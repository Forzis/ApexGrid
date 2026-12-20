import { reactive } from 'vue';
import { api, isStaticMode, getStoredToken, setStoredToken, getOrCreateDeviceId } from './api.js';
import { MESSAGES } from './i18n.js';
import { playRadioAuto, stopRadioClip, pauseRadioClip, resumeRadioClip } from './sound.js';

export const store = reactive({
  authChecked: false,
  authenticated: false,
  activeTab: 'home',
  booting: false,

  profile: {
    id: null,
    auth_type: 'guest',
    email: null,
    username: 'Гость',
    balance: 1000,
    theme: 'dark',
    lang: 'ru',
    sound_enabled: 1,
    favorite_driver_id: null,
    favorite_driver_name: null,
    favorite_driver_number: null,
    favorite_driver_photo: null,
    favorite_team_id: null,
    favorite_team_name: null,
    favorite_team_color: null,
  },
  transactions: [],
  overview: null,

  // 9-question daily quiz session
  quizSession: null,
  quizModalOpen: false,

  // Auto-detected live session + optional archived 2.5D telemetry replay
  isLive: false,
  replayOpen: false,
  liveLoading: false,
  liveBundle: null,
  liveLap: 1,
  liveLapProgress: 0,
  livePlaying: true,
  liveSpeed: 1,
  isScrubbing: false,
  selectedLiveDriver: null,
  playingRadioId: null,
  popupRadio: null,
  radioQueuePos: 0,
  radioQueueTotal: 0,

  // Predictions & DOTD
  predictions: [],
  activeEvent: null,
  lastCompletedEvent: null,
  eventStatus: 'open',
  dotdVote: null,

  toasts: [],
});

let radioPopupTimer = null;
let radioQueue = [];
let liveLoadSeq = 0;
let livePollTimer = null;
let liveEventSource = null;
let livePushThrottleTimer = null;
let liveSyncInFlight = false;
let liveSyncPending = false;
let lastLiveSyncMs = 0;
const seenLiveRadioUrls = new Set();
const playedReplayRadioIds = new Set();

export function t(key, vars = {}) {
  const lang = store.profile?.lang === 'en' ? 'en' : 'ru';
  let str = (MESSAGES[lang] && MESSAGES[lang][key]) || MESSAGES.ru[key] || key;
  for (const [k, v] of Object.entries(vars)) {
    str = str.replace(`{${k}}`, String(v));
  }
  return str;
}

export function addToast(message) {
  const id = Date.now() + Math.random();
  store.toasts.push({ id, message });
  setTimeout(() => {
    const idx = store.toasts.findIndex((x) => x.id === id);
    if (idx !== -1) store.toasts.splice(idx, 1);
  }, 3000);
}

export function applyThemeToDom(theme, lang = store.profile?.lang) {
  document.documentElement.dataset.theme = theme === 'light' ? 'light' : 'dark';
  if (lang) {
    document.documentElement.lang = lang === 'en' ? 'en' : 'ru';
  }
}

export function formatApiError(code) {
  const map = {
    prediction_too_early: 'predTooEarly',
    event_window_closed: 'predLocked',
    insufficient_balance: 'errInsufficientBalance',
    dotd_window_closed: 'dotdClosedDesc',
    driver_not_in_selected_team: 'errDriverTeamMismatch',
    quiz_already_completed: 'quizSummaryTitle',
  };
  if (map[code]) return t(map[code]);
  return code || t('errGeneric');
}

export async function updateProfileSetting(patch) {
  if (!store.authenticated) {
    if (patch.theme) {
      store.profile.theme = patch.theme;
    }
    if (patch.lang) {
      store.profile.lang = patch.lang;
    }
    applyThemeToDom(store.profile.theme, store.profile.lang);
    return;
  }
  const data = await api.updateProfile(patch);
  store.profile = data.profile;
  store.transactions = data.transactions || store.transactions;
  applyThemeToDom(store.profile.theme, store.profile.lang);
  if (Number(store.profile.sound_enabled) === 0) {
    stopRadioClip();
    store.playingRadioId = null;
  }
}

export async function refreshProfile() {
  const data = await api.getProfile();
  store.profile = data.profile;
  store.transactions = data.transactions || [];
  applyThemeToDom(store.profile.theme, store.profile.lang);
}

export async function refreshQuizSession() {
  store.quizSession = await api.getQuizSession();
  if (store.quizSession?.balance !== undefined) {
    store.profile.balance = store.quizSession.balance;
  }
}

export async function refreshPredictions() {
  const data = await api.getPredictions();
  store.predictions = data.predictions || [];
  store.activeEvent = data.activeEvent || store.overview?.activeEvent || null;
  store.lastCompletedEvent = data.lastCompletedEvent || store.overview?.lastCompletedEvent || null;
  store.eventStatus = data.eventStatus || 'open';
}

export async function loadLiveSession(sessionKey = '') {
  const seq = ++liveLoadSeq;
  store.liveLoading = true;
  dismissRadioPopup();
  store.selectedLiveDriver = null;
  seenLiveRadioUrls.clear();
  playedReplayRadioIds.clear();
  try {
    const bundle = await api.getLiveSession(sessionKey);
    if (seq !== liveLoadSeq) return;
    store.liveBundle = bundle;
    store.isLive = Boolean(bundle?.isLive);
    if (bundle?.available) {
      if (store.isLive) {
        store.liveLap = Math.max(1, Number(bundle.liveCurrentLap) || Number(bundle.totalLaps) || 1);
        store.liveLapProgress = Math.max(0, Math.min(0.98, Number(bundle.liveCurrentProgress) || 0));
        store.liveSpeed = 1;
        store.livePlaying = true;
        // Seed existing radios; only auto-play clips recorded in the last 20 seconds
        const serverNow = Date.parse(bundle.serverTime || '') || Date.now();
        const justDropped = [];
        for (const r of bundle.teamRadio || []) {
          const key = r.recording_url || r.id;
          seenLiveRadioUrls.add(key);
          const clipTs = Date.parse(r.date || '') || 0;
          if (clipTs > 0 && serverNow - clipTs <= 20000) {
            justDropped.push(r);
          }
        }
        if (justDropped.length > 0 && store.activeTab === 'live') {
          enqueueLiveRadios(justDropped);
        }
      } else {
        store.liveLap = 1;
        store.liveLapProgress = 0;
        if (store.activeTab === 'live' && store.replayOpen) {
          checkReplayRadiosBetween(0.99, 1.03);
        }
      }
      if (store.authenticated) {
        const dotd = await api.getDotd(bundle.session.session_key);
        if (seq !== liveLoadSeq) return;
        store.dotdVote = dotd.vote || null;
      }
    }
  } finally {
    if (seq === liveLoadSeq) {
      store.liveLoading = false;
    }
  }
}

export function enqueueLiveRadios(clips) {
  if (!Array.isArray(clips) || clips.length === 0) return;
  if (store.activeTab !== 'live') return;
  const sorted = [...clips].sort((a, b) => String(a.date || '').localeCompare(String(b.date || '')));
  const idle = !store.popupRadio && radioQueue.length === 0 && !store.playingRadioId;
  radioQueue.push(...sorted);
  if (idle) {
    store.radioQueueTotal = radioQueue.length;
    store.radioQueuePos = 0;
    advanceRadioQueue();
  } else {
    store.radioQueueTotal += sorted.length;
  }
}

export async function pollLiveUpdates() {
  if (!store.authenticated) return;
  // Don't interrupt when user is browsing a specific archived replay circuit offline
  if (!store.isLive && store.replayOpen) return;

  try {
    const bundle = await api.getLiveSession('');
    if (!bundle?.available) return;

    const wasLive = store.isLive;
    const nowLive = Boolean(bundle.isLive);
    store.isLive = nowLive;

    if (!nowLive) return;

    // Newly transitioned into a live race -> jump right to live lap
    if (!wasLive) {
      store.liveBundle = bundle;
      store.liveLap = Math.max(1, Number(bundle.liveCurrentLap) || 1);
      store.liveLapProgress = Math.max(0, Math.min(0.98, Number(bundle.liveCurrentProgress) || 0));
      store.liveSpeed = 1;
      store.livePlaying = true;
      seenLiveRadioUrls.clear();
      for (const r of bundle.teamRadio || []) {
        seenLiveRadioUrls.add(r.recording_url || r.id);
      }
      scheduleNextLivePoll();
      return;
    }

    // Seamless live telemetry refresh (no UI flicker, preserve smooth 60fps local clock)
    store.liveBundle = bundle;
    const targetLap = Math.max(1, Number(bundle.liveCurrentLap) || store.liveLap);
    const targetProg = Math.max(0, Math.min(0.98, Number(bundle.liveCurrentProgress) || 0));
    const localFloat = store.liveLap + store.liveLapProgress;
    const targetFloat = targetLap + targetProg;
    if (Math.abs(targetFloat - localFloat) > 0.16) {
      store.liveLap = targetLap;
      store.liveLapProgress = targetProg;
    }

    // Detect brand-new live radio clips immediately on arrival (no waiting for lap end)
    const freshRadios = [];
    for (const r of bundle.teamRadio || []) {
      const key = r.recording_url || r.id;
      if (!seenLiveRadioUrls.has(key)) {
        seenLiveRadioUrls.add(key);
        freshRadios.push(r);
      }
    }
    if (freshRadios.length > 0 && store.activeTab === 'live') {
      enqueueLiveRadios(freshRadios);
    }
  } catch {
    // Ignore transient polling hiccup; next poll will retry
  } finally {
    scheduleNextLivePoll();
  }
}

function scheduleNextLivePoll() {
  clearTimeout(livePollTimer);
  if (!store.authenticated) return;
  // When SSE stream from persistent Live Bridge is open, keep only a gentle 15s live / 60s idle safety poll
  const hasSse = Boolean(liveEventSource && liveEventSource.readyState === 1);
  const intervalMs = store.isLive ? (hasSse ? 15000 : 5000) : 60000;
  livePollTimer = setTimeout(() => {
    pollLiveUpdates();
  }, intervalMs);
}

function connectLiveEventStream() {
  if (typeof window === 'undefined' || typeof EventSource === 'undefined') return;
  if (liveEventSource || !store.authenticated) return;
  try {
    const es = new EventSource('/api/live-stream');
    liveEventSource = es;

    const runLeadingEdgeSync = async () => {
      if (!store.authenticated) return;
      if (liveSyncInFlight) {
        liveSyncPending = true;
        return;
      }
      liveSyncInFlight = true;
      lastLiveSyncMs = Date.now();
      try {
        await pollLiveUpdates();
      } finally {
        liveSyncInFlight = false;
        if (liveSyncPending && store.authenticated) {
          liveSyncPending = false;
          triggerImmediateSync();
        }
      }
    };

    const triggerImmediateSync = () => {
      if (!store.authenticated) return;
      const elapsed = Date.now() - lastLiveSyncMs;
      // Leading-edge: 0ms immediate fetch on first delta; 180ms cooldown during rapid bursts
      if (elapsed >= 180 && !liveSyncInFlight && !livePushThrottleTimer) {
        runLeadingEdgeSync();
        return;
      }
      if (livePushThrottleTimer) return;
      livePushThrottleTimer = setTimeout(() => {
        livePushThrottleTimer = null;
        runLeadingEdgeSync();
      }, Math.max(20, 180 - elapsed));
    };

    es.addEventListener('update', triggerImmediateSync);
    es.addEventListener('status', (ev) => {
      try {
        const d = JSON.parse(ev.data || '{}');
        if (Boolean(d.isLive) !== store.isLive) {
          triggerImmediateSync();
        }
      } catch {
        /* ignore */
      }
    });
    es.onerror = () => {
      // EventSource auto-reconnects; fallback poll continues safely
    };
  } catch {
    liveEventSource = null;
  }
}

export function startLivePolling() {
  if (isStaticMode()) return;
  connectLiveEventStream();
  scheduleNextLivePoll();
}

export function stopLivePolling() {
  clearTimeout(livePollTimer);
  livePollTimer = null;
  clearTimeout(livePushThrottleTimer);
  livePushThrottleTimer = null;
  if (liveEventSource) {
    try {
      liveEventSource.close();
    } catch {
      /* ignore */
    }
    liveEventSource = null;
  }
}

export function dismissRadioPopup() {
  clearTimeout(radioPopupTimer);
  radioPopupTimer = null;
  radioQueue = [];
  stopRadioClip();
  store.playingRadioId = null;
  store.popupRadio = null;
  store.radioQueuePos = 0;
  store.radioQueueTotal = 0;
}

function advanceRadioQueue() {
  clearTimeout(radioPopupTimer);
  radioPopupTimer = null;

  if (store.activeTab !== 'live' || (!store.isLive && !store.replayOpen)) {
    dismissRadioPopup();
    return;
  }

  // Queue finished -> hide popup immediately in exact sync with audio ending
  if (radioQueue.length === 0) {
    store.popupRadio = null;
    store.radioQueuePos = 0;
    store.radioQueueTotal = 0;
    return;
  }

  const next = radioQueue.shift();
  const queuePos = store.radioQueueTotal - radioQueue.length;
  const soundOn = Number(store.profile.sound_enabled) === 1;

  if (soundOn && store.livePlaying) {
    playRadioAuto(
      next,
      true,
      (id) => {
        store.playingRadioId = id;
      },
      // Exact end of audio clip -> close popup immediately and advance queue (0ms linger)
      () => {
        store.popupRadio = null;
        if (!store.livePlaying) return;
        advanceRadioQueue();
      },
      // Exact start of audio playback -> show popup right as voice begins
      () => {
        store.radioQueuePos = queuePos;
        store.popupRadio = next;
      },
      // If browser blocks autoplay before gesture, show card so user can press Listen
      () => {
        store.radioQueuePos = queuePos;
        store.popupRadio = next;
      }
    );
  } else if (!soundOn && store.livePlaying) {
    // Visual transcript cadence when sound is muted
    store.radioQueuePos = queuePos;
    store.popupRadio = next;
    radioPopupTimer = setTimeout(() => {
      store.popupRadio = null;
      advanceRadioQueue();
    }, 4500);
  }
}

export function syncReplayPauseToRadio(isPlaying) {
  if (!isPlaying) {
    clearTimeout(radioPopupTimer);
    radioPopupTimer = null;
    pauseRadioClip();
    return;
  }

  const soundOn = Number(store.profile.sound_enabled) === 1;
  if (soundOn) {
    const resumed = resumeRadioClip(true);
    if (!resumed && !store.playingRadioId) {
      if (radioQueue.length > 0) {
        advanceRadioQueue();
      } else if (!store.isLive && store.replayOpen) {
        // Trigger any unplayed radio right at the resumed position (e.g. scrubbed while paused)
        const nowClock = store.liveLap + store.liveLapProgress;
        checkReplayRadiosBetween(nowClock - 0.02, nowClock + 0.025);
      }
    }
  } else if (store.popupRadio) {
    clearTimeout(radioPopupTimer);
    radioPopupTimer = setTimeout(() => {
      store.popupRadio = null;
      advanceRadioQueue();
    }, 3000);
  }
}

export function getRadioRacePos(r) {
  if (typeof r?.race_pos === 'number' && Number.isFinite(r.race_pos)) return r.race_pos;
  return (Number(r?.lap) || 1) + (Number(r?.lap_progress) || 0.05);
}

/**
 * Unmarks any replay radios at or after `clockFloat` so scrubbing or jumping backward always replays them.
 */
export function resetReplayRadiosFrom(clockFloat) {
  const radios = store.liveBundle?.teamRadio || [];
  for (const r of radios) {
    if (getRadioRacePos(r) >= clockFloat - 0.015) {
      playedReplayRadioIds.delete(r.id);
    }
  }
}

/**
 * Triggers every replay radio whose exact race timestamp (lap + lap_progress) lies in (prevClock, currClock].
 */
export function checkReplayRadiosBetween(prevClock, currClock) {
  if (store.isLive || !store.replayOpen || store.activeTab !== 'live' || !store.livePlaying || store.isScrubbing) return;
  const radios = store.liveBundle?.teamRadio || [];
  if (radios.length === 0) return;

  const due = radios
    .filter((r) => {
      if (playedReplayRadioIds.has(r.id)) return false;
      const pos = getRadioRacePos(r);
      return pos > prevClock && pos <= currClock;
    })
    .sort((a, b) => getRadioRacePos(a) - getRadioRacePos(b));

  if (due.length === 0) return;
  for (const r of due) playedReplayRadioIds.add(r.id);
  enqueueLiveRadios(due);
}

export function handleReplayScrubStart() {
  store.isScrubbing = true;
  dismissRadioPopup();
}

/**
 * Resets replay radio tracking to a scrubbed race position (clockFloat = lap + progress).
 * Stops current radio immediately, marks ONLY strictly earlier clips passed, and never consumes
 * clips at/after clockFloat while paused so scrubbing backward always replays them cleanly.
 */
export function handleReplayScrubRadio(clockFloat) {
  store.isScrubbing = false;
  dismissRadioPopup();
  playedReplayRadioIds.clear();
  const radios = store.liveBundle?.teamRadio || [];
  const immediate = [];
  for (const r of radios) {
    const pos = getRadioRacePos(r);
    if (pos < clockFloat - 0.015) {
      playedReplayRadioIds.add(r.id);
    } else if (store.livePlaying && pos <= clockFloat + 0.03) {
      playedReplayRadioIds.add(r.id);
      immediate.push(r);
    }
  }
  if (immediate.length > 0 && store.activeTab === 'live' && store.replayOpen && store.livePlaying) {
    enqueueLiveRadios(immediate);
  }
}

export function resetReplayRadios() {
  dismissRadioPopup();
  playedReplayRadioIds.clear();
}

export async function completeAuthSession(res) {
  setStoredToken(res.token);
  store.profile = res.user;
  store.transactions = res.transactions || [];
  store.authenticated = true;
  applyThemeToDom(store.profile.theme, store.profile.lang);
  await loadAppData();
}

export async function loginAsGuest(username = '') {
  const deviceId = getOrCreateDeviceId();
  const res = await api.authGuest(deviceId, username, {
    lang: store.profile.lang,
    theme: store.profile.theme,
  });
  await completeAuthSession(res);
}

export async function logoutUser() {
  try {
    await api.authLogout();
  } catch {
    // ignore
  }
  const keepTheme = store.profile.theme || 'dark';
  const keepLang = store.profile.lang || 'ru';
  seenLiveRadioUrls.clear();
  playedReplayRadioIds.clear();
  stopLivePolling();
  dismissRadioPopup();
  setStoredToken('');
  store.authenticated = false;
  store.activeTab = 'home';
  store.quizModalOpen = false;
  store.replayOpen = false;
  store.selectedLiveDriver = null;
  store.playingRadioId = null;
  store.popupRadio = null;
  store.predictions = [];
  store.transactions = [];
  store.quizSession = null;
  store.dotdVote = null;
  store.profile = {
    id: null,
    auth_type: 'guest',
    email: null,
    username: keepLang === 'en' ? 'Guest' : 'Гость',
    balance: 1000,
    theme: keepTheme,
    lang: keepLang,
    sound_enabled: 1,
    favorite_driver_id: null,
    favorite_driver_name: null,
    favorite_driver_number: null,
    favorite_driver_photo: null,
    favorite_team_id: null,
    favorite_team_name: null,
    favorite_team_color: null,
  };
  applyThemeToDom(keepTheme, keepLang);
}

export async function loadAppData() {
  store.booting = true;
  try {
    const [overview, quiz] = await Promise.all([
      api.getOverview(),
      api.getQuizSession(),
    ]);
    store.overview = overview;
    store.quizSession = quiz;
    await Promise.all([
      refreshPredictions(),
      loadLiveSession(),
    ]);
    startLivePolling();
  } catch (err) {
    addToast(formatApiError(err.message));
  } finally {
    store.booting = false;
  }
}

export async function bootAuthAndApp() {
  applyThemeToDom(store.profile.theme, store.profile.lang);
  const token = getStoredToken();
  if (!token) {
    store.authenticated = false;
    store.authChecked = true;
    return;
  }
  try {
    const me = await api.authMe();
    store.profile = me.user;
    store.transactions = me.transactions || [];
    store.authenticated = true;
    applyThemeToDom(store.profile.theme, store.profile.lang);
    store.authChecked = true;
    await loadAppData();
  } catch {
    setStoredToken('');
    store.authenticated = false;
    store.authChecked = true;
  }
}
