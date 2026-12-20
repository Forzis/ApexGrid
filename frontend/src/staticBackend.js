// Autonomous browser-only backend for GitHub Pages static deployment.
// Stores auth/profile/quiz/predictions/DOTD in localStorage and serves real F1 data
// from pre-exported ./static-data/*.json snapshots + live public CORS APIs (Jolpica / OpenF1).

const DB_KEY = 'apexgrid_static_db_v1';

const TEAM_COLORS = {
  red_bull: '#3671C6',
  ferrari: '#E8002D',
  mercedes: '#27F4D2',
  mclaren: '#FF8000',
  aston_martin: '#229971',
  alpine: '#FF87BC',
  williams: '#64C4FF',
  rb: '#6692FF',
  racing_bulls: '#6692FF',
  haas: '#B6BABD',
  sauber: '#52E252',
  kick_sauber: '#52E252',
  audi: '#D6001C',
  cadillac: '#C8A22B',
};

function resolveTeamColor(constructorId = '', name = '') {
  const k = String(constructorId).toLowerCase().trim();
  if (TEAM_COLORS[k]) return TEAM_COLORS[k];
  const n = String(name).toLowerCase();
  if (n.includes('ferrari')) return '#E8002D';
  if (n.includes('mercedes')) return '#27F4D2';
  if (n.includes('mclaren')) return '#FF8000';
  if (n.includes('red bull')) return '#3671C6';
  if (n.includes('aston')) return '#229971';
  if (n.includes('alpine')) return '#FF87BC';
  if (n.includes('williams')) return '#64C4FF';
  if (n.includes('audi')) return '#D6001C';
  if (n.includes('cadillac')) return '#C8A22B';
  if (n.includes('haas')) return '#B6BABD';
  if (n.includes('rb') || n.includes('racing bulls')) return '#6692FF';
  return '#E10600';
}

function loadDb() {
  try {
    const raw = localStorage.getItem(DB_KEY);
    if (raw) {
      const parsed = JSON.parse(raw);
      if (parsed && typeof parsed === 'object') {
        parsed.users = parsed.users || [];
        parsed.tokens = parsed.tokens || {};
        parsed.transactions = parsed.transactions || [];
        parsed.quizSessions = parsed.quizSessions || {};
        parsed.predictions = parsed.predictions || [];
        parsed.dotdVotes = parsed.dotdVotes || {};
        parsed.nextId = parsed.nextId || 100;
        return parsed;
      }
    }
  } catch {
    // ignore corrupted storage
  }
  return {
    users: [],
    tokens: {},
    transactions: [],
    quizSessions: {},
    predictions: [],
    dotdVotes: {},
    nextId: 100,
  };
}

function saveDb(db) {
  try {
    localStorage.setItem(DB_KEY, JSON.stringify(db));
  } catch {
    // ignore quota errors
  }
}

function makeError(code, status = 400) {
  const err = new Error(code);
  err.status = status;
  return err;
}

function sanitizeUser(u) {
  const copy = { ...u };
  delete copy.password;
  return copy;
}

function getCurrentToken() {
  try {
    return localStorage.getItem('apexgrid_token_v2') || '';
  } catch {
    return '';
  }
}

function requireUser(db) {
  const token = getCurrentToken();
  const uid = db.tokens[token];
  const user = db.users.find((u) => u.id === uid);
  if (!user) throw makeError('unauthorized', 401);
  return user;
}

function getUserTransactions(db, userId) {
  return db.transactions
    .filter((tx) => tx.user_id === userId)
    .sort((a, b) => String(b.created_at).localeCompare(String(a.created_at)) || b.id - a.id)
    .slice(0, 20);
}

function recordTx(db, user, amount, reasonRu, reasonEn, kind = 'info', groupKey = null) {
  const now = new Date().toISOString();
  user.balance = Math.max(0, Number(user.balance || 0) + amount);
  user.updated_at = now;

  if (groupKey) {
    const existing = db.transactions.find((t) => t.user_id === user.id && t.group_key === groupKey);
    if (existing) {
      existing.amount += amount;
      existing.reason_ru = reasonRu;
      existing.reason_en = reasonEn;
      existing.created_at = now;
      return user.balance;
    }
  }

  db.transactions.push({
    id: ++db.nextId,
    user_id: user.id,
    group_key: groupKey,
    amount,
    reason_ru: reasonRu,
    reason_en: reasonEn,
    kind,
    created_at: now,
  });
  return user.balance;
}

function createToken(db, userId) {
  const token = 'st_' + Math.random().toString(36).slice(2) + Date.now().toString(36) + Math.random().toString(36).slice(2);
  db.tokens[token] = userId;
  return token;
}

function createUserRecord(db, overrides = {}) {
  const now = new Date().toISOString();
  const user = {
    id: ++db.nextId,
    auth_type: 'guest',
    device_id: null,
    email: null,
    password: null,
    username: overrides.lang === 'en' ? 'Guest' : 'Гость',
    balance: 1000,
    theme: overrides.theme === 'light' ? 'light' : 'dark',
    lang: overrides.lang === 'en' ? 'en' : 'ru',
    sound_enabled: 1,
    favorite_driver_id: null,
    favorite_driver_name: null,
    favorite_driver_number: null,
    favorite_driver_photo: null,
    favorite_team_id: null,
    favorite_team_name: null,
    favorite_team_color: null,
    created_at: now,
    updated_at: now,
    ...overrides,
  };
  db.users.push(user);
  db.transactions.push({
    id: ++db.nextId,
    user_id: user.id,
    group_key: 'welcome',
    amount: 1000,
    reason_ru: 'Стартовый баланс',
    reason_en: 'Starting balance',
    kind: 'welcome',
    created_at: now,
  });
  return user;
}

const staticJsonCache = new Map();

async function fetchStaticJson(relPath) {
  if (staticJsonCache.has(relPath)) return staticJsonCache.get(relPath);
  const res = await fetch(`./static-data/${relPath}`);
  if (!res.ok) throw new Error(`Failed to load static-data/${relPath}`);
  const data = await res.json();
  staticJsonCache.set(relPath, data);
  return data;
}

async function fetchExternalJson(url, timeoutMs = 4500) {
  const ctrl = new AbortController();
  const timer = setTimeout(() => ctrl.abort(), timeoutMs);
  try {
    const res = await fetch(url, { signal: ctrl.signal });
    if (!res.ok) return null;
    return await res.json();
  } catch {
    return null;
  } finally {
    clearTimeout(timer);
  }
}

function getQuizStepReward(stepIdx) {
  if (stepIdx < 3) return 20;
  if (stepIdx < 6) return 35;
  return 60;
}

function seededIndices(total, pick, seedStr) {
  let h = 2166136261;
  for (let i = 0; i < seedStr.length; i++) {
    h ^= seedStr.charCodeAt(i);
    h = Math.imul(h, 16777619);
  }
  const arr = Array.from({ length: total }, (_, i) => i);
  for (let i = arr.length - 1; i > 0; i--) {
    h = Math.imul(h ^ (h >>> 15), 2246822519);
    const j = Math.abs(h) % (i + 1);
    [arr[i], arr[j]] = [arr[j], arr[i]];
  }
  return arr.slice(0, pick);
}

async function ensureDailyQuiz(db, user) {
  const bank = await fetchStaticJson('quiz_bank.json');
  const today = new Date().toISOString().slice(0, 10);
  const key = `${user.id}:${today}`;
  let sess = db.quizSessions[key];
  if (!sess) {
    const easy = bank.map((q, i) => ({ ...q, id: i + 1 })).filter((q) => q.diff === 'easy');
    const med = bank.map((q, i) => ({ ...q, id: i + 1 })).filter((q) => q.diff === 'medium');
    const hard = bank.map((q, i) => ({ ...q, id: i + 1 })).filter((q) => q.diff === 'hard');
    const picked = [
      ...seededIndices(easy.length, 3, `${today}:easy:${user.id}`).map((i) => easy[i]),
      ...seededIndices(med.length, 3, `${today}:med:${user.id}`).map((i) => med[i]),
      ...seededIndices(hard.length, 3, `${today}:hard:${user.id}`).map((i) => hard[i]),
    ];
    sess = {
      sessionDate: today,
      questionIds: picked.map((q) => q.id),
      answers: [],
      totalReward: 0,
    };
    db.quizSessions[key] = sess;
    saveDb(db);
  }

  const byId = new Map(bank.map((q, i) => [i + 1, { ...q, id: i + 1 }]));
  const totalQuestions = sess.questionIds.length;
  const answeredCount = sess.answers.length;
  const correctCount = sess.answers.filter((a) => a.is_correct).length;
  const completed = answeredCount >= totalQuestions;

  let currentQuestion = null;
  if (!completed) {
    const qId = sess.questionIds[answeredCount];
    const rawQ = byId.get(qId);
    if (rawQ) {
      currentQuestion = {
        id: rawQ.id,
        step: answeredCount + 1,
        year: rawQ.year,
        difficulty: rawQ.diff,
        reward: getQuizStepReward(answeredCount),
        question_ru: rawQ.q_ru,
        question_en: rawQ.q_en,
        options_ru: rawQ.o_ru,
        options_en: rawQ.o_en,
      };
    }
  }

  return {
    rawSession: sess,
    byId,
    payload: {
      sessionDate: sess.sessionDate,
      totalQuestions,
      answeredCount,
      correctCount,
      totalReward: sess.totalReward,
      completed,
      answers: sess.answers,
      currentQuestion,
      balance: user.balance,
    },
  };
}

function refreshOverviewEventStatus(ov) {
  if (!ov || !ov.activeEvent) return ov;
  const copy = { ...ov, activeEvent: { ...ov.activeEvent } };
  const nowMs = Date.now();
  const opensMs = copy.activeEvent.opensAtDate ? Date.parse(copy.activeEvent.opensAtDate + 'T00:00:00Z') : 0;
  const eventMs = copy.activeEvent.date ? Date.parse(copy.activeEvent.date + 'T23:59:59Z') : 0;
  if (opensMs && nowMs < opensMs) {
    copy.eventStatus = 'too_early';
  } else if (eventMs && nowMs <= eventMs) {
    copy.eventStatus = 'open';
  } else {
    copy.eventStatus = copy.eventStatus || 'too_early';
  }
  return copy;
}

export const staticApi = {
  async getHealth() {
    return { status: 'ok', mode: 'static' };
  },

  async authMe() {
    const db = loadDb();
    const user = requireUser(db);
    return { user: sanitizeUser(user), transactions: getUserTransactions(db, user.id) };
  },

  async authGuest(deviceId, username = '', extra = {}) {
    const db = loadDb();
    let user = db.users.find((u) => u.auth_type === 'guest' && u.device_id === deviceId);
    if (!user) {
      user = createUserRecord(db, {
        auth_type: 'guest',
        device_id: deviceId,
        username: username.trim() || (extra.lang === 'en' ? 'Guest' : 'Гость'),
        lang: extra.lang || 'ru',
        theme: extra.theme || 'dark',
      });
    }
    const token = createToken(db, user.id);
    saveDb(db);
    return { token, user: sanitizeUser(user), transactions: getUserTransactions(db, user.id) };
  },

  async authRegister(payload) {
    const db = loadDb();
    const email = String(payload?.email || '').trim().toLowerCase();
    const password = String(payload?.password || '');
    const username = String(payload?.username || '').trim();
    if (!email || !email.includes('@')) throw makeError('invalid_email', 400);
    if (password.length < 6) throw makeError('password_too_short', 400);
    if (db.users.some((u) => u.email === email)) throw makeError('email_already_registered', 409);

    let current = null;
    try {
      current = requireUser(db);
    } catch {
      current = null;
    }

    let user;
    if (current && current.auth_type === 'guest') {
      current.auth_type = 'email';
      current.email = email;
      current.password = password;
      if (username) current.username = username;
      user = current;
    } else {
      user = createUserRecord(db, {
        auth_type: 'email',
        email,
        password,
        username: username || email.split('@')[0],
        lang: payload?.lang || 'ru',
        theme: payload?.theme || 'dark',
      });
    }
    const token = createToken(db, user.id);
    saveDb(db);
    return { token, user: sanitizeUser(user), transactions: getUserTransactions(db, user.id) };
  },

  async authLogin(payload) {
    const db = loadDb();
    const email = String(payload?.email || '').trim().toLowerCase();
    const password = String(payload?.password || '');
    const user = db.users.find((u) => u.email === email && u.password === password);
    if (!user) throw makeError('invalid_credentials', 401);
    const token = createToken(db, user.id);
    saveDb(db);
    return { token, user: sanitizeUser(user), transactions: getUserTransactions(db, user.id) };
  },

  async authLogout() {
    const db = loadDb();
    const token = getCurrentToken();
    if (token && db.tokens[token]) {
      delete db.tokens[token];
      saveDb(db);
    }
    return { ok: true };
  },

  async getProfile() {
    const db = loadDb();
    const user = requireUser(db);
    return { profile: sanitizeUser(user), transactions: getUserTransactions(db, user.id) };
  },

  async updateProfile(patch = {}) {
    const db = loadDb();
    const user = requireUser(db);
    const allowed = [
      'username', 'theme', 'lang', 'sound_enabled',
      'favorite_driver_id', 'favorite_driver_name', 'favorite_driver_number', 'favorite_driver_photo',
      'favorite_team_id', 'favorite_team_name', 'favorite_team_color',
    ];
    for (const k of allowed) {
      if (Object.prototype.hasOwnProperty.call(patch, k)) {
        user[k] = patch[k];
      }
    }
    user.updated_at = new Date().toISOString();
    saveDb(db);
    return { profile: sanitizeUser(user), transactions: getUserTransactions(db, user.id) };
  },

  async getOverview() {
    const ov = await fetchStaticJson('overview.json');
    return refreshOverviewEventStatus(ov);
  },

  async getRaceResults(round, season = '') {
    const yr = season || '2026';
    try {
      const local = await fetchStaticJson(`results_${yr}_${round}.json`);
      if (local && local.available) return local;
    } catch {
      // fetch live from Jolpica-F1
    }
    const raw = await fetchExternalJson(`https://api.jolpi.ca/ergast/f1/${yr}/${round}/results.json`, 5000);
    const race = raw?.MRData?.RaceTable?.Races?.[0];
    const resultsRaw = race?.Results || [];
    if (!resultsRaw.length) return { available: false, results: [] };
    return {
      available: true,
      raceName: race.raceName || '',
      results: resultsRaw.map((r) => {
        const d = r.Driver || {};
        const c = r.Constructor || {};
        return {
          position: Number(r.position || 0),
          driverId: d.driverId || '',
          code: d.code || '',
          fullName: `${d.givenName || ''} ${d.familyName || ''}`.trim(),
          teamName: c.name || '',
          teamColor: resolveTeamColor(c.constructorId || '', c.name || ''),
          time: r.Time?.time || '',
          status: r.status || '',
          points: Number(r.points || 0),
        };
      }),
    };
  },

  async getSessions() {
    const replay = await fetchStaticJson('replay.json');
    return { sessions: replay.sessions || [] };
  },

  async getLiveSession(sessionKey = '') {
    const replay = await fetchStaticJson('replay.json');
    if (!sessionKey || String(sessionKey) === String(replay.session?.session_key)) {
      return { ...replay, isLive: false };
    }
    // Keep default high-detail Yas Marina replay available if another archived session cannot be rebuilt offline
    return { ...replay, isLive: false };
  },

  async getQuizSession() {
    const db = loadDb();
    const user = requireUser(db);
    const { payload } = await ensureDailyQuiz(db, user);
    return payload;
  },

  async submitQuizAnswer(payload) {
    const db = loadDb();
    const user = requireUser(db);
    const { rawSession, byId } = await ensureDailyQuiz(db, user);
    if (rawSession.answers.length >= rawSession.questionIds.length) {
      throw makeError('quiz_already_completed', 409);
    }

    const stepIdx = rawSession.answers.length;
    const expectedId = rawSession.questionIds[stepIdx];
    const q = byId.get(expectedId);
    if (!q) throw makeError('question_not_found', 404);

    const selected = Number(payload?.selected_index);
    const isCorrect = selected === Number(q.idx);
    const reward = isCorrect ? getQuizStepReward(stepIdx) : 0;

    rawSession.answers.push({
      question_id: q.id,
      selected_index: selected,
      is_correct: isCorrect,
      reward,
    });
    rawSession.totalReward += reward;

    if (reward > 0) {
      recordTx(db, user, reward, 'Викторина дня', 'Daily quiz', 'quiz_win', `quiz:${rawSession.sessionDate}`);
    }
    saveDb(db);

    const { payload: nextSession } = await ensureDailyQuiz(db, user);
    return {
      is_correct: isCorrect,
      correct_index: Number(q.idx),
      reward,
      explanation_ru: q.exp_ru,
      explanation_en: q.exp_en,
      balance: user.balance,
      session: nextSession,
    };
  },

  async getPredictions() {
    const db = loadDb();
    const user = requireUser(db);
    const ov = await staticApi.getOverview();
    return {
      predictions: db.predictions.filter((p) => p.user_id === user.id),
      activeEvent: ov.activeEvent,
      lastCompletedEvent: ov.lastCompletedEvent,
      eventStatus: ov.eventStatus,
    };
  },

  async placePrediction(payload) {
    const db = loadDb();
    const user = requireUser(db);
    const ov = await staticApi.getOverview();
    if (ov.eventStatus === 'too_early') throw makeError('prediction_too_early', 409);
    if (ov.eventStatus !== 'open') throw makeError('event_window_closed', 409);

    const stake = Math.round(Number(payload?.stake) || 0);
    if (stake < 10 || stake > user.balance) throw makeError('insufficient_balance', 400);

    const drv = (ov.driverStandings || []).find((d) => d.driverId === payload?.driver_id);
    if (!drv) throw makeError('driver_not_found', 404);

    const odds = Number(drv.odds?.[payload.market] || 2.0);
    const payout = Math.round(stake * odds);
    const ev = ov.activeEvent;

    recordTx(
      db,
      user,
      -stake,
      `Прогнозы · ${ev.raceName}`,
      `Predictions · ${ev.raceName}`,
      'bet_stake',
      `pred:${ev.eventKey}`
    );

    db.predictions.unshift({
      id: ++db.nextId,
      user_id: user.id,
      event_key: ev.eventKey,
      event_type: ev.eventType,
      market: payload.market,
      driver_id: drv.driverId,
      driver_name: drv.fullName,
      team_color: drv.teamColor,
      stake,
      odds,
      potential_payout: payout,
      status: 'open',
      created_at: new Date().toISOString(),
    });
    saveDb(db);

    return {
      balance: user.balance,
      predictions: db.predictions.filter((p) => p.user_id === user.id),
    };
  },

  async getDotd(sessionKey) {
    const db = loadDb();
    const user = requireUser(db);
    const vote = db.dotdVotes[`${user.id}:${sessionKey}`] || null;
    return { vote };
  },

  async voteDotd(payload) {
    const db = loadDb();
    const user = requireUser(db);
    const sk = String(payload?.session_key || 0);
    const key = `${user.id}:${sk}`;
    const already = Boolean(db.dotdVotes[key]);
    const vote = {
      session_key: sk,
      driver_number: payload.driver_number,
      driver_name: payload.driver_name,
      voted_at: new Date().toISOString(),
    };
    db.dotdVotes[key] = vote;
    if (!already) {
      recordTx(db, user, 25, 'Голосование «Гонщик дня»', 'Driver of the Day vote', 'dotd', `dotd:${sk}`);
    }
    saveDb(db);
    return { vote, balance: user.balance };
  },
};
