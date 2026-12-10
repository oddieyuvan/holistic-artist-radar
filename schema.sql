-- Skema LENGKAP v2 untuk instalasi BARU (MySQL / Hostinger). Jalankan sekali di phpMyAdmin.
-- Upgrade dari v1? JANGAN pakai file ini: jalankan  php cron/migrate_v2.php  (aman diulang, data v1 tetap).

CREATE TABLE IF NOT EXISTS findings (
  tweet_id        VARCHAR(25)  NOT NULL PRIMARY KEY,
  kind            ENUM('post','quote','reply') NOT NULL,
  topic           ENUM('utama','terkait') NOT NULL DEFAULT 'utama',
  matched         VARCHAR(200) NULL,           -- kata kunci aktif yang cocok, mis. "broker, vgen"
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
  tg_message_id   BIGINT       NULL,               -- pesan merah di grup Telegram
  -- v2
  color           ENUM('merah','kuning','biasa') NOT NULL DEFAULT 'biasa',
  color_source    ENUM('otomatis','manual') NOT NULL DEFAULT 'otomatis',
  color_reason    VARCHAR(200) NULL,               -- frasa aturan yang cocok / "jangkauan ≥ 50"
  color_by        VARCHAR(100) NULL,
  color_at        DATETIME     NULL,
  conversation_id VARCHAR(25)  NULL,
  lang            VARCHAR(10)  NULL,
  raw_json        MEDIUMTEXT   NULL,               -- potongan respons asli X untuk post ini (bukti)
  red_sent_at     DATETIME     NULL,               -- pesan merah sudah dikirim (sekali saja)
  digest_at       DATETIME     NULL,               -- sudah masuk ringkasan kuning per jam
  archived_at     DATETIME     NULL,
  tindakan        ENUM('klarifikasi','report_x','pengacara','didiamkan') NULL,
  hasil           ENUM('post_dihapus','report_diterima','tidak_berubah','belum_diketahui') NULL,
  hasil_note      TEXT         NULL,
  tindakan_by     VARCHAR(100) NULL,
  tindakan_at     DATETIME     NULL,
  -- Kondisi post di X untuk temuan yang diarsipkan (dicek berkala oleh cron/fetch.php)
  post_state      ENUM('ada','dihapus','tidak_tersedia') NULL,   -- NULL = belum pernah dicek
  post_state_note VARCHAR(200) NULL,                             -- keterangan dari X (mis. akun dikunci/ditangguhkan)
  post_checked_at DATETIME     NULL,
  post_gone_at    DATETIME     NULL,                             -- pertama kali terdeteksi hilang
  INDEX idx_created (created_at),
  INDEX idx_status (status, created_at),
  INDEX idx_topic (topic, created_at),
  INDEX idx_color (color, created_at),
  INDEX idx_conv (conversation_id),
  FULLTEXT INDEX ft_text (text, author_username, author_name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Post/profil yang sudah tertagih hari ini (UTC). X hanya menagih sekali per sumber per hari UTC,
-- jadi pembacaan ulang (overlap pencarian) tidak dihitung dua kali di usage_monthly.
CREATE TABLE IF NOT EXISTS x_billed (
  day CHAR(10)    NOT NULL,
  rid VARCHAR(40) NOT NULL,
  PRIMARY KEY (day, rid)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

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

-- Akun per orang. Login lewat kode email (tanpa password). Peran: koordinator / member.
CREATE TABLE IF NOT EXISTS users (
  email         VARCHAR(190) NOT NULL PRIMARY KEY,
  name          VARCHAR(60)  NOT NULL DEFAULT '',
  role          ENUM('koordinator','member') NOT NULL DEFAULT 'member',
  created_at    DATETIME     NOT NULL,
  last_login_at DATETIME     NULL,
  tg_user_id    BIGINT       NULL,               -- akun Telegram yang ditautkan (opsional)
  tg_name       VARCHAR(100) NULL,
  UNIQUE KEY uq_tg (tg_user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS login_codes (
  email      VARCHAR(190) NOT NULL PRIMARY KEY,
  code_hash  CHAR(64)     NOT NULL,          -- HMAC, kode aslinya tidak disimpan
  link_hash  CHAR(64)     NULL,              -- HMAC token link masuk di email
  expires_at DATETIME     NOT NULL,
  attempts   TINYINT UNSIGNED NOT NULL DEFAULT 0,
  created_at DATETIME     NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Kata kunci (dikelola dari web). Hanya status 'aktif' yang dipakai cron.
CREATE TABLE IF NOT EXISTS keywords (
  id            INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  term          VARCHAR(80)  NOT NULL,
  term_norm     VARCHAR(80)  NOT NULL,
  grp           ENUM('utama','terkait_pemicu','terkait_konteks') NOT NULL,
  status        ENUM('menunggu','aktif','ditolak','nonaktif') NOT NULL DEFAULT 'menunggu',
  proposed_by   VARCHAR(190) NULL,
  reason        VARCHAR(500) NULL,
  proposed_at   DATETIME     NOT NULL,
  decided_by    VARCHAR(190) NULL,
  decided_at    DATETIME     NULL,
  decision_note VARCHAR(500) NULL,
  UNIQUE KEY uq_term (term_norm),
  INDEX idx_status (status, grp)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Aturan warna otomatis (tanpa AI): frasa → level.
CREATE TABLE IF NOT EXISTS color_rules (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  phrase      VARCHAR(80)  NOT NULL,
  phrase_norm VARCHAR(80)  NOT NULL,
  level       ENUM('merah','kuning') NOT NULL,
  active      TINYINT(1)   NOT NULL DEFAULT 1,
  created_by  VARCHAR(190) NULL,
  created_at  DATETIME     NOT NULL,
  updated_by  VARCHAR(190) NULL,
  updated_at  DATETIME     NULL,
  UNIQUE KEY uq_phrase (phrase_norm)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Log aktivitas: siapa mengubah apa dan kapan.
CREATE TABLE IF NOT EXISTS activity_log (
  id     BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  at     DATETIME     NOT NULL,
  actor  VARCHAR(190) NOT NULL,
  action VARCHAR(40)  NOT NULL,
  target VARCHAR(100) NULL,
  detail VARCHAR(1000) NULL,
  INDEX idx_at (at),
  INDEX idx_target (target)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Pesan Telegram terakhir per thread X (untuk reply merah ke pesan thread yang sama).
CREATE TABLE IF NOT EXISTS tg_threads (
  conversation_id VARCHAR(25) NOT NULL PRIMARY KEY,
  message_id      BIGINT      NOT NULL,
  updated_at      DATETIME    NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Arsip bukti (file di folder non-publik arsip/).
CREATE TABLE IF NOT EXISTS archives (
  id         INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  tweet_id   VARCHAR(25)  NOT NULL,
  path       VARCHAR(255) NOT NULL,             -- relatif terhadap archive_dir
  reason     VARCHAR(20)  NOT NULL,             -- merah_otomatis / merah_manual / manual
  created_by VARCHAR(190) NULL,
  created_at DATETIME     NOT NULL,
  files_json TEXT         NOT NULL,             -- {"nama": {"sha256": "...", "size": 123}}
  INDEX idx_tweet (tweet_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Draf respons Claude (hanya draf, tidak pernah dikirim ke X oleh sistem).
CREATE TABLE IF NOT EXISTS drafts (
  id                 INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  tweet_id           VARCHAR(25)  NOT NULL,
  status             ENUM('antre','proses','selesai','gagal') NOT NULL DEFAULT 'antre',
  via                ENUM('web','telegram') NOT NULL DEFAULT 'web',
  created_by         VARCHAR(190) NOT NULL,
  created_at         DATETIME     NOT NULL,
  finished_at        DATETIME     NULL,
  model              VARCHAR(60)  NULL,
  output_version     SMALLINT     NOT NULL DEFAULT 1,
  prompt_hash        CHAR(64)     NULL,
  knowledge_hash     CHAR(64)     NULL,
  context_json       MEDIUMTEXT   NULL,          -- input post yang dikirim ke Claude
  output_json        MEDIUMTEXT   NULL,          -- output ASLI Claude (sudah divalidasi)
  final_json         MEDIUMTEXT   NULL,          -- versi final yang diedit member
  final_by           VARCHAR(190) NULL,
  final_at           DATETIME     NULL,
  warnings           TEXT         NULL,
  error              VARCHAR(500) NULL,
  input_tokens       INT UNSIGNED NOT NULL DEFAULT 0,
  output_tokens      INT UNSIGNED NOT NULL DEFAULT 0,
  cache_write_tokens INT UNSIGNED NOT NULL DEFAULT 0,
  cache_read_tokens  INT UNSIGNED NOT NULL DEFAULT 0,
  cost_usd           DECIMAL(10,5) NOT NULL DEFAULT 0,
  rating             TINYINT      NULL,          -- 1 = 👍, -1 = 👎
  rating_note        TEXT         NULL,
  rated_by           VARCHAR(190) NULL,
  rated_at           DATETIME     NULL,
  used               ENUM('belum','dipakai','tidak_dipakai') NOT NULL DEFAULT 'belum',
  x_url              VARCHAR(300) NULL,
  tg_chat_id         BIGINT       NULL,
  tg_reply_to        BIGINT       NULL,
  INDEX idx_tweet (tweet_id),
  INDEX idx_by (created_by, created_at),
  INDEX idx_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
