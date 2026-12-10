<?php
// Preview lokal Holistic Artist Radar, tanpa kunci API dan tanpa MySQL.
//   php tools/preview.php            → siapkan folder preview/ lalu jalankan dashboard di http://127.0.0.1:8090
//   php tools/preview.php --reset    → hapus database preview dan mulai dari awal
//   php tools/preview.php --kosong   → database tanpa data contoh (hanya kata kunci dan aturan warna awal)
// Login: email admin@preview.local, kodenya ditulis ke preview/mail.log (tidak ada email yang dikirim).
// X, Telegram, dan Claude tidak dihubungi. Folder preview/ tidak ikut di-commit.
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit;

$ROOT = dirname(__DIR__);
$DIR  = "$ROOT/preview";
$DB   = "$DIR/radar.sqlite";
$PORT = (int)(getenv('PORT') ?: 8090);
$EMAIL = 'admin@preview.local';

foreach (['pdo_sqlite', 'mbstring', 'curl'] as $ext) {
    if (!extension_loaded($ext)) { fwrite(STDERR, "Ekstensi PHP '$ext' belum aktif.\n"); exit(1); }
}
if (in_array('--reset', $argv, true) || in_array('--kosong', $argv, true)) @unlink($DB);
@mkdir($DIR, 0700, true);

$cfg = require "$ROOT/config.example.php";
$cfg['db'] = ['driver' => 'sqlite', 'path' => $DB];
$cfg['dashboard_url'] = "http://127.0.0.1:$PORT/";
$cfg['app_secret'] = hash('sha256', $DIR . 'preview');
$cfg['owner_email'] = $EMAIL;
$cfg['mail'] = ['mode' => 'log', 'log_file' => "$DIR/mail.log", 'from_name' => 'Holistic Artist Radar'];
$cfg['archive_dir'] = "$DIR/arsip";
$cfg['backup_dir'] = "$DIR/backup";
$cfg['backup_method'] = 'php';
// Preview tidak menghubungi layanan luar
$cfg['x_bearer'] = 'preview';
$cfg['tg_token'] = 'preview';
$cfg['anthropic_api_key'] = 'GANTI';
file_put_contents("$DIR/config.php", '<?php return ' . var_export($cfg, true) . ';');

if (!is_file($DB)) {
    $pdo = new PDO("sqlite:$DB", null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $pdo->exec((string)file_get_contents("$ROOT/schema.sqlite.sql"));
    if (!in_array('--kosong', $argv, true)) {
        // data/data-awal.sql ditulis untuk MySQL, tetapi INSERT-nya juga diterima SQLite
        $sql = (string)file_get_contents("$ROOT/data/data-awal.sql");
        $n = 0;
        foreach (preg_split('/;\s*\n/', $sql) as $stmt) {
            $stmt = trim(preg_replace('/^\s*--.*$/m', '', $stmt));
            if ($stmt === '' || stripos($stmt, 'SET NAMES') === 0) continue;
            $stmt = str_replace("\\'", "''", $stmt);
            try { $pdo->exec($stmt); $n++; } catch (PDOException $e) { fwrite(STDERR, 'Lewati satu baris data: ' . $e->getMessage() . "\n"); }
        }
        // Geser tanggal supaya temuan terbaru terlihat "hari ini" di kartu 24 jam
        $max = $pdo->query('SELECT MAX(found_at) FROM findings')->fetchColumn();
        if ($max) {
            $shift = time() - strtotime($max . ' UTC') - 1800;
            foreach (['created_at', 'found_at', 'status_at', 'color_at', 'tindakan_at'] as $col) {
                $pdo->exec("UPDATE findings SET $col = datetime($col, '+$shift seconds') WHERE $col IS NOT NULL");
            }
            $pdo->exec("UPDATE findings SET status = 'baru' WHERE found_at > datetime('now', '-6 hours') AND status <> 'baru' AND tindakan IS NULL AND (tweet_id % 3) = 0");
        }
        echo "Data contoh dimuat ($n baris).\n";
    }
    $env = 'RADAR_CONFIG=' . escapeshellarg("$DIR/config.php");
    passthru("$env " . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg("$ROOT/cron/migrate_v2.php") . ' > ' . escapeshellarg("$DIR/migrate.log") . ' 2>&1');
}

putenv("RADAR_CONFIG=$DIR/config.php");
echo "\nHolistic Artist Radar (preview): http://127.0.0.1:$PORT/\n";
echo "Login: $EMAIL, lalu buka preview/mail.log untuk kodenya.\n";
echo "Berhenti: tekan Ctrl+C.\n\n";
passthru(escapeshellarg(PHP_BINARY) . " -S 127.0.0.1:$PORT -t " . escapeshellarg("$ROOT/public"));
