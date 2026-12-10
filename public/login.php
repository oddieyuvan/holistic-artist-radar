<?php
// Masuk tanpa password (kode + link lewat email): email terdaftar → kode 6 angka + link masuk dikirim ke email.
declare(strict_types=1);
require __DIR__ . '/app_path.php';
require_once APP_ROOT . '/src/bootstrap.php';
require_once APP_ROOT . '/src/auth.php';

ensure_owner();
if (is_logged_in()) { header('Location: ./'); exit; }

$step = !empty($_SESSION['login_email']) ? 'kode' : 'email';
$email = (string)($_SESSION['login_email'] ?? '');
$msg = ''; $err = '';
$wa = preg_replace('/\D/', '', (string)cfg('admin_whatsapp'));

/** Masuk: sesi baru, catat waktu masuk, ke dashboard. */
function finish_login(string $email): never {
    session_regenerate_id(true);
    unset($_SESSION['login_email']);
    $_SESSION['email'] = $email;
    db()->prepare('UPDATE users SET last_login_at = ? WHERE email = ?')->execute([now_utc(), $email]);
    header('Location: ./'); exit;
}

// Link masuk dari email. Dibuka dulu sebagai halaman konfirmasi (GET tidak langsung memakai link),
// supaya pemindai link di aplikasi email tidak menghabiskan link sekali pakai ini.
$linkToken = is_string($_GET['t'] ?? null) ? $_GET['t'] : (is_string($_POST['t'] ?? null) ? $_POST['t'] : '');
$linkEmail = $linkToken !== '' ? login_link_email($linkToken) : null;
if ($linkToken !== '') $step = 'link';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $act = is_string($_POST['act'] ?? null) ? $_POST['act'] : '';

    if ($act === 'ganti') {
        unset($_SESSION['login_email']);
        $step = 'email'; $email = '';
    } elseif (ip_throttled()) {
        $err = 'Terlalu banyak percobaan dari jaringan ini. Coba lagi 15 menit lagi.';
    } elseif ($act === 'link') {
        if ($linkEmail === null || !user_exists($linkEmail)) {
            $err = 'Link masuk sudah tidak berlaku. Minta kode baru.';
        } else {
            db()->prepare('DELETE FROM login_codes WHERE email = ?')->execute([$linkEmail]);
            finish_login($linkEmail);
        }
    } elseif ($act === 'kirim' || $act === 'ulang') {
        $email = $act === 'ulang' ? $email : norm_email(is_string($_POST['email'] ?? null) ? $_POST['email'] : '');
        if (!valid_email($email)) {
            $err = 'Format email belum benar.'; $step = 'email';
        } elseif (!user_exists($email)) {
            $err = 'Email ini belum terdaftar. Minta akses ke koordinator.'; $step = 'email';
        } elseif ($e = login_send_code($email)) {
            $_SESSION['login_email'] = $email; $step = 'kode'; $err = $e;
        } else {
            $_SESSION['login_email'] = $email; $step = 'kode';
            $msg = (cfg('mail')['mode'] ?? '') === 'log'
                ? 'Mode localhost: email tidak benar-benar dikirim. Kode 6 angka dan link masuk ada di file radar-mail.log di folder proyek.'
                : 'Kode 6 angka dan link masuk sudah dikirim ke ' . $email . '. Ketik kodenya di sini, atau klik link di email. Cek juga folder Spam.';
        }
    } elseif ($act === 'masuk' && $step === 'kode') {
        $code = preg_replace('/\D/', '', is_string($_POST['kode'] ?? null) ? $_POST['kode'] : '');
        if (strlen($code) !== 6) {
            $err = 'Ketik 6 angka dari email.';
        } elseif (!user_exists($email)) {
            unset($_SESSION['login_email']); $step = 'email';
            $err = 'Email ini sudah tidak terdaftar. Minta akses ke koordinator.';
        } elseif ($e = login_check_code($email, $code)) {
            $err = $e;
        } else {
            finish_login($email);
        }
    }
}
if ($step === 'link' && $linkEmail === null && !$err) $err = 'Link masuk sudah tidak berlaku atau sudah dipakai. Minta kode baru.';
$waText = 'Halo koordinator, saya tidak bisa masuk ' . app_name() . ($email ? ' (email: ' . $email . ')' : '') . '.';
?><!doctype html>
<html lang="id"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title>Masuk · <?= h(app_name()) ?></title><link rel="stylesheet" href="assets/style.css?v=<?= (int)@filemtime(__DIR__ . '/assets/style.css') ?>"><?= app_head() ?></head>
<body class="login">
<div class="panel login-box">
  <img class="login-wordmark" src="assets/brand/holistic-wordmark-white.png" width="240" height="77" alt="Holistic Ecosystem">
  <h1>Masuk ke <?= h(app_name()) ?></h1>
  <?php if ($step === 'link'): ?>
    <?php if ($linkEmail !== null): ?>
      <p class="hint">Masuk sebagai <strong><?= h($linkEmail) ?></strong>?</p>
      <form method="post" class="login-form">
        <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
        <input type="hidden" name="act" value="link">
        <input type="hidden" name="t" value="<?= h($linkToken) ?>">
        <?php if ($err): ?><p class="err" role="alert"><?= h($err) ?></p><?php endif; ?>
        <button class="btn-primary">Masuk</button>
      </form>
    <?php else: ?>
      <p class="err" role="alert"><?= h($err) ?></p>
      <a class="btn-primary" href="login.php">Minta kode baru</a>
    <?php endif; ?>
  <?php elseif ($step === 'email'): ?>
    <p class="hint">Khusus tim. Masukkan email yang sudah didaftarkan koordinator, nanti kami kirim kode dan link masuk. Tanpa password.</p>
    <form method="post" class="login-form">
      <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
      <input type="hidden" name="act" value="kirim">
      <label>Email<input type="email" name="email" required maxlength="190" autocomplete="email" inputmode="email" placeholder="nama@email.com" value="<?= h($email) ?>" autofocus></label>
      <?php if ($err): ?><p class="err" role="alert"><?= h($err) ?></p><?php endif; ?>
      <button class="btn-primary">Kirim kode masuk</button>
    </form>
  <?php else: ?>
    <p class="hint"><?= $msg ? h($msg) : 'Ketik kode 6 angka yang dikirim ke ' . h($email) . ', atau klik link masuk di email itu.' ?></p>
    <form method="post" class="login-form">
      <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
      <input type="hidden" name="act" value="masuk">
      <label>Kode dari email<input name="kode" required inputmode="numeric" pattern="[0-9 ]{6,7}" maxlength="7" autocomplete="one-time-code" class="code" autofocus></label>
      <?php if ($err): ?><p class="err" role="alert"><?= h($err) ?></p><?php endif; ?>
      <button class="btn-primary">Masuk</button>
    </form>
    <div class="login-links">
      <form method="post"><input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>"><input type="hidden" name="act" value="ulang"><button class="link-btn">Kirim ulang kode</button></form>
      <form method="post"><input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>"><input type="hidden" name="act" value="ganti"><button class="link-btn">Ganti email</button></form>
    </div>
  <?php endif; ?>
  <?php if ($wa): ?>
    <div class="login-help">
      <p>Kode tidak sampai atau tetap tidak bisa masuk?</p>
      <a class="btn-secondary" href="https://wa.me/<?= h($wa) ?>?text=<?= rawurlencode($waText) ?>" target="_blank" rel="noopener">Hubungi koordinator (WhatsApp)</a>
    </div>
  <?php endif; ?>
</div>
</body></html>
