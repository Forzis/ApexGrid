/**
 * Formula 1 SignalR Core Deep-Merge Engine
 * Handles nested object patches AND F1's signature numeric-key object patches into arrays
 * (e.g. Sectors["1"].Segments["4"], TeamRadio.Captures["26"], RaceControlMessages.Messages["161"]).
 */

function isPlainObject(v) {
  return v !== null && typeof v === 'object' && !Array.isArray(v);
}

export function deepMergeF1(target, patch) {
  if (patch === null || patch === undefined) return target;

  // F1 frequently patches an existing array using an object keyed by numeric indices ("0", "1", ...)
  if (Array.isArray(target) && isPlainObject(patch)) {
    const keys = Object.keys(patch);
    const allNumeric = keys.length > 0 && keys.every((k) => /^\d+$/.test(k));
    if (allNumeric) {
      const next = target.slice();
      for (const k of keys) {
        const idx = Number(k);
        next[idx] = deepMergeF1(next[idx], patch[k]);
      }
      return next;
    }
  }

  if (Array.isArray(patch)) {
    if (!Array.isArray(target)) return patch.slice();
    const next = target.slice();
    for (let i = 0; i < patch.length; i++) {
      if (patch[i] !== undefined) {
        next[i] = deepMergeF1(next[i], patch[i]);
      }
    }
    return next;
  }

  if (isPlainObject(patch)) {
    const base = isPlainObject(target) ? { ...target } : {};
    for (const [k, v] of Object.entries(patch)) {
      if (v === undefined) continue;
      base[k] = deepMergeF1(base[k], v);
    }
    return base;
  }

  return patch;
}

/**
 * Parses F1 SessionInfo StartDate + GmtOffset (e.g. "2026-12-06T17:00:00" + "+04:00") into epoch ms.
 */
export function parseF1SessionStartMs(sessionInfo) {
  const start = String(sessionInfo?.StartDate || '').trim();
  if (!start) return 0;
  if (/[zZ]|[+-]\d{2}:?\d{2}$/.test(start)) {
    const t = Date.parse(start);
    return Number.isFinite(t) ? t : 0;
  }
  const rawOff = String(sessionInfo?.GmtOffset || '00:00:00').trim();
  const m = rawOff.match(/^([+-]?)(\d{2}):(\d{2})/);
  const sign = m ? (m[1] === '-' ? '-' : '+') : '+';
  const offStr = m ? `${sign}${m[2]}:${m[3]}` : '+00:00';
  const t = Date.parse(`${start}${offStr}`);
  return Number.isFinite(t) ? t : 0;
}

/**
 * Decides whether the persistent SignalR Core SSE bridge should be connected:
 * - 'live': session is currently Started or Aborted
 * - 'prewarm': within 15 minutes before scheduled start (formation lap / grid) and not Finalised/Ends
 * - 'idle': no live or imminent session -> stay completely silent (0 SignalR requests)
 */
export function computePreWarmWindow(nowMs, sessionStartMs, sessionStatus = '') {
  const st = String(sessionStatus || '');
  if (st === 'Started' || st === 'Aborted') {
    return { shouldConnect: true, mode: 'live', msUntilStart: 0 };
  }
  const finished = st === 'Finalised' || st === 'Ends';
  if (!finished && sessionStartMs > 0) {
    const msUntilStart = sessionStartMs - nowMs;
    const preWarmLeadMs = 15 * 60 * 1000; // 15 minutes before lights out
    const postStartGraceMs = 20 * 60 * 1000;
    if (msUntilStart <= preWarmLeadMs && msUntilStart >= -postStartGraceMs) {
      return { shouldConnect: true, mode: 'prewarm', msUntilStart };
    }
    return { shouldConnect: false, mode: 'idle', msUntilStart };
  }
  return { shouldConnect: false, mode: 'idle', msUntilStart: null };
}
