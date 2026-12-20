import { isStaticMode } from './api.js';

const GLOBAL_KEY = '__apexGridAudioSingleton';
const SILENT_WAV = 'data:audio/wav;base64,UklGRigAAABXQVZFZm10IBIAAAABAAEARKwAAIhYAQACABAAAABkYXRhAgAAAAEA';

function getState() {
  if (typeof window === 'undefined') {
    return {
      audio: null,
      unlocked: false,
      activeRadioId: null,
      activeRadioUrl: null,
      triedFallback: false,
      pausedRadioId: null,
      desiredState: 'stopped', // 'stopped' | 'paused' | 'playing'
      opSeq: 0,
      onChange: null,
      onStarted: null,
      onEnded: null,
      onError: null,
    };
  }
  if (!window[GLOBAL_KEY]) {
    const audio = new Audio();
    audio.preload = 'auto';
    audio.volume = 0.9;

    const state = {
      audio,
      unlocked: false,
      activeRadioId: null,
      activeRadioUrl: null,
      triedFallback: false,
      pausedRadioId: null,
      desiredState: 'stopped',
      opSeq: 0,
      onChange: null,
      onStarted: null,
      onEnded: null,
      onError: null,
    };

    audio.addEventListener('playing', () => {
      if (state.desiredState !== 'playing' || !state.activeRadioId) return;
      state.unlocked = true;
      if (state.onStarted) state.onStarted(state.activeRadioId);
    });

    audio.addEventListener('ended', () => {
      if (state.desiredState !== 'playing') return;
      const finishedId = state.activeRadioId;
      state.activeRadioId = null;
      state.activeRadioUrl = null;
      state.triedFallback = false;
      state.pausedRadioId = null;
      state.desiredState = 'stopped';
      if (state.onChange) state.onChange(null);
      if (state.onEnded && finishedId) state.onEnded(finishedId);
    });

    audio.addEventListener('error', () => {
      if (state.desiredState !== 'playing') return;
      if (state.triedFallback && state.audio.currentSrc && state.audio.currentSrc.includes('/api/f1/radio-audio')) {
        return;
      }
      handleMediaFailure(state, state.opSeq, null);
    });

    window[GLOBAL_KEY] = state;
  }
  return window[GLOBAL_KEY];
}

function buildProxiedRadioUrl(rawUrl) {
  if (!rawUrl) return '';
  return `/api/f1/radio-audio?url=${encodeURIComponent(rawUrl)}`;
}

function failClipCompletely(st) {
  const failedId = st.activeRadioId;
  st.activeRadioId = null;
  st.activeRadioUrl = null;
  st.triedFallback = false;
  st.pausedRadioId = null;
  st.desiredState = 'stopped';
  if (st.audio) {
    try {
      st.audio.pause();
      st.audio.removeAttribute('src');
    } catch {
      // ignore
    }
  }
  if (st.onChange) st.onChange(null);
  if (st.onError && failedId) st.onError(failedId);
  if (st.onEnded && failedId) st.onEnded(failedId);
}

function handleMediaFailure(st, mySeq, onBlocked) {
  if (mySeq !== st.opSeq || st.desiredState !== 'playing') return;

  // In static mode (GitHub Pages), no local PHP proxy exists
  if (isStaticMode()) {
    failClipCompletely(st);
    return;
  }

  // Primary uses same-origin disk-cached PHP proxy (HTTP 206 Range + permanent radio_cache);
  // fallback once to direct Formula 1 MP3 URL in browser (e.g. when VPN is browser-extension only).
  if (!st.triedFallback && st.activeRadioUrl && st.audio) {
    st.triedFallback = true;
    const retrySeq = ++st.opSeq;
    const fallbackUrl = st.activeRadioUrl;
    st.audio.muted = false;
    st.audio.volume = 0.9;
    st.audio.src = fallbackUrl;
    st.audio.currentTime = 0;
    const retryPromise = st.audio.play();
    if (retryPromise && typeof retryPromise.then === 'function') {
      retryPromise
        .then(() => {
          st.unlocked = true;
          if (retrySeq !== st.opSeq || st.desiredState !== 'playing') {
            try {
              st.audio.pause();
            } catch {
              // ignore
            }
          }
        })
        .catch((err) => {
          if (retrySeq !== st.opSeq || st.desiredState !== 'playing') return;
          if (err && err.name === 'NotAllowedError') {
            const blockedId = st.activeRadioId;
            st.activeRadioId = null;
            st.pausedRadioId = blockedId;
            st.desiredState = 'paused';
            if (st.onChange) st.onChange(null);
            if (onBlocked && blockedId) onBlocked(blockedId);
            return;
          }
          failClipCompletely(st);
        });
    }
    return;
  }

  failClipCompletely(st);
}

// Unlock Chrome document autoplay state on a SEPARATE disposable Audio element
// so it NEVER touches or races with the shared radio <audio> player.
export function unlockAudio() {
  const st = getState();
  if (typeof window === 'undefined' || st.unlocked) return;
  try {
    const dummy = new Audio(SILENT_WAV);
    dummy.muted = true;
    const p = dummy.play();
    if (p && typeof p.then === 'function') {
      p.then(() => {
        st.unlocked = true;
        dummy.pause();
      }).catch(() => {
        // retry on next user gesture
      });
    } else {
      st.unlocked = true;
    }
  } catch {
    // ignore
  }
}

export function pauseRadioClip() {
  const st = getState();
  st.opSeq += 1;
  st.desiredState = 'paused';

  const hadClip = Boolean(st.activeRadioId || st.pausedRadioId);
  if (st.activeRadioId) {
    st.pausedRadioId = st.activeRadioId;
    st.activeRadioId = null;
  }

  if (st.audio) {
    try {
      st.audio.pause();
    } catch {
      // ignore
    }
  }
  if (st.onChange) st.onChange(null);
  return hadClip;
}

export function resumeRadioClip(soundEnabled = true) {
  const st = getState();
  if (!soundEnabled || !st.audio || !st.pausedRadioId || !st.audio.getAttribute('src')) {
    return false;
  }

  const mySeq = ++st.opSeq;
  const resumeId = st.pausedRadioId;
  st.desiredState = 'playing';
  st.activeRadioId = resumeId;
  st.pausedRadioId = null;
  if (st.onChange) st.onChange(resumeId);

  st.audio.muted = false;
  st.audio.volume = 0.9;
  const playPromise = st.audio.play();
  if (playPromise && typeof playPromise.then === 'function') {
    playPromise
      .then(() => {
        st.unlocked = true;
        if (mySeq !== st.opSeq || st.desiredState !== 'playing') {
          try {
            st.audio.pause();
          } catch {
            // ignore
          }
        }
      })
      .catch((err) => {
        if (mySeq !== st.opSeq || st.activeRadioId !== resumeId) return;
        if (err && err.name === 'NotAllowedError') {
          st.activeRadioId = null;
          st.pausedRadioId = resumeId;
          st.desiredState = 'paused';
          if (st.onChange) st.onChange(null);
        } else {
          handleMediaFailure(st, mySeq, null);
        }
      });
  }
  return true;
}

export function stopRadioClip() {
  const st = getState();
  st.opSeq += 1;
  st.desiredState = 'stopped';
  st.activeRadioId = null;
  st.activeRadioUrl = null;
  st.triedFallback = false;
  st.pausedRadioId = null;
  st.onStarted = null;
  st.onEnded = null;
  st.onError = null;

  if (st.audio) {
    try {
      st.audio.pause();
      st.audio.currentTime = 0;
      st.audio.removeAttribute('src');
      st.audio.load();
    } catch {
      // ignore
    }
  }
  if (st.onChange) {
    st.onChange(null);
  }
}

export function playRadioAuto(radioItem, soundEnabled, onChange, onEnded = null, onStarted = null, onBlocked = null, onError = null) {
  const st = getState();
  st.onChange = onChange;
  st.onStarted = onStarted;
  st.onEnded = onEnded;
  st.onError = onError;

  if (!soundEnabled || !radioItem?.recording_url || !st.audio) {
    return false;
  }

  if (st.activeRadioId === radioItem.id && st.desiredState === 'playing' && !st.audio.paused) {
    if (onStarted) onStarted(radioItem.id);
    return true;
  }

  const mySeq = ++st.opSeq;
  st.desiredState = 'playing';
  st.pausedRadioId = null;
  st.activeRadioId = radioItem.id;
  st.activeRadioUrl = radioItem.recording_url;
  st.triedFallback = false;

  try {
    st.audio.pause();
  } catch {
    // ignore
  }
  st.audio.muted = false;
  st.audio.volume = 0.9;
  st.audio.src = isStaticMode() ? radioItem.recording_url : buildProxiedRadioUrl(radioItem.recording_url);
  st.audio.currentTime = 0;
  if (st.onChange) st.onChange(radioItem.id);

  const playPromise = st.audio.play();
  if (playPromise && typeof playPromise.then === 'function') {
    playPromise
      .then(() => {
        st.unlocked = true;
        if (mySeq !== st.opSeq || st.desiredState !== 'playing') {
          try {
            st.audio.pause();
          } catch {
            // ignore
          }
        }
      })
      .catch((err) => {
        if (mySeq !== st.opSeq || st.activeRadioId !== radioItem.id) return;
        if (err && err.name === 'NotAllowedError') {
          st.activeRadioId = null;
          st.pausedRadioId = radioItem.id;
          st.desiredState = 'paused';
          if (st.onChange) st.onChange(null);
          if (onBlocked) onBlocked(radioItem.id);
        } else {
          handleMediaFailure(st, mySeq, onBlocked);
        }
      });
  }
  return true;
}

export function toggleRadioClip(radioItem, soundEnabled, onChange, onError = null) {
  const st = getState();
  st.onChange = onChange;
  st.onError = onError;
  if (!soundEnabled) {
    stopRadioClip();
    return false;
  }
  if (st.activeRadioId === radioItem.id && st.desiredState === 'playing') {
    pauseRadioClip();
    return false;
  }
  if (st.pausedRadioId === radioItem.id && st.audio && st.audio.getAttribute('src')) {
    return resumeRadioClip(soundEnabled);
  }
  return playRadioAuto(radioItem, soundEnabled, onChange, null, null, null, onError);
}
