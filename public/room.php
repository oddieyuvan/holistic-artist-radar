<?php
// Room: satu kelompok temuan saja (dibuka dari kartu angka di dashboard).
declare(strict_types=1);
require __DIR__ . '/app_path.php';
require_once APP_ROOT . '/src/bootstrap.php';
require_once APP_ROOT . '/src/auth.php';
require_once APP_ROOT . '/src/x_api.php';
require_once APP_ROOT . '/src/telegram.php';
require_once APP_ROOT . '/src/claude.php';
require_once APP_ROOT . '/src/ui.php';
require_login();

$k = is_string($_GET['k'] ?? null) ? $_GET['k'] : '';
if (!isset(ROOMS[$k])) { header('Location: ./'); exit; }
$room = ROOMS[$k];
$limit = max(30, min(500, (int)($_GET['n'] ?? 0) ?: 30));

[$w, $a, $order] = room_where($k);
$cnt = db()->prepare("SELECT COUNT(*) FROM findings WHERE $w");
$cnt->execute($a);
$total = (int)$cnt->fetchColumn();
$st = db()->prepare("SELECT * FROM findings WHERE $w ORDER BY $order LIMIT $limit");
$st->execute($a);
$rows = $st->fetchAll();
$back = 'room.php?k=' . $k;
$latestId = (string)(db()->query("SELECT tweet_id FROM findings ORDER BY LENGTH(tweet_id) DESC, tweet_id DESC LIMIT 1")->fetchColumn() ?: '');

page_start($room['title'] . ' · ' . app_name());
?>
<div class="wrap">
  <?php app_header($room['title']); ?>

  <div class="room-head t-<?= h($room['tone']) ?>">
    <a class="round-btn" href="./" aria-label="Kembali ke dashboard" title="Kembali"><?= icon('back', 22) ?></a>
    <span class="room-ic"><?= icon($room['icon'], 26) ?></span>
    <div class="room-t"><h1><?= h($room['title']) ?></h1><p><?= h($room['desc']) ?></p></div>
    <b class="room-n" data-room="<?= h($k) ?>"><?= $total ?></b>
  </div>

  <?= kpi_cards($k) ?>

  <main class="feed" data-since="<?= h($latestId) ?>" data-room="<?= h($k) ?>">
    <?php if (!$rows): ?><p class="empty"><?= icon('inbox', 30) ?><span>Kosong. Tidak ada temuan di sini.</span></p><?php endif; ?>
    <?php if ($rows): ?><div class="grid"><?php foreach ($rows as $f) echo finding_card($f, $back); ?></div><?php endif; ?>
    <?php if ($total > count($rows)): ?>
      <a class="more" href="room.php?k=<?= h($k) ?>&amp;n=<?= $limit + 30 ?>">Muat lagi (<?= $total - count($rows) ?> lagi)</a>
    <?php endif; ?>
  </main>
  <button id="newbar" class="newbar" hidden></button>
</div>
</body></html>
