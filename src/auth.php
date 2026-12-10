<?php
declare(strict_types=1);
require_once __DIR__ . '/mailer.php';

// Login tanpa password: email terdaftar → kode 6 angka dikirim ke email → masuk.
// Hanya email yang didaftarkan koordinator (tabel users) yang bisa masuk.

const LOGIN_CODE_TTL      = 600;  // kode berlaku 10 menit
const LOGIN_CODE_TRIES    = 5;    // maks. salah ketik per kode
const LOGIN_CODE_COOLDOWN = 60;   // jeda minimal antar permintaan kode per email
const SESSION_DAYS        = 30;

$https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
ini_set('session.use_strict_mode', '1');
ini_set('session.gc_maxlifetime', (string)(60 * 60 * 24 * SESSION_DAYS));
// Folder sesi khusus instalasi ini. Tanpa ini, sesi tersimpan di folder sementara bersama aplikasi lain
// (di localhost: sesi dari server tes ikut terbaca, sehingga dashboard terbuka tanpa login).
$sessDir = sys_get_temp_dir() . '/artist_radar_sess_' . substr(hash('sha256', APP_ROOT_DIR . '|' . app_secret()), 0, 16);
if (!is_dir($sessDir)) @mkdir($sessDir, 0700, true);
session_save_path($sessDir);
session_name('aradar_sess');
session_set_cookie_params(['lifetime' => 60 * 60 * 24 * SESSION_DAYS, 'path' => '/', 'httponly' => true, 'secure' => $https, 'samesite' => 'Lax']);
session_start();

// Tidak boleh dibingkai situs lain (cegah clickjacking tombol status), tidak di-cache, tidak bocor referrer.
header('X-Frame-Options: DENY');
header("Content-Security-Policy: frame-ancestors 'none'");
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');
header('Cache-Control: no-store');

function norm_email(string $e): string { return strtolower(trim($e)); }
function valid_email(string $e): bool { return strlen($e) <= 190 && filter_var($e, FILTER_VALIDATE_EMAIL) !== false; }

/** Data user yang sedang login (dicek ulang ke database tiap permintaan, supaya email yang dihapus langsung keluar). */
function current_user(): ?array {
    static $u = false;
    if ($u !== false) return $u;
    $u = null;
    if (empty($_SESSION['email'])) return null;
    $s = db()->prepare('SELECT email, name, role, tg_user_id, tg_name FROM users WHERE email = ?');
    $s->execute([$_SESSION['email']]);
    $row = $s->fetch();
    if (!$row) { $_SESSION = []; session_regenerate_id(true); return null; }
    return $u = $row;
}
function is_logged_in(): bool { return current_user() !== null; }
/** Koordinator: semua hak member + kata kunci, aturan warna, akun, log, ekspor. */
function is_koordinator(): bool { return (current_user()['role'] ?? '') === 'koordinator'; }
function is_admin(): bool { return is_koordinator(); }   // nama lama v1
function user_label(): string { $u = current_user(); return $u ? ($u['name'] ?: $u['email']) : 'Tim'; }

function require_login(): void {
    if (!is_logged_in()) { header('Location: login.php'); exit; }
}
function require_koordinator(): void {
    require_login();
    if (!is_koordinator()) { http_response_code(403); exit('Hanya koordinator.'); }
}
function require_admin(): void { require_koordinator(); }

/** Label pelaku untuk log aktivitas: "Nama <email>". */
function actor_label(): string { $u = current_user(); return $u ? (($u['name'] ? $u['name'] . ' ' : '') . '<' . $u['email'] . '>') : '?'; }

function csrf_token(): string {
    if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(16));
    return $_SESSION['csrf'];
}
function csrf_check(): void {
    $t = $_POST['csrf'] ?? '';
    if (!is_string($t) || !hash_equals($_SESSION['csrf'] ?? '', $t)) { http_response_code(400); exit('Sesi kedaluwarsa, muat ulang halaman.'); }
}

/** Koordinator utama dari config (owner_email) selalu ada dan selalu koordinator. */
function ensure_owner(): void {
    $owner = norm_email((string)cfg('owner_email'));
    if (!valid_email($owner)) return;
    $s = db()->prepare('SELECT role FROM users WHERE email = ?');
    $s->execute([$owner]);
    $role = $s->fetchColumn();
    if ($role === false) db()->prepare("INSERT INTO users (email, name, role, created_at) VALUES (?, '', 'koordinator', ?)")->execute([$owner, now_utc()]);
    elseif ($role !== 'koordinator') db()->prepare("UPDATE users SET role = 'koordinator' WHERE email = ?")->execute([$owner]);
}

function user_exists(string $email): bool {
    $s = db()->prepare('SELECT 1 FROM users WHERE email = ?');
    $s->execute([$email]);
    return (bool)$s->fetchColumn();
}

function link_hash(string $token): string { return hash_hmac('sha256', 'link|' . $token, app_secret()); }
function login_link_url(string $token): string { return rtrim((string)cfg('dashboard_url'), '/') . '/login.php?t=' . $token; }

/** Email pemilik token link masuk yang masih berlaku, atau null. */
function login_link_email(string $token): ?string {
    if (!preg_match('/^[0-9a-f]{48}$/', $token)) return null;
    $s = db()->prepare('SELECT email, expires_at FROM login_codes WHERE link_hash = ?');
    $s->execute([link_hash($token)]);
    $r = $s->fetch();
    if (!$r || strtotime($r['expires_at'] . ' UTC') < time()) return null;
    return $r['email'];
}

function code_hash(string $email, string $code): string { return hash_hmac('sha256', $email . '|' . $code, app_secret()); }

/**
 * Buat dan kirim kode masuk. Mengembalikan null kalau terkirim, atau pesan untuk pengguna.
 * Pemanggil sudah memastikan email terdaftar.
 */
function login_send_code(string $email): ?string {
    $s = db()->prepare('SELECT created_at FROM login_codes WHERE email = ?');
    $s->execute([$email]);
    $last = $s->fetchColumn();
    if ($last && time() - strtotime($last . ' UTC') < LOGIN_CODE_COOLDOWN) {
        return 'Kode baru saja dikirim. Tunggu sekitar 1 menit sebelum minta kode lagi.';
    }
    $code = str_pad((string)random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    $token = bin2hex(random_bytes(24));   // untuk link masuk di email
    db()->prepare('DELETE FROM login_codes WHERE email = ?')->execute([$email]);
    db()->prepare('INSERT INTO login_codes (email, code_hash, link_hash, expires_at, attempts, created_at) VALUES (?, ?, ?, ?, 0, ?)')
        ->execute([$email, code_hash($email, $code), link_hash($token), gmdate('Y-m-d H:i:s', time() + LOGIN_CODE_TTL), now_utc()]);
    try {
        send_mail($email, "Kode masuk " . app_name() . ": $code",
            "Kode masuk " . app_name() . " kamu:\n\n    $code\n\nAtau klik link ini untuk langsung masuk:\n" . login_link_url($token)
            . "\n\nKode dan link berlaku 10 menit dan hanya bisa dipakai sekali. Kalau kamu tidak sedang masuk, abaikan email ini.\n");
    } catch (Throwable $e) {
        db()->prepare('DELETE FROM login_codes WHERE email = ?')->execute([$email]);
        error_log('Kirim kode gagal: ' . $e->getMessage());
        return 'Kode belum bisa dikirim. Coba lagi sebentar lagi, atau hubungi koordinator.';
    }
    return null;
}

/** Cek kode. Mengembalikan null kalau benar (dan kode dihapus), atau pesan kesalahan. */
function login_check_code(string $email, string $code): ?string {
    $s = db()->prepare('SELECT code_hash, expires_at, attempts FROM login_codes WHERE email = ?');
    $s->execute([$email]);
    $r = $s->fetch();
    if (!$r || strtotime($r['expires_at'] . ' UTC') < time()) return 'Kode sudah kedaluwarsa. Minta kode baru.';
    if ((int)$r['attempts'] >= LOGIN_CODE_TRIES) return 'Terlalu banyak salah. Minta kode baru.';
    if (!hash_equals($r['code_hash'], code_hash($email, $code))) {
        db()->prepare('UPDATE login_codes SET attempts = attempts + 1 WHERE email = ?')->execute([$email]);
        return 'Kode salah. Cek lagi angka di email.';
    }
    db()->prepare('DELETE FROM login_codes WHERE email = ?')->execute([$email]);
    return null;
}

/** Batas permintaan per IP: maks. 20 per 15 menit (minta kode + coba kode). */
function ip_throttled(): bool {
    $k = 'login_' . substr(hash('sha256', $_SERVER['REMOTE_ADDR'] ?? ''), 0, 20);
    $v = state_get($k);
    [$n, $since] = $v ? array_map('intval', explode('|', $v)) : [0, 0];
    if (time() - $since >= 900) { $n = 0; $since = time(); }
    state_set($k, ($n + 1) . '|' . $since);
    return $n + 1 > 20;
}
