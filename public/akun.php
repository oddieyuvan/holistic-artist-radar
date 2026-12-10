<?php
// Tautkan akun Telegram (opsional): tombol yang ditekan di grup tercatat atas nama akun web ini.
declare(strict_types=1);
require __DIR__ . '/app_path.php';
require_once APP_ROOT . '/src/bootstrap.php';
require_once APP_ROOT . '/src/auth.php';
require_once APP_ROOT . '/src/telegram.php';
require_once APP_ROOT . '/src/tg_callback.php';
require_once APP_ROOT . '/src/ui.php';
require_login();
$me = current_user();
$code = ''; $msg = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    if (($_POST['act'] ?? '') === 'kode') $code = tg_link_code($me['email']);
    if (($_POST['act'] ?? '') === 'lepas') {
        db()->prepare('UPDATE users SET tg_user_id = NULL, tg_name = NULL WHERE email = ?')->execute([$me['email']]);
        log_activity(actor_label(), 'lepas_telegram', 'akun:' . $me['email']);
        $msg = 'Tautan Telegram dilepas.';
        $me['tg_user_id'] = null;
    }
}
$bot = tg_bot_username();
$csrf = h(csrf_token());
page_start('Tautkan Telegram · ' . app_name());
?>
<div class="wrap narrow">
  <?php app_header('Akun Telegram'); ?>
  <?php if ($msg): ?><p class="ok-msg" role="status"><?= h($msg) ?></p><?php endif; ?>
  <?= tg_join_button() ?>
  <section class="panel sec stack">
    <h2>Tautkan akun Telegram</h2>
    <?php if (!empty($me['tg_user_id'])): ?>
      <p>Tertaut ke <b><?= h((string)$me['tg_name']) ?></b>. Tombol yang kamu tekan di grup tercatat atas nama akun dashboard ini.</p>
      <form method="post"><input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="act" value="lepas"><button class="btn-ghost">Lepas tautan</button></form>
    <?php else: ?>
      <p>Belum tertaut. Tanpa tautan, tombol di grup tetap bisa dipakai dan dicatat dengan nama Telegram-mu.</p>
    <?php endif; ?>
    <?php if ($code): ?>
      <p class="ok-msg">Kirim pesan ini ke bot<?= $bot ? ' <b>@' . h($bot) . '</b>' : '' ?> di chat pribadi (atau di grup) dalam 15 menit:</p>
      <p class="bigcode"><code>/tautkan <?= h($code) ?></code></p>
      <?php if ($bot): ?><a class="btn-secondary" href="https://t.me/<?= h(rawurlencode($bot)) ?>" target="_blank" rel="noopener">Buka chat dengan bot</a><?php endif; ?>
    <?php else: ?>
      <form method="post"><input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="act" value="kode"><button class="btn-primary">Buat kode tautan</button></form>
    <?php endif; ?>
  </section>
</div>
</body></html>
