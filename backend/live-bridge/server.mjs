import http from 'node:http';
import { deepMergeF1, parseF1SessionStartMs, computePreWarmWindow } from './merge.mjs';

const PORT = Number(process.env.LIVE_BRIDGE_PORT || 8001);
const HOST = process.env.LIVE_BRIDGE_HOST || '127.0.0.1';
const RS = '\x1e';
const TOPICS = [
  'SessionInfo',
  'DriverList',
  'TimingData',
  'TimingAppData',
  'LapCount',
  'WeatherData',
  'TrackStatus',
  'RaceControlMessages',
  'TeamRadio',
];

const bridgeState = {
  connected: false,
  isLive: false,
  preWarm: false,
  mode: 'idle', // 'idle' | 'prewarm' | 'live'
  sessionStatus: 'Unknown',
  sessionKey: null,
  nextScheduledStartMs: 0,
  startedAt: Date.now(),
  connectedSince: null,
  lastDeltaAt: null,
  deltaCount: 0,
  negotiateCount: 0,
  snapshot: null,
  lastError: null,
};

const sseClients = new Set();
let activeAbort = null;
let activeSignalRUrl = null;
let activeSignalRHeaders = null;
let reconnectTimer = null;
let reconnectDelayMs = 1000;
let lastBroadcastMs = 0;
let broadcastTimer = null;
let pendingBroadcastReason = null;
let scheduleCache = { ts: 0, startMs: 0 };
let forceSnapshotCache = { ts: 0, data: null };

function stripBom(str) {
  return str.charCodeAt(0) === 0xfeff ? str.slice(1) : str;
}

function isActiveStatus(status) {
  return status === 'Started' || status === 'Aborted';
}

function emitSseUpdate(reason = 'delta') {
  lastBroadcastMs = Date.now();
  const payload = JSON.stringify({
    type: reason,
    isLive: bridgeState.isLive,
    preWarm: bridgeState.preWarm,
    mode: bridgeState.mode,
    sessionKey: bridgeState.sessionKey,
    sessionStatus: bridgeState.sessionStatus,
    deltaCount: bridgeState.deltaCount,
    ts: lastBroadcastMs,
  });
  const frame = `event: update\ndata: ${payload}\n\n`;
  for (const res of sseClients) {
    try {
      res.write(frame);
    } catch {
      sseClients.delete(res);
    }
  }
}

/**
 * Leading-edge + 180ms trailing coalescer:
 * First delta of an overtake, flag, or radio pushes in 0ms; rapid bursts coalesce within 180ms.
 */
function broadcastDeltaFast(reason = 'delta') {
  const now = Date.now();
  const elapsed = now - lastBroadcastMs;
  const minIntervalMs = 180;

  if (elapsed >= minIntervalMs && !broadcastTimer) {
    emitSseUpdate(reason);
    return;
  }

  pendingBroadcastReason = reason;
  if (broadcastTimer) return;
  broadcastTimer = setTimeout(() => {
    broadcastTimer = null;
    const r = pendingBroadcastReason || 'delta';
    pendingBroadcastReason = null;
    emitSseUpdate(r);
  }, Math.max(20, minIntervalMs - elapsed));
}

async function fetchUpcomingScheduleStartMs() {
  if (scheduleCache.ts && Date.now() - scheduleCache.ts < 1800000) {
    return scheduleCache.startMs;
  }
  try {
    const res = await fetch('http://127.0.0.1:8000/api/f1/overview');
    if (res.ok) {
      const ov = await res.json();
      const iso = ov?.activeEvent?.startIso || '';
      const t = iso ? Date.parse(iso) : 0;
      if (Number.isFinite(t) && t > 0) {
        scheduleCache = { ts: Date.now(), startMs: t };
        return t;
      }
    }
  } catch {
    /* ignore */
  }
  return scheduleCache.startMs || 0;
}

async function fetchSessionInfo() {
  const res = await fetch('https://livetiming.formula1.com/static/SessionInfo.json', {
    headers: { 'User-Agent': 'BestHTTP' },
  });
  if (!res.ok) return null;
  const text = stripBom(await res.text());
  return JSON.parse(text);
}

async function closeActiveSignalR() {
  if (activeAbort) {
    try { activeAbort.abort(); } catch { /* ignore */ }
    activeAbort = null;
  }
  if (activeSignalRUrl && activeSignalRHeaders) {
    const url = activeSignalRUrl;
    const hdrs = activeSignalRHeaders;
    activeSignalRUrl = null;
    activeSignalRHeaders = null;
    try {
      await fetch(url, { method: 'DELETE', headers: hdrs });
    } catch {
      /* ignore */
    }
  }
  bridgeState.connected = false;
  bridgeState.connectedSince = null;
}

/**
 * Opens ONE single persistent SignalR Core SSE stream for the entire live F1 session.
 */
async function connectPersistentSignalR() {
  if (bridgeState.connected || activeAbort) return;

  try {
    bridgeState.negotiateCount += 1;
    const negRes = await fetch('https://livetiming.formula1.com/signalrcore/negotiate?negotiateVersion=1', {
      method: 'POST',
      headers: { 'User-Agent': 'BestHTTP' },
    });
    if (!negRes.ok) {
      throw new Error(`negotiate HTTP ${negRes.status}`);
    }
    const cookies = (negRes.headers.getSetCookie ? negRes.headers.getSetCookie() : [])
      .map((c) => c.split(';')[0])
      .join('; ');
    const neg = await negRes.json();
    const token = neg.connectionToken;
    if (!token) throw new Error('missing connectionToken');

    const streamUrl = 'https://livetiming.formula1.com/signalrcore?id=' + encodeURIComponent(token);
    const baseHeaders = {
      'User-Agent': 'BestHTTP',
      ...(cookies ? { Cookie: cookies } : {}),
    };

    const ac = new AbortController();
    activeAbort = ac;
    activeSignalRUrl = streamUrl;
    activeSignalRHeaders = baseHeaders;

    const sseRes = await fetch(streamUrl, {
      method: 'GET',
      headers: { ...baseHeaders, Accept: 'text/event-stream' },
      signal: ac.signal,
    });
    if (!sseRes.ok || !sseRes.body) {
      throw new Error(`SSE connect HTTP ${sseRes.status}`);
    }

    bridgeState.connected = true;
    bridgeState.connectedSince = Date.now();
    bridgeState.lastError = null;
    reconnectDelayMs = 2000;

    // Handshake + Subscribe ONCE for the lifetime of this persistent SSE stream
    const hsRes = await fetch(streamUrl, {
      method: 'POST',
      headers: { ...baseHeaders, 'Content-Type': 'text/plain;charset=UTF-8' },
      body: JSON.stringify({ protocol: 'json', version: 1 }) + RS,
    });
    if (!hsRes.ok) throw new Error(`handshake HTTP ${hsRes.status}`);

    const subRes = await fetch(streamUrl, {
      method: 'POST',
      headers: { ...baseHeaders, 'Content-Type': 'text/plain;charset=UTF-8' },
      body: JSON.stringify({
        type: 1,
        invocationId: '1',
        target: 'Subscribe',
        arguments: [TOPICS],
      }) + RS,
    });
    if (!subRes.ok) throw new Error(`subscribe HTTP ${subRes.status}`);

    const reader = sseRes.body.getReader();
    const decoder = new TextDecoder();
    let buf = '';

    while (true) {
      const { done, value } = await reader.read();
      if (done) break;
      buf += decoder.decode(value, { stream: true }).replace(/\r\n/g, '\n');

      let sepIdx;
      while ((sepIdx = buf.indexOf('\n\n')) !== -1) {
        const block = buf.slice(0, sepIdx);
        buf = buf.slice(sepIdx + 2);
        const dataLines = block
          .split('\n')
          .filter((l) => l.startsWith('data:'))
          .map((l) => l.slice(5).trim());
        if (!dataLines.length) continue;

        const payload = dataLines.join('\n');
        for (const frame of payload.split(RS).filter(Boolean)) {
          let msg;
          try {
            msg = JSON.parse(frame);
          } catch {
            continue;
          }

          // Initial full snapshot response from Subscribe
          if (msg.type === 3 && msg.invocationId === '1' && msg.result && typeof msg.result === 'object') {
            bridgeState.snapshot = msg.result;
            const st = msg.result.SessionInfo?.SessionStatus || bridgeState.sessionStatus;
            bridgeState.sessionStatus = st;
            bridgeState.sessionKey = msg.result.SessionInfo?.Key || bridgeState.sessionKey;
            bridgeState.isLive = isActiveStatus(st);
            if (bridgeState.isLive) {
              bridgeState.preWarm = false;
              bridgeState.mode = 'live';
            }
            bridgeState.lastDeltaAt = Date.now();
            broadcastDeltaFast('snapshot');
          }
          // Real-time incremental feed delta: { type: 1, target: "feed", arguments: [topic, patch, utc] }
          else if (msg.type === 1 && msg.target === 'feed' && Array.isArray(msg.arguments)) {
            const [topic, patch] = msg.arguments;
            if (typeof topic === 'string' && patch !== undefined) {
              if (!bridgeState.snapshot) bridgeState.snapshot = {};
              bridgeState.snapshot[topic] = deepMergeF1(bridgeState.snapshot[topic], patch);
              bridgeState.deltaCount += 1;
              bridgeState.lastDeltaAt = Date.now();

              if (topic === 'SessionInfo' && patch?.SessionStatus) {
                bridgeState.sessionStatus = patch.SessionStatus;
                bridgeState.isLive = isActiveStatus(patch.SessionStatus);
                if (bridgeState.isLive) {
                  bridgeState.preWarm = false;
                  bridgeState.mode = 'live';
                } else if (patch.SessionStatus === 'Finalised' || patch.SessionStatus === 'Ends') {
                  bridgeState.preWarm = false;
                  bridgeState.mode = 'idle';
                  broadcastDeltaFast('session_ended');
                  await closeActiveSignalR();
                  return;
                }
              }
              broadcastDeltaFast(topic);
            }
          }
          // Server close frame
          else if (msg.type === 7) {
            throw new Error(msg.error || 'SignalR closed by server');
          }
        }
      }
    }
  } catch (err) {
    if (err?.name !== 'AbortError') {
      bridgeState.lastError = String(err?.message || err);
    }
  } finally {
    await closeActiveSignalR();
    if (bridgeState.isLive || bridgeState.preWarm) {
      clearTimeout(reconnectTimer);
      const delay = bridgeState.preWarm ? 1000 : reconnectDelayMs;
      reconnectTimer = setTimeout(() => {
        connectPersistentSignalR();
      }, delay);
      reconnectDelayMs = Math.min(15000, Math.round(reconnectDelayMs * 1.6));
    }
  }
}

/**
 * One-shot verified SSE snapshot pull used ONLY when explicitly requested via /snapshot?force=1 while idle.
 */
async function pullOneShotSSESnapshot() {
  if (forceSnapshotCache.data && Date.now() - forceSnapshotCache.ts < 15000) {
    return forceSnapshotCache.data;
  }

  let streamUrl = null;
  let baseHeaders = null;
  const ac = new AbortController();
  const timer = setTimeout(() => ac.abort(), 8000);
  let result = null;

  try {
    const negRes = await fetch('https://livetiming.formula1.com/signalrcore/negotiate?negotiateVersion=1', {
      method: 'POST',
      headers: { 'User-Agent': 'BestHTTP' },
      signal: ac.signal,
    });
    if (!negRes.ok) return null;
    const cookies = (negRes.headers.getSetCookie ? negRes.headers.getSetCookie() : [])
      .map((c) => c.split(';')[0])
      .join('; ');
    const neg = await negRes.json();
    const token = neg.connectionToken;
    if (!token) return null;

    streamUrl = 'https://livetiming.formula1.com/signalrcore?id=' + encodeURIComponent(token);
    baseHeaders = { 'User-Agent': 'BestHTTP', ...(cookies ? { Cookie: cookies } : {}) };

    const sseRes = await fetch(streamUrl, {
      method: 'GET',
      headers: { ...baseHeaders, Accept: 'text/event-stream' },
      signal: ac.signal,
    });
    if (!sseRes.ok || !sseRes.body) return null;

    await fetch(streamUrl, {
      method: 'POST',
      headers: { ...baseHeaders, 'Content-Type': 'text/plain;charset=UTF-8' },
      body: JSON.stringify({ protocol: 'json', version: 1 }) + RS,
    });
    await fetch(streamUrl, {
      method: 'POST',
      headers: { ...baseHeaders, 'Content-Type': 'text/plain;charset=UTF-8' },
      body: JSON.stringify({
        type: 1,
        invocationId: '1',
        target: 'Subscribe',
        arguments: [TOPICS],
      }) + RS,
    });

    const reader = sseRes.body.getReader();
    const decoder = new TextDecoder();
    let buf = '';

    while (true) {
      const { done, value } = await reader.read();
      if (done) break;
      buf += decoder.decode(value, { stream: true }).replace(/\r\n/g, '\n');
      let idx;
      while ((idx = buf.indexOf('\n\n')) !== -1) {
        const block = buf.slice(0, idx);
        buf = buf.slice(idx + 2);
        const dataLines = block
          .split('\n')
          .filter((l) => l.startsWith('data:'))
          .map((l) => l.slice(5).trim());
        for (const frame of dataLines.join('\n').split(RS).filter(Boolean)) {
          try {
            const msg = JSON.parse(frame);
            if (msg.type === 3 && msg.invocationId === '1' && msg.result) {
              result = msg.result;
              forceSnapshotCache = { ts: Date.now(), data: result };
              return result;
            }
          } catch {
            /* ignore */
          }
        }
      }
    }
  } catch {
    /* ignore */
  } finally {
    clearTimeout(timer);
    try { ac.abort(); } catch { /* ignore */ }
    if (streamUrl && baseHeaders) {
      try { await fetch(streamUrl, { method: 'DELETE', headers: baseHeaders }); } catch { /* ignore */ }
    }
  }
  return result;
}

process.on('unhandledRejection', (err) => {
  bridgeState.lastError = String(err?.message || err);
});

/**
 * Polite 30s SessionInfo + schedule watcher:
 * - Idle outside race windows (0 SignalR requests).
 * - Pre-warms ONE persistent SSE connection 15 minutes before scheduled start so lights out & Turn 1 are never missed.
 * - Stays connected continuously through Started/Aborted until Finalised/Ends.
 */
async function watchSessionLifecycle() {
  try {
    const si = await fetchSessionInfo();
    const nowMs = Date.now();
    const status = si ? String(si.SessionStatus || '') : '';
    const siStartMs = si ? parseF1SessionStartMs(si) : 0;
    const schedStartMs = await fetchUpcomingScheduleStartMs();

    // If SessionInfo already points to a non-finalised upcoming session use its StartDate;
    // otherwise check upcoming schedule start time (e.g. before F1 switches SessionInfo.json)
    const effectiveStartMs =
      siStartMs > 0 && status !== 'Finalised' && status !== 'Ends'
        ? siStartMs
        : schedStartMs;
    const effectiveStatus =
      effectiveStartMs === schedStartMs && schedStartMs > nowMs - 20 * 60 * 1000 && status === 'Finalised'
        ? 'Scheduled'
        : status;

    const win = computePreWarmWindow(nowMs, effectiveStartMs, effectiveStatus);
    bridgeState.sessionStatus = status || 'Unknown';
    bridgeState.sessionKey = si?.Key ? Number(si.Key) : bridgeState.sessionKey;
    bridgeState.nextScheduledStartMs = effectiveStartMs;
    bridgeState.mode = win.mode;
    bridgeState.isLive = win.mode === 'live';
    bridgeState.preWarm = win.mode === 'prewarm';

    if (win.shouldConnect && !bridgeState.connected && !activeAbort) {
      connectPersistentSignalR();
    } else if (!win.shouldConnect && bridgeState.connected) {
      await closeActiveSignalR();
    }
  } catch (err) {
    bridgeState.lastError = String(err?.message || err);
  }
}

watchSessionLifecycle();
setInterval(watchSessionLifecycle, 30000);

// Keep-alive ping for local browser SSE subscribers every 25s
setInterval(() => {
  for (const res of sseClients) {
    try {
      res.write(': ping\n\n');
    } catch {
      sseClients.delete(res);
    }
  }
}, 25000);

const server = http.createServer(async (req, res) => {
  const urlObj = new URL(req.url || '/', `http://${HOST}:${PORT}`);
  const path = urlObj.pathname;

  res.setHeader('Access-Control-Allow-Origin', '*');

  if (path === '/health') {
    res.writeHead(200, { 'Content-Type': 'application/json; charset=utf-8' });
    res.end(
      JSON.stringify({
        ok: true,
        connected: bridgeState.connected,
        isLive: bridgeState.isLive,
        preWarm: bridgeState.preWarm,
        mode: bridgeState.mode,
        sessionStatus: bridgeState.sessionStatus,
        sessionKey: bridgeState.sessionKey,
        nextScheduledStartIso: bridgeState.nextScheduledStartMs ? new Date(bridgeState.nextScheduledStartMs).toISOString() : null,
        negotiateCount: bridgeState.negotiateCount,
        deltaCount: bridgeState.deltaCount,
        lastDeltaAt: bridgeState.lastDeltaAt,
        sseClients: sseClients.size,
        uptimeSec: Math.round((Date.now() - bridgeState.startedAt) / 1000),
        lastError: bridgeState.lastError,
      })
    );
    return;
  }

  if (path === '/snapshot') {
    const force = urlObj.searchParams.get('force') === '1';
    let snap = bridgeState.snapshot;
    if (!snap && force) {
      snap = await pullOneShotSSESnapshot();
    }
    if (!snap) {
      res.writeHead(200, { 'Content-Type': 'application/json; charset=utf-8' });
      res.end(JSON.stringify({ available: false, isLive: bridgeState.isLive, sessionStatus: bridgeState.sessionStatus }));
      return;
    }
    res.writeHead(200, { 'Content-Type': 'application/json; charset=utf-8' });
    res.end(
      JSON.stringify({
        available: true,
        persistent: bridgeState.connected,
        isLive: bridgeState.isLive,
        sessionStatus: bridgeState.sessionStatus,
        deltaCount: bridgeState.deltaCount,
        snapshot: snap,
      })
    );
    return;
  }

  if (path === '/events') {
    res.writeHead(200, {
      'Content-Type': 'text/event-stream; charset=utf-8',
      'Cache-Control': 'no-cache, no-transform',
      Connection: 'keep-alive',
    });
    sseClients.add(res);
    res.write(
      `event: status\ndata: ${JSON.stringify({
        connected: bridgeState.connected,
        isLive: bridgeState.isLive,
        sessionStatus: bridgeState.sessionStatus,
        sessionKey: bridgeState.sessionKey,
      })}\n\n`
    );
    req.on('close', () => {
      sseClients.delete(res);
    });
    return;
  }

  res.writeHead(404, { 'Content-Type': 'application/json' });
  res.end(JSON.stringify({ error: 'not_found' }));
});

server.listen(PORT, HOST, () => {
  console.log(`[ApexGrid LiveBridge] Listening on http://${HOST}:${PORT} (persistent SignalR Core SSE)`);
});
