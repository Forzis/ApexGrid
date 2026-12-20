<script setup>
import { ref, computed, watch, nextTick, onMounted } from 'vue';
import { api } from '../api.js';
import { store, t } from '../store.js';

const expandedRound = ref(null);
const resultsByKey = ref({});
const loadingKey = ref(null);
const selectedCalendarSeason = ref('');
const calendarScrollRef = ref(null);

const activeEvent = computed(() => store.activeEvent || store.overview?.activeEvent || null);
const favorites = computed(() => (store.overview?.favorites || []).slice(0, 4));
const availableSeasons = computed(() => (store.overview?.availableSeasons || []).map(String));

watch(
  () => [store.overview?.season, activeEvent.value?.season, availableSeasons.value.join(',')],
  () => {
    if (selectedCalendarSeason.value && availableSeasons.value.includes(selectedCalendarSeason.value)) return;
    const preferred = String(activeEvent.value?.season || store.overview?.season || new Date().getUTCFullYear());
    selectedCalendarSeason.value = availableSeasons.value.includes(preferred)
      ? preferred
      : (availableSeasons.value[0] || preferred);
  },
  { immediate: true }
);

const calendar = computed(() => {
  const bySeason = store.overview?.calendarBySeason || {};
  if (selectedCalendarSeason.value && Array.isArray(bySeason[selectedCalendarSeason.value])) {
    return bySeason[selectedCalendarSeason.value];
  }
  return store.overview?.calendar || [];
});

// Round to auto-focus inside the scrollable calendar:
// first upcoming/active round in the season, or the final round if the season is finished
const focusedRoundNumber = computed(() => {
  const list = calendar.value;
  if (!list.length) return null;
  const firstUpcoming = list.find((r) => r.status === 'upcoming');
  if (firstUpcoming) return firstUpcoming.round;
  return list[list.length - 1].round;
});

function scrollToFocusedRound() {
  nextTick(() => {
    const container = calendarScrollRef.value;
    const targetRound = focusedRoundNumber.value;
    if (!container || !targetRound) return;
    const el = container.querySelector(`[data-round="${targetRound}"]`);
    if (!el) return;
    // Place the focused round slightly below the top edge (~1 row down) so the previous finished race is right above it
    const targetTop = Math.max(0, el.offsetTop - 54);
    container.scrollTop = targetTop;
  });
}

watch(() => [selectedCalendarSeason.value, calendar.value.length], () => {
  scrollToFocusedRound();
});

onMounted(() => {
  scrollToFocusedRound();
});

const quizDesc = computed(() => {
  const qs = store.quizSession;
  if (!qs) return t('quizDescStart');
  if (qs.completed) {
    return t('quizDescDone', { correct: qs.correctCount, total: qs.totalQuestions, reward: qs.totalReward });
  }
  if (qs.answeredCount > 0) {
    return t('quizDescContinue', { done: qs.answeredCount, total: qs.totalQuestions, reward: qs.totalReward });
  }
  return t('quizDescStart');
});

const quizBtnText = computed(() => {
  const qs = store.quizSession;
  if (!qs || qs.answeredCount === 0) return t('quizBtnStart');
  if (qs.completed) return t('quizBtnDone');
  return t('quizBtnContinue');
});

function selectCalendarSeason(yr) {
  selectedCalendarSeason.value = String(yr);
  expandedRound.value = null;
}

async function toggleRound(round) {
  const season = selectedCalendarSeason.value || String(store.overview?.season || new Date().getUTCFullYear());
  const key = `${season}-${round}`;
  if (expandedRound.value === key) {
    expandedRound.value = null;
    return;
  }
  expandedRound.value = key;
  if (!resultsByKey.value[key]) {
    loadingKey.value = key;
    try {
      resultsByKey.value[key] = await api.getRaceResults(round, season);
    } catch {
      resultsByKey.value[key] = { available: false, results: [] };
    } finally {
      loadingKey.value = null;
    }
  }
}

function formatDate(dateStr, withYear = false) {
  if (!dateStr) return '';
  const d = new Date(dateStr + 'T00:00:00Z');
  return d.toLocaleDateString(store.profile.lang === 'en' ? 'en-GB' : 'ru-RU', {
    day: '2-digit',
    month: 'short',
    timeZone: 'UTC',
    ...(withYear ? { year: 'numeric' } : {}),
  });
}

const predStatusText = computed(() => {
  if (store.eventStatus === 'open') return t('predOpen');
  if (store.eventStatus === 'too_early' && activeEvent.value?.opensAtDate) {
    return t('predOpensDate', { date: formatDate(activeEvent.value.opensAtDate) });
  }
  return t('predLocked');
});

function favoriteOdds(drv) {
  const isQuali = activeEvent.value?.eventType === 'qualifying';
  const val = isQuali ? drv.odds?.pole : drv.odds?.winner;
  return (val || 2.0).toFixed(2);
}
</script>

<template>
  <div class="page-stack">
    <!-- 1. Daily 9-Question Quiz Banner (SINGLE button!) -->
    <section class="surface-card quiz-banner">
      <div class="quiz-banner-left">
        <span class="card-accent-bar" aria-hidden="true"></span>
        <div class="quiz-banner-copy">
          <span class="quiz-kicker">{{ t('quizDailyTag') }}</span>
          <h2 class="quiz-banner-title">{{ t('quizTitle') }}</h2>
          <p class="quiz-banner-desc">{{ quizDesc }}</p>
        </div>
      </div>
      <div class="quiz-banner-actions">
        <button
          type="button"
          class="btn"
          @click="store.quizModalOpen = true"
        >
          {{ quizBtnText }}
        </button>
      </div>
    </section>

    <!-- 2. Upcoming Event & Prediction Favorites (equal height desktop grid) -->
    <section v-if="activeEvent" class="upcoming-grid">
      <div class="surface-card upcoming-hero-card">
        <div>
          <div class="race-meta-row">
            <span class="race-round-tag">{{ t('roundShort') }} {{ activeEvent.round }}</span>
            <span>{{ activeEvent.eventType === 'qualifying' ? t('upcomingQuali') : t('upcomingRace') }}</span>
          </div>
          <h2 class="race-hero-name">{{ activeEvent.raceName }}</h2>
          <p class="race-hero-circuit">{{ activeEvent.circuitName }} · {{ activeEvent.locality }}, {{ activeEvent.country }}</p>
        </div>

        <div class="event-info-strip">
          <div class="event-info-cell">
            <span class="event-info-label">{{ t('nextEventDateLabel') }}</span>
            <strong class="event-info-val mono">{{ formatDate(activeEvent.date, true) }}</strong>
          </div>
          <div class="event-info-cell">
            <span class="event-info-label">{{ t('nextEventFormatLabel') }}</span>
            <strong class="event-info-val">{{ activeEvent.eventType === 'qualifying' ? t('eventQualifying') : t('eventRace') }}</strong>
          </div>
          <div class="event-info-cell">
            <span class="event-info-label">{{ t('nextEventPredLabel') }}</span>
            <strong class="event-info-val mono">{{ predStatusText }}</strong>
          </div>
        </div>
      </div>

      <div class="surface-card">
        <div class="section-head" style="margin-bottom: 12px;">
          <h3 class="section-title" style="font-size: 16px;">{{ t('favoritesTitle') }}</h3>
        </div>

        <div class="favorites-list">
          <div v-for="(drv, idx) in favorites" :key="drv.driverId" class="favorite-row">
            <span class="fav-pos mono">P{{ idx + 1 }}</span>
            <div class="fav-driver">
              <span class="team-swatch" :style="{ backgroundColor: drv.teamColor }"></span>
              <div style="min-width: 0;">
                <div class="fav-driver-name">{{ drv.fullName }}</div>
                <div class="fav-team-name">{{ drv.teamName }}</div>
              </div>
            </div>
            <div class="fav-prob-wrap">
              <div class="fav-prob-bar">
                <div class="fav-prob-fill" :style="{ width: drv.impliedPct + '%', backgroundColor: drv.teamColor }"></div>
              </div>
              <span class="fav-prob-pct mono">{{ drv.impliedPct }}%</span>
            </div>
            <span class="fav-odds mono">×{{ favoriteOdds(drv) }}</span>
          </div>
        </div>
      </div>
    </section>

    <!-- 3. Season Calendar (always chronological R01 -> R24 in scrollable list auto-focused on active/upcoming round) -->
    <section class="surface-card">
      <div class="section-head" style="margin-bottom: 12px;">
        <div>
          <h3 class="section-title">{{ t('calendarTitle', { year: selectedCalendarSeason || store.overview?.season || new Date().getUTCFullYear() }) }}</h3>
          <p class="section-sub">{{ t('calendarSub') }}</p>
        </div>
        <div v-if="availableSeasons.length > 1" class="segmented">
          <button
            v-for="yr in availableSeasons"
            :key="yr"
            type="button"
            class="seg-btn mono"
            :class="{ active: selectedCalendarSeason === yr }"
            @click="selectCalendarSeason(yr)"
          >
            {{ yr }}
          </button>
        </div>
      </div>

      <div ref="calendarScrollRef" class="calendar-list calendar-scroll">
        <div
          v-for="race in calendar"
          :key="`${selectedCalendarSeason}-${race.round}`"
          :data-round="race.round"
          class="calendar-item"
          :class="{ 'focused-round': race.round === focusedRoundNumber }"
        >
          <button type="button" class="calendar-row" @click="toggleRound(race.round)">
            <span class="calendar-round">R{{ String(race.round).padStart(2, '0') }}</span>
            <span class="calendar-name-col">
              <span class="calendar-name">{{ race.raceName }}</span>
              <span class="calendar-circuit-mobile">{{ race.locality }}, {{ race.country }}</span>
            </span>
            <span class="calendar-circuit">{{ race.locality }}, {{ race.country }}</span>
            <span class="calendar-date">{{ formatDate(race.date) }}</span>
            <span class="calendar-status" :class="race.status">
              {{ race.status === 'upcoming' ? t('statusUpcoming') : t('statusCompleted') }}
            </span>
          </button>

          <div v-if="expandedRound === `${selectedCalendarSeason}-${race.round}`" class="calendar-results-drawer">
            <div v-if="loadingKey === `${selectedCalendarSeason}-${race.round}`" style="font-size: 13px; color: var(--ink-secondary); padding: 6px 0;">
              {{ t('resultsLoading') }}
            </div>
            <div v-else-if="resultsByKey[`${selectedCalendarSeason}-${race.round}`]?.available" class="race-results-scroll">
              <table class="data-table race-results-table compact-mobile">
                <thead>
                  <tr>
                    <th style="width: 38px;">{{ t('colPos') }}</th>
                    <th>{{ t('colDriver') }}</th>
                    <th class="hide-sm">{{ t('colTeam') }}</th>
                    <th>{{ t('colTimeStatus') }}</th>
                    <th style="width: 64px; text-align: right;">{{ t('colPts') }}</th>
                  </tr>
                </thead>
                <tbody>
                  <tr v-for="res in resultsByKey[`${selectedCalendarSeason}-${race.round}`].results" :key="res.driverId || res.position">
                    <td class="mono" style="font-weight: 500;">{{ res.position }}</td>
                    <td>
                      <div class="driver-cell">
                        <span class="team-swatch" :style="{ backgroundColor: res.teamColor, height: '16px' }"></span>
                        <div style="min-width: 0;">
                          <div class="driver-name-line">{{ res.fullName || res.code }}</div>
                          <div class="driver-sub-mobile">{{ res.teamName }}</div>
                        </div>
                      </div>
                    </td>
                    <td class="hide-sm" style="color: var(--ink-secondary);">{{ res.teamName }}</td>
                    <td class="mono nowrap" style="color: var(--ink-secondary);">{{ res.time || res.status || '—' }}</td>
                    <td class="mono" style="text-align: right; font-weight: 500;">
                      {{ res.points > 0 ? `+${res.points}` : '0' }}
                    </td>
                  </tr>
                </tbody>
              </table>
            </div>
            <div v-else style="font-size: 13px; color: var(--ink-muted); padding: 4px 0;">
              {{ t('resultsUnavailable') }}
            </div>
          </div>
        </div>
      </div>
    </section>
  </div>
</template>
