<?php
declare(strict_types=1);
require __DIR__ . '/app_path.php';
require_once APP_ROOT . '/src/bootstrap.php';
require_once APP_ROOT . '/src/auth.php';
require_once APP_ROOT . '/src/x_api.php';
require_once APP_ROOT . '/src/telegram.php';
require_once APP_ROOT . '/src/claude.php';
require_once APP_ROOT . '/src/ui.php';
require_login();

// ---- Filter dari URL ----
$g = fn(string $k): string => is_string($_GET[$k] ?? null) ? $_GET[$k] : '';   // abaikan parameter berbentuk array
$tab   = in_array($g('tab'), ['perlu', 'ditinjau', 'semua', 'selesai'], true) ? $g('tab') : 'perlu';
$kind  = isset(KIND_LABEL[$g('kind')]) ? $g('kind') : '';
$topic = isset(TOPIC_LABEL[$g('topic')]) ? $g('topic') : '';
$color = isset(COLOR_LABEL[$g('color')]) ? $g('color') : '';
$tind  = (isset(TINDAKAN_LABEL[$g('tindakan')]) || $g('tindakan') === 'belum') ? $g('tindakan') : '';
$hasil = isset(HASIL_LABEL[$g('hasil')]) ? $g('hasil') : '';
$q     = mb_substr(trim($g('q')), 0, 100);
$day   = (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $g('d'), $dm) && checkdate((int)$dm[2], (int)$dm[3], (int)$dm[1])) ? $g('d') : '';
$limit = max(20, min(500, (int)$g('n') ?: 20));

$where = []; $args = [];
// Perlu ditinjau = belum disentuh siapa pun. Begitu ditandai "Ditinjau", temuan pindah ke tab Ditinjau.
if ($tab === 'perlu')    $where[] = "status = 'baru'";
if ($tab === 'ditinjau') $where[] = "status = 'ditinjau'";
if ($tab === 'selesai') $where[] = "status IN ('ditangani','diabaikan')";
if ($kind) { $where[] = 'kind = ?'; $args[] = $kind; }
if ($topic) { $where[] = 'topic = ?'; $args[] = $topic; }
if ($color) { $where[] = 'color = ?'; $args[] = $color; }
if ($tind === 'belum') $where[] = 'tindakan IS NULL';
elseif ($tind) { $where[] = 'tindakan = ?'; $args[] = $tind; }
if ($hasil) { $where[] = 'hasil = ?'; $args[] = $hasil; }
if ($q !== '') {
    // Escape karakter LIKE dengan "!" (sama di MySQL dan SQLite)
    $like = '%' . strtr(ltrim($q, '@'), ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
    $where[] = "(text LIKE ? ESCAPE '!' OR author_username LIKE ? ESCAPE '!' OR author_name LIKE ? ESCAPE '!' OR parent_text LIKE ? ESCAPE '!')";
    array_push($args, $like, $like, $like, $like);
}
if ($day) {
    $start = (new DateTime($day . ' 00:00', new DateTimeZone(cfg('timezone'))))->setTimezone(new DateTimeZone('UTC'));
    $where[] = 'created_at >= ? AND created_at < ?';
    array_push($args, $start->format('Y-m-d H:i:s'), (clone $start)->modify('+1 day')->format('Y-m-d H:i:s'));
}
$sqlWhere = $where ? 'WHERE ' . implode(' AND ', $where) : '';

// Tab "Perlu ditinjau": temuan MERAH selalu paling atas (blok sendiri), sisanya per hari
$redFirst = $tab === 'perlu' && $color !== 'kuning' && $color !== 'biasa';
$redRows = [];
if ($redFirst) {
    $s = db()->prepare('SELECT * FROM findings ' . ($sqlWhere ? "$sqlWhere AND" : 'WHERE') . " color = 'merah' ORDER BY created_at DESC, tweet_id DESC LIMIT 200");
    $s->execute($args);
    $redRows = $s->fetchAll();
}
$restWhere = $redFirst ? ($sqlWhere ? "$sqlWhere AND" : 'WHERE') . " color <> 'merah'" : $sqlWhere;

$cnt = db()->prepare("SELECT COUNT(*) FROM findings $restWhere");
$cnt->execute($args);
$total = (int)$cnt->fetchColumn();

$st = db()->prepare("SELECT * FROM findings $restWhere ORDER BY created_at DESC, tweet_id DESC LIMIT $limit");
$st->execute($args);
$rows = $st->fetchAll();

// ---- Angka ringkas ----
$one = function (string $sql, array $a = []): int { $s = db()->prepare($sql); $s->execute($a); return (int)$s->fetchColumn(); };
$nPerlu = $one("SELECT COUNT(*) FROM findings WHERE status = 'baru'");
$nTinjau = $one("SELECT COUNT(*) FROM findings WHERE status = 'ditinjau'");
$latestId = (string)(db()->query("SELECT tweet_id FROM findings ORDER BY LENGTH(tweet_id) DESC, tweet_id DESC LIMIT 1")->fetchColumn() ?: '');

// ---- Kelompok per hari (WIB) ----
$today = (new DateTime('now', new DateTimeZone(cfg('timezone'))))->format('Y-m-d');
$yday  = (new DateTime('yesterday', new DateTimeZone(cfg('timezone'))))->format('Y-m-d');
$groups = [];
foreach ($rows as $r) $groups[to_local($r['created_at'])->format('Y-m-d')][] = $r;

function url_with(array $over): string {
    $p = array_merge(array_filter($_GET, 'is_string'), $over);
    $p = array_filter($p, fn($v) => $v !== '' && $v !== null);
    return './' . ($p ? '?' . http_build_query($p) : '');
}
function day_label(string $d, string $today, string $yday): string {
    if ($d === $today) return 'Hari ini';
    if ($d === $yday) return 'Kemarin';
    $bulan = ['', 'Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Agu', 'Sep', 'Okt', 'Nov', 'Des'];
    [$y, $m, $dd] = explode('-', $d);
    return (int)$dd . ' ' . $bulan[(int)$m] . ' ' . $y;
}
function chip(string $label, array $over, bool $on, string $cls = ''): string {
    return '<a href="' . h(url_with($over + ['n' => ''])) . '" class="' . trim(($on ? 'on ' : '') . $cls) . '"' . ($on ? ' aria-current="true"' : '') . '>' . $label . '</a>';
}
$back = url_with([]);

// Filter tambahan di Menu "Semua Fitur": tindakan & hasil (kotak ikon)
$mt = fn(string $ic, string $label, array $over, bool $on) => menu_tile(url_with($over + ['n' => '']), $ic, $label, $on);
$TIND_ICON = ['klarifikasi' => 'megaphone', 'report_x' => 'flag', 'pengacara' => 'scale', 'didiamkan' => 'mute'];
$HASIL_ICON = ['post_dihapus' => 'trash', 'report_diterima' => 'done', 'tidak_berubah' => 'minus', 'belum_diketahui' => 'help'];
$tt = $mt('layers', 'Semua tindakan', ['tindakan' => ''], $tind === '') . $mt('inbox', 'Belum ada tindakan', ['tindakan' => 'belum'], $tind === 'belum');
foreach (TINDAKAN_LABEL as $k => $l) $tt .= $mt($TIND_ICON[$k], $l, ['tindakan' => $k], $tind === $k);
$ht = $mt('layers', 'Semua hasil', ['hasil' => ''], $hasil === '');
foreach (HASIL_LABEL as $k => $l) $ht .= $mt($HASIL_ICON[$k], $l, ['hasil' => $k], $hasil === $k);
$menuExtra = menu_section('Tindakan', $tt) . menu_section('Hasil', $ht);

page_start('Artist Radar');
?>
<div class="wrap">
  <?php app_header('Temuan di X', $menuExtra); ?>
  <?= status_chips() ?>

  <?= color_legend() ?>

  <?= kpi_cards() ?>

  <nav class="tabs" aria-label="Status">
    <?= chip(icon('eye', 18) . '<span>Perlu ditinjau</span><em>' . $nPerlu . '</em>', ['tab' => 'perlu'], $tab === 'perlu') ?>
    <?= chip(icon('clock', 18) . '<span>Ditinjau</span><em>' . $nTinjau . '</em>', ['tab' => 'ditinjau'], $tab === 'ditinjau') ?>
    <?= chip(icon('list', 18) . '<span>Semua</span>', ['tab' => 'semua'], $tab === 'semua') ?>
    <?= chip(icon('done', 18) . '<span>Selesai</span>', ['tab' => 'selesai'], $tab === 'selesai') ?>
  </nav>

  <div class="filterbar">
    <nav class="kinds colorf" aria-label="Warna">
      <?= chip(icon('layers', 16) . 'Semua', ['color' => ''], $color === '') ?>
      <?= chip('<i class="cdot-i"></i>Merah', ['color' => 'merah'], $color === 'merah', 'f-merah') ?>
      <?= chip('<i class="cdot-i"></i>Kuning', ['color' => 'kuning'], $color === 'kuning', 'f-kuning') ?>
      <?= chip('<i class="cdot-i"></i>Biasa', ['color' => 'biasa'], $color === 'biasa', 'f-biasa') ?>
    </nav>
  </div>

  <form class="search" method="get">
    <?php foreach (['tab' => $tab, 'kind' => $kind, 'topic' => $topic, 'color' => $color, 'tindakan' => $tind, 'hasil' => $hasil] as $hk => $hv): if ($hv !== ''): ?>
      <input type="hidden" name="<?= $hk ?>" value="<?= h($hv) ?>"><?php endif; endforeach; ?>
    <label class="field-ic q-field"><?= icon('search', 18) ?><span class="sr">Cari</span>
      <input id="q" name="q" value="<?= h($q) ?>" placeholder="Cari kata atau @akun"></label>
    <label class="field-ic d-field"><?= icon('calendar', 18) ?><span class="sr">Tanggal</span>
      <input id="d" type="date" name="d" value="<?= h($day) ?>"></label>
    <button class="btn-primary"><?= icon('search', 18) ?><span>Cari</span></button>
    <?php if ($q || $day || $tind || $hasil): ?><a class="reset" href="<?= h(url_with(['q' => '', 'd' => '', 'tindakan' => '', 'hasil' => '', 'n' => ''])) ?>"><?= icon('x', 16) ?>Hapus filter</a><?php endif; ?>
  </form>

  <details class="filters">
    <summary><?= icon('filter', 18) ?><span>Filter lain<?= ($kind || $topic) ? ' <em>aktif</em>' : '' ?></span><?= icon('next', 16, 'chev') ?></summary>
    <nav class="kinds" aria-label="Kelompok">
      <?= chip('Semua kelompok', ['topic' => ''], $topic === '') ?><?= chip('Utama', ['topic' => 'utama'], $topic === 'utama') ?><?= chip('Terkait', ['topic' => 'terkait'], $topic === 'terkait') ?>
    </nav>
    <nav class="kinds" aria-label="Jenis">
      <?= chip('Semua jenis', ['kind' => ''], $kind === '') ?>
      <?php foreach (KIND_LABEL as $k => $lbl) echo chip($lbl, ['kind' => $k], $kind === $k); ?>
    </nav>
  </details>
  <?php if ($tind || $hasil): ?><p class="filter-note"><?= icon('filter', 15) ?>Filter: <?= $tind ? 'tindakan ' . h($tind === 'belum' ? 'belum ada' : TINDAKAN_LABEL[$tind]) : '' ?><?= $hasil ? ' · hasil ' . h(HASIL_LABEL[$hasil]) : '' ?></p><?php endif; ?>

  <button id="newbar" class="newbar" hidden></button>

  <main class="feed" data-since="<?= h($latestId) ?>">
    <?php if ($redRows): ?>
      <h2 class="day red-head"><span class="day-t"><?= icon('alert', 18) ?>Merah · perlu segera</span><span><?= count($redRows) ?> temuan</span></h2>
      <div class="grid"><?php foreach ($redRows as $f) echo finding_card($f, $back); ?></div>
    <?php endif; ?>
    <?php if (!$rows && !$redRows): ?><p class="empty"><?= icon('inbox', 30) ?><span>Tidak ada temuan untuk filter ini.</span></p><?php endif; ?>
    <?php foreach ($groups as $d => $items): ?>
      <h2 class="day"><span class="day-t"><?= icon('calendar', 17) ?><?= day_label($d, $today, $yday) ?></span><span><?= count($items) ?> temuan</span></h2>
      <?php if ($d === $today): ?>
        <div class="grid"><?php foreach ($items as $f) echo finding_card($f, $back); ?></div>
      <?php else: ?>
        <div class="list"><?php foreach ($items as $f) echo finding_row($f, $back); ?></div>
      <?php endif; ?>
    <?php endforeach; ?>

    <?php if ($total > count($rows)): ?>
      <a class="more" href="<?= h(url_with(['n' => (string)($limit + 20)])) ?>#r<?= h($rows[count($rows) - 1]['tweet_id']) ?>">Muat temuan sebelumnya (<?= $total - count($rows) ?> lagi)</a>
    <?php endif; ?>
  </main>

  <?= tg_join_button('at-foot') ?>
  <p class="foot">Masuk sebagai <?= h(current_user()['email']) ?><?= is_koordinator() ? ' · <a href="users.php">Member</a> · <a href="log.php">Log</a>' : '' ?> · <a href="logout.php">Keluar</a></p>
</div>
</body></html>
