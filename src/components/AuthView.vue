<script setup>
import { ref } from 'vue';
import { api } from '../api.js';
import { store, t, completeAuthSession, loginAsGuest, updateProfileSetting } from '../store.js';
import { unlockAudio } from '../sound.js';

const authMode = ref('register'); // 'register' | 'login'
const email = ref('');
const password = ref('');
const username = ref('');
const busy = ref(false);
const errorText = ref('');

function mapAuthError(code) {
  if (code === 'invalid_email') return t('authErrInvalidEmail');
  if (code === 'password_too_short') return t('authErrShortPass');
  if (code === 'email_already_registered') return t('authErrExists');
  if (code === 'invalid_credentials') return t('authErrCreds');
  return code;
}

async function submitEmailAuth() {
  if (busy.value) return;
  unlockAudio();
  errorText.value = '';
  busy.value = true;
  try {
    if (authMode.value === 'register') {
      const res = await api.authRegister({
        email: email.value.trim(),
        password: password.value,
        username: username.value.trim(),
        lang: store.profile.lang,
        theme: store.profile.theme,
      });
      await completeAuthSession(res);
    } else {
      const res = await api.authLogin({
        email: email.value.trim(),
        password: password.value,
      });
      await completeAuthSession(res);
    }
  } catch (err) {
    errorText.value = mapAuthError(err.message);
  } finally {
    busy.value = false;
  }
}

async function continueGuest() {
  if (busy.value) return;
  unlockAudio();
  errorText.value = '';
  busy.value = true;
  try {
    await loginAsGuest(username.value.trim());
  } catch (err) {
    errorText.value = err.message;
  } finally {
    busy.value = false;
  }
}
</script>

<template>
  <div class="auth-screen">
    <div class="auth-topbar">
      <div class="brand-wrap">
        <span class="brand-bar" aria-hidden="true"></span>
        <span class="brand-title">{{ t('appTitle') }}</span>
      </div>
      <div style="display: flex; align-items: center; gap: 8px;">
        <div class="segmented">
          <button
            type="button"
            class="seg-btn"
            :class="{ active: store.profile.lang === 'ru' }"
            @click="updateProfileSetting({ lang: 'ru' })"
          >RU</button>
          <button
            type="button"
            class="seg-btn"
            :class="{ active: store.profile.lang === 'en' }"
            @click="updateProfileSetting({ lang: 'en' })"
          >EN</button>
        </div>
        <button
          type="button"
          class="icon-btn"
          :title="t('settingTheme')"
          @click="updateProfileSetting({ theme: store.profile.theme === 'dark' ? 'light' : 'dark' })"
        >
          <svg v-if="store.profile.theme === 'dark'" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="4"/><path d="M12 2v2M12 20v2M4.93 4.93l1.41 1.41M17.66 17.66l1.41 1.41M2 12h2M20 12h2M6.34 17.66l-1.41 1.41M19.07 4.93l-1.41 1.41"/></svg>
          <svg v-else width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"><path d="M12 3a6 6 0 0 0 9 9 9 9 0 1 1-9-9Z"/></svg>
        </button>
      </div>
    </div>

    <div class="auth-card surface-card">
      <div class="auth-hero">
        <h1 class="auth-title">{{ t('appTitle') }}</h1>
        <p class="auth-sub">{{ t('authSubtitle') }}</p>
      </div>

      <div class="segmented" style="width: 100%; display: grid; grid-template-columns: 1fr 1fr; margin-bottom: 16px;">
        <button type="button" class="seg-btn" :class="{ active: authMode === 'register' }" @click="authMode = 'register'; errorText = ''">
          {{ t('authRegisterTab') }}
        </button>
        <button type="button" class="seg-btn" :class="{ active: authMode === 'login' }" @click="authMode = 'login'; errorText = ''">
          {{ t('authLoginTab') }}
        </button>
      </div>

      <form class="auth-form" @submit.prevent="submitEmailAuth">
        <div v-if="authMode === 'register'" class="field-group">
          <label class="field-label" for="auth-name">{{ t('authNameLabel') }}</label>
          <input id="auth-name" v-model="username" type="text" class="text-input" autocomplete="nickname" maxlength="32">
        </div>

        <div class="field-group">
          <label class="field-label" for="auth-email">{{ t('authEmailLabel') }}</label>
          <input id="auth-email" v-model="email" type="email" class="text-input" required autocomplete="email">
        </div>

        <div class="field-group">
          <label class="field-label" for="auth-pass">{{ t('authPasswordLabel') }}</label>
          <input id="auth-pass" v-model="password" type="password" class="text-input" required minlength="6" autocomplete="current-password">
        </div>

        <div v-if="errorText" class="auth-error">{{ errorText }}</div>

        <button type="submit" class="btn btn-primary" style="width: 100%; height: 40px;" :disabled="busy">
          {{ authMode === 'register' ? t('authRegisterBtn') : t('authLoginBtn') }}
        </button>
      </form>

      <div class="auth-divider">
        <span>{{ t('authOr') }}</span>
      </div>

      <button type="button" class="btn" style="width: 100%; height: 40px;" :disabled="busy" @click="continueGuest">
        {{ t('authGuestBtn') }}
      </button>
      <p class="auth-guest-note">{{ t('authGuestNote') }}</p>
    </div>
  </div>
</template>
