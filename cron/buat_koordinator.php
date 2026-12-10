<?php
// Buat (atau naikkan) akun KOORDINATOR dari server, mis. koordinator pertama:
//   php cron/buat_koordinator.php nama@email.com "Nama Tampil"
// Login tetap tanpa password: kode 6 angka dikirim ke email itu.
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
require_once __DIR__ . '/../src/bootstrap.php';

$email = strtolower(trim((string)($argv[1] ?? '')));
$name = mb_substr(trim((string)($argv[2] ?? '')), 0, 60);
if (strlen($email) > 190 || !filter_var($email, FILTER_VALIDATE_EMAIL)) { fwrite(STDERR, "Pakai: php cron/buat_koordinator.php nama@email.com \"Nama\"\n"); exit(1); }
$s = db()->prepare('SELECT role FROM users WHERE email = ?'); $s->execute([$email]);
$role = $s->fetchColumn();
if ($role === false) {
    db()->prepare("INSERT INTO users (email, name, role, created_at) VALUES (?, ?, 'koordinator', ?)")->execute([$email, $name, now_utc()]);
    echo "Koordinator $email dibuat.\n";
} else {
    db()->prepare("UPDATE users SET role = 'koordinator'" . ($name !== '' ? ', name = ?' : '') . ' WHERE email = ?')->execute($name !== '' ? [$name, $email] : [$email]);
    echo "$email sekarang koordinator" . ($role === 'koordinator' ? ' (sudah sebelumnya)' : '') . ".\n";
}
log_activity('CLI server', 'akun_koordinator', 'akun:' . $email, $name);
