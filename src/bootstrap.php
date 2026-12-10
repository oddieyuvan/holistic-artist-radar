<?php
declare(strict_types=1);

// RADAR_CONFIG hanya dipakai skrip tes lokal (CLI). Di server, config.php selalu di folder proyek.
$cfgFile = (in_array(PHP_SAPI, ['cli', 'cli-server'], true) && getenv('RADAR_CONFIG')) ? getenv('RADAR_CONFIG') : __DIR__ . '/../config.php';
if (!is_file($cfgFile)) {
    http_response_code(500);
    exit("config.php belum dibuat. Salin dari config.example.php.\n");
}
$CFG = require $cfgFile;
date_default_timezone_set('UTC'); // semua tanggal di DB disimpan UTC

function cfg(string $key) { global $CFG; return $CFG[$key] ?? null; }
/** Nama aplikasi di judul, header, email, dan Telegram (config 'app_name'). */
function app_name(): string { $n = cfg('app_name'); return is_string($n) && trim($n) !== '' ? trim($n) : 'Holistic Artist Radar'; }

define('APP_ROOT_DIR', dirname(__DIR__));

/**
 * Ubah satu nilai teks di config.php (dipakai skrip CLI pengisian kunci). Nilai lama di baris yang sama diganti;
 * kalau kuncinya belum ada, ditambahkan di akhir. File baru diuji dulu (harus bisa dimuat), baru menggantikan yang lama.
 */
function config_set_string(string $key, string $value): void {
    global $cfgFile, $CFG;
    if (!preg_match('/^[a-z0-9_]+$/', $key)) throw new InvalidArgumentException('Nama kunci tidak valid.');
    $src = (string)file_get_contents($cfgFile);
    $lit = var_export($value, true);
    $pat = "/^([ \t]*'" . $key . "'\s*=>\s*)'(?:[^'\\\\]|\\\\.)*'/m";
    if (preg_match($pat, $src)) {
        $new = preg_replace_callback($pat, fn($m) => $m[1] . $lit, $src, 1);
    } else {
        $i = strrpos(rtrim($src), '];');
        if ($i === false) throw new RuntimeException('Format config.php tidak dikenali.');
        $new = substr($src, 0, $i) . "    '$key' => $lit,\n" . substr($src, $i);
    }
    $tmp = $cfgFile . '.baru';
    file_put_contents($tmp, $new, LOCK_EX);
    try { $arr = include $tmp; } catch (Throwable $e) { $arr = null; }
    if (!is_array($arr) || ($arr[$key] ?? null) !== $value) { @unlink($tmp); throw new RuntimeException('Gagal menulis config.php (tidak ada yang diubah).'); }
    @unlink($tmp);
    // Tulis ke file yang sama (bukan rename), supaya pemilik/grup/izin config.php tidak berubah (web server tetap bisa membaca)
    if (file_put_contents($cfgFile, $new, LOCK_EX) !== strlen($new)) throw new RuntimeException('Gagal menulis config.php.');
    $CFG[$key] = $value;
}

/** Rahasia aplikasi (untuk hash kode login dan folder sesi). Wajib diisi di config.php, min. 32 karakter. */
function app_secret(): string {
    $s = (string)cfg('app_secret');
    if (strlen($s) < 32 || str_contains($s, 'GANTI')) {
        http_response_code(500);
        exit("Isi 'app_secret' di config.php (min. 32 karakter acak).\n");
    }
    return $s;
}

function db(): PDO {
    static $pdo = null;
    if ($pdo === null) {
        $d = cfg('db');
        $opt = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC];
        if (($d['driver'] ?? 'mysql') === 'sqlite') {          // khusus tes lokal
            $pdo = new PDO('sqlite:' . $d['path'], null, null, $opt);
            $pdo->exec('PRAGMA busy_timeout = 5000');
        } else {
            // FOUND_ROWS: UPDATE yang nilainya sama tetap dihitung "cocok" (dipakai state_set/usage_add)
            $opt[PDO::MYSQL_ATTR_FOUND_ROWS] = true;
            $pdo = new PDO("mysql:host={$d['host']};dbname={$d['name']};charset=utf8mb4", $d['user'], $d['pass'], $opt);
            $pdo->exec("SET time_zone = '+00:00'");
        }
    }
    return $pdo;
}

function state_get(string $k): ?string {
    $s = db()->prepare('SELECT v FROM app_state WHERE k = ?');
    $s->execute([$k]);
    $v = $s->fetchColumn();
    return $v === false ? null : $v;
}

function state_set(string $k, ?string $v): void {
    $u = db()->prepare('UPDATE app_state SET v = ? WHERE k = ?');
    $u->execute([$v, $k]);
    if ($u->rowCount() === 0) db()->prepare('INSERT INTO app_state (k, v) VALUES (?, ?)')->execute([$k, $v]);
}

function now_utc(): string { return gmdate('Y-m-d H:i:s'); }

/** Waktu UTC N detik lalu, untuk dipakai sebagai parameter query (portabel, tanpa INTERVAL). */
function ago_utc(int $seconds): string { return gmdate('Y-m-d H:i:s', time() - $seconds); }

/** UTC 'Y-m-d H:i:s' → DateTime di zona lokal (WIB) */
function to_local(string $utc): DateTime {
    $d = new DateTime($utc, new DateTimeZone('UTC'));
    $d->setTimezone(new DateTimeZone(cfg('timezone')));
    return $d;
}

function h(?string $s): string { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }

/** Kondisi SQL "tweet_id > ?" secara numerik tanpa CAST (id X selalu angka, bisa beda panjang). */
function sql_id_gt(): string { return '(LENGTH(tweet_id) > LENGTH(?) OR (LENGTH(tweet_id) = LENGTH(?) AND tweet_id > ?))'; }

function http_json(string $method, string $url, array $headers = [], ?array $body = null, int $timeout = 20): array {
    // Seam untuk tes lokal: tes mendefinisikan $GLOBALS['HTTP_MOCK'] lewat auto_prepend_file. Tidak dipakai di server.
    if (isset($GLOBALS['HTTP_MOCK']) && is_callable($GLOBALS['HTTP_MOCK'])) {
        return ($GLOBALS['HTTP_MOCK'])($method, $url, $headers, $body);
    }
    $ch = curl_init($url);
    $h = $headers;
    $opts = [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => $timeout, CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_CUSTOMREQUEST => $method];
    if ($body !== null) {
        $h[] = 'Content-Type: application/json';
        $opts[CURLOPT_POSTFIELDS] = json_encode($body, JSON_UNESCAPED_UNICODE);
    }
    $opts[CURLOPT_HTTPHEADER] = $h;
    curl_setopt_array($ch, $opts);
    $raw = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    if ($raw === false) throw new RuntimeException("HTTP gagal: $err");
    $json = json_decode($raw, true);
    return ['code' => $code, 'json' => is_array($json) ? $json : null, 'raw' => $raw];
}

/** Teks yang mengandung salah satu hidden_terms (tidak ditampilkan di luar isi post). */
function term_hidden(string $term): bool {
    foreach ((array)cfg('hidden_terms') as $h) {
        $h = mb_strtolower(trim((string)$h));
        if ($h !== '' && str_contains(mb_strtolower($term), $h)) return true;
    }
    return false;
}

/**
 * Label kata kunci untuk DITAMPILKAN (dashboard, Telegram, Claude, ekspor): kata yang mengandung hidden_terms
 * dibuang, "balasan ke @akun" yang tersamar jadi "balasan ke akun pantauan". Kolom matched di database tetap utuh.
 */
function matched_display(?string $matched): ?string {
    $out = [];
    foreach (array_filter(array_map('trim', explode(',', (string)$matched))) as $m) {
        if (str_starts_with($m, 'balasan ke ')) { $out[] = term_hidden($m) ? 'balasan ke akun pantauan' : $m; continue; }
        if (!term_hidden($m)) $out[] = $m;
    }
    $out = array_values(array_unique($out));
    return $out ? implode(', ', $out) : null;
}

/** Nama akun untuk label: akun yang namanya mengandung hidden_terms ditampilkan sebagai "akun pantauan". */
function handle_label(?string $u): string {
    $u = (string)$u;
    if ($u === '') return '@?';
    return term_hidden($u) ? 'akun pantauan' : '@' . $u;
}
function name_label(?string $n): string { $n = (string)$n; return $n !== '' && term_hidden($n) ? 'Akun pantauan' : $n; }
/** Link post tanpa nama akun di URL. */
function post_url(string $id): string { return 'https://x.com/i/status/' . $id; }

/** Tag <head> bersama: ikon, manifest, dan tampilan app saat ditambahkan ke layar utama HP. */
function app_head(): string {
    return '<link rel="icon" type="image/png" sizes="32x32" href="assets/icons/favicon-32.png">'
        . '<link rel="apple-touch-icon" href="assets/icons/apple-touch-icon.png">'
        . '<link rel="manifest" href="manifest.json">'
        . '<meta name="theme-color" content="#0C0C0D">'
        . '<meta name="mobile-web-app-capable" content="yes"><meta name="apple-mobile-web-app-capable" content="yes">'
        . '<meta name="apple-mobile-web-app-title" content="' . h(app_name()) . '">'
        . '<meta name="apple-mobile-web-app-status-bar-style" content="black">';
}

// =====================================================================
// v2: helper bersama
// =====================================================================

const COLOR_LABEL   = ['merah' => 'Merah', 'kuning' => 'Kuning', 'biasa' => 'Biasa'];
const COLOR_RANK    = ['biasa' => 0, 'kuning' => 1, 'merah' => 2];
const COLOR_EMOJI   = ['merah' => '🔴', 'kuning' => '🟡', 'biasa' => '⚪'];
const TINDAKAN_LABEL = ['klarifikasi' => 'Klarifikasi', 'report_x' => 'Report ke X', 'pengacara' => 'Diteruskan ke pengacara', 'didiamkan' => 'Didiamkan'];
const HASIL_LABEL    = ['post_dihapus' => 'Post dihapus', 'report_diterima' => 'Report diterima', 'tidak_berubah' => 'Tidak ada perubahan', 'belum_diketahui' => 'Belum diketahui'];
const ROLE_LABEL     = ['koordinator' => 'Koordinator', 'member' => 'Member'];

function db_driver(): string { return ((cfg('db')['driver'] ?? 'mysql') === 'sqlite') ? 'sqlite' : 'mysql'; }

/** Folder non-publik (arsip bukti, backup). Default di dalam folder proyek, yang sudah di luar public_html. */
function data_dir(string $key): string {
    $default = ['archive_dir' => APP_ROOT_DIR . '/arsip', 'backup_dir' => APP_ROOT_DIR . '/cadangan/db'][$key];
    $d = rtrim((string)(cfg($key) ?: $default), '/');
    // Arsip ditulis cron dan web (grup www-data) → 2770; backup hanya cron → 0700
    if (!is_dir($d)) { @mkdir($d, $key === 'archive_dir' ? 02770 : 0700, true); @chmod($d, $key === 'archive_dir' ? 02770 : 0700); }
    // Pengaman tambahan kalau folder ini suatu saat ikut terbuka di web
    if (is_dir($d) && !is_file("$d/.htaccess")) @file_put_contents("$d/.htaccess", "Require all denied\n");
    return $d;
}

/** Link absolut ke halaman dashboard, mis. dash_url('detail.php?id=1'). */
function dash_url(string $path = ''): string { return rtrim((string)cfg('dashboard_url'), '/') . '/' . ltrim($path, '/'); }
function detail_url(string $id): string { return dash_url('detail.php?id=' . rawurlencode($id)); }

/** Catat aktivitas: siapa mengubah apa dan kapan. Gagal mencatat tidak boleh menggagalkan aksi utamanya. */
function log_activity(string $actor, string $action, ?string $target = null, ?string $detail = null): void {
    try {
        db()->prepare('INSERT INTO activity_log (at, actor, action, target, detail) VALUES (?, ?, ?, ?, ?)')
            ->execute([now_utc(), mb_substr($actor, 0, 190), mb_substr($action, 0, 40), $target === null ? null : mb_substr($target, 0, 100),
                $detail === null ? null : mb_substr($detail, 0, 1000)]);
    } catch (Throwable $e) { error_log('log_activity: ' . $e->getMessage()); }
}

/** GET biner (gambar). Hanya untuk unduhan arsip; bukan X API, tidak ada biaya. */
function http_raw(string $url, int $maxBytes = 15_000_000, int $timeout = 30): array {
    if (isset($GLOBALS['HTTP_MOCK']) && is_callable($GLOBALS['HTTP_MOCK'])) {
        $r = ($GLOBALS['HTTP_MOCK'])('GET', $url, [], null);
        return ['code' => $r['code'], 'body' => (string)$r['raw'], 'type' => $r['type'] ?? ''];
    }
    $ch = curl_init($url);
    $buf = '';
    curl_setopt_array($ch, [CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => $timeout, CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_WRITEFUNCTION => function ($ch, $chunk) use (&$buf, $maxBytes) {
            $buf .= $chunk;
            return strlen($buf) > $maxBytes ? 0 : strlen($chunk);   // 0 = hentikan unduhan
        }]);
    $ok = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $type = (string)curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
    if ($ok === false) throw new RuntimeException('Unduh gagal: ' . curl_error($ch));
    return ['code' => $code, 'body' => $buf, 'type' => $type];
}

/** POST multipart (kirim file ke Telegram). */
function http_multipart(string $url, array $fields, string $fileField, string $filePath, int $timeout = 120): array {
    if (isset($GLOBALS['HTTP_MOCK']) && is_callable($GLOBALS['HTTP_MOCK'])) {
        return ($GLOBALS['HTTP_MOCK'])('POST', $url, [], $fields + ['_file' => [$fileField => $filePath]]);
    }
    $ch = curl_init($url);
    $fields[$fileField] = new CURLFile($filePath);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => $timeout, CURLOPT_POST => true, CURLOPT_POSTFIELDS => $fields]);
    $raw = curl_exec($ch);
    if ($raw === false) throw new RuntimeException('HTTP gagal: ' . curl_error($ch));
    $json = json_decode((string)$raw, true);
    return ['code' => (int)curl_getinfo($ch, CURLINFO_HTTP_CODE), 'json' => is_array($json) ? $json : null, 'raw' => (string)$raw];
}

/** Hentikan respons ke klien (webhook/web) lalu lanjut bekerja di belakang, kalau server mendukung. */
function finish_response(): void {
    ignore_user_abort(true);
    if (function_exists('fastcgi_finish_request')) { fastcgi_finish_request(); return; }
    if (function_exists('litespeed_finish_request')) { litespeed_finish_request(); return; }   // Hostinger (LiteSpeed)
    @ob_end_flush(); @flush();
}
