/**
 * Shared F1 Telemetry & Circuit Kerb Geometry Engine
 * Single source of truth consumed by TrackMapCanvas, StandingsLiveView, and automated simulations.
 */

export function formatTelemetryGap(gapSec, lapsDown, retired, position, lang = 'ru') {
  if (retired) {
    return lang === 'en' ? 'OUT' : 'Сход';
  }
  if (position === 1 || gapSec === 0) {
    return lang === 'en' ? 'Leader' : 'Лидер';
  }
  if (lapsDown >= 1) {
    if (lang === 'en') {
      return lapsDown === 1 ? '+1 lap' : `+${lapsDown} laps`;
    }
    if (lapsDown === 1) return '+1 круг';
    if (lapsDown >= 2 && lapsDown <= 4) return `+${lapsDown} круга`;
    return `+${lapsDown} кругов`;
  }
  if (typeof gapSec === 'number' && Number.isFinite(gapSec)) {
    const val = gapSec.toFixed(3);
    return lang === 'en' ? `+${val}s` : `+${val} с`;
  }
  return '—';
}

export function formatTelemetryInterval(intervalSec, lapsDown, retired, position, lang = 'ru') {
  if (retired || position === 1) return '—';
  if (lapsDown >= 1 && (intervalSec === null || intervalSec === undefined || intervalSec > 55)) {
    return formatTelemetryGap(intervalSec, lapsDown, retired, position, lang);
  }
  if (typeof intervalSec === 'number' && Number.isFinite(intervalSec)) {
    const val = intervalSec.toFixed(3);
    return lang === 'en' ? `+${val}s` : `+${val} с`;
  }
  return '—';
}

// Cached per-bundle strictly forward-monotonic visual lap coordinates so cars NEVER drive backwards
// during OpenF1 pit-stop / lapped-car interval step jumps or Safety Car lap-duration shifts.
const monotonicCoordCache = new WeakMap();

function getMonotonicDriverCoords(bundle) {
  let cached = monotonicCoordCache.get(bundle);
  if (cached) return cached;

  const totalLaps = Math.max(1, Number(bundle?.totalLaps) || 58);
  const avgLapSec = Math.max(55, Number(bundle?.avgLapSeconds) || 88);
  const firstLapCps = bundle?.lapTelemetry?.['1'];
  const cpCount = Array.isArray(firstLapCps) && firstLapCps.length > 0
    ? firstLapCps.length
    : (Number(bundle?.checkpointsPerLap) || 8);

  const totalFrames = totalLaps * cpCount;
  const driverSeries = new Map(); // driver_number => Float64Array(totalFrames), NaN when retired/absent

  for (let lap = 1; lap <= totalLaps; lap++) {
    const cpList = bundle?.lapTelemetry?.[String(lap)];
    if (!Array.isArray(cpList)) continue;
    for (let k = 0; k < cpCount; k++) {
      const cp = cpList[k] || cpList[cpList.length - 1] || [];
      const f = (lap - 1) * cpCount + k;
      const leaderCoord = (lap - 1) + (k / cpCount);
      let prevGap = 0;
      for (let i = 0; i < cp.length; i++) {
        const [driverNum, , gapSec, , , retFlag] = cp[i];
        if (retFlag) continue;
        let g = i === 0 ? 0 : (typeof gapSec === 'number' ? gapSec : prevGap + 0.8);
        if (i > 0 && g < prevGap + 0.04) g = prevGap + 0.04;
        prevGap = g;
        let arr = driverSeries.get(driverNum);
        if (!arr) {
          arr = new Float64Array(totalFrames);
          arr.fill(NaN);
          driverSeries.set(driverNum, arr);
        }
        arr[f] = leaderCoord - (g / avgLapSec);
      }
    }
  }

  // Backward isotonic pass per driver: guarantees strictly forward motion (delta >= +0.008 laps/checkpoint)
  // so pit stops smoothly slow down into pit entry instead of speeding ahead and teleporting backwards.
  const minForwardStep = 0.008;
  for (const arr of driverSeries.values()) {
    for (let f = totalFrames - 2; f >= 0; f--) {
      if (!Number.isFinite(arr[f]) || !Number.isFinite(arr[f + 1])) continue;
      const maxAllowed = arr[f + 1] - minForwardStep;
      if (arr[f] > maxAllowed) {
        arr[f] = maxAllowed;
      }
    }
  }

  cached = { cpCount, totalFrames, driverSeries };
  monotonicCoordCache.set(bundle, cached);
  return cached;
}

/**
 * Computes exact live telemetry frame for a continuous race moment (liveLap, liveLapProgress).
 * - Timing table fields (position, gap_sec, interval_sec, laps_down) update at every sub-lap
 *   telemetry checkpoint (8 checkpoints per lap from OpenF1 /intervals + /laps sectors).
 * - Visual track coordinates (visualLapCoord, trackU) interpolate strictly forward-monotonic
 *   trajectories so cars NEVER drive backwards on pit stops, SC laps, or interval jumps.
 */
export function computeTelemetryFrame(bundle, liveLap, liveLapProgress = 0) {
  if (!bundle || !bundle.available) {
    return {
      lap: 1,
      progress: 0,
      checkpointIndex: 0,
      checkpointsPerLap: 8,
      sector: 1,
      lapDurSec: 88,
      rows: [],
    };
  }

  const totalLaps = Math.max(1, Number(bundle.totalLaps) || 58);
  const lap = Math.max(1, Math.min(totalLaps, Math.floor(Number(liveLap) || 1)));
  const progress = Math.max(0, Math.min(0.9999, Number(liveLapProgress) || 0));
  const lapKey = String(lap);

  const avgLapSec = Math.max(55, Number(bundle.avgLapSeconds) || 88);
  const lapDurSec = Math.max(55, Number(bundle.lapDurations?.[lapKey]) || avgLapSec);

  const lapStandingsRows = bundle.lapStandings?.[lapKey] || [];
  const staticByDriver = new Map();
  for (const r of lapStandingsRows) {
    staticByDriver.set(r.driver_number, r);
  }

  const lapCpList = bundle.lapTelemetry?.[lapKey] || null;
  const cpCount = Array.isArray(lapCpList) && lapCpList.length > 0
    ? lapCpList.length
    : (Number(bundle.checkpointsPerLap) || 1);

  const sector = progress < 0.3334 ? 1 : (progress < 0.6667 ? 2 : 3);

  // Fallback path if bundle lacks sub-lap lapTelemetry (older cache)
  if (!Array.isArray(lapCpList) || lapCpList.length === 0) {
    const nextLap = Math.min(totalLaps, lap + 1);
    const nextRows = bundle.lapStandings?.[String(nextLap)] || lapStandingsRows;
    const nextMap = new Map(nextRows.map((r) => [r.driver_number, r]));

    let prevSmooth = 0;
    const rows = lapStandingsRows.map((row, idx) => {
      const retired = Boolean(row.retired);
      const gapBefore = prevSmooth;
      const gCurr = typeof row.gap_sec === 'number' ? row.gap_sec : (idx === 0 ? 0 : gapBefore + 1.2);
      const nRow = nextMap.get(row.driver_number);
      const gNext = nRow && !nRow.retired && typeof nRow.gap_sec === 'number' ? nRow.gap_sec : gCurr;
      const smoothGap = retired ? null : (idx === 0 ? 0 : Math.max(gapBefore + 0.05, gCurr + (gNext - gCurr) * progress));
      if (smoothGap !== null) prevSmooth = smoothGap;

      const intervalSec = (idx === 0 || retired || smoothGap === null)
        ? null
        : Number(Math.max(0.05, smoothGap - gapBefore).toFixed(3));
      const raceLapCoord = smoothGap === null ? null : ((lap - 1) + progress - smoothGap / lapDurSec);
      const trackU = raceLapCoord === null ? null : (((raceLapCoord % 1) + 1) % 1);

      return {
        ...row,
        position: idx + 1,
        gap_sec: retired ? null : Number((smoothGap ?? 0).toFixed(3)),
        interval_sec: intervalSec,
        smoothGapSec: smoothGap,
        raceLapCoord,
        trackU,
        gap_ru: formatTelemetryGap(smoothGap, row.laps_down || 0, retired, idx + 1, 'ru'),
        gap_en: formatTelemetryGap(smoothGap, row.laps_down || 0, retired, idx + 1, 'en'),
        interval_ru: formatTelemetryInterval(intervalSec, row.laps_down || 0, retired, idx + 1, 'ru'),
        interval_en: formatTelemetryInterval(intervalSec, row.laps_down || 0, retired, idx + 1, 'en'),
      };
    });

    return { lap, progress, checkpointIndex: 0, checkpointsPerLap: 1, sector, lapDurSec, rows };
  }

  const exactCp = progress * cpCount;
  const cpIdx = Math.min(cpCount - 1, Math.floor(exactCp));
  const alpha = Math.max(0, Math.min(1, exactCp - cpIdx));

  const currCp = lapCpList[cpIdx] || [];
  let nextCp = null;
  if (cpIdx + 1 < cpCount) {
    nextCp = lapCpList[cpIdx + 1];
  } else if (lap < totalLaps && Array.isArray(bundle.lapTelemetry?.[String(lap + 1)])) {
    nextCp = bundle.lapTelemetry[String(lap + 1)][0] || currCp;
  } else {
    nextCp = currCp;
  }

  const nextByDriver = new Map();
  for (const tup of nextCp) {
    nextByDriver.set(tup[0], tup);
  }

  // Each compact tuple: [driver_number, position, gap_sec, interval_sec, laps_down, retired]
  const mono = getMonotonicDriverCoords(bundle);
  const frameIdx = (lap - 1) * cpCount + cpIdx;
  const nextFrameIdx = Math.min(mono.totalFrames - 1, frameIdx + 1);
  const assembled = [];
  let prevSmoothGap = 0;

  for (let i = 0; i < currCp.length; i++) {
    const [driverNum, pos, gapSec, intervalSec, lapsDown, retFlag] = currCp[i];
    const retired = Boolean(retFlag);
    const meta = staticByDriver.get(driverNum) || {
      compound: 'MEDIUM',
      pits: 0,
      lap_duration: null,
    };

    const nextTup = nextByDriver.get(driverNum);
    const nextGap = nextTup && !nextTup[5] && typeof nextTup[2] === 'number' ? nextTup[2] : gapSec;

    let smoothGapSec = null;
    if (!retired) {
      if (i === 0) {
        smoothGapSec = 0;
        prevSmoothGap = 0;
      } else {
        const g0 = typeof gapSec === 'number' ? gapSec : prevSmoothGap + 0.8;
        const g1 = typeof nextGap === 'number' ? nextGap : g0;
        let blended = g0 + (g1 - g0) * alpha;
        if (blended < prevSmoothGap + 0.04) {
          blended = prevSmoothGap + 0.04;
        }
        smoothGapSec = blended;
        prevSmoothGap = blended;
      }
    }

    const raceLapCoord = smoothGapSec === null
      ? null
      : ((lap - 1) + progress - (smoothGapSec / avgLapSec));

    let visualLapCoord = raceLapCoord;
    if (!retired) {
      const series = mono.driverSeries.get(driverNum);
      if (series && Number.isFinite(series[frameIdx])) {
        const c0 = series[frameIdx];
        const c1 = nextFrameIdx > frameIdx && Number.isFinite(series[nextFrameIdx])
          ? series[nextFrameIdx]
          : (c0 + 1 / cpCount);
        visualLapCoord = c0 + (c1 - c0) * alpha;
      }
    }

    const trackU = visualLapCoord === null
      ? null
      : (((visualLapCoord % 1) + 1) % 1);

    const effLapsDown = retired
      ? 0
      : Math.max(lapsDown || 0, Math.floor((gapSec || 0) / lapDurSec));

    assembled.push({
      driver_number: driverNum,
      position: pos,
      compound: meta.compound || 'MEDIUM',
      pits: meta.pits || 0,
      lap_duration: meta.lap_duration ?? null,
      gap_sec: retired ? null : gapSec,
      interval_sec: retired ? null : intervalSec,
      laps_down: effLapsDown,
      retired,
      smoothGapSec,
      raceLapCoord,
      visualLapCoord,
      trackU,
      gap_ru: formatTelemetryGap(gapSec, effLapsDown, retired, pos, 'ru'),
      gap_en: formatTelemetryGap(gapSec, effLapsDown, retired, pos, 'en'),
      interval_ru: formatTelemetryInterval(intervalSec, effLapsDown, retired, pos, 'ru'),
      interval_en: formatTelemetryInterval(intervalSec, effLapsDown, retired, pos, 'en'),
    });
  }

  return {
    lap,
    progress,
    checkpointIndex: cpIdx,
    checkpointsPerLap: cpCount,
    sector,
    lapDurSec,
    rows: assembled,
  };
}

/**
 * Computes clean, contiguous corner centerline runs for drawing flush red/white kerbs
 * underneath the matte asphalt stroke (eliminating parallel-offset geometry glitches and
 * smeared round-cap textures).
 * Guarantees:
 * - Only placed on real bends (5-point smoothed curvature above threshold).
 * - Filters out tiny stray fragments shorter than `minArcPx` in screen space.
 * - Lies directly on the exact projected track centerline so kerbs hug both track edges seamlessly.
 */
export function computeSmoothKerbs(pts, projected, minArcPx = 14) {
  const n = Math.min(pts.length, projected.length);
  if (n < 12) return [];

  // 1. Signed turning angle at every point using 2-point chord to ignore GPS micro-noise
  const rawCurv = new Array(n).fill(0);
  for (let i = 0; i < n; i++) {
    const pPrev = pts[(i - 2 + n) % n];
    const pCurr = pts[i];
    const pNext = pts[(i + 2) % n];
    const v1x = pCurr[0] - pPrev[0];
    const v1y = pCurr[1] - pPrev[1];
    const v2x = pNext[0] - pCurr[0];
    const v2y = pNext[1] - pCurr[1];
    const cross = v1x * v2y - v1y * v2x;
    const dot = v1x * v2x + v1y * v2y;
    rawCurv[i] = Math.atan2(cross, dot);
  }

  // 2. Smooth curvature with 5-point Gaussian-like kernel [1, 2, 3, 2, 1] / 9
  const smoothCurv = new Array(n).fill(0);
  const weights = [1, 2, 3, 2, 1];
  for (let i = 0; i < n; i++) {
    let sum = 0;
    for (let k = -2; k <= 2; k++) {
      sum += rawCurv[(i + k + n) % n] * weights[k + 2];
    }
    smoothCurv[i] = sum / 9;
  }

  // 3. Extract contiguous corner runs where |curvature| exceeds bend threshold
  const threshold = 0.14;
  const active = smoothCurv.map((c) => (Math.abs(c) >= threshold ? 1 : 0));

  // Merge 1-2 point micro-gaps between adjacent bends (e.g. tight S-curves / chicanes)
  for (let i = 0; i < n; i++) {
    if (!active[i] && active[(i - 1 + n) % n] && active[(i + 1) % n]) {
      active[i] = 1;
    }
  }

  let startOffset = active.findIndex((s) => s === 0);
  if (startOffset === -1) startOffset = 0;

  const runs = [];
  let current = [];
  for (let step = 0; step < n; step++) {
    const idx = (startOffset + step) % n;
    if (active[idx]) {
      current.push(idx);
    } else if (current.length > 0) {
      runs.push(current);
      current = [];
    }
  }
  if (current.length > 0) runs.push(current);

  // 4. Build exact centerline screen polylines with smooth 1-point entry/exit, filtering short crumbs
  const arcs = [];
  for (const idxs of runs) {
    if (idxs.length < 3) continue;
    const first = (idxs[0] - 1 + n) % n;
    const last = (idxs[idxs.length - 1] + 1) % n;
    const fullIdxs = [first, ...idxs, last];

    const points = fullIdxs.map((i) => [projected[i][0], projected[i][1]]);
    let arcLen = 0;
    for (let j = 1; j < points.length; j++) {
      arcLen += Math.hypot(points[j][0] - points[j - 1][0], points[j][1] - points[j - 1][1]);
    }
    if (arcLen >= minArcPx) {
      arcs.push({ points, lengthPx: arcLen });
    }
  }

  return arcs;
}

/**
 * Builds a physically realistic F1 longitudinal speed & time-to-arc-length map for a closed circuit.
 * Uses curvature-based lateral grip limits + cyclic forward (acceleration) / backward (braking)
 * velocity passes so cars fly down straights (~320 km/h), brake hard into hairpins (~75-95 km/h),
 * visibly bunch up in braking zones, and STILL complete every lap in exact real lapDurSec.
 */
export function buildTrackSpeedTimeMap(pts) {
  const n = Array.isArray(pts) ? pts.length : 0;
  if (n < 8) {
    return { cumTime: [0, 1], speeds: [1], minSpeed: 1, maxSpeed: 1 };
  }

  // 1. Curvature magnitude at each point (2-step chord + 5-point smoothing)
  const rawMag = new Array(n).fill(0);
  for (let i = 0; i < n; i++) {
    const pPrev = pts[(i - 2 + n) % n];
    const pCurr = pts[i];
    const pNext = pts[(i + 2) % n];
    const v1x = pCurr[0] - pPrev[0];
    const v1y = pCurr[1] - pPrev[1];
    const v2x = pNext[0] - pCurr[0];
    const v2y = pNext[1] - pCurr[1];
    const cross = v1x * v2y - v1y * v2x;
    const dot = v1x * v2x + v1y * v2y;
    rawMag[i] = Math.abs(Math.atan2(cross, dot));
  }

  const smoothMag = new Array(n).fill(0);
  const w = [1, 2, 3, 2, 1];
  for (let i = 0; i < n; i++) {
    let s = 0;
    for (let k = -2; k <= 2; k++) {
      s += rawMag[(i + k + n) % n] * w[k + 2];
    }
    smoothMag[i] = s / 9;
  }

  // 2. Cornering speed ceiling from lateral-G limit (normalized 0.24..1.0)
  const speeds = new Array(n);
  for (let i = 0; i < n; i++) {
    const k = smoothMag[i];
    speeds[i] = Math.max(0.24, Math.min(1.0, 1.0 / (1.0 + 3.4 * Math.pow(k, 1.35))));
  }

  // 3. Two cyclic passes of F1 braking (backward) & acceleration (forward)
  const brakeStepV2 = 0.22; // sharp carbon-ceramic braking zone before corners
  const accelStepV2 = 0.095; // progressive traction acceleration exiting corners
  for (let pass = 0; pass < 2; pass++) {
    for (let i = n - 1; i >= 0; i--) {
      const nextV = speeds[(i + 1) % n];
      const maxBrakeV = Math.sqrt(nextV * nextV + brakeStepV2);
      if (speeds[i] > maxBrakeV) speeds[i] = maxBrakeV;
    }
    for (let i = 0; i < n; i++) {
      const prevV = speeds[(i - 1 + n) % n];
      const maxAccelV = Math.sqrt(prevV * prevV + accelStepV2);
      if (speeds[i] > maxAccelV) speeds[i] = maxAccelV;
    }
  }

  // 4. Integrate segment travel time dt = 1 / vMid around the closed loop & normalize to [0, 1]
  const cumTime = new Array(n + 1).fill(0);
  let totalTime = 0;
  let minSpeed = Infinity;
  let maxSpeed = 0;
  for (let i = 0; i < n; i++) {
    const v0 = speeds[i];
    const v1 = speeds[(i + 1) % n];
    if (v0 < minSpeed) minSpeed = v0;
    if (v0 > maxSpeed) maxSpeed = v0;
    const vMid = Math.max(0.15, (v0 + v1) * 0.5);
    totalTime += 1 / vMid;
    cumTime[i + 1] = totalTime;
  }

  for (let i = 0; i <= n; i++) {
    cumTime[i] = cumTime[i] / totalTime;
  }
  cumTime[0] = 0;
  cumTime[n] = 1;

  return { cumTime, speeds, minSpeed, maxSpeed };
}

/**
 * Strictly monotonic mapping from normalized lap time fraction [0, 1) -> arc-length coordinate u [0, 1).
 */
export function timeToArcU(timeMap, timeFrac) {
  const wrapped = ((timeFrac % 1) + 1) % 1;
  const cum = timeMap?.cumTime;
  if (!cum || cum.length < 3) return wrapped;

  const n = cum.length - 1;
  let lo = 0;
  let hi = n;
  while (lo + 1 < hi) {
    const mid = (lo + hi) >> 1;
    if (cum[mid] <= wrapped) lo = mid;
    else hi = mid;
  }

  const t0 = cum[lo];
  const t1 = cum[lo + 1];
  const local = t1 > t0 ? (wrapped - t0) / (t1 - t0) : 0;
  return (lo + Math.max(0, Math.min(1, local))) / n;
}
