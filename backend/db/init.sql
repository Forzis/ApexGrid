PRAGMA journal_mode = WAL;
PRAGMA foreign_keys = ON;

CREATE TABLE IF NOT EXISTS users (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  auth_type TEXT NOT NULL DEFAULT 'guest',
  device_id TEXT UNIQUE DEFAULT NULL,
  email TEXT UNIQUE DEFAULT NULL,
  password_hash TEXT DEFAULT NULL,
  username TEXT NOT NULL DEFAULT 'Гость',
  balance INTEGER NOT NULL DEFAULT 1000,
  theme TEXT NOT NULL DEFAULT 'dark',
  lang TEXT NOT NULL DEFAULT 'ru',
  sound_enabled INTEGER NOT NULL DEFAULT 1,
  favorite_driver_id TEXT DEFAULT NULL,
  favorite_driver_name TEXT DEFAULT NULL,
  favorite_driver_number TEXT DEFAULT NULL,
  favorite_driver_photo TEXT DEFAULT NULL,
  favorite_team_id TEXT DEFAULT NULL,
  favorite_team_name TEXT DEFAULT NULL,
  favorite_team_color TEXT DEFAULT NULL,
  created_at TEXT NOT NULL,
  updated_at TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS auth_tokens (
  token TEXT PRIMARY KEY,
  user_id INTEGER NOT NULL,
  created_at TEXT NOT NULL,
  FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS transactions (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  user_id INTEGER NOT NULL,
  group_key TEXT DEFAULT NULL,
  amount INTEGER NOT NULL,
  reason_ru TEXT NOT NULL,
  reason_en TEXT NOT NULL,
  kind TEXT NOT NULL DEFAULT 'info',
  created_at TEXT NOT NULL,
  FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS quiz_questions (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  question_ru TEXT NOT NULL,
  question_en TEXT NOT NULL,
  options_ru TEXT NOT NULL,
  options_en TEXT NOT NULL,
  correct_index INTEGER NOT NULL,
  explanation_ru TEXT NOT NULL,
  explanation_en TEXT NOT NULL,
  year INTEGER NOT NULL,
  difficulty TEXT NOT NULL DEFAULT 'medium'
);

CREATE TABLE IF NOT EXISTS quiz_sessions (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  user_id INTEGER NOT NULL,
  quiz_date TEXT NOT NULL,
  question_ids_json TEXT NOT NULL,
  answers_json TEXT NOT NULL DEFAULT '[]',
  completed INTEGER NOT NULL DEFAULT 0,
  total_reward INTEGER NOT NULL DEFAULT 0,
  created_at TEXT NOT NULL,
  UNIQUE(user_id, quiz_date),
  FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS predictions (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  user_id INTEGER NOT NULL,
  event_key TEXT NOT NULL,
  event_type TEXT NOT NULL,
  race_round INTEGER NOT NULL,
  race_name TEXT NOT NULL,
  market TEXT NOT NULL,
  driver_id TEXT NOT NULL,
  driver_name TEXT NOT NULL,
  team_color TEXT NOT NULL DEFAULT '#E10600',
  odds REAL NOT NULL,
  stake INTEGER NOT NULL,
  potential_payout INTEGER NOT NULL,
  status TEXT NOT NULL DEFAULT 'open',
  created_at TEXT NOT NULL,
  FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS dotd_votes (
  user_id INTEGER NOT NULL,
  session_key INTEGER NOT NULL,
  driver_number INTEGER NOT NULL,
  driver_name TEXT NOT NULL,
  voted_at TEXT NOT NULL,
  PRIMARY KEY (user_id, session_key),
  FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS api_cache (
  cache_key TEXT PRIMARY KEY,
  payload TEXT NOT NULL,
  fetched_at INTEGER NOT NULL,
  ttl_seconds INTEGER NOT NULL
);
