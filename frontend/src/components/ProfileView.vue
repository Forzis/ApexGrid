<script setup>
import { ref, computed, onMounted, onUnmounted } from 'vue';
import { api } from '../api.js';
import { store, t, updateProfileSetting, completeAuthSession, logoutUser, addToast, formatApiError } from '../store.js';
import {
  resolveTeamLogoUrl,
  resolveDriverPhotoCandidates,
  upgradeOpenF1Headshot,
  normalizeNameAscii,
  teamMonogram,
} from '../teamEmblems.js';

// Adaptive modal flow: 'closed' | 'team' (list + showcase card) | 'driver' (2 driver showcase cards)
const pickerStep = ref('closed');
const previewTeamId = ref('');
const pickedTeamId = ref('');
const mobileTeamDetailOpen = ref(false);
const driverPhotoAttempt = ref({});
const loadedDriverPhotos = ref({});
const brokenTeamLogos = ref({});
const loadedTeamLogos = ref({});

const bindModalOpen = ref(false);
const bindEmail = ref('');
const bindPassword = ref('');
const bindName = ref('');
const bindError = ref('');
const avatarBroken = ref(false);

function openBindModal() {
  bindEmail.value = '';
  bindPassword.value = '';
  bindError.value = '';
  bindName.value = store.profile.username || '';
  bindModalOpen.value = true;
}

function handleProfileEsc(e) {
  if (e.key !== 'Escape') return;
  if (bindModalOpen.value) bindModalOpen.value = false;
  else if (pickerStep.value !== 'closed') pickerStep.value = 'closed';
}

onMounted(() => document.addEventListener('keydown', handleProfileEsc));
onUnmounted(() => document.removeEventListener('keydown', handleProfileEsc));

const teams = computed(() => store.overview?.constructorStandings || []);
const allDrivers = computed(() => store.overview?.driverStandings || []);

const previewTeam = computed(() => teams.value.find((x) => x.constructorId === previewTeamId.value) || teams.value[0] || null);
const previewTeamDrivers = computed(() =>
  previewTeam.value ? allDrivers.value.filter((d) => d.constructorId === previewTeam.value.constructorId) : []
);

const pickedTeam = computed(() => teams.value.find((x) => x.constructorId === pickedTeamId.value) || null);
const teamDrivers = computed(() =>
  allDrivers.value.filter((d) => d.constructorId === pickedTeamId.value)
);

const favoriteDriverStats = computed(() => {
  if (!store.profile.favorite_driver_id) return null;
  return allDrivers.value.find((d) => d.driverId === store.profile.favorite_driver_id) || null;
});

function matchOpenF1Driver(drv) {
  if (!drv) return null;
  const list = store.liveBundle?.drivers || [];
  const fam = normalizeNameAscii(drv.familyName || '');
  const num = String(drv.number || '').trim();
  return (
    list.find((d) => fam && normalizeNameAscii(d.full_name || '').includes(fam)) ||
    (num ? list.find((d) => String(d.driver_number) === num) : null) ||
    null
  );
}

function teamLogoSrc(team) {
  if (!team) return null;
  const key = `${team.constructorId}_${store.profile.theme}`;
  if (brokenTeamLogos.value[key]) return null;
  return resolveTeamLogoUrl(team.constructorId, team.name, store.profile.theme);
}

function teamLogoKey(team) {
  return team ? `${team.constructorId}_${store.profile.theme}` : '';
}

function markTeamLogoLoaded(team) {
  const key = teamLogoKey(team);
  if (key) loadedTeamLogos.value = { ...loadedTeamLogos.value, [key]: true };
}

function markTeamLogoBroken(team) {
  const key = teamLogoKey(team);
  if (key) brokenTeamLogos.value = { ...brokenTeamLogos.value, [key]: true };
}

function driverHeadshot(drv) {
  if (!drv) return null;
  const candidates = resolveDriverPhotoCandidates(drv, matchOpenF1Driver(drv));
  const idx = driverPhotoAttempt.value[drv.driverId] || 0;
  return candidates[idx] || null;
}

function markDriverPhotoBroken(driverId) {
  const nextIdx = (driverPhotoAttempt.value[driverId] || 0) + 1;
  driverPhotoAttempt.value = { ...driverPhotoAttempt.value, [driverId]: nextIdx };
  loadedDriverPhotos.value = { ...loadedDriverPhotos.value, [driverId]: false };
}

function markDriverPhotoLoaded(driverId) {
  loadedDriverPhotos.value = { ...loadedDriverPhotos.value, [driverId]: true };
}

const profileAvatarSrc = computed(() => {
  if (favoriteDriverStats.value) {
    const hd = driverHeadshot(favoriteDriverStats.value);
    if (hd) return hd;
  }
  return upgradeOpenF1Headshot(store.profile.favorite_driver_photo || '') || null;
});

function driverDisplayNumber(drv) {
  if (!drv) return '';
  if (drv.number) return String(drv.number);
  const match = matchOpenF1Driver(drv);
  return match?.driver_number ? String(match.driver_number) : '';
}

function openTeamWindow() {
  const initialTeam = store.profile.favorite_team_id || teams.value[0]?.constructorId || '';
  previewTeamId.value = initialTeam;
  pickedTeamId.value = initialTeam;
  mobileTeamDetailOpen.value = false;
  pickerStep.value = 'team';
}

function selectTeamForPreview(constructorId) {
  previewTeamId.value = constructorId;
  mobileTeamDetailOpen.value = true;
}

function confirmPreviewTeam() {
  if (!previewTeam.value) return;
  pickedTeamId.value = previewTeam.value.constructorId;
  pickerStep.value = 'driver';
}

function backFromTeamDetail() {
  mobileTeamDetailOpen.value = false;
}

function backToTeamPicker() {
  if (pickedTeamId.value) {
    previewTeamId.value = pickedTeamId.value;
  }
  mobileTeamDetailOpen.value = true;
  pickerStep.value = 'team';
}

async function selectDriverAndSave(drv) {
  const team = pickedTeam.value;
  if (!team || !drv) return;
  const openF1Match = matchOpenF1Driver(drv);
  const bestPhoto = driverHeadshot(drv) || upgradeOpenF1Headshot(openF1Match?.headshot_url || '') || null;

  try {
    await updateProfileSetting({
      favorite_team_id: team.constructorId || null,
      favorite_team_name: team.name || null,
      favorite_team_color: team.teamColor || drv.teamColor || '#E10600',
      favorite_driver_id: drv.driverId || null,
      favorite_driver_name: drv.fullName || null,
      favorite_driver_number: drv.number || (openF1Match ? String(openF1Match.driver_number) : ''),
      favorite_driver_photo: bestPhoto,
    });
    pickerStep.value = 'closed';
    mobileTeamDetailOpen.value = false;
    avatarBroken.value = false;
    addToast(store.profile.lang === 'en' ? 'Saved' : 'Выбор сохранён');
  } catch (err) {
    addToast(formatApiError(err.message));
  }
}

async function submitBindEmail() {
  bindError.value = '';
  try {
    const res = await api.authRegister({
      email: bindEmail.value.trim(),
      password: bindPassword.value,
      username: bindName.value.trim() || store.profile.username,
    });
    await completeAuthSession(res);
    bindModalOpen.value = false;
    addToast(store.profile.lang === 'en' ? 'Email linked' : 'Почта привязана');
  } catch (err) {
    bindError.value = err.message === 'email_already_registered'
      ? t('authErrExists')
      : err.message === 'password_too_short'
        ? t('authErrShortPass')
        : t('authErrInvalidEmail');
  }
}

async function setTheme(theme) {
  await updateProfileSetting({ theme });
}

async function setLang(lang) {
  await updateProfileSetting({ lang });
}

async function setSound(enabled) {
  await updateProfileSetting({ sound_enabled: enabled ? 1 : 0 });
}
</script>

<template>
  <div class="page-stack">
    <div class="profile-grid">
      <section class="surface-card profile-balance-card">
        <div class="section-head" style="margin-bottom: 4px;">
          <span class="profile-eyebrow">{{ t('profileBalanceTitle') }}</span>
          <button type="button" class="btn btn-sm" @click="logoutUser">{{ t('logoutBtn') }}</button>
        </div>
        <div class="balance-hero">
          {{ store.profile.balance }} <span style="color: var(--ink-muted);">CR</span>
        </div>

        <div class="account-meta-box">
          <div style="min-width: 0;">
            <div style="font-weight: 500; font-size: 14px; line-height: 1.3;">{{ store.profile.username }}</div>
            <div style="font-size: 12px; color: var(--ink-muted); margin-top: 2px;">
              {{ store.profile.auth_type === 'email' ? (store.profile.email || t('accountEmail')) : t('accountGuest') }}
            </div>
          </div>
          <button
            v-if="store.profile.auth_type === 'guest'"
            type="button"
            class="btn btn-sm btn-primary"
            @click="openBindModal"
          >
            {{ t('bindEmailBtn') }}
          </button>
        </div>

        <div class="history-section-head">{{ t('historyTitle') }}</div>
        <div class="feed-list history-scroll">
          <div v-for="tx in store.transactions" :key="tx.id" class="feed-item history-row">
            <span style="font-size: 13px; color: var(--ink-secondary);">
              {{ store.profile.lang === 'en' ? tx.reason_en : tx.reason_ru }}
            </span>
            <span
              class="mono"
              style="font-size: 13px; font-weight: 500; white-space: nowrap;"
              :style="{ color: tx.amount >= 0 ? 'var(--status-green)' : 'var(--ink-secondary)' }"
            >
              {{ tx.amount >= 0 ? `+${tx.amount}` : tx.amount }} CR
            </span>
          </div>
        </div>
      </section>

      <div class="page-stack">
        <section class="surface-card">
          <div class="section-head profile-fav-head" style="margin-bottom: 12px;">
            <h2 class="section-title" style="font-size: 16px;">{{ t('profileFavTitle') }}</h2>
            <button
              v-if="store.profile.favorite_team_id"
              type="button"
              class="btn btn-sm"
              @click="openTeamWindow"
            >
              {{ t('changeFavBtn') }}
            </button>
          </div>

          <div v-if="store.profile.favorite_team_id" class="fav-plaque">
            <span
              class="card-accent-bar"
              :style="{ background: store.profile.favorite_team_color || 'var(--accent)' }"
              aria-hidden="true"
            ></span>
            <div style="display: flex; align-items: center; gap: 16px; min-width: 0; flex: 1;">
              <img
                v-if="profileAvatarSrc && !avatarBroken"
                :src="profileAvatarSrc"
                :alt="store.profile.favorite_driver_name || ''"
                class="fav-avatar"
                @error="avatarBroken = true"
              >
              <div style="min-width: 0;">
                <div style="font-size: 16px; font-weight: 500; line-height: 1.25;">
                  {{ store.profile.favorite_driver_name || '—' }}
                  <span v-if="store.profile.favorite_driver_number" class="mono" style="font-size: 13px; color: var(--ink-muted); margin-left: 4px;">
                    #{{ store.profile.favorite_driver_number }}
                  </span>
                </div>
                <div style="font-size: 13px; color: var(--ink-secondary); margin-top: 2px;">
                  {{ store.profile.favorite_team_name }}
                </div>
                <div v-if="favoriteDriverStats" class="mono" style="font-size: 12px; color: var(--ink-muted); margin-top: 4px;">
                  P{{ favoriteDriverStats.position }} · {{ favoriteDriverStats.points }} {{ t('ptsShort') }}
                </div>
              </div>
            </div>
          </div>

          <div v-else class="fav-empty-box">
            <p class="section-sub" style="margin: 0;">{{ t('profileFavEmpty') }}</p>
            <button type="button" class="btn btn-sm" @click="openTeamWindow">
              {{ t('chooseFavBtn') }}
            </button>
          </div>
        </section>

        <section class="surface-card">
          <h3 class="section-title" style="font-size: 16px; margin-bottom: 8px;">{{ t('profileSettingsTitle') }}</h3>

          <div class="setting-row">
            <span>{{ t('settingTheme') }}</span>
            <div class="segmented">
              <button type="button" class="seg-btn" :class="{ active: store.profile.theme === 'dark' }" @click="setTheme('dark')">
                {{ t('themeDark') }}
              </button>
              <button type="button" class="seg-btn" :class="{ active: store.profile.theme === 'light' }" @click="setTheme('light')">
                {{ t('themeLight') }}
              </button>
            </div>
          </div>

          <div class="setting-row">
            <span>{{ t('settingLang') }}</span>
            <div class="segmented">
              <button type="button" class="seg-btn" :class="{ active: store.profile.lang === 'ru' }" @click="setLang('ru')">
                Русский
              </button>
              <button type="button" class="seg-btn" :class="{ active: store.profile.lang === 'en' }" @click="setLang('en')">
                English
              </button>
            </div>
          </div>

          <div class="setting-row">
            <span>{{ t('settingSound') }}</span>
            <div class="segmented">
              <button type="button" class="seg-btn" :class="{ active: Number(store.profile.sound_enabled) === 1 }" @click="setSound(true)">
                {{ t('soundOn') }}
              </button>
              <button type="button" class="seg-btn" :class="{ active: Number(store.profile.sound_enabled) === 0 }" @click="setSound(false)">
                {{ t('soundOff') }}
              </button>
            </div>
          </div>
        </section>
      </div>
    </div>

    <!-- STEP 1: Adaptive Vertical Team List + Team Showcase Card -->
    <div v-if="pickerStep === 'team'" class="modal-backdrop" @click.self="pickerStep = 'closed'">
      <div
        class="modal-panel modal-picker modal-structured"
        :class="{ 'mobile-detail-open': mobileTeamDetailOpen }"
        role="dialog"
        aria-modal="true"
      >
        <div class="modal-header">
          <div class="modal-header-left">
            <button
              v-if="mobileTeamDetailOpen"
              type="button"
              class="back-chevron-btn mobile-only-back"
              :aria-label="t('backBtn')"
              @click="backFromTeamDetail"
            >
              <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="15 18 9 12 15 6"/></svg>
            </button>
            <h3 class="section-title" style="font-size: 18px;">
              <span class="team-modal-title-default">{{ t('pickTeamTitle') }}</span>
              <span v-if="mobileTeamDetailOpen && previewTeam" class="team-modal-title-mobile">{{ previewTeam.name }}</span>
            </h3>
          </div>
          <button type="button" class="btn btn-sm" @click="pickerStep = 'closed'">{{ t('quizClose') }}</button>
        </div>

        <div class="modal-body team-picker-body">
          <div class="team-picker-split">
            <!-- Left: Vertical list of teams -->
            <div class="team-list-col">
              <button
                v-for="team in teams"
                :key="team.constructorId"
                type="button"
                class="team-list-row"
                :class="{ active: previewTeam?.constructorId === team.constructorId }"
                @click="selectTeamForPreview(team.constructorId)"
              >
                <span class="team-swatch" :style="{ backgroundColor: team.teamColor, height: '24px' }"></span>
                <div style="min-width: 0; flex: 1;">
                  <div class="picker-card-title">{{ team.name }}</div>
                  <div class="picker-card-sub mono">P{{ team.position }} · {{ team.points }} {{ t('ptsShort') }}</div>
                </div>
                <svg class="team-list-chevron" width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round"><polyline points="9 18 15 12 9 6"/></svg>
              </button>
            </div>

            <!-- Right (or full-width on narrow screens): Team Showcase Card -->
            <div v-if="previewTeam" class="team-detail-col">
              <div class="showcase-card">
                <div class="showcase-accent-top" :style="{ backgroundColor: previewTeam.teamColor }"></div>

                <div class="showcase-visual">
                  <div
                    v-if="!teamLogoSrc(previewTeam) || !loadedTeamLogos[teamLogoKey(previewTeam)]"
                    class="showcase-team-fallback"
                    :style="{ color: previewTeam.teamColor }"
                  >
                    {{ teamMonogram(previewTeam.name) }}
                  </div>
                  <img
                    v-if="teamLogoSrc(previewTeam)"
                    :key="teamLogoKey(previewTeam)"
                    :src="teamLogoSrc(previewTeam)"
                    :alt="previewTeam.name"
                    class="showcase-team-logo"
                    :class="{ loaded: Boolean(loadedTeamLogos[teamLogoKey(previewTeam)]) }"
                    @load="markTeamLogoLoaded(previewTeam)"
                    @error="markTeamLogoBroken(previewTeam)"
                  >
                </div>

                <div class="showcase-body">
                  <div>
                    <div class="showcase-title">{{ previewTeam.name }}</div>
                    <div class="showcase-meta mono">
                      P{{ previewTeam.position }} · {{ previewTeam.points }} {{ t('ptsShort') }} · {{ t('colWins') }}: {{ previewTeam.wins }}
                    </div>
                  </div>

                  <div v-if="previewTeamDrivers.length" class="showcase-roster">
                    <div v-for="drv in previewTeamDrivers" :key="drv.driverId" class="showcase-roster-line">
                      <span class="showcase-roster-name">{{ drv.fullName }}</span>
                      <span v-if="driverDisplayNumber(drv)" class="mono showcase-roster-num">#{{ driverDisplayNumber(drv) }}</span>
                    </div>
                  </div>

                  <button type="button" class="btn btn-primary showcase-cta" @click="confirmPreviewTeam">
                    {{ t('chooseFavBtn') }}
                  </button>
                </div>
              </div>
            </div>
          </div>
        </div>
      </div>
    </div>

    <!-- STEP 2: Two Driver Showcase Cards (Horizontal on Desktop, Vertical on Narrow Screens) -->
    <div v-if="pickerStep === 'driver'" class="modal-backdrop" @click.self="pickerStep = 'closed'">
      <div class="modal-panel modal-picker modal-structured" role="dialog" aria-modal="true">
        <div class="modal-header">
          <div class="modal-header-left">
            <button
              type="button"
              class="back-chevron-btn"
              :aria-label="t('backBtn')"
              @click="backToTeamPicker"
            >
              <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="15 18 9 12 15 6"/></svg>
            </button>
            <div>
              <h3 class="section-title" style="font-size: 18px;">{{ t('pickDriverTitle') }}</h3>
              <div v-if="pickedTeam" style="font-size: 12.5px; color: var(--ink-secondary);">{{ pickedTeam.name }}</div>
            </div>
          </div>
          <button type="button" class="btn btn-sm" @click="pickerStep = 'closed'">{{ t('quizClose') }}</button>
        </div>

        <div class="modal-body">
          <div class="driver-showcase-grid">
            <div v-for="d in teamDrivers" :key="d.driverId" class="showcase-card">
              <div class="showcase-accent-top" :style="{ backgroundColor: d.teamColor }"></div>

              <div class="showcase-visual showcase-driver-visual">
                <div
                  v-if="!driverHeadshot(d) || !loadedDriverPhotos[d.driverId]"
                  class="showcase-driver-fallback mono"
                  :style="{ color: d.teamColor }"
                >
                  {{ driverDisplayNumber(d) ? `#${driverDisplayNumber(d)}` : d.code }}
                </div>
                <img
                  v-if="driverHeadshot(d)"
                  :src="driverHeadshot(d)"
                  :alt="d.fullName"
                  class="showcase-driver-photo"
                  :class="{ loaded: Boolean(loadedDriverPhotos[d.driverId]) }"
                  @load="markDriverPhotoLoaded(d.driverId)"
                  @error="markDriverPhotoBroken(d.driverId)"
                >
              </div>

              <div class="showcase-body">
                <div>
                  <div class="showcase-title">
                    {{ d.fullName }}
                    <span v-if="driverDisplayNumber(d)" class="mono showcase-driver-num">#{{ driverDisplayNumber(d) }}</span>
                  </div>
                  <div class="showcase-meta mono">
                    P{{ d.position }} · {{ d.points }} {{ t('ptsShort') }}
                  </div>
                </div>

                <button
                  type="button"
                  class="btn btn-primary showcase-cta"
                  @click="selectDriverAndSave(d)"
                >
                  {{ t('chooseFavBtn') }}
                </button>
              </div>
            </div>
          </div>
        </div>
      </div>
    </div>

    <!-- Modal: Link Email to Guest Account -->
    <div v-if="bindModalOpen" class="modal-backdrop" @click.self="bindModalOpen = false">
      <div class="modal-panel modal-structured" role="dialog" aria-modal="true">
        <div class="modal-header">
          <h3 class="section-title">{{ t('bindEmailBtn') }}</h3>
          <button type="button" class="btn btn-sm" @click="bindModalOpen = false">{{ t('quizClose') }}</button>
        </div>
        <div class="modal-body">
          <form class="auth-form" @submit.prevent="submitBindEmail">
            <div class="field-group">
              <label class="field-label">{{ t('authNameLabel') }}</label>
              <input v-model="bindName" type="text" class="text-input" maxlength="32">
            </div>
            <div class="field-group">
              <label class="field-label">{{ t('authEmailLabel') }}</label>
              <input v-model="bindEmail" type="email" class="text-input" required>
            </div>
            <div class="field-group">
              <label class="field-label">{{ t('authPasswordLabel') }}</label>
              <input v-model="bindPassword" type="password" class="text-input" required minlength="6">
            </div>
            <div v-if="bindError" class="auth-error">{{ bindError }}</div>
            <button type="submit" class="btn btn-primary" style="width: 100%;">{{ t('saveBtn') }}</button>
          </form>
        </div>
      </div>
    </div>
  </div>
</template>
