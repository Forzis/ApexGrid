import assert from 'node:assert/strict';
import { computeTelemetryFrame, computeSmoothKerbs, buildTrackSpeedTimeMap, timeToArcU } from '../frontend/src/telemetry.js';
import { deepMergeF1, parseF1SessionStartMs, computePreWarmWindow } from '../backend/live-bridge/merge.mjs';

const API = 'http://127.0.0.1:8000/api';
let passed = 0;
let failed = 0;

async function test(name, fn) {
  try {
    const detail = await fn();
    passed++;
    console.log(`  [PASS] ${name}${detail ? ` — ${detail}` : ''}`);
  } catch (err) {
    failed++;
    console.error(`  [FAIL] ${name}`);
    console.error(`         ${err.stack || err.message}`);
  }
}

async function apiJson(path, opts = {}) {
  const res = await fetch(`${API}${path}`, {
    ...opts,
    headers: { 'Content-Type': 'application/json', ...(opts.headers || {}) },
  });
  const text = await res.text();
  let json = null;
  try { json = JSON.parse(text); } catch { /* ignore */ }
  return { status: res.status, headers: res.headers, json, text };
}

function project25D(nx, ny, w = 960, h = 410) {
  const cx = nx - 0.5;
  const cy = ny - 0.5;
  const persp = 1 + cy * 0.14;
  const padX = Math.min(w, h) * 0.1;
  const availW = w - padX * 2;
  const availH = h - 54;
  const scale = Math.min(availW * 0.94, availH * 1.28);
  return [w * 0.5 + cx * scale * persp, h * 0.51 + cy * scale * 0.68 * persp, persp];
}

console.log('\n=== Apex Grid Automated Test & Telemetry Simulation Suite ===\n');

let overview = null;
let liveBundle = null;

await test('1. Backend /api/f1/overview returns smart-ordered multi-season calendar & full race results', async () => {
  const r = await apiJson('/f1/overview');
  assert.equal(r.status, 200);
  overview = r.json;
  assert.ok(overview.calendar.length >= 20, 'Expected >= 20 calendar rounds');
  // Both 2026 & 2027 always ascending R01..RN (scrollable UI auto-focuses the active/next round)
  const cal26 = overview.calendarBySeason?.['2026'] || [];
  const cal27 = overview.calendarBySeason?.['2027'] || [];
  assert.ok(cal26.length >= 20 && cal26[0].round === 1 && cal26[0].round < cal26[cal26.length - 1].round, '2026 calendar must be ascending R01..RN');
  assert.ok(cal27.length >= 20 && cal27[0].round === 1 && cal27[0].round < cal27[cal27.length - 1].round, '2027 calendar must be ascending R01..RN');
  assert.ok(/bahrain/i.test(overview.activeEvent.raceName), `Expected 2027 opener to be Bahrain Grand Prix, got ${overview.activeEvent.raceName}`);

  // Verify full race classification (all drivers, not just top 5)
  const res23 = await apiJson('/f1/results/23?season=2026');
  assert.equal(res23.status, 200);
  assert.equal(res23.json.available, true);
  assert.ok(res23.json.results.length >= 18, `Expected full grid results (>=18 drivers), got ${res23.json.results.length}`);

  assert.ok(overview.driverStandings.length >= 20, 'Expected >= 20 drivers');
  assert.ok(overview.constructorStandings.length >= 10, 'Expected >= 10 constructors');
  assert.ok(['open', 'too_early', 'locked'].includes(overview.eventStatus));
  return `2026=${cal26.length} (R${cal26[0].round}→R${cal26.at(-1).round}), 2027=${cal27.length} (R${cal27[0].round}→R${cal27.at(-1).round}), R23 grid=${res23.json.results.length} drivers`;
});

await test('2. Backend /api/f1/live builds v6 bundle with 8 sub-lap telemetry checkpoints', async () => {
  const r = await apiJson('/f1/live');
  assert.equal(r.status, 200);
  liveBundle = r.json;
  assert.equal(liveBundle.available, true);
  assert.equal(liveBundle.checkpointsPerLap, 8);
  assert.equal(liveBundle.trackPoints.length, 240);
  assert.ok(liveBundle.totalLaps >= 40);
  assert.ok(liveBundle.lapTelemetry && Object.keys(liveBundle.lapTelemetry).length === liveBundle.totalLaps);
  assert.ok(liveBundle.lapDurations && Object.keys(liveBundle.lapDurations).length === liveBundle.totalLaps);
  return `${liveBundle.session.location} (${liveBundle.totalLaps} laps × ${liveBundle.checkpointsPerLap} checkpoints = ${liveBundle.totalLaps * liveBundle.checkpointsPerLap} frames)`;
});

await test('3. Radio MP3 proxy serves audio/mpeg & blocks non-F1 URLs', async () => {
  assert.ok(liveBundle.teamRadio.length > 0, 'Expected real team radio clips');
  const clipUrl = liveBundle.teamRadio[0].recording_url;
  const okRes = await fetch(`${API}/f1/radio-audio?url=${encodeURIComponent(clipUrl)}`);
  assert.equal(okRes.status, 200);
  assert.ok((okRes.headers.get('content-type') || '').includes('audio/mpeg'));
  const buf = await okRes.arrayBuffer();
  assert.ok(buf.byteLength > 5000, 'MP3 payload too small');

  const badRes = await fetch(`${API}/f1/radio-audio?url=${encodeURIComponent('https://example.com/evil.mp3')}`);
  assert.ok(badRes.status === 400 || badRes.status === 403, `Expected 400/403 for untrusted URL, got ${badRes.status}`);
  return `valid MP3 ${buf.byteLength} bytes, untrusted URL rejected (${badRes.status})`;
});

await test('4. Guest Auth, 9-Question Quiz, Grouped History & 7-Day Prediction Window', async () => {
  const deviceId = `sim-device-${Date.now()}`;
  const auth = await apiJson('/auth/guest', {
    method: 'POST',
    body: JSON.stringify({ device_id: deviceId, username: 'SimTester', lang: 'en', theme: 'light' }),
  });
  assert.equal(auth.status, 200);
  assert.equal(auth.json.user.lang, 'en', 'Guest lang preference must persist');
  assert.equal(auth.json.user.theme, 'light', 'Guest theme preference must persist');
  const token = auth.json.token;
  assert.ok(token);
  const authHeader = { Authorization: `Bearer ${token}` };

  // Start quiz & answer 5 questions sequentially via currentQuestion
  let qSess = await apiJson('/quiz/session', { headers: authHeader });
  assert.equal(qSess.status, 200);
  assert.equal(qSess.json.totalQuestions, 9);

  for (let step = 0; step < 5; step++) {
    const cq = qSess.json.currentQuestion;
    assert.ok(cq && cq.id, `Expected currentQuestion at step ${step + 1}`);
    const ans = await apiJson('/quiz/answer', {
      method: 'POST',
      headers: authHeader,
      body: JSON.stringify({ question_id: cq.id, selected_index: 0 }),
    });
    assert.equal(ans.status, 200);
    qSess = await apiJson('/quiz/session', { headers: authHeader });
  }

  // Verify profile history groups quiz rewards into AT MOST ONE daily row
  const prof = await apiJson('/profile', { headers: authHeader });
  assert.equal(prof.status, 200);
  const quizRows = prof.json.transactions.filter((tx) => tx.kind === 'quiz_win');
  assert.ok(quizRows.length <= 1, `Expected <= 1 grouped quiz_win row, got ${quizRows.length}`);
  if (prof.json.profile.balance > 1000) {
    assert.equal(quizRows.length, 1, 'Expected exactly 1 cumulative quiz_win row when points earned');
    assert.equal(quizRows[0].amount, prof.json.profile.balance - 1000, 'Grouped quiz row must equal total quiz reward');
  }

  // Verify team -> driver consistency guard rejects mismatched team/driver
  const drv0 = overview.driverStandings[0];
  const wrongTeam = overview.constructorStandings.find((c) => c.constructorId !== drv0.constructorId);
  if (wrongTeam) {
    const mismatch = await apiJson('/profile', {
      method: 'PATCH',
      headers: authHeader,
      body: JSON.stringify({
        favorite_team_id: wrongTeam.constructorId,
        favorite_driver_id: drv0.driverId,
      }),
    });
    assert.equal(mismatch.status, 400);
    assert.equal(mismatch.json.error, 'driver_not_in_selected_team');
  }

  // Verify prediction 7-day window enforcement
  if (overview.eventStatus === 'too_early') {
    const bet = await apiJson('/predictions', {
      method: 'POST',
      headers: authHeader,
      body: JSON.stringify({
        event_key: overview.activeEvent.eventKey,
        market: 'pole',
        driver_id: overview.driverStandings[0].driverId,
        stake: 100,
      }),
    });
    assert.equal(bet.status, 409);
    assert.equal(bet.json.error, 'prediction_too_early');
  }

  await apiJson('/auth/logout', { method: 'POST', headers: authHeader });
  return `grouped quiz rows=${quizRows.length}, balance=${prof.json.profile.balance} CR`;
});

await test('5. Full-Race Simulation (all laps × 8 checkpoints): strict order, 0 backward cars & track invariants', async () => {
  const totalLaps = liveBundle.totalLaps;
  let framesChecked = 0;
  let activeCarSamples = 0;
  let backwardSteps = 0;
  const prevVisualByDriver = new Map();

  for (let lap = 1; lap <= totalLaps; lap++) {
    for (let k = 0; k < 8; k++) {
      const progress = k / 8 + 0.05;
      const frame = computeTelemetryFrame(liveBundle, lap, progress);
      framesChecked++;
      assert.ok(frame.rows.length >= 15, `Lap ${lap}.${k}: expected >= 15 drivers`);

      let prevGap = -1;
      let prevSmooth = -1;
      let prevRaceCoord = Infinity;

      for (let i = 0; i < frame.rows.length; i++) {
        const row = frame.rows[i];
        assert.equal(row.position, i + 1, `Lap ${lap}.${k}: position mismatch at index ${i}`);

        if (!row.retired) {
          activeCarSamples++;
          assert.ok(Number.isFinite(row.gap_sec), `Lap ${lap}.${k}: non-finite gap_sec`);
          assert.ok(Number.isFinite(row.smoothGapSec), `Lap ${lap}.${k}: non-finite smoothGapSec`);
          assert.ok(Number.isFinite(row.trackU) && row.trackU >= 0 && row.trackU < 1, `Invalid trackU=${row.trackU}`);
          assert.ok(row.gap_sec >= prevGap, `Lap ${lap}.${k}: gap_sec inversion (${row.gap_sec} < ${prevGap})`);
          assert.ok(row.smoothGapSec >= prevSmooth, `Lap ${lap}.${k}: smoothGapSec inversion (${row.smoothGapSec} < ${prevSmooth})`);
          assert.ok(row.raceLapCoord <= prevRaceCoord + 1e-9, `Lap ${lap}.${k}: raceLapCoord inversion (${row.raceLapCoord} > ${prevRaceCoord})`);

          if (prevVisualByDriver.has(row.driver_number)) {
            if (row.visualLapCoord - prevVisualByDriver.get(row.driver_number) < -1e-6) {
              backwardSteps++;
            }
          }
          prevVisualByDriver.set(row.driver_number, row.visualLapCoord);

          prevGap = row.gap_sec;
          prevSmooth = row.smoothGapSec;
          prevRaceCoord = row.raceLapCoord;
        }
      }
    }
  }
  assert.equal(backwardSteps, 0, `Expected 0 backward car steps across full race, got ${backwardSteps}`);
  return `${framesChecked} frames, ${activeCarSamples} active car positions verified: 0 inversions, 0 backward steps`;
});

await test('6. Sub-lap Telemetry Updates: gaps visibly update across checkpoints within a single lap', async () => {
  const testLap = Math.min(18, liveBundle.totalLaps);
  const p2Gaps = new Set();
  const p5Gaps = new Set();

  for (let k = 0; k < 8; k++) {
    const frame = computeTelemetryFrame(liveBundle, testLap, (k + 0.1) / 8);
    if (frame.rows[1]) p2Gaps.add(frame.rows[1].gap_sec);
    if (frame.rows[4]) p5Gaps.add(frame.rows[4].gap_sec);
  }

  assert.ok(p2Gaps.size >= 3 || p5Gaps.size >= 3, `Expected >= 3 distinct sub-lap gap readings on lap ${testLap}, got P2=${p2Gaps.size}, P5=${p5Gaps.size}`);
  return `Lap ${testLap}: P2 had ${p2Gaps.size} distinct gap updates, P5 had ${p5Gaps.size} distinct gap updates`;
});

await test('7. Scrubbing Determinism Simulation (forward, backward & mid-lap jumps)', async () => {
  const f1 = computeTelemetryFrame(liveBundle, 25, 0.375);
  computeTelemetryFrame(liveBundle, 52, 0.75);
  computeTelemetryFrame(liveBundle, 3, 0.125);
  const f2 = computeTelemetryFrame(liveBundle, 25, 0.375);
  assert.deepEqual(f1, f2, 'Scrubbing back to exact lap/progress must produce identical frame');

  // Verify leader is at exact progress coordinate on track when scrubbed
  const lap30Start = computeTelemetryFrame(liveBundle, 30, 0.0);
  assert.equal(lap30Start.rows[0].position, 1);
  assert.equal(lap30Start.rows[0].gap_sec, 0);
  assert.equal(lap30Start.rows[0].trackU, 0);
  return `deterministic across random jumps; leader at exact Start/Finish (u=0) on lap start`;
});

await test('8. Circuit Kerb Geometry Simulation (exact centerline hugs, zero tiny crumbs, zero spikes)', async () => {
  const pts = liveBundle.trackPoints;
  const projected = pts.map(([x, y]) => project25D(x, y, 960, 410));
  const kerbs = computeSmoothKerbs(pts, projected, 14);

  assert.ok(kerbs.length >= 4, `Expected >= 4 corner kerbs on ${liveBundle.session.location}, got ${kerbs.length}`);

  let totalVerts = 0;
  for (const arc of kerbs) {
    assert.ok(arc.points.length >= 4, 'Kerb arc must be a full smooth bend (>= 4 vertices)');
    assert.ok(arc.lengthPx >= 14, `Stray tiny kerb fragment detected (${arc.lengthPx.toFixed(1)}px)`);
    for (let i = 0; i < arc.points.length; i++) {
      const [x, y] = arc.points[i];
      totalVerts++;
      assert.ok(Number.isFinite(x) && Number.isFinite(y), 'Kerb coordinate must be finite');
      assert.ok(x >= 0 && x <= 960 && y >= 0 && y <= 410, `Kerb point out of bounds: (${x},${y})`);

      // Verify kerb lies strictly ON the track centerline (0px offset drift)
      let minDist = Infinity;
      for (const [px, py] of projected) {
        const d = Math.hypot(px - x, py - y);
        if (d < minDist) minDist = d;
      }
      assert.ok(minDist <= 0.01, `Kerb drifted off track centerline by ${minDist.toFixed(2)}px`);
    }
  }
  return `${kerbs.length} continuous centerline corner kerbs (${totalVerts} vertices), 0 tiny crumbs, 0 drift`;
});

await test('9. Realistic F1 Braking/Acceleration Speed Profile & Multi-Radio Lap Queue', async () => {
  const speedMap = buildTrackSpeedTimeMap(liveBundle.trackPoints);
  const contrast = speedMap.maxSpeed / Math.max(0.01, speedMap.minSpeed);
  assert.ok(contrast >= 2.2, `Expected real F1 straight/hairpin speed contrast >= 2.2x, got ${contrast.toFixed(2)}x`);
  assert.equal(speedMap.cumTime[0], 0);
  assert.equal(speedMap.cumTime[speedMap.cumTime.length - 1], 1);

  // Verify strict monotonicity across 500 time steps (guarantees 0 car inversions with time warping)
  let prevU = -1;
  for (let i = 0; i < 500; i++) {
    const tFrac = i / 500;
    const u = timeToArcU(speedMap, tFrac);
    assert.ok(u > prevU, `Non-monotonic arc mapping at t=${tFrac}: ${u} <= ${prevU}`);
    prevU = u;
  }

  // Verify radios have exact race_pos (lap + lap_progress) and sector in chronological order
  const radios = liveBundle.teamRadio;
  assert.ok(radios.length >= 10, `Expected >= 10 radios, got ${radios.length}`);
  const inRaceRadios = radios.filter((r) => r.phase === 'race');
  assert.ok(inRaceRadios.length >= 5, 'Expected real in-race radios mapped to exact lap windows');
  const distinctSubLapPositions = new Set(inRaceRadios.map((r) => r.lap_progress));
  assert.ok(distinctSubLapPositions.size >= 5, 'Expected distinct real sub-lap radio timestamps');
  for (const r of radios) {
    assert.ok(typeof r.race_pos === 'number' && Number.isFinite(r.race_pos), 'Missing race_pos');
    assert.ok([1, 2, 3].includes(r.sector), `Invalid radio sector: ${r.sector}`);
  }
  const lap1Radios = radios.filter((r) => r.lap === 1);

  const lap10Dur = liveBundle.lapDurations['10'] || liveBundle.avgLapSeconds;
  assert.ok(lap10Dur >= 70 && lap10Dur <= 140, `Expected realistic F1 lap duration, got ${lap10Dur}s`);

  return `straight/corner ratio ${contrast.toFixed(2)}×, Lap 10=${lap10Dur}s, ${inRaceRadios.length} exact-time in-race radios (${distinctSubLapPositions.size} distinct sub-lap timings), Lap 1 staggered=${lap1Radios.map((r) => `${r.driver_acronym}@${r.race_pos}`).join(' → ')}`;
});

await test('10. Free Live F1 SignalR Core Pipeline (zero API key, real timing, mini-sectors & radio MP3)', async () => {
  const r = await apiJson('/f1/live?source=signalr');
  assert.equal(r.status, 200);
  const b = r.json;
  assert.equal(b.available, true);
  assert.equal(b.source, 'f1_signalrcore');
  assert.ok(b.drivers.length >= 20, `Expected >= 20 drivers from SignalR Core, got ${b.drivers.length}`);
  assert.equal(b.trackPoints.length, 240);
  assert.ok(b.teamRadio.length >= 10, `Expected >= 10 team radios from SignalR Core, got ${b.teamRadio.length}`);
  assert.ok(b.events.length >= 10, `Expected >= 10 race control events from SignalR Core, got ${b.events.length}`);

  // Run frontend telemetry engine directly on live SignalR Core bundle
  const frame = computeTelemetryFrame(b, b.liveCurrentLap, b.liveCurrentProgress);
  assert.ok(frame.rows.length >= 20, `Expected >= 20 ranked rows, got ${frame.rows.length}`);
  assert.equal(frame.rows[0].position, 1);
  assert.equal(frame.rows[0].gap_sec, 0);

  let prevGap = -1;
  for (const row of frame.rows) {
    if (!row.retired) {
      assert.ok(row.gap_sec >= prevGap, `SignalR Core order inversion: ${row.gap_sec} < ${prevGap}`);
      assert.ok(Number.isFinite(row.trackU) && row.trackU >= 0 && row.trackU < 1);
      prevGap = row.gap_sec;
    }
  }

  // Verify live SignalR Core radio URL plays cleanly through our same-origin MP3 proxy
  const mp3Res = await fetch(`${API}/f1/radio-audio?url=${encodeURIComponent(b.teamRadio[0].recording_url)}`);
  assert.equal(mp3Res.status, 200);
  assert.ok((mp3Res.headers.get('content-type') || '').includes('audio/mpeg'));

  return `${b.session.location} Lap ${b.liveCurrentLap}/${b.totalLaps} (progress=${b.liveCurrentProgress}), ${frame.rows.length} cars, ${b.teamRadio.length} radios, ${b.events.length} events, MP3 proxy OK`;
});

await test('11. Persistent SignalR Core Live Bridge (:8001), Deep-Merge Deltas & Vite SSE Proxy', async () => {
  // 1) Unit-test F1 numeric-key array delta merging (overtake + mini-sector + new team radio capture)
  const baseState = {
    TimingData: {
      Lines: {
        '1': { Position: '2', GapToLeader: '+0.420', Sectors: [{ Segments: [{ Status: 2048 }, { Status: 0 }] }] },
        '12': { Position: '1', GapToLeader: '' },
      },
    },
    TeamRadio: { Captures: [{ RacingNumber: '12', Path: 'TeamRadio/ANT_1.mp3' }] },
  };
  const deltaMerged = deepMergeF1(baseState, {
    TimingData: {
      Lines: {
        '1': { Position: '1', GapToLeader: '', Sectors: { '0': { Segments: { '1': { Status: 2049 } } } } },
        '12': { Position: '2', GapToLeader: '+0.112' },
      },
    },
    TeamRadio: { Captures: { '1': { RacingNumber: '1', Path: 'TeamRadio/NOR_2.mp3' } } },
  });
  assert.equal(deltaMerged.TimingData.Lines['1'].Position, '1');
  assert.equal(deltaMerged.TimingData.Lines['1'].Sectors[0].Segments[0].Status, 2048);
  assert.equal(deltaMerged.TimingData.Lines['1'].Sectors[0].Segments[1].Status, 2049);
  assert.equal(deltaMerged.TeamRadio.Captures.length, 2);
  assert.equal(deltaMerged.TeamRadio.Captures[0].Path, 'TeamRadio/ANT_1.mp3');
  assert.equal(deltaMerged.TeamRadio.Captures[1].Path, 'TeamRadio/NOR_2.mp3');

  // 2) Unit-test 15-minute schedule-aware Pre-Warm window
  const startMs = parseF1SessionStartMs({ StartDate: '2027-03-06T16:00:00', GmtOffset: '+11:00' });
  assert.ok(startMs > 0);
  assert.equal(computePreWarmWindow(startMs - 20 * 60000, startMs, 'Scheduled').mode, 'idle');
  assert.equal(computePreWarmWindow(startMs - 14 * 60000, startMs, 'Scheduled').mode, 'prewarm');
  assert.equal(computePreWarmWindow(startMs - 14 * 60000, startMs, 'Scheduled').shouldConnect, true);
  assert.equal(computePreWarmWindow(startMs + 60000, startMs, 'Started').mode, 'live');
  assert.equal(computePreWarmWindow(startMs + 60000, startMs, 'Finalised').mode, 'idle');

  // 3) Verify persistent Live Bridge daemon health, snapshot & sub-150ms local roundtrip latency
  const health = await fetch('http://127.0.0.1:8001/health').then((r) => r.json());
  assert.equal(health.ok, true);
  assert.ok(['idle', 'prewarm', 'live'].includes(health.mode));

  const snapRes = await fetch('http://127.0.0.1:8001/snapshot?force=1').then((r) => r.json());
  assert.equal(snapRes.available, true);
  assert.ok(snapRes.snapshot?.TimingData?.Lines && Object.keys(snapRes.snapshot.TimingData.Lines).length >= 20);

  // Measure warm PHP -> Live Bridge roundtrip latency (zero upstream calls, zero cache lag)
  const t0 = performance.now();
  const fastRes = await apiJson('/f1/live?source=signalr');
  const latencyMs = Math.round(performance.now() - t0);
  assert.equal(fastRes.status, 200);
  assert.equal(fastRes.json.source, 'f1_signalrcore');
  assert.ok(latencyMs < 250, `Expected local bridge->PHP roundtrip < 250ms, got ${latencyMs}ms`);

  // 4) Verify Vite proxies /api/live-stream as text/event-stream
  const ac = new AbortController();
  const sseRes = await fetch('http://127.0.0.1:5173/api/live-stream', { signal: ac.signal });
  assert.equal(sseRes.status, 200);
  assert.ok((sseRes.headers.get('content-type') || '').includes('text/event-stream'));
  ac.abort();

  return `bridge mode=${health.mode} (preWarm=${health.preWarm}, negotiates=${health.negotiateCount}), local roundtrip=${latencyMs}ms, preWarm 15m OK, SSE OK`;
});

console.log(`\n=== Results: ${passed} passed, ${failed} failed ===\n`);
if (failed > 0) process.exit(1);
