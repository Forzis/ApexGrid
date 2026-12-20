<script setup>
import { ref, computed, watch } from 'vue';
import { api } from '../api.js';
import { store, t, refreshProfile, addToast, formatApiError } from '../store.js';

const activeEvent = computed(() => store.activeEvent || store.overview?.activeEvent || null);
const isQualifying = computed(() => activeEvent.value?.eventType === 'qualifying');
const isTooEarly = computed(() => store.eventStatus === 'too_early');
const isOpen = computed(() => store.eventStatus === 'open');

const market = ref('pole');
const selectedDriverId = ref('');
const stakeAmount = ref(100);
const submittingBet = ref(false);
const submittingDotd = ref(false);

const marketOptions = computed(() =>
  isQualifying.value
    ? [
        { id: 'pole', label: t('marketPole') },
        { id: 'top3', label: t('marketTop3') },
        { id: 'q3', label: t('marketQ3') },
      ]
    : [
        { id: 'winner', label: t('marketWinner') },
        { id: 'podium', label: t('marketPodium') },
        { id: 'fastest_lap', label: t('marketFastest') },
      ]
);

watch(
  isQualifying,
  (q) => {
    market.value = q ? 'pole' : 'winner';
  },
  { immediate: true }
);

const drivers = computed(() => (store.overview?.driverStandings || []).slice(0, 16));
const selectedDriver = computed(() => drivers.value.find((d) => d.driverId === selectedDriverId.value) || drivers.value[0] || null);
const currentOdds = computed(() => selectedDriver.value?.odds?.[market.value] || 2.0);
const validStake = computed(() => {
  const n = Number(stakeAmount.value);
  return Number.isFinite(n) && n >= 10 && n <= store.profile.balance;
});
const potentialPayout = computed(() => Math.round(Math.max(0, Number(stakeAmount.value) || 0) * currentOdds.value));

const totalLaps = computed(() => store.liveBundle?.totalLaps || 58);
const dotdOpen = computed(() => !store.isLive || store.liveLap >= Math.max(1, totalLaps.value - 10));

const dotdCandidates = computed(() => {
  const list = store.liveBundle?.drivers || [];
  const finalLapKey = String(store.isLive ? store.liveLap : totalLaps.value);
  const standings = store.liveBundle?.lapStandings?.[finalLapKey] || [];
  const orderMap = new Map(standings.map((r) => [r.driver_number, r.position]));
  return [...list]
    .sort((a, b) => (orderMap.get(a.driver_number) || 99) - (orderMap.get(b.driver_number) || 99))
    .slice(0, 8);
});

function dotdShare(driverNum, idx) {
  const baseWeights = [28, 21, 16, 12, 9, 6, 5, 3];
  let w = baseWeights[idx] || 4;
  if (store.dotdVote?.driver_number === driverNum) w += 18;
  const total = baseWeights.slice(0, dotdCandidates.value.length).reduce((a, b) => a + b, 0) + (store.dotdVote ? 18 : 0);
  return Math.round((w / Math.max(1, total)) * 100);
}

function formatDate(dateStr) {
  if (!dateStr) return '';
  const d = new Date(dateStr + 'T00:00:00Z');
  return d.toLocaleDateString(store.profile.lang === 'en' ? 'en-GB' : 'ru-RU', {
    day: '2-digit',
    month: 'short',
    year: 'numeric',
    timeZone: 'UTC',
  });
}

async function placeBet() {
  if (!selectedDriver.value || !activeEvent.value || !isOpen.value || submittingBet.value) return;
  const stake = Math.round(Number(stakeAmount.value) || 0);
  if (stake < 10 || stake > store.profile.balance) {
    addToast(formatApiError('insufficient_balance'));
    return;
  }
  submittingBet.value = true;
  try {
    const res = await api.placePrediction({
      event_key: activeEvent.value.eventKey,
      market: market.value,
      driver_id: selectedDriver.value.driverId,
      stake,
    });
    store.profile.balance = res.balance;
    store.predictions = res.predictions || [];
    await refreshProfile();
    addToast(store.profile.lang === 'en' ? 'Prediction placed' : 'Прогноз принят');
  } catch (err) {
    addToast(formatApiError(err.message));
  } finally {
    submittingBet.value = false;
  }
}

async function voteDotd(drv) {
  if (!dotdOpen.value || submittingDotd.value || !store.liveBundle?.session) return;
  submittingDotd.value = true;
  try {
    const res = await api.voteDotd({
      session_key: store.liveBundle.session.session_key,
      driver_number: drv.driver_number,
      driver_name: drv.full_name,
      current_lap: store.liveLap,
      total_laps: totalLaps.value,
    });
    store.dotdVote = res.vote;
    store.profile.balance = res.balance;
    await refreshProfile();
  } catch (err) {
    addToast(formatApiError(err.message));
  } finally {
    submittingDotd.value = false;
  }
}

function marketLabel(m) {
  const map = {
    winner: t('marketWinner'),
    podium: t('marketPodium'),
    fastest_lap: t('marketFastest'),
    pole: t('marketPole'),
    top3: t('marketTop3'),
    q3: t('marketQ3'),
  };
  return map[m] || m;
}
</script>

<template>
  <div class="page-stack">
    <div class="predictions-layout">
      <section class="surface-card">
        <div class="section-head" style="margin-bottom: 16px;">
          <div>
            <h2 class="section-title">{{ t('predTitle') }}</h2>
            <p v-if="activeEvent" class="section-sub">
              {{ isQualifying ? t('eventQualifying') : t('eventRace') }} · {{ activeEvent.raceName }} · {{ formatDate(activeEvent.date) }}
            </p>
          </div>
          <span class="flag-pill mono" :class="isOpen ? 'green' : 'muted'">
            {{ isOpen ? t('predOpen') : (isTooEarly && activeEvent?.opensAtDate ? t('predOpensDate', { date: formatDate(activeEvent.opensAtDate) }) : t('predLocked')) }}
          </span>
        </div>

        <div class="segmented" style="margin-bottom: 16px;">
          <button
            v-for="m in marketOptions"
            :key="m.id"
            type="button"
            class="seg-btn"
            :class="{ active: market === m.id }"
            @click="market = m.id"
          >
            {{ m.label }}
          </button>
        </div>

        <div class="odds-grid" style="margin-bottom: 16px;">
          <button
            v-for="drv in drivers"
            :key="drv.driverId"
            type="button"
            class="odds-card"
            :class="{ selected: isOpen && selectedDriver?.driverId === drv.driverId }"
            :disabled="!isOpen"
            @click="selectedDriverId = drv.driverId"
          >
            <div class="odds-card-top">
              <div style="display: flex; align-items: center; gap: 8px; min-width: 0;">
                <span class="team-swatch" :style="{ backgroundColor: drv.teamColor, height: '16px' }"></span>
                <span style="font-size: 13px; font-weight: 500; white-space: nowrap; overflow: hidden; text-overflow: ellipsis;">{{ drv.familyName }}</span>
              </div>
              <span class="mono" style="font-size: 13px; font-weight: 500; color: var(--accent-ink);">×{{ (drv.odds?.[market] || 2.0).toFixed(2) }}</span>
            </div>
            <div class="mono" style="font-size: 12px; color: var(--ink-muted);">{{ drv.teamName }} · P{{ drv.position }}</div>
          </button>
        </div>

        <div class="stake-panel">
          <div class="stake-controls-row">
            <div class="stake-summary">
              <span class="stake-label">{{ t('stakeLabel') }}</span>
              <span class="stake-payout">
                {{ t('potentialPayout') }}: <strong class="mono">{{ potentialPayout }} CR</strong>
              </span>
            </div>

            <div class="stake-actions">
              <div class="stake-presets">
                <button
                  v-for="preset in [50, 100, 250, 500]"
                  :key="preset"
                  type="button"
                  class="btn btn-sm mono"
                  :class="{ 'stake-preset-active': Number(stakeAmount) === preset }"
                  :disabled="!isOpen"
                  @click="stakeAmount = preset"
                >
                  {{ preset }}
                </button>
              </div>
              <input
                v-model.number="stakeAmount"
                type="number"
                min="10"
                step="10"
                class="text-input mono stake-input"
                :disabled="!isOpen"
              >
              <button
                type="button"
                class="btn btn-primary stake-submit"
                :disabled="!isOpen || submittingBet || !selectedDriver || !validStake"
                @click="placeBet"
              >
                {{ t('placeBetBtn') }}
              </button>
            </div>
          </div>
        </div>
      </section>

      <div class="page-stack">
        <section class="surface-card">
          <div class="section-head" style="margin-bottom: 8px;">
            <h3 class="section-title" style="font-size: 16px;">{{ t('dotdTitle') }}</h3>
            <span v-if="store.liveBundle?.session" style="font-size: 12px; color: var(--ink-muted);">
              {{ store.liveBundle.session.country_name }}
            </span>
          </div>

          <p class="section-sub" style="margin-bottom: 12px;">
            {{ dotdOpen ? t('dotdOpenDesc') : t('dotdClosedDesc') }}
          </p>

          <div v-if="store.dotdVote" style="margin-bottom: 12px; font-size: 13px; color: var(--status-green); font-weight: 500;">
            {{ t('dotdVoted') }}: {{ store.dotdVote.driver_name }}
          </div>

          <div class="feed-list">
            <button
              v-for="(drv, idx) in dotdCandidates"
              :key="drv.driver_number"
              type="button"
              class="dotd-row"
              :class="{ voted: store.dotdVote?.driver_number === drv.driver_number }"
              :disabled="!dotdOpen || submittingDotd"
              @click="voteDotd(drv)"
            >
              <div class="dotd-row-head">
                <div style="display: flex; align-items: center; gap: 8px; min-width: 0;">
                  <span class="team-swatch" :style="{ backgroundColor: drv.team_colour, height: '16px' }"></span>
                  <span style="font-size: 13px; font-weight: 500; white-space: nowrap; overflow: hidden; text-overflow: ellipsis;">
                    {{ drv.name_acronym }} · {{ drv.last_name || drv.full_name }}
                  </span>
                </div>
                <span class="mono" style="font-size: 12px; color: var(--ink-secondary); flex-shrink: 0;">
                  {{ dotdShare(drv.driver_number, idx) }}%
                </span>
              </div>
              <div class="dotd-progress">
                <div
                  class="dotd-progress-fill"
                  :style="{ width: dotdShare(drv.driver_number, idx) + '%', backgroundColor: drv.team_colour }"
                ></div>
              </div>
            </button>
          </div>
        </section>

        <section class="surface-card">
          <h3 class="section-title" style="font-size: 16px; margin-bottom: 12px;">{{ t('myBetsTitle') }}</h3>
          <div v-if="store.predictions.length === 0" style="font-size: 13px; color: var(--ink-muted);">
            {{ t('noBets') }}
          </div>
          <div v-else class="feed-list">
            <div v-for="p in store.predictions" :key="p.id" class="feed-item" style="padding: 12px 0;">
              <div class="feed-item-main">
                <span class="team-swatch" :style="{ backgroundColor: p.team_color, height: '24px' }"></span>
                <div>
                  <div style="font-weight: 500; font-size: 13px;">{{ p.driver_name }}</div>
                  <div style="font-size: 12px; color: var(--ink-muted);">
                    {{ p.event_type === 'qualifying' ? t('eventQualifying') : t('eventRace') }} · {{ marketLabel(p.market) }} · <span class="mono">{{ p.stake }} CR × {{ Number(p.odds).toFixed(2) }}</span>
                  </div>
                </div>
              </div>
              <div style="text-align: right;">
                <div class="mono" style="font-size: 13px; font-weight: 500;">{{ p.potential_payout }} CR</div>
                <div style="font-size: 12px;" :style="{ color: p.status === 'won' ? 'var(--status-green)' : p.status === 'lost' ? 'var(--status-red)' : 'var(--ink-secondary)' }">
                  {{ t('betStatus_' + p.status) }}
                </div>
              </div>
            </div>
          </div>
        </section>
      </div>
    </div>
  </div>
</template>
