<?php
// Log aktivitas: siapa mengubah apa dan kapan. Khusus koordinator.
declare(strict_types=1);
require __DIR__ . '/app_path.php';
require_once APP_ROOT . '/src/bootstrap.php';
require_once APP_ROOT . '/src/auth.php';
require_once APP_ROOT . '/src/telegram.php';
require_once APP_ROOT . '/src/claude.php';
require_once APP_ROOT . '/src/ui.php';
require_koordinator();

$page = max(1, (int)($_GET['p'] ?? 1));
$who = is_string($_GET['who'] ?? null) ? mb_substr(trim($_GET['who']), 0, 100) : '';
$where = ''; $args = [];
if ($who !== '') { $where = "WHERE actor LIKE ? ESCAPE '!' OR action LIKE ? ESCAPE '!' OR detail LIKE ? ESCAPE '!'"; $l = '%' . strtr($who, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%'; $args = [$l, $l, $l]; }
$s = db()->prepare("SELECT * FROM activity_log $where ORDER BY id DESC LIMIT 101 OFFSET " . (($page - 1) * 100));
$s->execute($args);
$rows = $s->fetchAll();
$more = count($rows) > 100; $rows = array_slice($rows, 0, 100);
page_start('Log aktivitas · ' . app_name());
?>
<div class="wrap narrow">
  <?php app_header('Log aktivitas'); ?>
  <form class="search" method="get"><label class="sr" for="who">Cari</label><input id="who" name="who" value="<?= h($who) ?>" placeholder="Cari nama, aksi, atau isi"><button class="btn-primary">Cari</button></form>
  <div class="panel sec">
    <ul class="hist">
      <?php foreach ($rows as $r):
        $t = (string)$r['target'];
        $link = preg_match('/^temuan:(\d+)$/', $t, $m) ? 'detail.php?id=' . $m[1] : ($t !== '' && str_starts_with($t, 'kata:') ? 'keywords.php' : null); ?>
        <li><span class="muted"><?= to_local($r['at'])->format('d M Y, H.i') ?></span> · <b><?= h($r['actor']) ?></b> · <?= h($r['action']) ?>
          <?= $t !== '' ? ' · ' . ($link ? '<a href="' . h($link) . '">' . h($t) . '</a>' : h($t)) : '' ?><?= $r['detail'] ? '<br><span class="small">' . h($r['detail']) . '</span>' : '' ?></li>
      <?php endforeach; ?>
      <?php if (!$rows): ?><li class="muted">Belum ada aktivitas.</li><?php endif; ?>
    </ul>
    <div class="pager">
      <?php if ($page > 1): ?><a class="btn-ghost" href="?p=<?= $page - 1 ?>&amp;who=<?= h(rawurlencode($who)) ?>">← Lebih baru</a><?php endif; ?>
      <?php if ($more): ?><a class="btn-ghost" href="?p=<?= $page + 1 ?>&amp;who=<?= h(rawurlencode($who)) ?>">Lebih lama →</a><?php endif; ?>
    </div>
  </div>
</div>
</body></html>
