<?php
// Backup database MINGGUAN (Minggu 03.00 WIB):  0 20 * * 6  php /home/USER/radar-jruhub/cron/backup.php
// File terkompresi ke folder non-publik backup_dir (default <proyek>/cadangan/db), menyimpan 8 backup terakhir.
// Pakai mysqldump kalau tersedia; kalau tidak (shared hosting tanpa exec/mysqldump), ekspor lewat PHP.
// Opsional: kirim file ke chat PRIBADI koordinator utama (backup_send_to_owner + tg_owner_chat_id), bukan ke grup.
// Gagal → laporan ke grup.
//   php cron/backup.php            → backup + rotasi
//   php cron/backup.php --php      → paksa ekspor lewat PHP
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
require_once __DIR__ . '/../src/bootstrap.php';
require_once __DIR__ . '/../src/telegram.php';

const BACKUP_KEEP = 8;

function can_exec(): bool {
    if (!function_exists('proc_open')) return false;
    $dis = array_map('trim', explode(',', (string)ini_get('disable_functions')));
    return !in_array('proc_open', $dis, true);
}

function mysqldump_path(): ?string {
    if (!can_exec()) return null;
    foreach (['/usr/bin/mysqldump', '/usr/local/bin/mysqldump', '/usr/bin/mariadb-dump'] as $p) if (is_executable($p)) return $p;
    return null;
}

/** mysqldump | gzip. Mengembalikan null kalau berhasil, atau pesan galat. */
function backup_mysqldump(string $bin, string $file): ?string {
    $d = cfg('db');
    $cmd = escapeshellarg($bin) . ' --single-transaction --no-tablespaces --default-character-set=utf8mb4 -h ' . escapeshellarg($d['host']) . ' -u ' . escapeshellarg($d['user'])
         . ' ' . escapeshellarg($d['name']) . ' | gzip > ' . escapeshellarg($file) . '; exit ${PIPESTATUS[0]}';
    $proc = proc_open(['bash', '-c', $cmd], [2 => ['pipe', 'w']], $pipes, null, ['MYSQL_PWD' => $d['pass'], 'PATH' => '/usr/bin:/bin:/usr/local/bin']);
    if (!is_resource($proc)) return 'proc_open gagal';
    $err = stream_get_contents($pipes[2]);
    $code = proc_close($proc);
    return $code === 0 ? null : "mysqldump keluar dengan kode $code: " . trim((string)$err);
}

/** Ekspor SQL lewat PHP (tanpa exec): struktur + isi semua tabel, gzip. */
function backup_php(string $file): void {
    $pdo = db();
    $sqlite = db_driver() === 'sqlite';
    $gz = gzopen($file, 'wb6');
    if (!$gz) throw new RuntimeException('File backup tidak bisa dibuat.');
    gzwrite($gz, "-- Backup " . app_name() . " " . gmdate('Y-m-d H:i:s') . " UTC (ekspor PHP, " . ($sqlite ? 'SQLite' : 'MySQL') . ")\n");
    if (!$sqlite) gzwrite($gz, "SET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS=0;\n");
    $tables = $sqlite
        ? $pdo->query("SELECT name, sql FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%' ORDER BY name")->fetchAll(PDO::FETCH_KEY_PAIR)
        : array_fill_keys($pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN), null);
    foreach ($tables as $t => $create) {
        $q = $sqlite ? '"' . str_replace('"', '""', $t) . '"' : '`' . str_replace('`', '``', $t) . '`';
        if (!$sqlite) $create = $pdo->query("SHOW CREATE TABLE $q")->fetch(PDO::FETCH_NUM)[1];
        gzwrite($gz, "\nDROP TABLE IF EXISTS $q;\n$create;\n");
        $st = $pdo->query("SELECT * FROM $q");
        $batch = [];
        while ($row = $st->fetch(PDO::FETCH_NUM)) {
            $batch[] = '(' . implode(',', array_map(fn($v) => $v === null ? 'NULL' : $pdo->quote((string)$v), $row)) . ')';
            if (count($batch) >= 200) { gzwrite($gz, "INSERT INTO $q VALUES\n" . implode(",\n", $batch) . ";\n"); $batch = []; }
        }
        if ($batch) gzwrite($gz, "INSERT INTO $q VALUES\n" . implode(",\n", $batch) . ";\n");
    }
    if (!$sqlite) gzwrite($gz, "SET FOREIGN_KEY_CHECKS=1;\n");
    gzclose($gz);
}

/** Simpan hanya BACKUP_KEEP file terbaru. Mengembalikan daftar file yang dihapus. */
function backup_rotate(string $dir): array {
    $files = glob("$dir/radar-*.sql.gz") ?: [];
    rsort($files);   // nama berisi tanggal → urut terbaru dulu
    $old = array_slice($files, BACKUP_KEEP);
    foreach ($old as $f) @unlink($f);
    return $old;
}

$dir = data_dir('backup_dir');
$file = $dir . '/radar-' . gmdate('Ymd-His') . '.sql.gz';
$forcePhp = in_array('--php', $argv, true) || cfg('backup_method') === 'php';
try {
    $how = 'PHP';
    $bin = (!$forcePhp && db_driver() === 'mysql') ? mysqldump_path() : null;
    if ($bin) {
        $err = backup_mysqldump($bin, $file);
        if ($err === null) $how = 'mysqldump';
        else { error_log("mysqldump gagal, pakai ekspor PHP: $err"); @unlink($file); backup_php($file); }
    } else {
        backup_php($file);
    }
    clearstatcache();
    if (!is_file($file) || filesize($file) < 50) throw new RuntimeException('File backup kosong.');
    // Uji cepat: file gzip bisa dibaca
    $h = gzopen($file, 'rb'); $head = gzread($h, 64); gzclose($h);
    if ($head === '' || $head === false) throw new RuntimeException('File backup rusak (gzip tidak terbaca).');
    @chmod($file, 0600);
    $created = true;
    $removed = backup_rotate($dir);
    echo gmdate('Y-m-d H:i') . " UTC backup OK ($how): $file (" . filesize($file) . ' byte)' . ($removed ? ', ' . count($removed) . ' backup lama dihapus' : '') . "\n";
    state_set('backup_last', gmdate('Y-m-d H:i:s') . '|' . basename($file) . '|' . filesize($file));

    // Opsional: kirim ke chat pribadi koordinator utama (BUKAN grup)
    $owner = (string)(cfg('tg_owner_chat_id') ?? '');
    if (cfg('backup_send_to_owner') && $owner !== '' && $owner !== (string)cfg('tg_chat_id') && !str_starts_with($owner, '-')) {
        if (filesize($file) > 49 * 1024 * 1024) {
            tg_text('Backup minggu ini lebih dari 49 MB, tidak dikirim lewat Telegram. File ada di server: ' . h(basename($file)), $owner);
        } else {
            $r = http_multipart('https://api.telegram.org/bot' . cfg('tg_token') . '/sendDocument',
                ['chat_id' => $owner, 'caption' => 'Backup database ' . app_name() . ' ' . gmdate('Y-m-d') . ' (' . $how . '). Simpan di tempat aman.'],
                'document', $file);
            if (!($r['json']['ok'] ?? false)) throw new RuntimeException('Backup dibuat, tapi kirim ke chat pribadi gagal: ' . substr((string)$r['raw'], 0, 200));
            echo "Dikirim ke chat pribadi koordinator.\n";
        }
    }
} catch (Throwable $e) {
    if (empty($created)) @unlink($file);   // file setengah jadi tidak ikut dirotasi
    fwrite(STDERR, 'Backup gagal: ' . $e->getMessage() . "\n");
    try { tg_text('⚠️ <b>Backup database gagal</b>: ' . h(cut($e->getMessage(), 300)) . "\nCek server secepatnya."); } catch (Throwable $_) {}
    exit(1);
}
