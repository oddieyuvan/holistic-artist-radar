-- Jalankan sekali di phpMyAdmin (hPanel → Databases → phpMyAdmin)
CREATE TABLE IF NOT EXISTS findings (
  tweet_id        VARCHAR(25)  NOT NULL PRIMARY KEY,
  kind            ENUM('post','quote','reply') NOT NULL,
  topic           ENUM('utama','terkait') NOT NULL DEFAULT 'utama',
  matched         VARCHAR(200) NULL,           -- kata kunci yang cocok, mis. "broker, vgen"
  author_name     VARCHAR(100) NULL,
  author_username VARCHAR(50)  NULL,
  author_avatar   VARCHAR(500) NULL,
  text            TEXT         NOT NULL,
  media_url       VARCHAR(500) NULL,
  parent_id       VARCHAR(25)  NULL,
  parent_author   VARCHAR(50)  NULL,
  parent_text     TEXT         NULL,
  like_count      INT UNSIGNED NOT NULL DEFAULT 0,
  repost_count    INT UNSIGNED NOT NULL DEFAULT 0,
  reply_count     INT UNSIGNED NOT NULL DEFAULT 0,
  quote_count     INT UNSIGNED NOT NULL DEFAULT 0,
  url             VARCHAR(200) NOT NULL,
  created_at      DATETIME     NOT NULL,           -- UTC
  found_at        DATETIME     NOT NULL,           -- UTC
  status          ENUM('baru','ditinjau','ditangani','diabaikan') NOT NULL DEFAULT 'baru',
  pic             VARCHAR(100) NULL,
  note            TEXT         NULL,
  status_at       DATETIME     NULL,
  tg_message_id   BIGINT       NULL,
  INDEX idx_created (created_at),
  INDEX idx_status (status, created_at),
  INDEX idx_topic (topic, created_at),
  FULLTEXT INDEX ft_text (text, author_username, author_name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS app_state (
  k VARCHAR(50)  NOT NULL PRIMARY KEY,
  v VARCHAR(255) NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS usage_monthly (
  month      CHAR(7)      NOT NULL PRIMARY KEY,  -- 2026-11
  post_reads INT UNSIGNED NOT NULL DEFAULT 0,
  user_reads INT UNSIGNED NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS fetch_log (
  id        INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  ran_at    DATETIME     NOT NULL,
  ok        TINYINT(1)   NOT NULL,
  new_count INT UNSIGNED NOT NULL DEFAULT 0,
  error     VARCHAR(500) NULL,
  INDEX idx_ran (ran_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Kalau tabel findings sudah dibuat sebelum versi ini, jalankan:
-- ALTER TABLE findings ADD COLUMN topic ENUM('utama','terkait') NOT NULL DEFAULT 'utama' AFTER kind,
--   ADD COLUMN matched VARCHAR(200) NULL AFTER topic, ADD INDEX idx_topic (topic, created_at);

-- Login lewat kode email: hanya email di tabel ini yang bisa masuk (dikelola Admin di halaman Akses).
CREATE TABLE IF NOT EXISTS users (
  email         VARCHAR(190) NOT NULL PRIMARY KEY,
  name          VARCHAR(60)  NOT NULL DEFAULT '',
  role          ENUM('admin','member') NOT NULL DEFAULT 'member',
  created_at    DATETIME     NOT NULL,
  last_login_at DATETIME     NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS login_codes (
  email      VARCHAR(190) NOT NULL PRIMARY KEY,
  code_hash  CHAR(64)     NOT NULL,          -- HMAC, kode aslinya tidak disimpan
  link_hash  CHAR(64)     NULL,              -- HMAC token link masuk di email
  expires_at DATETIME     NOT NULL,
  attempts   TINYINT UNSIGNED NOT NULL DEFAULT 0,
  created_at DATETIME     NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
