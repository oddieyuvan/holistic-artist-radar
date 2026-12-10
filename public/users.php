<?php
// Kelola member (khusus koordinator): daftar email yang boleh masuk dan perannya.
declare(strict_types=1);
require __DIR__ . '/app_path.php';
require_once APP_ROOT . '/src/bootstrap.php';
require_once APP_ROOT . '/src/auth.php';
require_once APP_ROOT . '/src/telegram.php';
require_once APP_ROOT . '/src/claude.php';
require_once APP_ROOT . '/src/ui.php';
ensure_owner();
require_koordinator();

$owner = norm_email((string)cfg('owner_email'));
$me = current_user()['email'];
$msg = ''; $err = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $p = fn(string $k): string => is_string($_POST[$k] ?? null) ? trim($_POST[$k]) : '';
    $act = $p('act');
    $email = norm_email($p('email'));
    if ($act === 'tambah') {
        $name = mb_substr($p('name'), 0, 60);
        $role = $p('role') === 'koordinator' ? 'koordinator' : 'member';
        if (!valid_email($email)) $err = 'Format email belum benar.';
        elseif (user_exists($email)) $err = "$email sudah terdaftar.";
        else {
            db()->prepare('INSERT INTO users (email, name, role, created_at) VALUES (?, ?, ?, ?)')->execute([$email, $name, $role, now_utc()]);
            log_activity(actor_label(), 'akun_tambah', 'akun:' . $email, ROLE_LABEL[$role] . ($name !== '' ? " · $name" : ''));
            $msg = "$email ditambahkan. Dia sekarang bisa masuk dengan kode lewat email.";
        }
    } elseif ($act === 'hapus') {
        if ($email === $owner) $err = 'Koordinator utama tidak bisa dihapus.';
        elseif ($email === $me) $err = 'Tidak bisa menghapus akun sendiri.';
        else {
            db()->prepare('DELETE FROM users WHERE email = ?')->execute([$email]);
            db()->prepare('DELETE FROM login_codes WHERE email = ?')->execute([$email]);
            log_activity(actor_label(), 'akun_hapus', 'akun:' . $email);
            $msg = "$email dihapus dan langsung tidak bisa masuk lagi.";
        }
    } elseif ($act === 'peran') {
        $role = $p('role') === 'koordinator' ? 'koordinator' : 'member';
        if ($email === $owner) $err = 'Peran koordinator utama tidak bisa diubah.';
        elseif ($email === $me) $err = 'Tidak bisa mengubah peran sendiri.';
        else { db()->prepare('UPDATE users SET role = ? WHERE email = ?')->execute([$role, $email]); log_activity(actor_label(), 'akun_peran', 'akun:' . $email, ROLE_LABEL[$role]); $msg = "Peran $email diubah."; }
    } elseif ($act === 'nama') {
        db()->prepare('UPDATE users SET name = ? WHERE email = ?')->execute([mb_substr($p('name'), 0, 60), $email]);
        log_activity(actor_label(), 'akun_nama', 'akun:' . $email, mb_substr($p('name'), 0, 60));
        $msg = 'Nama disimpan.';
    }
}
$users = db()->query("SELECT email, name, role, created_at, last_login_at, tg_name FROM users ORDER BY role = 'koordinator' DESC, email")->fetchAll();
$fmt = fn(?string $t) => $t ? to_local($t)->format('d M Y, H.i') : 'belum pernah';
page_start('Member · ' . app_name());
?>
<div class="wrap narrow">
  <?php app_header('Email yang boleh masuk'); ?>
  <?php if ($msg): ?><p class="ok-msg" role="status"><?= h($msg) ?></p><?php endif; ?>
  <?php if ($err): ?><p class="err" role="alert"><?= h($err) ?></p><?php endif; ?>

  <form method="post" class="panel add-user">
    <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
    <input type="hidden" name="act" value="tambah">
    <h2>Tambah member</h2>
    <label>Email<input type="email" name="email" required maxlength="190" inputmode="email"></label>
    <label>Nama (tampil sebagai PIC)<input name="name" maxlength="60"></label>
    <label>Peran<select name="role"><option value="member">Member: temuan, warna, catatan, usul kata, draf</option><option value="koordinator">Koordinator: + setujui kata, aturan warna, akun, log, ekspor</option></select></label>
    <button class="btn-primary">Tambah</button>
  </form>

  <div class="users">
    <?php foreach ($users as $u): $isOwner = $u['email'] === $owner; $isMe = $u['email'] === $me; ?>
      <div class="panel user">
        <div class="user-head">
          <strong><?= h($u['email']) ?></strong>
          <span class="badge <?= $u['role'] === 'koordinator' ? 'b-baru' : 'b-diabaikan' ?>"><?= $isOwner ? 'Koordinator utama' : h(ROLE_LABEL[$u['role']] ?? $u['role']) ?></span>
        </div>
        <span class="user-meta">Terakhir masuk: <?= h($fmt($u['last_login_at'])) ?><?= $isMe ? ' · ini kamu' : '' ?><?= $u['tg_name'] ? ' · Telegram: ' . h($u['tg_name']) : '' ?></span>
        <form method="post" class="inline">
          <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>"><input type="hidden" name="act" value="nama"><input type="hidden" name="email" value="<?= h($u['email']) ?>">
          <label class="sr" for="n<?= h(md5($u['email'])) ?>">Nama</label>
          <input id="n<?= h(md5($u['email'])) ?>" name="name" value="<?= h($u['name']) ?>" maxlength="60" placeholder="Nama">
          <button class="btn-ghost">Simpan nama</button>
        </form>
        <?php if (!$isOwner && !$isMe): ?>
          <div class="user-actions">
            <form method="post"><input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>"><input type="hidden" name="act" value="peran"><input type="hidden" name="email" value="<?= h($u['email']) ?>">
              <input type="hidden" name="role" value="<?= $u['role'] === 'koordinator' ? 'member' : 'koordinator' ?>">
              <button class="btn-ghost"><?= $u['role'] === 'koordinator' ? 'Jadikan member' : 'Jadikan koordinator' ?></button></form>
            <form method="post" onsubmit="return confirm(<?= h(json_encode('Hapus akses ' . $u['email'] . '?', JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP)) ?>)"><input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>"><input type="hidden" name="act" value="hapus"><input type="hidden" name="email" value="<?= h($u['email']) ?>">
              <button class="btn-danger">Hapus akses</button></form>
          </div>
        <?php endif; ?>
      </div>
    <?php endforeach; ?>
  </div>
</div>
</body></html>
