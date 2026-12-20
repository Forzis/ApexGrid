<script setup>
import { ref, computed, watch, onMounted, onUnmounted } from 'vue';
import { store, t, handleReplayScrubStart, handleReplayScrubRadio, resetReplayRadiosFrom, dismissRadioPopup, syncReplayPauseToRadio, addToast } from '../store.js';
import { toggleRadioClip, unlockAudio } from '../sound.js';
import { computeTelemetryFrame, computeSmoothKerbs, buildTrackSpeedTimeMap, timeToArcU } from '../telemetry.js';

const canvasRef = ref(null);
const boxRef = ref(null);
let resizeObserver = null;
let animId = null;
let lastDriverScreenPositions = [];
let cachedKerbKey = '';
let cachedKerbs = [];
let cachedSpeedKey = '';
let cachedSpeedMap = null;
let cachedThemeColors = { isLight: false, bgCanvas: '#060608', bgSurface: '#0C0C0E', inkPrimary: '#F5F5F7', accent: '#E10600' };

function refreshThemeCache() {
  const isLight = document.documentElement.dataset.theme === 'light';
  const styles = getComputedStyle(document.documentElement);
  cachedThemeColors = {
    isLight,
    bgCanvas: isLight ? '#F4F4F6' : '#060608',
    bgSurface: styles.getPropertyValue('--bg-surface').trim() || (isLight ? '#FFFFFF' : '#0C0C0E'),
    inkPrimary: styles.getPropertyValue('--ink-primary').trim() || (isLight ? '#111113' : '#F5F5F7'),
    accent: styles.getPropertyValue('--accent').trim() || '#E10600',
  };
}

const totalLaps = computed(() => store.liveBundle?.totalLaps || 58);

const driversMap = computed(() => {
  const m = new Map();
  for (const d of store.liveBundle?.drivers || []) {
    m.set(d.driver_number, d);
  }
  return m;
});

const telemetryFrame = computed(() =>
  computeTelemetryFrame(store.liveBundle, store.liveLap, store.liveLapProgress)
);

// Continuous race clock for scrubber: integer part = liveLap (1..totalLaps), fractional = liveLapProgress [0..0.875]
const scrubValue = computed({
  get: () => Number((store.liveLap + Math.min(0.875, store.liveLapProgress)).toFixed(3)),
  set: (val) => {
    const prevClock = store.liveLap + store.liveLapProgress;
    const maxVal = totalLaps.value + 0.875;
    const clamped = Math.max(1, Math.min(maxVal, Number(val) || 1));
    const newLap = Math.min(totalLaps.value, Math.floor(clamped));
    const newProg = Math.max(0, Math.min(0.95, clamped - newLap));
    store.liveLap = newLap;
    store.liveLapProgress = newProg;
    if (clamped < prevClock) {
      resetReplayRadiosFrom(clamped);
    }
  },
});

const currentWeather = computed(() => {
  const list = store.liveBundle?.weather || [];
  if (!list.length) return { air_temp: 24, track_temp: 30, rainfall: 0 };
  const idx = Math.min(
    list.length - 1,
    Math.floor(((store.liveLap - 1) / Math.max(1, totalLaps.value - 1)) * (list.length - 1))
  );
  return list[idx] || list[0];
});

function eventMessage(ev) {
  if (!ev) return '';
  return store.profile.lang === 'en' ? (ev.message_en || ev.message_ru || '') : (ev.message_ru || ev.message_en || '');
}

const trackSituation = computed(() => {
  const events = store.liveBundle?.events || [];
  const lap = store.liveLap;
  const recent = events.filter((e) => e.lap <= lap && e.lap >= Math.max(1, lap - 2));

  // Scan newest events first so subsequent GREEN / TRACK CLEAR / CHEQUERED overrides older flags
  for (let i = recent.length - 1; i >= 0; i--) {
    const e = recent[i];
    const upperEn = String(e.message_en || '').toUpperCase();
    if (e.flag === 'CHEQUERED' || upperEn.includes('CHEQUERED')) {
      return { flagClass: 'chequered', flagLabel: t('flagGreen'), detail: eventMessage(e) };
    }
    if (e.flag === 'GREEN' || upperEn.includes('TRACK CLEAR') || upperEn.includes('CLEAR IN TRACK')) {
      return { flagClass: 'green', flagLabel: t('flagGreen'), detail: eventMessage(e) };
    }
    if (upperEn.includes('VSC') || upperEn.includes('VIRTUAL SAFETY CAR')) {
      return { flagClass: 'vsc', flagLabel: 'VSC', detail: eventMessage(e) };
    }
    if (e.type === 'safety_car' || upperEn.includes('SAFETY CAR')) {
      return { flagClass: 'sc', flagLabel: t('flagSC'), detail: eventMessage(e) };
    }
    if (e.flag === 'RED') {
      return { flagClass: 'red', flagLabel: t('flagRed'), detail: eventMessage(e) };
    }
    if (e.flag === 'DOUBLE YELLOW') {
      return { flagClass: 'double-yellow', flagLabel: t('flagYellow'), detail: eventMessage(e) };
    }
    if (e.flag === 'YELLOW') {
      return { flagClass: 'yellow', flagLabel: t('flagYellow'), detail: eventMessage(e) };
    }
  }

  for (let i = recent.length - 1; i >= 0; i--) {
    const e = recent[i];
    if (e.type === 'incident' || e.type === 'penalty') {
      return { flagClass: 'green', flagLabel: t('flagGreen'), detail: eventMessage(e) };
    }
  }

  return {
    flagClass: 'green',
    flagLabel: t('flagGreen'),
    detail: store.liveBundle?.session?.location || '',
  };
});

// Points are uniform arc-length resampled on the backend, so constant delta-u = constant physical speed
function sampleClosedTrack(points, u) {
  const n = points.length;
  if (n < 2) return [0.5, 0.5];
  const wrapped = ((u % 1) + 1) % 1;
  const f = wrapped * n;
  const i0 = Math.floor(f) % n;
  const i1 = (i0 + 1) % n;
  const frac = f - Math.floor(f);
  const p0 = points[i0];
  const p1 = points[i1];
  return [p0[0] + (p1[0] - p0[0]) * frac, p0[1] + (p1[1] - p0[1]) * frac];
}

// Uniform aspect-preserving top-down 2D projection
function getTrackTransform(pts, w, h) {
  let minX = 1;
  let maxX = 0;
  let minY = 1;
  let maxY = 0;
  for (const [x, y] of pts) {
    if (x < minX) minX = x;
    if (x > maxX) maxX = x;
    if (y < minY) minY = y;
    if (y > maxY) maxY = y;
  }
  const spanX = Math.max(0.01, maxX - minX);
  const spanY = Math.max(0.01, maxY - minY);
  const padX = Math.max(36, w * 0.08);
  const padTop = 34;
  const padBottom = 40;
  const availW = Math.max(40, w - padX * 2);
  const availH = Math.max(40, h - padTop - padBottom);
  const scale = Math.min(availW / spanX, availH / spanY);
  return {
    cx: (minX + maxX) * 0.5,
    cy: (minY + maxY) * 0.5,
    ox: w * 0.5,
    oy: padTop + availH * 0.5,
    scale,
  };
}

function project2D(nx, ny, tr) {
  return [tr.ox + (nx - tr.cx) * tr.scale, tr.oy + (ny - tr.cy) * tr.scale];
}

function drawFrame() {
  const canvas = canvasRef.value;
  const box = boxRef.value;
  if (!canvas || !box) return;

  const dpr = window.devicePixelRatio || 1;
  const w = box.clientWidth;
  const h = box.clientHeight;
  if (w === 0 || h === 0) return;

  if (canvas.width !== Math.round(w * dpr) || canvas.height !== Math.round(h * dpr)) {
    canvas.width = Math.round(w * dpr);
    canvas.height = Math.round(h * dpr);
  }

  const ctx = canvas.getContext('2d');
  ctx.setTransform(dpr, 0, 0, dpr, 0, 0);

  const { isLight, bgCanvas, bgSurface, inkPrimary, accent } = cachedThemeColors;

  // Flat solid 2D AMOLED/light background (no gradients, no 3D floor)
  ctx.fillStyle = bgCanvas;
  ctx.fillRect(0, 0, w, h);

  const pts = store.liveBundle?.trackPoints || [];
  if (pts.length < 3) return;

  const tr = getTrackTransform(pts, w, h);
  const projected = pts.map(([nx, ny]) => project2D(nx, ny, tr));

  const tracePath = () => {
    ctx.beginPath();
    projected.forEach(([x, y], idx) => {
      if (idx === 0) ctx.moveTo(x, y);
      else ctx.lineTo(x, y);
    });
    ctx.closePath();
  };

  ctx.lineJoin = 'round';
  ctx.lineCap = 'round';

  // Flat 2D outer border
  tracePath();
  ctx.strokeStyle = isLight ? '#D6D6DC' : '#2A2A32';
  ctx.lineWidth = 14;
  ctx.stroke();

  // Crisp red-and-white corner kerbs drawn continuously along centerline UNDER asphalt
  const kerbCacheKey = `${store.liveBundle?.session?.session_key || 'x'}_${w}x${h}_${pts.length}`;
  if (cachedKerbKey !== kerbCacheKey) {
    cachedKerbs = computeSmoothKerbs(pts, projected, 14);
    cachedKerbKey = kerbCacheKey;
  }

  ctx.save();
  ctx.lineJoin = 'round';
  ctx.lineCap = 'butt';
  for (const kerb of cachedKerbs) {
    if (kerb.points.length < 2) continue;
    ctx.beginPath();
    ctx.moveTo(kerb.points[0][0], kerb.points[0][1]);
    for (let j = 1; j < kerb.points.length; j++) {
      ctx.lineTo(kerb.points[j][0], kerb.points[j][1]);
    }
    ctx.setLineDash([]);
    ctx.strokeStyle = isLight ? '#FFFFFF' : '#E4E4E7';
    ctx.lineWidth = 14;
    ctx.stroke();

    ctx.setLineDash([4.5, 4.5]);
    ctx.strokeStyle = accent;
    ctx.lineWidth = 14;
    ctx.stroke();
  }
  ctx.setLineDash([]);
  ctx.restore();

  // Flat matte 2D asphalt drawn cleanly ON TOP of the kerbs
  ctx.lineJoin = 'round';
  ctx.lineCap = 'round';
  tracePath();
  ctx.strokeStyle = isLight ? '#3A3A42' : '#1B1B20';
  ctx.lineWidth = 10;
  ctx.stroke();

  // Subtle racing centerline
  tracePath();
  ctx.strokeStyle = isLight ? 'rgba(255,255,255,0.22)' : 'rgba(255,255,255,0.09)';
  ctx.lineWidth = 1;
  ctx.stroke();

  // Flat checkered Start / Finish line
  const [sx, sy] = projected[0];
  const [sx2, sy2] = projected[1];
  const angle = Math.atan2(sy2 - sy, sx2 - sx) + Math.PI / 2;
  ctx.save();
  ctx.translate(sx, sy);
  ctx.rotate(angle);
  ctx.fillStyle = '#FFFFFF';
  ctx.fillRect(-5.5, -2, 11, 4);
  ctx.fillStyle = '#18181B';
  for (let c = -5.5; c < 5.5; c += 2.75) {
    ctx.fillRect(c, -2, 1.375, 2);
    ctx.fillRect(c + 1.375, 0, 1.375, 2);
  }
  ctx.restore();

  // Build / reuse realistic F1 speed profile for this circuit (straights fast, corners braking)
  const speedKey = `${store.liveBundle?.session?.session_key || 'x'}_${pts.length}`;
  if (cachedSpeedKey !== speedKey) {
    cachedSpeedMap = buildTrackSpeedTimeMap(pts);
    cachedSpeedKey = speedKey;
  }

  // Draw clean flat 2D circular driver markers
  const frame = telemetryFrame.value;
  const hitList = [];
  let selectedCarDraw = null;

  const drawOrder = [...frame.rows].sort((a, b) => {
    if (a.driver_number === store.selectedLiveDriver) return 1;
    if (b.driver_number === store.selectedLiveDriver) return -1;
    return b.position - a.position;
  });

  for (const row of drawOrder) {
    if (row.retired || row.trackU === null) continue;
    const drv = driversMap.value.get(row.driver_number);
    if (!drv) continue;

    // Warp normalized lap time fraction through physical F1 braking/acceleration curve
    const physicalArcU = timeToArcU(cachedSpeedMap, row.trackU);
    const pCurr = sampleClosedTrack(pts, physicalArcU);
    const [px, py] = project2D(pCurr[0], pCurr[1], tr);

    const isSelected = store.selectedLiveDriver === row.driver_number;
    const radius = isSelected ? 7 : 5.5;

    hitList.push({ driverNumber: row.driver_number, x: px, y: py });

    // Selection ring ONLY around user-chosen driver
    if (isSelected) {
      ctx.beginPath();
      ctx.arc(px, py, radius + 4, 0, Math.PI * 2);
      ctx.strokeStyle = accent;
      ctx.lineWidth = 2;
      ctx.stroke();
    }

    // Crisp flat 2D circular team marker
    ctx.beginPath();
    ctx.arc(px, py, radius, 0, Math.PI * 2);
    ctx.fillStyle = drv.team_colour;
    ctx.fill();
    ctx.lineWidth = 1.5;
    ctx.strokeStyle = isSelected ? '#FFFFFF' : bgCanvas;
    ctx.stroke();

    if (isSelected) {
      selectedCarDraw = { px, py, drv, pos: row.position };
    }
  }

  lastDriverScreenPositions = hitList;

  // Name callout ONLY for the user-selected driver
  if (selectedCarDraw) {
    const { px, py, drv, pos } = selectedCarDraw;
    const labelText = `P${pos} · ${drv.full_name || drv.name_acronym}`;
    ctx.font = '500 12px "IBM Plex Sans", sans-serif';
    const textW = ctx.measureText(labelText).width;
    const pillW = textW + 20;
    const pillH = 26;
    const bx = Math.max(10, Math.min(w - pillW - 10, px - pillW / 2));
    const placeBelow = py < 48;
    const by = placeBelow ? Math.min(h - pillH - 10, py + 14) : (py - 38);
    const connX = Math.max(bx + 8, Math.min(bx + pillW - 8, px));

    ctx.strokeStyle = drv.team_colour;
    ctx.lineWidth = 1.5;
    ctx.beginPath();
    if (placeBelow) {
      ctx.moveTo(px, py + 9);
      ctx.lineTo(connX, by);
    } else {
      ctx.moveTo(px, py - 9);
      ctx.lineTo(connX, by + pillH);
    }
    ctx.stroke();

    ctx.fillStyle = bgSurface;
    ctx.strokeStyle = drv.team_colour;
    ctx.lineWidth = 1.5;
    ctx.beginPath();
    ctx.roundRect(bx, by, pillW, pillH, 6);
    ctx.fill();
    ctx.stroke();

    ctx.fillStyle = inkPrimary;
    ctx.textBaseline = 'middle';
    ctx.fillText(labelText, bx + 10, by + pillH / 2);
  }
}

function handleCanvasClick(e) {
  const canvas = canvasRef.value;
  if (!canvas) return;
  const rect = canvas.getBoundingClientRect();
  const cx = e.clientX - rect.left;
  const cy = e.clientY - rect.top;

  let nearest = null;
  let bestDist = 24;
  for (const item of lastDriverScreenPositions) {
    const d = Math.hypot(item.x - cx, item.y - cy);
    if (d < bestDist) {
      bestDist = d;
      nearest = item.driverNumber;
    }
  }
  store.selectedLiveDriver = nearest === store.selectedLiveDriver ? null : nearest;
}

function stopLoop() {
  if (animId) {
    cancelAnimationFrame(animId);
    animId = null;
  }
}

function renderLoop() {
  drawFrame();
  if (store.livePlaying && (store.isLive || store.replayOpen)) {
    animId = requestAnimationFrame(renderLoop);
  } else {
    animId = null;
  }
}

function ensureLoop() {
  if (store.livePlaying && (store.isLive || store.replayOpen)) {
    if (!animId) animId = requestAnimationFrame(renderLoop);
  } else {
    stopLoop();
    drawFrame();
  }
}

function handleScrubStart() {
  handleReplayScrubStart();
}

function handleScrubEnd() {
  store.isScrubbing = false;
}

function handleScrubCommit() {
  handleReplayScrubRadio(store.liveLap + store.liveLapProgress);
}

function togglePopupAudio() {
  if (!store.popupRadio) return;
  unlockAudio();
  toggleRadioClip(
    store.popupRadio,
    Number(store.profile.sound_enabled) === 1,
    (id) => {
      store.playingRadioId = id;
    },
    () => {
      addToast(t('radioUnavailable'));
    }
  );
}

function closeRadioPopup() {
  dismissRadioPopup();
}

function togglePlay() {
  unlockAudio();
  store.livePlaying = !store.livePlaying;
  syncReplayPauseToRadio(store.livePlaying);
}

onMounted(() => {
  refreshThemeCache();
  if (boxRef.value) {
    resizeObserver = new ResizeObserver(() => drawFrame());
    resizeObserver.observe(boxRef.value);
  }
  ensureLoop();
});

onUnmounted(() => {
  if (resizeObserver) resizeObserver.disconnect();
  stopLoop();
});

watch(() => store.profile.theme, () => {
  refreshThemeCache();
  cachedKerbKey = '';
  drawFrame();
});

watch(() => [store.livePlaying, store.isLive, store.replayOpen], () => {
  ensureLoop();
});

watch(() => [store.liveBundle, store.selectedLiveDriver, store.profile.lang, store.liveLap, store.liveLapProgress], () => {
  if (!animId) drawFrame();
});
</script>

<template>
  <div class="track-stage">
    <div class="track-hud-top">
      <div class="hud-metrics">
        <span class="hud-status" :class="trackSituation.flagClass" :title="trackSituation.flagLabel">
          <!-- Custom vibrant pole-free flat 2D F1 flag cloths & SC/VSC marshalling boards -->
          <span v-if="trackSituation.flagClass === 'sc'" class="hud-board-icon mono">SC</span>
          <span v-else-if="trackSituation.flagClass === 'vsc'" class="hud-board-icon mono">VSC</span>
          <svg v-else-if="trackSituation.flagClass === 'chequered'" class="hud-flag-svg" width="24" height="16" viewBox="0 0 24 16" fill="none" aria-hidden="true">
            <defs>
              <clipPath id="f1-cheq-wave">
                <path d="M1.5 2.4 C6 0.6, 11 4.2, 16 2.4 C18.8 1.4, 21 1.7, 22.5 2.4 V13.6 C21 12.9, 18.8 12.6, 16 13.6 C11 15.4, 6 11.8, 1.5 13.6 Z" />
              </clipPath>
            </defs>
            <g clip-path="url(#f1-cheq-wave)">
              <rect x="0" y="0" width="24" height="16" fill="#FFFFFF" />
              <rect x="1.5" y="0" width="5.25" height="5.3" fill="#111114" />
              <rect x="12" y="0" width="5.25" height="5.3" fill="#111114" />
              <rect x="6.75" y="5.3" width="5.25" height="5.3" fill="#111114" />
              <rect x="17.25" y="5.3" width="5.25" height="5.3" fill="#111114" />
              <rect x="1.5" y="10.6" width="5.25" height="5.4" fill="#111114" />
              <rect x="12" y="10.6" width="5.25" height="5.4" fill="#111114" />
            </g>
            <path d="M1.5 2.4 C6 0.6, 11 4.2, 16 2.4 C18.8 1.4, 21 1.7, 22.5 2.4 V13.6 C21 12.9, 18.8 12.6, 16 13.6 C11 15.4, 6 11.8, 1.5 13.6 Z" stroke="var(--hairline-strong)" stroke-width="0.9" />
          </svg>
          <svg v-else-if="trackSituation.flagClass === 'double-yellow'" class="hud-flag-svg" width="26" height="16" viewBox="0 0 26 16" fill="none" aria-hidden="true">
            <path d="M5.5 1.4 C9.6 0, 14 3.1, 18.5 1.5 C21 0.6, 23 0.9, 24.5 1.5 V11.4 C23 10.8, 21 10.5, 18.5 11.4 C14 13, 9.6 9.9, 5.5 11.4 Z" fill="currentColor" opacity="0.48" />
            <path d="M1.5 4.2 C5.6 2.7, 10 5.9, 14.5 4.3 C17 3.4, 19 3.7, 20.5 4.3 V14.4 C19 13.8, 17 13.5, 14.5 14.4 C10 16, 5.6 12.8, 1.5 14.4 Z" fill="currentColor" />
            <path d="M12.2 4.6 V14.6" stroke="rgba(0,0,0,0.16)" stroke-width="1.3" />
          </svg>
          <svg v-else class="hud-flag-svg" width="24" height="16" viewBox="0 0 24 16" fill="none" aria-hidden="true">
            <path d="M1.5 2.5 C6 0.6, 11 4.4, 16 2.5 C18.8 1.4, 21 1.8, 22.5 2.5 V13.5 C21 12.8, 18.8 12.4, 16 13.5 C11 15.4, 6 11.6, 1.5 13.5 Z" fill="currentColor" />
            <path d="M13.5 3.1 V13.9" stroke="rgba(0,0,0,0.16)" stroke-width="1.5" />
          </svg>
        </span>
        <span class="hud-metric">
          <span>{{ t('lapLabel') }}</span>
          <strong class="mono">{{ store.liveLap }} / {{ totalLaps }}</strong>
        </span>
        <span class="hud-metric">
          <span>{{ t('sectorShort') }}</span>
          <strong class="mono">S{{ telemetryFrame.sector }}</strong>
        </span>
        <span class="hud-metric">
          <span>{{ currentWeather.rainfall > 0 ? t('weatherRain') : t('weatherDry') }}</span>
        </span>
        <span class="hud-metric">
          <span>{{ t('airTemp') }}</span>
          <strong class="mono">{{ currentWeather.air_temp }}°C</strong>
        </span>
        <span class="hud-metric">
          <span>{{ t('trackTemp') }}</span>
          <strong class="mono">{{ currentWeather.track_temp }}°C</strong>
        </span>
      </div>
      <div v-if="trackSituation.detail" class="hud-detail">
        {{ trackSituation.detail }}
      </div>
    </div>

    <div ref="boxRef" class="track-canvas-box">
      <canvas ref="canvasRef" class="track-canvas" style="cursor: pointer;" @click="handleCanvasClick"></canvas>

      <div v-if="!store.selectedLiveDriver" class="track-hint">
        {{ t('selectDriverHint') }}
      </div>

      <div v-if="store.popupRadio" class="radio-popup">
        <div class="radio-popup-head">
          <div style="display: flex; align-items: center; gap: 8px;">
            <span class="team-swatch" :style="{ backgroundColor: store.popupRadio.team_colour, height: '16px' }"></span>
            <span>
              {{ store.popupRadio.driver_acronym }} · {{ t('tabRadio') }}
              <span v-if="store.radioQueueTotal > 1" class="mono" style="color: var(--ink-muted); font-weight: 400; margin-left: 4px;">
                {{ store.radioQueuePos }}/{{ store.radioQueueTotal }}
              </span>
            </span>
          </div>
          <div style="display: flex; align-items: center; gap: 8px;">
            <button
              type="button"
              class="btn btn-sm"
              :class="{ 'btn-primary': store.playingRadioId === store.popupRadio.id }"
              @click="togglePopupAudio"
            >
              {{ store.playingRadioId === store.popupRadio.id ? t('pauseRadio') : t('playRadio') }}
            </button>
            <button type="button" class="icon-btn" style="width: 28px; height: 28px;" @click="closeRadioPopup">×</button>
          </div>
        </div>
        <p class="radio-popup-text">
          {{ store.profile.lang === 'en' ? store.popupRadio.transcript_en : store.popupRadio.transcript_ru }}
        </p>
      </div>
    </div>

    <div v-if="!store.isLive" class="playback-bar">
      <button type="button" class="btn btn-sm" @click="togglePlay">
        {{ store.livePlaying ? t('pauseReplay') : t('playReplay') }}
      </button>
      <input
        v-model.number="scrubValue"
        type="range"
        class="lap-scrubber"
        :min="1"
        :max="totalLaps + 0.875"
        :step="0.125"
        @pointerdown="handleScrubStart"
        @pointerup="handleScrubEnd"
        @pointercancel="handleScrubEnd"
        @change="handleScrubCommit"
      >
      <span class="mono nowrap" style="font-size: 12px; color: var(--ink-secondary); min-width: 80px; text-align: right;">
        {{ store.liveLap }} / {{ totalLaps }} · S{{ telemetryFrame.sector }}
      </span>
    </div>
  </div>
</template>
