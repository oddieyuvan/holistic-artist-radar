<?php
// Isi App Password Gmail ke config.php tanpa terlihat di layar, lalu kirim email tes ke Admin utama.
//   php cron/set_mail_pass.php
// App Password dibuat di https://myaccount.google.com/apppasswords (16 huruf, BUKAN password Gmail).
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }

$configFile = getenv('RADAR_CONFIG') ?: dirname(__DIR__) . '/config.php';
$src = (string)file_get_contents($configFile);
// Hanya baris 'pass' di dalam blok 'mail' (bukan password database)
// Blok 'mail' bisa ditulis [ ... ] (config.example.php) atau array ( ... ) (config hasil var_export, mis. dari skrip pasang)
const MAIL_BLOCK = "/'mail'\s*=>\s*(?:\[[^\]]*\]|array\s*\([^)]*\))/s";
if (!preg_match(MAIL_BLOCK, $src, $mb) || !preg_match("/'pass'\s*=>\s*'[^']*'/", $mb[0])) { fwrite(STDERR, "Baris 'pass' di config.php tidak ditemukan.\n"); exit(1); }

// Alamat Gmail pengirim (mail.user = mail.from). Ditanyakan kalau masih kosong atau masih contoh dari config.example.php.
$cfgNow = require $configFile;
$curUser = (string)($cfgNow['mail']['user'] ?? '');
$gmail = '';
if ($curUser === '' || str_contains($curUser, 'contoh.com') || in_array('--ganti-email', $argv, true)) {
    $default = (string)($cfgNow['owner_email'] ?? '');
    echo 'Alamat Gmail pengirim' . ($default !== '' ? " [Enter = $default]" : '') . ': ';
    $gmail = strtolower(trim((string)fgets(STDIN)));
    if ($gmail === '') $gmail = strtolower($default);
    if (!filter_var($gmail, FILTER_VALIDATE_EMAIL)) { fwrite(STDERR, "Alamat email tidak valid. Tidak ada yang diubah.\n"); exit(1); }
    echo "App Password nanti harus dibuat dari akun $gmail.\n";
}

echo 'Tempel App Password Gmail (tidak tampil di layar), lalu Enter: ';
system('stty -echo');
$pass = trim((string)fgets(STDIN));
system('stty echo');
echo "\n";
$pass = strtolower(str_replace(' ', '', $pass));
if (!preg_match('/^[a-z]{16}$/', $pass)) { fwrite(STDERR, "App Password harus 16 huruf (spasi boleh). Tidak ada yang diubah.\n"); exit(1); }

$new = preg_replace_callback(MAIL_BLOCK, function ($m) use ($pass, $gmail) {
    $blk = preg_replace("/('pass'\s*=>\s*)'[^']*'/", "\${1}'$pass'", $m[0], 1);
    if ($gmail !== '') {   // Gmail mewajibkan user dan from sama
        $q = var_export($gmail, true);
        $blk = preg_replace("/('user'\s*=>\s*)'[^']*'/", '${1}' . $q, $blk, 1);
        $blk = preg_replace("/('from'\s*=>\s*)'[^']*'/", '${1}' . $q, $blk, 1);
    }
    return preg_replace("/('mode'\s*=>\s*)'log'/", "\${1}'smtp'", $blk, 1);   // email sungguhan, bukan file log
}, $src, 1);   // email sungguhan, bukan file log
file_put_contents($configFile, $new, LOCK_EX);
echo "Tersimpan di config.php (mail.mode = smtp" . ($gmail !== '' ? ", pengirim $gmail" : '') . ").\n";

require_once __DIR__ . '/../src/bootstrap.php';
require_once __DIR__ . '/../src/mailer.php';
$to = (string)cfg('owner_email');
try {
    send_mail($to, 'Tes email ' . app_name(), "Email dari " . app_name() . " sudah bisa dikirim.\nKode masuk akan dikirim dari alamat ini.\n");
    echo "Email tes terkirim ke $to. Cek inbox (dan Spam).\n";
} catch (Throwable $e) {
    fwrite(STDERR, 'Email tes gagal: ' . $e->getMessage() . "\nCek lagi App Password-nya, lalu jalankan ulang.\n");
    exit(1);
}
