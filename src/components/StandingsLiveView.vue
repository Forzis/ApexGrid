<script setup>
import { ref, computed } from 'vue';
import { store, t, loadLiveSession, handleReplayScrubRadio, dismissRadioPopup, getRadioRacePos, addToast } from '../store.js';
import { toggleRadioClip, unlockAudio } from '../sound.js';
import TrackMapCanvas from './TrackMapCanvas.vue';
import CustomSelect from './CustomSelect.vue';
import { computeTelemetryFrame } from '../telemetry.js';

const infoTab = ref('race');
const eventFilter = ref('all');
const champTab = ref('drivers');

const sessionOptions = computed(() =>
  (store.liveBundle?.sessions || []).map((s) => ({
    value: s.session_key,
    label: s.country_name || s.circuit_short_name,
    sub: s.circuit_short_name,
    right: String(s.year || new Date().getUTCFullYear()),
  }))
);

const selectedSessionKey = computed({
  get: () => store.liveBundle?.session?.session_key || '',
  set: (val) => {
    if (val) loadLiveSession(val);
  },
});

const showTelemetry = computed(() => store.isLive || store.replayOpen);

const driversMap = computed(() => {
  const m = new Map();
  for (const d of store.liveBundle?.drivers || []) {
    m.set(d.driver_number, d);
  }
  return m;
});

const currentRaceRows = computed(() => {
  const frame = computeTelemetryFrame(store.liveBundle, store.liveLap, store.liveLapProgress);
  return frame.rows.map((r) => ({
    ...r,
    driver: driversMap.value.get(r.driver_number) || {
      name_acronym: '#' + r.driver_number,
      full_name: 'Driver #' + r.driver_number,
      team_name: '',
      team_colour: '#E10600',
    },
  }));
});

const radios = computed(() =>
  [...(store.liveBundle?.teamRadio || [])].sort((a, b) => getRadioRacePos(a) - getRadioRacePos(b))
);

const filteredEvents = computed(() => {
  const list = (store.liveBundle?.events || []).filter((e) => e.lap <= store.liveLap);
  const sorted = [...list].sort((a, b) => b.lap - a.lap);
  if (eventFilter.value === 'pit') return sorted.filter((e) => e.type === 'pit');
  if (eventFilter.value === 'incident') return sorted.filter((e) => e.type !== 'pit');
  return sorted;
});

function toggleReplay() {
  unlockAudio();
  store.replayOpen = !store.replayOpen;
  if (store.replayOpen) {
    handleReplayScrubRadio(store.liveLap + store.liveLapProgress);
  } else {
    dismissRadioPopup();
  }
}

function compoundLetter(compound) {
  return (compound || 'M').toUpperCase().charAt(0);
}

function formatLapDuration(sec) {
  if (!sec || sec <= 0) return '—';
  const m = Math.floor(sec / 60);
  const s = (sec % 60).toFixed(3).padStart(6, '0');
  return `${m}:${s}`;
}

function formatGap(row) {
  return store.profile.lang === 'en' ? (row.gap_en || row.gap || '—') : (row.gap_ru || row.gap || '—');
}

function formatInterval(row) {
  return store.profile.lang === 'en' ? (row.interval_en || '—') : (row.interval_ru || '—');
}

function formatEventText(ev) {
  return store.profile.lang === 'en' ? (ev.message_en || ev.message_ru || '') : (ev.message_ru || ev.message_en || '');
}

function handleRadioPlay(item) {
  unlockAudio();
  toggleRadioClip(
    item,
    Number(store.profile.sound_enabled) === 1,
    (id) => {
      store.playingRadioId = id;
    },
    () => {
      addToast(t('radioUnavailable'));
    }
  );
}

function isFavDriver(drv) {
  if (store.profile.favorite_driver_id && drv.driverId) {
    return store.profile.favorite_driver_id === drv.driverId;
  }
  const fav = (store.profile.favorite_driver_name || '').toLowerCase();
  return Boolean(fav && (drv.fullName || '').toLowerCase() === fav);
}

function isFavTeam(con) {
  if (store.profile.favorite_team_id && con.constructorId) {
    return store.profile.favorite_team_id === con.constructorId;
  }
  const fav = (store.profile.favorite_team_name || '').toLowerCase();
  return Boolean(fav && (con.name || '').toLowerCase() === fav);
}
</script>

<template>
  <div class="page-stack">
    <!-- Single compact Replay / Live status toolbar -->
    <section v-if="!store.isLive" class="surface-card surface-card-tight">
      <div class="live-toolbar" :class="{ 'replay-open': store.replayOpen }">
        <div class="live-toolbar-left">
          <h2 class="live-toolbar-title">{{ store.replayOpen ? t('replayTitle') : t('noLiveTitle') }}</h2>
          <span v-if="!store.replayOpen" class="live-toolbar-desc">{{ t('noLiveDesc') }}</span>
        </div>
        <div v-if="store.replayOpen && sessionOptions.length" class="replay-circuit-select">
          <CustomSelect
            v-model="selectedSessionKey"
            :options="sessionOptions"
            :placeholder="t('selectCircuitLabel')"
          />
        </div>
        <button type="button" class="btn btn-sm live-toolbar-toggle" :class="{ 'btn-primary': !store.replayOpen }" @click="toggleReplay">
          {{ store.replayOpen ? t('hideReplayBtn') : t('openReplayBtn') }}
        </button>
      </div>
    </section>

    <template v-if="showTelemetry">
      <div v-if="store.liveLoading" class="surface-card" style="color: var(--ink-secondary);">
        {{ t('loading') }}
      </div>

      <template v-else-if="store.liveBundle?.available">
        <TrackMapCanvas />

        <section class="info-panel">
          <div class="info-panel-head">
            <div class="segmented">
              <button type="button" class="seg-btn" :class="{ active: infoTab === 'race' }" @click="infoTab = 'race'">
                {{ t('tabRaceTable') }}
              </button>
              <button type="button" class="seg-btn" :class="{ active: infoTab === 'radio' }" @click="infoTab = 'radio'">
                {{ t('tabRadio') }}
              </button>
              <button type="button" class="seg-btn" :class="{ active: infoTab === 'events' }" @click="infoTab = 'events'">
                {{ t('tabEvents') }}
              </button>
            </div>

            <div v-if="infoTab === 'events'" class="segmented">
              <button type="button" class="seg-btn" :class="{ active: eventFilter === 'all' }" @click="eventFilter = 'all'">
                {{ t('filterAll') }}
              </button>
              <button type="button" class="seg-btn" :class="{ active: eventFilter === 'pit' }" @click="eventFilter = 'pit'">
                {{ t('filterPits') }}
              </button>
              <button type="button" class="seg-btn" :class="{ active: eventFilter === 'incident' }" @click="eventFilter = 'incident'">
                {{ t('filterIncidents') }}
              </button>
            </div>
          </div>

          <div v-if="infoTab === 'race'" class="data-table-wrap">
            <table class="data-table interactive compact-mobile">
              <thead>
                <tr>
                  <th style="width: 36px;">{{ t('colPos') }}</th>
                  <th>{{ t('colDriver') }}</th>
                  <th style="text-align: right;">{{ t('colGap') }}</th>
                  <th class="hide-sm" style="text-align: right;">{{ t('colInt') }}</th>
                  <th style="text-align: center; width: 52px;">{{ t('colTyre') }}</th>
                  <th class="hide-xs" style="text-align: right;">{{ t('colPits') }}</th>
                  <th class="hide-sm" style="text-align: right;">{{ t('colLap') }}</th>
                </tr>
              </thead>
              <tbody>
                <tr
                  v-for="row in currentRaceRows"
                  :key="row.driver_number"
                  :class="{ highlighted: store.selectedLiveDriver === row.driver_number }"
                  @click="store.selectedLiveDriver = store.selectedLiveDriver === row.driver_number ? null : row.driver_number"
                >
                  <td class="mono" style="font-weight: 500;">{{ row.position }}</td>
                  <td>
                    <div class="driver-cell">
                      <span class="team-swatch" :style="{ backgroundColor: row.driver.team_colour, height: '20px' }"></span>
                      <div style="min-width: 0;">
                        <div class="driver-name-line">{{ row.driver.full_name }}</div>
                        <div class="driver-sub-line">{{ row.driver.team_name }}</div>
                      </div>
                    </div>
                  </td>
                  <td class="mono nowrap" style="text-align: right;">{{ formatGap(row) }}</td>
                  <td class="mono nowrap hide-sm" style="color: var(--ink-secondary); text-align: right;">{{ formatInterval(row) }}</td>
                  <td style="text-align: center;">
                    <span class="tyre-badge" :class="'tyre-' + row.compound" :title="row.compound">
                      {{ compoundLetter(row.compound) }}
                    </span>
                  </td>
                  <td class="mono hide-xs" style="text-align: right;">{{ row.pits }}</td>
                  <td class="mono hide-sm nowrap" style="text-align: right;">{{ formatLapDuration(row.lap_duration) }}</td>
                </tr>
              </tbody>
            </table>
          </div>

          <div v-else-if="infoTab === 'radio'" class="feed-list">
            <div v-for="r in radios" :key="r.id" class="feed-item radio-feed-item">
              <div class="radio-feed-top">
                <span class="feed-lap mono nowrap">{{ t('lapLabel') }} {{ r.lap }}<template v-if="r.sector"> · S{{ r.sector }}</template></span>
                <div class="radio-feed-identity">
                  <span class="team-swatch" :style="{ backgroundColor: r.team_colour, height: '24px' }"></span>
                  <div style="min-width: 0;">
                    <div class="radio-feed-driver">{{ r.driver_name }}</div>
                    <div class="radio-feed-meta">
                      <span>{{ r.team_name }}</span>
                      <span class="radio-feed-lap-mobile mono">· {{ t('lapLabel') }} {{ r.lap }}<template v-if="r.sector"> S{{ r.sector }}</template></span>
                    </div>
                  </div>
                </div>
                <button
                  type="button"
                  class="btn btn-sm radio-feed-btn"
                  :class="{ 'btn-primary': store.playingRadioId === r.id }"
                  @click="handleRadioPlay(r)"
                >
                  {{ store.playingRadioId === r.id ? t('pauseRadio') : t('playRadio') }}
                </button>
              </div>
              <div class="radio-feed-text">
                {{ store.profile.lang === 'en' ? r.transcript_en : r.transcript_ru }}
              </div>
            </div>
          </div>

          <div v-else class="feed-list">
            <div v-if="filteredEvents.length === 0" style="padding: 18px; color: var(--ink-muted); font-size: 13.5px;">
              {{ t('noEventsYet') }}
            </div>
            <div v-for="ev in filteredEvents" :key="ev.id" class="feed-item event-feed-item">
              <div class="feed-item-main">
                <span class="feed-lap mono nowrap">{{ t('lapLabel') }} {{ ev.lap }}</span>
                <span
                  class="team-swatch"
                  :style="{
                    backgroundColor: ev.team_colour || (ev.type === 'safety_car' ? 'var(--status-sc)' : ev.type === 'penalty' ? 'var(--status-red)' : 'var(--status-yellow)'),
                    height: '20px',
                  }"
                ></span>
                <div style="font-size: 13.5px; min-width: 0; flex: 1;">
                  {{ formatEventText(ev) }}
                </div>
              </div>
            </div>
          </div>
        </section>
      </template>
    </template>

    <section class="surface-card" style="padding: 0; overflow: hidden;">
      <div class="info-panel-head">
        <h3 class="section-title" style="font-size: 18px;">{{ t('championshipTitle', { year: store.overview?.season || new Date().getUTCFullYear() }) }}</h3>
        <div class="segmented">
          <button type="button" class="seg-btn" :class="{ active: champTab === 'drivers' }" @click="champTab = 'drivers'">
            {{ t('tabDrivers') }}
          </button>
          <button type="button" class="seg-btn" :class="{ active: champTab === 'constructors' }" @click="champTab = 'constructors'">
            {{ t('tabConstructors') }}
          </button>
        </div>
      </div>

      <div v-if="champTab === 'drivers'" class="data-table-wrap">
        <table class="data-table compact-mobile">
          <thead>
            <tr>
              <th style="width: 38px;">{{ t('colPos') }}</th>
              <th>{{ t('colDriver') }}</th>
              <th class="hide-sm">{{ t('colTeam') }}</th>
              <th style="width: 68px; text-align: right;">{{ t('colWins') }}</th>
              <th style="width: 68px; text-align: right;">{{ t('colPts') }}</th>
            </tr>
          </thead>
          <tbody>
            <tr
              v-for="d in (store.overview?.driverStandings || [])"
              :key="d.driverId"
              :class="{ highlighted: isFavDriver(d) }"
            >
              <td class="mono" style="font-weight: 500;">{{ d.position }}</td>
              <td>
                <div class="driver-cell">
                  <span class="team-swatch" :style="{ backgroundColor: d.teamColor, height: '20px' }"></span>
                  <div style="min-width: 0;">
                    <div class="driver-name-line">{{ d.fullName }}</div>
                    <div class="driver-sub-mobile">{{ d.teamName }}</div>
                  </div>
                </div>
              </td>
              <td class="hide-sm" style="color: var(--ink-secondary);">{{ d.teamName }}</td>
              <td class="mono" style="text-align: right;">{{ d.wins }}</td>
              <td class="mono" style="font-weight: 500; text-align: right;">{{ d.points }}</td>
            </tr>
          </tbody>
        </table>
      </div>

      <div v-else class="data-table-wrap">
        <table class="data-table compact-mobile">
          <thead>
            <tr>
              <th style="width: 38px;">{{ t('colPos') }}</th>
              <th>{{ t('colTeam') }}</th>
              <th style="width: 72px; text-align: right;">{{ t('colWins') }}</th>
              <th style="width: 72px; text-align: right;">{{ t('colPts') }}</th>
            </tr>
          </thead>
          <tbody>
            <tr
              v-for="c in (store.overview?.constructorStandings || [])"
              :key="c.constructorId"
              :class="{ highlighted: isFavTeam(c) }"
            >
              <td class="mono" style="font-weight: 500;">{{ c.position }}</td>
              <td>
                <div class="driver-cell">
                  <span class="team-swatch" :style="{ backgroundColor: c.teamColor, height: '20px' }"></span>
                  <span style="font-weight: 500;">{{ c.name }}</span>
                </div>
              </td>
              <td class="mono" style="text-align: right;">{{ c.wins }}</td>
              <td class="mono" style="font-weight: 500; text-align: right;">{{ c.points }}</td>
            </tr>
          </tbody>
        </table>
      </div>
    </section>
  </div>
</template>
