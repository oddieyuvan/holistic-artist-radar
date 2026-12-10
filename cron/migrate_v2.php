<?php
// Migrasi database v1 → v2. AMAN dijalankan berulang kali (idempotent) dan TIDAK menghapus data v1.
//   php /home/USER/radar-jruhub/cron/migrate_v2.php
// Yang dilakukan:
//   1. Tambah kolom baru di findings & users, buat tabel baru (keywords, color_rules, activity_log, tg_threads, archives, drafts).
//   2. Peran 'admin' → 'koordinator'.
//   3. Kata kunci dari config.php (x_queries v1) → tabel keywords sebagai 'aktif' (hanya kalau tabel masih kosong).
//   4. Aturan warna contoh (hanya kalau tabel masih kosong).
//   5. Warna otomatis untuk temuan lama. Temuan lama ditandai "sudah dikirim" supaya tidak dikirim ulang ke grup.
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
require_once __DIR__ . '/../src/bootstrap.php';
require_once __DIR__ . '/../src/keywords.php';
require_once __DIR__ . '/../src/colors.php';

$pdo = db();
$sqlite = db_driver() === 'sqlite';
$log = fn(string $s) => print("  $s\n");

function columns(string $table): array {
    if (db_driver() === 'sqlite') return array_column(db()->query("PRAGMA table_info($table)")->fetchAll(), 'name');
    $s = db()->prepare('SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?');
    $s->execute([$table]);
    return $s->fetchAll(PDO::FETCH_COLUMN);
}
function has_index(string $table, string $name): bool {
    if (db_driver() === 'sqlite') return (bool)db()->query("SELECT 1 FROM sqlite_master WHERE type = 'index' AND name = " . db()->quote($name))->fetchColumn();
    $s = db()->prepare('SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ?');
    $s->execute([$table, $name]);
    return (bool)$s->fetchColumn();
}

echo "Migrasi v2 (" . ($sqlite ? 'SQLite' : 'MySQL') . ")\n";

// ---- 1. Tabel baru: diambil dari skema v2 (CREATE TABLE IF NOT EXISTS → aman diulang) ----
$schema = (string)file_get_contents(APP_ROOT_DIR . ($sqlite ? '/schema.sqlite.sql' : '/schema.sql'));
$schema = preg_replace('/--[^\n]*/', '', $schema);   // buang komentar SQL
foreach (array_filter(array_map('trim', explode(';', $schema))) as $stmt) {
    if (!preg_match('/^CREATE TABLE IF NOT EXISTS (\w+)/i', $stmt, $m)) continue;
    if (in_array($m[1], ['findings', 'users', 'app_state', 'usage_monthly', 'fetch_log', 'login_codes'], true)
        && in_array($m[1], $sqlite ? array_column($pdo->query("SELECT name FROM sqlite_master WHERE type='table'")->fetchAll(), 'name')
                                   : $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN), true)) continue;   // tabel v1: kolomnya ditambah di bawah
    $pdo->exec($stmt);
}
$log('tabel v2 siap');

// ---- 2. Kolom baru di findings ----
$fcols = [
    'color'           => ["ENUM('merah','kuning','biasa') NOT NULL DEFAULT 'biasa'", "TEXT NOT NULL DEFAULT 'biasa'"],
    'color_source'    => ["ENUM('otomatis','manual') NOT NULL DEFAULT 'otomatis'", "TEXT NOT NULL DEFAULT 'otomatis'"],
    'color_reason'    => ['VARCHAR(200) NULL', 'TEXT'],
    'color_by'        => ['VARCHAR(100) NULL', 'TEXT'],
    'color_at'        => ['DATETIME NULL', 'TEXT'],
    'conversation_id' => ['VARCHAR(25) NULL', 'TEXT'],
    'lang'            => ['VARCHAR(10) NULL', 'TEXT'],
    'raw_json'        => ['MEDIUMTEXT NULL', 'TEXT'],
    'red_sent_at'     => ['DATETIME NULL', 'TEXT'],
    'digest_at'       => ['DATETIME NULL', 'TEXT'],
    'archived_at'     => ['DATETIME NULL', 'TEXT'],
    'tindakan'        => ["ENUM('klarifikasi','report_x','pengacara','didiamkan') NULL", 'TEXT'],
    'hasil'           => ["ENUM('post_dihapus','report_diterima','tidak_berubah','belum_diketahui') NULL", 'TEXT'],
    'hasil_note'      => ['TEXT NULL', 'TEXT'],
    'tindakan_by'     => ['VARCHAR(100) NULL', 'TEXT'],
    'tindakan_at'     => ['DATETIME NULL', 'TEXT'],
    'post_state'      => ["ENUM('ada','dihapus','tidak_tersedia') NULL", 'TEXT'],
    'post_state_note' => ['VARCHAR(200) NULL', 'TEXT'],
    'post_checked_at' => ['DATETIME NULL', 'TEXT'],
    'post_gone_at'    => ['DATETIME NULL', 'TEXT'],
];
$have = columns('findings');
$added = [];
foreach ($fcols as $col => [$my, $lite]) {
    if (in_array($col, $have, true)) continue;
    $pdo->exec("ALTER TABLE findings ADD COLUMN $col " . ($sqlite ? $lite : $my));
    $added[] = $col;
}
if (!has_index('findings', $sqlite ? 'idx_f_color' : 'idx_color')) $pdo->exec($sqlite ? 'CREATE INDEX idx_f_color ON findings(color, created_at)' : 'ALTER TABLE findings ADD INDEX idx_color (color, created_at)');
if (!has_index('findings', $sqlite ? 'idx_f_conv' : 'idx_conv')) $pdo->exec($sqlite ? 'CREATE INDEX idx_f_conv ON findings(conversation_id)' : 'ALTER TABLE findings ADD INDEX idx_conv (conversation_id)');
$log('findings: ' . ($added ? 'kolom ditambah: ' . implode(', ', $added) : 'kolom sudah lengkap'));

// ---- 3. users: peran koordinator + tautan Telegram ----
$ucols = columns('users');
if ($sqlite) {
    $def = (string)$pdo->query("SELECT sql FROM sqlite_master WHERE type = 'table' AND name = 'users'")->fetchColumn();
    if (str_contains($def, "'admin'") || !in_array('tg_user_id', $ucols, true)) {
        // SQLite tidak bisa mengubah CHECK: bangun ulang tabel users (data disalin, tidak ada yang hilang)
        $pdo->beginTransaction();
        $pdo->exec('ALTER TABLE users RENAME TO users_v1');
        $pdo->exec("CREATE TABLE users (email TEXT PRIMARY KEY, name TEXT NOT NULL DEFAULT '', role TEXT NOT NULL DEFAULT 'member' CHECK(role IN ('koordinator','member')),
            created_at TEXT NOT NULL, last_login_at TEXT, tg_user_id INTEGER UNIQUE, tg_name TEXT)");
        $tg = in_array('tg_user_id', $ucols, true) ? 'tg_user_id, tg_name' : 'NULL, NULL';
        $pdo->exec("INSERT INTO users (email, name, role, created_at, last_login_at, tg_user_id, tg_name)
            SELECT email, name, CASE WHEN role = 'member' THEN 'member' ELSE 'koordinator' END, created_at, last_login_at, $tg FROM users_v1");
        $pdo->exec('DROP TABLE users_v1');
        $pdo->commit();
        $log('users: peran admin → koordinator, kolom Telegram ditambah');
    }
} else {
    $type = (string)$pdo->query("SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'role'")->fetchColumn();
    if (str_contains($type, "'admin'")) {
        $pdo->exec("ALTER TABLE users MODIFY role ENUM('admin','member','koordinator') NOT NULL DEFAULT 'member'");
        $pdo->exec("UPDATE users SET role = 'koordinator' WHERE role = 'admin'");
        $pdo->exec("ALTER TABLE users MODIFY role ENUM('koordinator','member') NOT NULL DEFAULT 'member'");
        $log('users: peran admin → koordinator');
    }
    if (!in_array('tg_user_id', $ucols, true)) {
        $pdo->exec('ALTER TABLE users ADD COLUMN tg_user_id BIGINT NULL, ADD COLUMN tg_name VARCHAR(100) NULL, ADD UNIQUE KEY uq_tg (tg_user_id)');
        $log('users: kolom Telegram ditambah');
    }
}

// ---- 4. Kata kunci & aturan warna ----
$n = kw_seed_from_config();
$log($n ? "kata kunci v1 dipindah ke database: $n kata (aktif)" : 'kata kunci: tabel sudah berisi, tidak diubah');
$n = color_seed_defaults();
$log($n ? "aturan warna contoh dibuat: $n frasa" : 'aturan warna: tabel sudah berisi, tidak diubah');

// ---- 5. Warna untuk temuan lama (hanya yang belum pernah diwarnai), tanpa kirim ulang ----
$rules = color_rules_active(true);
$old = $pdo->query("SELECT tweet_id, text, like_count, repost_count, quote_count, found_at FROM findings WHERE color_at IS NULL AND red_sent_at IS NULL AND digest_at IS NULL")->fetchAll();
$up = $pdo->prepare("UPDATE findings SET color = ?, color_reason = ?, color_at = ?, red_sent_at = COALESCE(red_sent_at, ?), digest_at = COALESCE(digest_at, ?) WHERE tweet_id = ?");
$cnt = ['merah' => 0, 'kuning' => 0, 'biasa' => 0];
foreach ($old as $f) {
    $c = color_auto($f, $rules);
    // v1 sudah mengirim semua temuan ke grup: tandai terkirim supaya v2 tidak mengirim/merangkum ulang
    $up->execute([$c['color'], $c['reason'], now_utc(), $f['found_at'], $f['found_at'], $f['tweet_id']]);
    $cnt[$c['color']]++;
}
$log('warna temuan lama: ' . ($old ? "merah {$cnt['merah']}, kuning {$cnt['kuning']}, biasa {$cnt['biasa']} (tidak dikirim ulang)" : 'tidak ada yang perlu diwarnai'));

// ---- 6. Cek panjang query dari kata aktif ----
foreach (kw_query_room() as $t => $r) {
    if ($r['len'] === 0) $log("query $t: kosong (kelompok ini tidak dicari)");
    elseif ($r['left'] < 0) $log("⚠️  query $t: {$r['len']} karakter, MELEWATI batas " . X_QUERY_MAX . ". Kelompok ini dilewati cron sampai koordinator menonaktifkan beberapa kata di halaman Kata kunci.");
    else $log("query $t: {$r['len']} karakter (sisa {$r['left']})");
}

// Folder non-publik
data_dir('archive_dir'); data_dir('backup_dir');
$log('folder arsip & backup siap: ' . data_dir('archive_dir') . ' · ' . data_dir('backup_dir'));
echo "Selesai. Aman dijalankan ulang.\n";
