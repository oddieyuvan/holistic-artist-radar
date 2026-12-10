<?php
// Arsip bukti: daftar semua arsip + kondisi post aslinya di X (masih ada / dihapus / tidak tersedia).
// Kondisi dicek otomatis oleh cron/fetch.php tiap archive_check_hours; koordinator bisa mengecek sekarang juga.
declare(strict_types=1);
require __DIR__ . '/app_path.php';
require_once APP_ROOT . '/src/bootstrap.php';
require_once APP_ROOT . '/src/auth.php';
require_once APP_ROOT . '/src/x_api.php';
require_once APP_ROOT . '/src/telegram.php';
require_once APP_ROOT . '/src/claude.php';
require_once APP_ROOT . '/src/archive.php';
require_once APP_ROOT . '/src/ui.php';
require_login();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    require_koordinator();
    try {
        $m = archive_check_posts((float)cfg('monthly_budget_usd'), true, actor_label());
        $q = 'msg=' . rawurlencode((string)$m);
    } catch (Throwable $e) { $q = 'err=' . rawurlencode('Cek kondisi gagal: ' . $e->getMessage()); }
    header('Location: arsip.php?' . $q); exit;
}

$g = fn(string $k): string => is_string($_GET[$k] ?? null) ? $_GET[$k] : '';
$kond = (isset(POST_STATE_LABEL[$g('k')]) || $g('k') === 'belum') ? $g('k') : '';
$reason = isset(ARCHIVE_REASON_LABEL[$g('r')]) ? $g('r') : '';
$q = mb_substr(trim($g('q')), 0, 100);
$limit = max(30, min(500, (int)$g('n') ?: 30));
$msg = mb_substr($g('msg'), 0, 300);
$err = mb_substr($g('err'), 0, 300);

$where = []; $args = [];
if ($kond === 'belum') $where[] = 'f.post_state IS NULL';
elseif ($kond) { $where[] = 'f.post_state = ?'; $args[] = $kond; }
if ($reason) { $where[] = 'a.reason = ?'; $args[] = $reason; }
if ($q !== '') {
    $like = '%' . strtr(ltrim($q, '@'), ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
    $where[] = "(f.text LIKE ? ESCAPE '!' OR f.author_username LIKE ? ESCAPE '!' OR f.author_name LIKE ? ESCAPE '!')";
    array_push($args, $like, $like, $like);
}
$sqlWhere = $where ? 'WHERE ' . implode(' AND ', $where) : '';
$from = 'FROM archives a JOIN findings f ON f.tweet_id = a.tweet_id';

$c = db()->prepare("SELECT COUNT(*) $from $sqlWhere"); $c->execute($args); $total = (int)$c->fetchColumn();
$s = db()->prepare("SELECT a.id, a.tweet_id, a.reason, a.created_at, a.created_by, a.files_json,
    f.author_username, f.author_name, f.author_avatar, f.text, f.color, f.kind, f.created_at AS post_at,
    f.post_state, f.post_state_note, f.post_checked_at, f.post_gone_at, f.tindakan, f.hasil
    $from $sqlWhere ORDER BY a.id DESC LIMIT $limit");
$s->execute($args);
$rows = $s->fetchAll();

// Jumlah per kondisi (per arsip) untuk kotak filter
$byState = ['' => 0, 'ada' => 0, 'dihapus' => 0, 'tidak_tersedia' => 0, 'belum' => 0];
foreach (db()->query("SELECT f.post_state AS st, COUNT(*) AS n $from GROUP BY f.post_state")->fetchAll() as $r) {
    $byState[$r['st'] ?? 'belum'] = (int)$r['n'];
    $byState[''] += (int)$r['n'];
}
$lastCheck = state_get('archive_check_at');
$hours = (float)(cfg('archive_check_hours') ?? 3);
$checkDays = max(1, (int)(cfg('archive_check_days') ?? 30));

function arsip_url(array $over): string {
    $p = array_merge(array_filter($_GET, 'is_string'), ['msg' => '', 'err' => '', 'n' => ''], $over);
    $p = array_filter($p, fn($v) => $v !== '' && $v !== null);
    return 'arsip.php' . ($p ? '?' . http_build_query($p) : '');
}
function ago_label(int $ts): string {
    $d = max(0, time() - $ts);
    if ($d < 90) return 'baru saja';
    if ($d < 3600) return floor($d / 60) . ' mnt lalu';
    if ($d < 86400) return floor($d / 3600) . ' jam lalu';
    return floor($d / 86400) . ' hari lalu';
}
const STATE_ICON = ['ada' => 'check2', 'dihapus' => 'trash', 'tidak_tersedia' => 'lock', 'belum' => 'clock'];
$fmt = fn(?string $t) => $t ? to_local($t)->format('d M Y, H.i') . ' WIB' : '–';

$tiles = menu_tile(arsip_url(['k' => '']), 'layers', 'Semua arsip', $kond === '', (string)$byState['']);
foreach (POST_STATE_LABEL + ['belum' => 'Belum dicek'] as $k => $l) {
    $tiles .= menu_tile(arsip_url(['k' => $k]), STATE_ICON[$k], $l, $kond === $k, $byState[$k] ? (string)$byState[$k] : '');
}

page_start('Arsip bukti · ' . app_name());
?>
<div class="wrap">
  <?php app_header('Arsip bukti'); ?>

  <div class="room-head t-accent">
    <a class="round-btn" href="./" aria-label="Kembali ke dashboard" title="Kembali"><?= icon('back', 22) ?></a>
    <span class="room-ic"><?= icon('archive', 26) ?></span>
    <div class="room-t"><h1>Arsip bukti</h1><p>Salinan post merah (teks, gambar, respons asli X, hash SHA-256). Tetap ada walaupun post aslinya dihapus.</p></div>
    <b class="room-n"><?= $byState[''] ?></b>
  </div>

  <?php if ($msg): ?><p class="ok-msg" role="status"><?= h($msg) ?></p><?php endif; ?>
  <?php if ($err): ?><p class="err" role="alert"><?= h($err) ?></p><?php endif; ?>

  <section class="msec arsip-states" aria-label="Kondisi post di X"><h3>Kondisi post di X</h3><div class="tiles"><?= $tiles ?></div></section>

  <div class="arsip-check">
    <span class="arsip-check-t"><?= icon('clock', 17) ?>
      <?= $hours > 0 ? 'Dicek otomatis tiap ' . h(rtrim(rtrim(number_format($hours, 1, ',', ''), '0'), ',')) . ' jam (arsip ' . $checkDays . ' hari terakhir)' : 'Cek otomatis dimatikan' ?>
      · terakhir <?= $lastCheck ? h(ago_label((int)$lastCheck)) : 'belum pernah' ?></span>
    <?php if (is_koordinator()): ?>
      <form method="post" action="arsip.php"><input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
        <button class="btn-ghost sm"><?= icon('repeat', 16) ?><span>Cek sekarang</span></button></form>
    <?php endif; ?>
  </div>

  <form class="search" method="get" action="arsip.php">
    <?php if ($kond !== ''): ?><input type="hidden" name="k" value="<?= h($kond) ?>"><?php endif; ?>
    <?php if ($reason !== ''): ?><input type="hidden" name="r" value="<?= h($reason) ?>"><?php endif; ?>
    <label class="field-ic q-field"><?= icon('search', 18) ?><span class="sr">Cari</span>
      <input name="q" value="<?= h($q) ?>" placeholder="Cari kata atau @akun"></label>
    <button class="btn-primary"><?= icon('search', 18) ?><span>Cari</span></button>
    <?php if ($q !== '' || $reason !== '' || $kond !== ''): ?><a class="reset" href="arsip.php"><?= icon('x', 16) ?>Hapus filter</a><?php endif; ?>
  </form>

  <nav class="kinds" aria-label="Alasan arsip">
    <a href="<?= h(arsip_url(['r' => ''])) ?>"<?= $reason === '' ? ' class="on" aria-current="true"' : '' ?>>Semua alasan</a>
    <?php foreach (ARCHIVE_REASON_LABEL as $k => $l): ?>
      <a href="<?= h(arsip_url(['r' => $k])) ?>"<?= $reason === $k ? ' class="on" aria-current="true"' : '' ?>><?= h($l) ?></a>
    <?php endforeach; ?>
  </nav>

  <main class="feed">
    <?php if (!$rows): ?><p class="empty"><?= icon('inbox', 30) ?><span><?= $byState[''] ? 'Tidak ada arsip untuk filter ini.' : 'Belum ada arsip. Post merah diarsipkan otomatis.' ?></span></p><?php endif; ?>
    <div class="list">
    <?php foreach ($rows as $a):
      $files = json_decode((string)$a['files_json'], true) ?: [];
      $size = array_sum(array_map(fn($m) => (int)($m['size'] ?? 0), $files));
      $imgs = count(array_filter(array_keys($files), fn($n) => str_starts_with((string)$n, 'gambar-')));
      $st = $a['post_state'] ?? 'belum';
      $color = $a['color'] ?? 'biasa';
    ?>
      <article class="arow c-<?= h($color) ?>" id="a<?= (int)$a['id'] ?>">
        <div class="arow-top">
          <?php if ($a['author_avatar']): ?><img class="avatar sm" src="<?= h($a['author_avatar']) ?>" alt="" loading="lazy" referrerpolicy="no-referrer" onerror="this.style.visibility='hidden'"><?php else: ?><span class="avatar sm"></span><?php endif; ?>
          <div class="row-main">
            <span class="row-meta"><b><?= h(handle_label($a['author_username'])) ?></b> · <?= h(KIND_LABEL[$a['kind']] ?? '') ?> · diposting <?= $fmt($a['post_at']) ?></span>
            <span class="row-text post-body"><?= h(cut((string)$a['text'], 180)) ?></span>
          </div>
          <span class="pstate ps-<?= h($st) ?>" title="<?= h((string)($a['post_state_note'] ?? '')) ?>"><?= icon(STATE_ICON[$st], 14) ?><?= h(POST_STATE_LABEL[$st] ?? 'Belum dicek') ?></span>
        </div>
        <div class="arow-meta">
          <span><?= icon('archive', 14) ?>Arsip #<?= (int)$a['id'] ?> · <?= h(ARCHIVE_REASON_LABEL[$a['reason']] ?? $a['reason']) ?> · <?= $fmt($a['created_at']) ?></span>
          <span><?= icon('note', 14) ?><?= count($files) ?> file<?= $imgs ? " ($imgs gambar)" : '' ?> · <?= number_format($size / 1024, 0, ',', '.') ?> KB</span>
          <?php if ($a['post_checked_at']): ?><span><?= icon('clock', 14) ?>dicek <?= h(ago_label(strtotime($a['post_checked_at'] . ' UTC'))) ?><?= $a['post_gone_at'] ? ' · hilang sejak ' . $fmt($a['post_gone_at']) : '' ?></span><?php endif; ?>
          <?php if (!empty($a['tindakan'])): ?><span><?= icon('flag', 14) ?><?= h(TINDAKAN_LABEL[$a['tindakan']] ?? '') ?><?= !empty($a['hasil']) ? ' → ' . h(HASIL_LABEL[$a['hasil']] ?? '') : '' ?></span><?php endif; ?>
        </div>
        <div class="arow-act">
          <a class="btn-primary sm" href="archive.php?id=<?= (int)$a['id'] ?>"><?= icon('download', 16) ?><span>Unduh .zip</span></a>
          <a class="btn-ghost sm" href="detail.php?id=<?= h(rawurlencode((string)$a['tweet_id'])) ?>#arsip"><?= icon('more', 16) ?><span>Detail</span></a>
          <?php if ($st !== 'dihapus'): ?><a class="btn-ghost sm" href="<?= h(post_url((string)$a['tweet_id'])) ?>" target="_blank" rel="noopener"><?= x_logo_svg(13) ?><span>Buka di X</span></a><?php endif; ?>
        </div>
      </article>
    <?php endforeach; ?>
    </div>
    <?php if ($total > count($rows)): ?>
      <a class="more" href="<?= h(arsip_url(['n' => (string)($limit + 30)])) ?>">Muat lagi (<?= $total - count($rows) ?> lagi)</a>
    <?php endif; ?>
  </main>
</div>
</body></html>
