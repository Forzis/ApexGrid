<script setup>
import { watch, onMounted, onUnmounted } from 'vue';
import { store, t, bootAuthAndApp, updateProfileSetting, checkReplayRadiosBetween, resetReplayRadios, dismissRadioPopup, stopLivePolling } from './store.js';
import { unlockAudio } from './sound.js';
import AuthView from './components/AuthView.vue';
import HomeView from './components/HomeView.vue';
import StandingsLiveView from './components/StandingsLiveView.vue';
import PredictionsView from './components/PredictionsView.vue';
import ProfileView from './components/ProfileView.vue';
import QuizModal from './components/QuizModal.vue';

let simTimer = null;
let lastTick = 0;

function tickSimulation(ts) {
  if (!lastTick) lastTick = ts;
  const dt = Math.min(0.1, (ts - lastTick) / 1000);
  lastTick = ts;

  if (
    store.authenticated &&
    store.activeTab === 'live' &&
    (store.isLive || store.replayOpen) &&
    store.livePlaying &&
    !store.isScrubbing &&
    store.liveBundle?.available
  ) {
    const total = store.liveBundle.totalLaps || 58;
    // Realistic F1 lap pace matching each lap's real duration (incl. Safety Car laps)
    const lapDur = store.liveBundle.lapDurations?.[String(store.liveLap)] || store.liveBundle.avgLapSeconds || 88;
    const prevClock = store.liveLap + store.liveLapProgress;
    const lapRate = 1 / Math.max(55, lapDur);
    store.liveLapProgress += dt * lapRate;
    if (store.liveLapProgress >= 1) {
      store.liveLapProgress -= 1;
      if (store.liveLap < total) {
        store.liveLap += 1;
      } else if (!store.isLive) {
        store.liveLap = 1;
        store.liveLapProgress = 0;
        resetReplayRadios();
        checkReplayRadiosBetween(0.99, 1.01);
        simTimer = requestAnimationFrame(tickSimulation);
        return;
      } else {
        store.liveLapProgress = 0.99;
      }
    }
    const currClock = store.liveLap + store.liveLapProgress;
    // In replay mode trigger radios at their exact race_pos (lap + sector/time); in live mode via 5s poll
    if (!store.isLive && currClock > prevClock) {
      checkReplayRadiosBetween(prevClock, currClock);
    }
  }

  simTimer = requestAnimationFrame(tickSimulation);
}

function toggleThemeQuick() {
  const next = store.profile.theme === 'dark' ? 'light' : 'dark';
  updateProfileSetting({ theme: next });
}

function handleFirstGesture() {
  unlockAudio();
}

onMounted(() => {
  bootAuthAndApp();
  simTimer = requestAnimationFrame(tickSimulation);
  window.addEventListener('pointerdown', handleFirstGesture, { passive: true });
  window.addEventListener('keydown', handleFirstGesture, { passive: true });
});

onUnmounted(() => {
  if (simTimer) cancelAnimationFrame(simTimer);
  stopLivePolling();
  window.removeEventListener('pointerdown', handleFirstGesture);
  window.removeEventListener('keydown', handleFirstGesture);
});

watch(() => store.activeTab, (tab) => {
  window.scrollTo({ top: 0, behavior: 'auto' });
  if (tab !== 'live') {
    dismissRadioPopup();
  }
});
</script>

<template>
  <!-- Auth Gate -->
  <div v-if="!store.authChecked" class="auth-screen">
    <div style="color: var(--ink-secondary);">{{ t('loading') }}</div>
  </div>
  <AuthView v-else-if="!store.authenticated" />

  <!-- Main Authenticated Application -->
  <div v-else class="app-shell">
    <header class="top-header">
      <div class="top-header-inner">
        <div class="brand-wrap">
          <span class="brand-bar" aria-hidden="true"></span>
          <span class="brand-title">{{ t('appTitle') }}</span>
          <span class="brand-season">{{ t('seasonTag', { year: store.overview?.season || new Date().getUTCFullYear() }) }}</span>
        </div>

        <nav class="desktop-nav" aria-label="Main sections">
          <button type="button" class="desktop-nav-link" :class="{ active: store.activeTab === 'home' }" @click="store.activeTab = 'home'">
            {{ t('navHome') }}
          </button>
          <button type="button" class="desktop-nav-link" :class="{ active: store.activeTab === 'live' }" @click="store.activeTab = 'live'">
            {{ t('navLive') }}
          </button>
          <button type="button" class="desktop-nav-link" :class="{ active: store.activeTab === 'predictions' }" @click="store.activeTab = 'predictions'">
            {{ t('navPredictions') }}
          </button>
          <button type="button" class="desktop-nav-link" :class="{ active: store.activeTab === 'profile' }" @click="store.activeTab = 'profile'">
            {{ t('navProfile') }}
          </button>
        </nav>

        <div class="header-actions">
          <button
            v-if="store.isLive && store.liveBundle?.available"
            type="button"
            class="live-indicator"
            @click="store.activeTab = 'live'"
          >
            <span class="live-dot" aria-hidden="true"></span>
            <span class="mono">{{ t('liveBadge') }} · {{ store.liveLap }}/{{ store.liveBundle.totalLaps }}</span>
          </button>

          <button type="button" class="balance-chip" @click="store.activeTab = 'profile'">
            <span class="mono">{{ store.profile.balance }}</span>
            <span class="balance-unit">CR</span>
          </button>

          <button type="button" class="icon-btn" :title="t('settingTheme')" @click="toggleThemeQuick">
            <svg v-if="store.profile.theme === 'dark'" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="4"/><path d="M12 2v2M12 20v2M4.93 4.93l1.41 1.41M17.66 17.66l1.41 1.41M2 12h2M20 12h2M6.34 17.66l-1.41 1.41M19.07 4.93l-1.41 1.41"/></svg>
            <svg v-else width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"><path d="M12 3a6 6 0 0 0 9 9 9 9 0 1 1-9-9Z"/></svg>
          </button>
        </div>
      </div>
    </header>

    <main class="main-content">
      <div v-if="store.booting" class="surface-card" style="color: var(--ink-secondary);">
        {{ t('loading') }}
      </div>
      <HomeView v-else-if="store.activeTab === 'home'" />
      <StandingsLiveView v-else-if="store.activeTab === 'live'" />
      <PredictionsView v-else-if="store.activeTab === 'predictions'" />
      <ProfileView v-else-if="store.activeTab === 'profile'" />
    </main>

    <nav class="bottom-nav" aria-label="Mobile sections">
      <div class="bottom-nav-inner">
        <button type="button" class="nav-tab" :class="{ active: store.activeTab === 'home' }" @click="store.activeTab = 'home'">
          <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="4" width="18" height="18" rx="2"/><path d="M16 2v4M8 2v4M3 10h18"/></svg>
          <span>{{ t('navHome') }}</span>
        </button>
        <button type="button" class="nav-tab" :class="{ active: store.activeTab === 'live' }" @click="store.activeTab = 'live'">
          <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"><path d="M3 3v18h18"/><path d="m19 9-5 5-4-4-3 3"/></svg>
          <span>{{ t('navLive') }}</span>
        </button>
        <button type="button" class="nav-tab" :class="{ active: store.activeTab === 'predictions' }" @click="store.activeTab = 'predictions'">
          <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"><polygon points="12 2 15.09 8.26 22 9.27 17 14.14 18.18 21.02 12 17.77 5.82 21.02 7 14.14 2 9.27 8.91 8.26 12 2"/></svg>
          <span>{{ t('navPredictions') }}</span>
        </button>
        <button type="button" class="nav-tab" :class="{ active: store.activeTab === 'profile' }" @click="store.activeTab = 'profile'">
          <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"><path d="M19 21v-2a4 4 0 0 0-4-4H9a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/></svg>
          <span>{{ t('navProfile') }}</span>
        </button>
      </div>
    </nav>

    <QuizModal v-if="store.quizModalOpen" @close="store.quizModalOpen = false" />

    <div v-if="store.toasts.length" class="toast-stack">
      <div v-for="toast in store.toasts" :key="toast.id" class="toast-item">
        {{ toast.message }}
      </div>
    </div>
  </div>
</template>
