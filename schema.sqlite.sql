-- Skema SQLite v2, HANYA untuk localhost / tes. Di Hostinger pakai schema.sql (MySQL).
-- Upgrade database v1: php cron/migrate_v2.php
CREATE TABLE IF NOT EXISTS findings (tweet_id TEXT PRIMARY KEY, kind TEXT NOT NULL CHECK(kind IN ('post','quote','reply')),
  topic TEXT NOT NULL DEFAULT 'utama' CHECK(topic IN ('utama','terkait')), matched TEXT, author_name TEXT, author_username TEXT,
  author_avatar TEXT, text TEXT NOT NULL, media_url TEXT, parent_id TEXT, parent_author TEXT, parent_text TEXT,
  like_count INT NOT NULL DEFAULT 0, repost_count INT NOT NULL DEFAULT 0, reply_count INT NOT NULL DEFAULT 0, quote_count INT NOT NULL DEFAULT 0,
  url TEXT NOT NULL, created_at TEXT NOT NULL, found_at TEXT NOT NULL,
  status TEXT NOT NULL DEFAULT 'baru' CHECK(status IN ('baru','ditinjau','ditangani','diabaikan')),
  pic TEXT, note TEXT, status_at TEXT, tg_message_id INTEGER,
  color TEXT NOT NULL DEFAULT 'biasa', color_source TEXT NOT NULL DEFAULT 'otomatis', color_reason TEXT, color_by TEXT, color_at TEXT,
  conversation_id TEXT, lang TEXT, raw_json TEXT, red_sent_at TEXT, digest_at TEXT, archived_at TEXT,
  tindakan TEXT, hasil TEXT, hasil_note TEXT, tindakan_by TEXT, tindakan_at TEXT,
  post_state TEXT, post_state_note TEXT, post_checked_at TEXT, post_gone_at TEXT);
CREATE INDEX IF NOT EXISTS idx_f_color ON findings(color, created_at);
CREATE INDEX IF NOT EXISTS idx_f_conv ON findings(conversation_id);
CREATE TABLE IF NOT EXISTS app_state (k TEXT PRIMARY KEY, v TEXT);
CREATE TABLE IF NOT EXISTS x_billed (day TEXT NOT NULL, rid TEXT NOT NULL, PRIMARY KEY (day, rid));
CREATE TABLE IF NOT EXISTS usage_monthly (month TEXT PRIMARY KEY, post_reads INT NOT NULL DEFAULT 0, user_reads INT NOT NULL DEFAULT 0);
CREATE TABLE IF NOT EXISTS fetch_log (id INTEGER PRIMARY KEY AUTOINCREMENT, ran_at TEXT NOT NULL, ok INT NOT NULL, new_count INT NOT NULL DEFAULT 0, error TEXT);
CREATE TABLE IF NOT EXISTS users (email TEXT PRIMARY KEY, name TEXT NOT NULL DEFAULT '', role TEXT NOT NULL DEFAULT 'member' CHECK(role IN ('koordinator','member')),
  created_at TEXT NOT NULL, last_login_at TEXT, tg_user_id INTEGER UNIQUE, tg_name TEXT);
CREATE TABLE IF NOT EXISTS login_codes (email TEXT PRIMARY KEY, code_hash TEXT NOT NULL, link_hash TEXT, expires_at TEXT NOT NULL, attempts INT NOT NULL DEFAULT 0, created_at TEXT NOT NULL);
CREATE TABLE IF NOT EXISTS keywords (id INTEGER PRIMARY KEY AUTOINCREMENT, term TEXT NOT NULL, term_norm TEXT NOT NULL UNIQUE,
  grp TEXT NOT NULL CHECK(grp IN ('utama','terkait_pemicu','terkait_konteks')),
  status TEXT NOT NULL DEFAULT 'menunggu' CHECK(status IN ('menunggu','aktif','ditolak','nonaktif')),
  proposed_by TEXT, reason TEXT, proposed_at TEXT NOT NULL, decided_by TEXT, decided_at TEXT, decision_note TEXT);
CREATE TABLE IF NOT EXISTS color_rules (id INTEGER PRIMARY KEY AUTOINCREMENT, phrase TEXT NOT NULL, phrase_norm TEXT NOT NULL UNIQUE,
  level TEXT NOT NULL CHECK(level IN ('merah','kuning')), active INT NOT NULL DEFAULT 1, created_by TEXT, created_at TEXT NOT NULL, updated_by TEXT, updated_at TEXT);
CREATE TABLE IF NOT EXISTS activity_log (id INTEGER PRIMARY KEY AUTOINCREMENT, at TEXT NOT NULL, actor TEXT NOT NULL, action TEXT NOT NULL, target TEXT, detail TEXT);
CREATE INDEX IF NOT EXISTS idx_log_at ON activity_log(at);
CREATE TABLE IF NOT EXISTS tg_threads (conversation_id TEXT PRIMARY KEY, message_id INTEGER NOT NULL, updated_at TEXT NOT NULL);
CREATE TABLE IF NOT EXISTS archives (id INTEGER PRIMARY KEY AUTOINCREMENT, tweet_id TEXT NOT NULL, path TEXT NOT NULL, reason TEXT NOT NULL,
  created_by TEXT, created_at TEXT NOT NULL, files_json TEXT NOT NULL);
CREATE TABLE IF NOT EXISTS drafts (id INTEGER PRIMARY KEY AUTOINCREMENT, tweet_id TEXT NOT NULL,
  status TEXT NOT NULL DEFAULT 'antre' CHECK(status IN ('antre','proses','selesai','gagal')),
  via TEXT NOT NULL DEFAULT 'web', created_by TEXT NOT NULL, created_at TEXT NOT NULL, finished_at TEXT, model TEXT,
  output_version INT NOT NULL DEFAULT 1, prompt_hash TEXT, knowledge_hash TEXT, context_json TEXT, output_json TEXT, final_json TEXT,
  final_by TEXT, final_at TEXT, warnings TEXT, error TEXT, input_tokens INT NOT NULL DEFAULT 0, output_tokens INT NOT NULL DEFAULT 0,
  cache_write_tokens INT NOT NULL DEFAULT 0, cache_read_tokens INT NOT NULL DEFAULT 0, cost_usd REAL NOT NULL DEFAULT 0,
  rating INT, rating_note TEXT, rated_by TEXT, rated_at TEXT, used TEXT NOT NULL DEFAULT 'belum', x_url TEXT, tg_chat_id INTEGER, tg_reply_to INTEGER);
CREATE INDEX IF NOT EXISTS idx_d_by ON drafts(created_by, created_at);
