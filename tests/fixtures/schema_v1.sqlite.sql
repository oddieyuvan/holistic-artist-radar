-- Skema SQLite, HANYA untuk menjalankan di localhost / tes. Di Hostinger pakai schema.sql (MySQL).
CREATE TABLE findings (tweet_id TEXT PRIMARY KEY, kind TEXT NOT NULL CHECK(kind IN ('post','quote','reply')),
  topic TEXT NOT NULL DEFAULT 'utama' CHECK(topic IN ('utama','terkait')), matched TEXT, author_name TEXT, author_username TEXT,
  author_avatar TEXT, text TEXT NOT NULL, media_url TEXT, parent_id TEXT, parent_author TEXT, parent_text TEXT,
  like_count INT NOT NULL DEFAULT 0, repost_count INT NOT NULL DEFAULT 0, reply_count INT NOT NULL DEFAULT 0, quote_count INT NOT NULL DEFAULT 0,
  url TEXT NOT NULL, created_at TEXT NOT NULL, found_at TEXT NOT NULL,
  status TEXT NOT NULL DEFAULT 'baru' CHECK(status IN ('baru','ditinjau','ditangani','diabaikan')),
  pic TEXT, note TEXT, status_at TEXT, tg_message_id INTEGER);
CREATE TABLE app_state (k TEXT PRIMARY KEY, v TEXT);
CREATE TABLE usage_monthly (month TEXT PRIMARY KEY, post_reads INT NOT NULL DEFAULT 0, user_reads INT NOT NULL DEFAULT 0);
CREATE TABLE fetch_log (id INTEGER PRIMARY KEY AUTOINCREMENT, ran_at TEXT NOT NULL, ok INT NOT NULL, new_count INT NOT NULL DEFAULT 0, error TEXT);

CREATE TABLE IF NOT EXISTS users (email TEXT PRIMARY KEY, name TEXT NOT NULL DEFAULT '', role TEXT NOT NULL DEFAULT 'member' CHECK(role IN ('admin','member')), created_at TEXT NOT NULL, last_login_at TEXT);
CREATE TABLE IF NOT EXISTS login_codes (email TEXT PRIMARY KEY, code_hash TEXT NOT NULL, link_hash TEXT, expires_at TEXT NOT NULL, attempts INT NOT NULL DEFAULT 0, created_at TEXT NOT NULL);
