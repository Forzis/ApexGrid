import { staticApi } from './staticBackend.js';

const TOKEN_STORAGE_KEY = 'apexgrid_token_v2';
const DEVICE_STORAGE_KEY = 'apexgrid_device_id_v1';

export function isStaticMode() {
  if (import.meta.env.VITE_STATIC_MODE === 'true') return true;
  if (typeof window !== 'undefined' && window.location.hostname.endsWith('.github.io')) return true;
  return false;
}

export function getStoredToken() {
  try {
    return localStorage.getItem(TOKEN_STORAGE_KEY) || '';
  } catch {
    return '';
  }
}

export function setStoredToken(token) {
  try {
    if (token) localStorage.setItem(TOKEN_STORAGE_KEY, token);
    else localStorage.removeItem(TOKEN_STORAGE_KEY);
  } catch {
    // ignore
  }
}

export function getOrCreateDeviceId() {
  try {
    let id = localStorage.getItem(DEVICE_STORAGE_KEY);
    if (!id || id.length < 8) {
      const rand = (typeof crypto !== 'undefined' && crypto.randomUUID)
        ? crypto.randomUUID()
        : 'dev-' + Date.now().toString(36) + '-' + Math.random().toString(36).slice(2, 12);
      id = rand;
      localStorage.setItem(DEVICE_STORAGE_KEY, id);
    }
    return id;
  } catch {
    return 'dev-fallback-' + Date.now().toString(36);
  }
}

async function request(path, options = {}) {
  const token = getStoredToken();
  const headers = {
    'Content-Type': 'application/json',
    ...(token ? { Authorization: `Bearer ${token}` } : {}),
    ...(options.headers || {}),
  };

  const res = await fetch(path, { ...options, headers });
  const data = await res.json().catch(() => ({}));
  if (!res.ok) {
    const err = new Error(data.error || `HTTP ${res.status}`);
    err.status = res.status;
    err.payload = data;
    throw err;
  }
  return data;
}

const serverApi = {
  getHealth: () => request('/api/health'),
  authMe: () => request('/api/auth/me'),
  authGuest: (deviceId, username = '', extra = {}) =>
    request('/api/auth/guest', { method: 'POST', body: JSON.stringify({ device_id: deviceId, username, ...extra }) }),
  authRegister: (payload) =>
    request('/api/auth/register', { method: 'POST', body: JSON.stringify(payload) }),
  authLogin: (payload) =>
    request('/api/auth/login', { method: 'POST', body: JSON.stringify(payload) }),
  authLogout: () =>
    request('/api/auth/logout', { method: 'POST' }),

  getProfile: () => request('/api/profile'),
  updateProfile: (patch) => request('/api/profile', { method: 'PATCH', body: JSON.stringify(patch) }),

  getOverview: () => request('/api/f1/overview'),
  getRaceResults: (round, season = '') =>
    request(`/api/f1/results/${round}${season ? `?season=${encodeURIComponent(season)}` : ''}`),
  getSessions: () => request('/api/f1/sessions'),
  getLiveSession: (sessionKey = '') =>
    request(`/api/f1/live${sessionKey ? `?session_key=${encodeURIComponent(sessionKey)}` : ''}`),

  getQuizSession: () => request('/api/quiz/session'),
  submitQuizAnswer: (payload) => request('/api/quiz/answer', { method: 'POST', body: JSON.stringify(payload) }),

  getPredictions: () => request('/api/predictions'),
  placePrediction: (payload) => request('/api/predictions', { method: 'POST', body: JSON.stringify(payload) }),

  getDotd: (sessionKey) => request(`/api/dotd?session_key=${encodeURIComponent(sessionKey || 0)}`),
  voteDotd: (payload) => request('/api/dotd', { method: 'POST', body: JSON.stringify(payload) }),
};

export const api = new Proxy(serverApi, {
  get(target, prop) {
    return isStaticMode() ? staticApi[prop] : target[prop];
  },
});
