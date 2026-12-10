<?php
// Kata kunci: member mengusulkan (tanpa pencarian apa pun), koordinator menyetujui / menolak / menonaktifkan.
declare(strict_types=1);
require __DIR__ . '/app_path.php';
require_once APP_ROOT . '/src/bootstrap.php';
require_once APP_ROOT . '/src/auth.php';
require_once APP_ROOT . '/src/telegram.php';
require_once APP_ROOT . '/src/keywords.php';
require_once APP_ROOT . '/src/claude.php';
require_once APP_ROOT . '/src/ui.php';
require_login();

$msg = ''; $err = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $p = fn(string $k): string => is_string($_POST[$k] ?? null) ? trim($_POST[$k]) : '';
    $act = $p('act');
    if ($act === 'usul') {
        [$ok, $m] = kw_propose($p('term'), $p('grp'), $p('reason'), actor_label());
    } else {
        if (!is_koordinator()) { http_response_code(403); exit('Hanya koordinator.'); }
        $id = (int)$p('id');
        [$ok, $m] = match ($act) {
            'setuju'   => kw_approve($id, actor_label()),
            'tolak'    => kw_set_status($id, 'ditolak', actor_label(), $p('note')),
            'nonaktif' => kw_set_status($id, 'nonaktif', actor_label(), $p('note')),
            default    => [false, 'Aksi tidak dikenal.'],
        };
    }
    $ok ? $msg = $m : $err = $m;
}

$room = kw_query_room();
$stats = kw_stats();
$all = db()->query('SELECT * FROM keywords ORDER BY grp, term_norm')->fetchAll();
$by = ['menunggu' => [], 'aktif' => [], 'nonaktif' => [], 'ditolak' => []];
foreach ($all as $k) $by[$k['status']][] = $k;
$fmt = fn(?string $t) => $t ? to_local($t)->format('d M Y, H.i') : '–';
$csrf = h(csrf_token());
$isK = is_koordinator();

page_start('Kata kunci · ' . app_name());
?>
<div class="wrap narrow">
  <?php app_header('Kata kunci pencarian'); ?>
  <?php if ($msg): ?><p class="ok-msg" role="status"><?= h($msg) ?></p><?php endif; ?>
  <?php if ($err): ?><p class="err" role="alert"><?= h($err) ?></p><?php endif; ?>

  <section class="panel sec">
    <h2>Panjang query X</h2>
    <p class="muted">Batas X untuk paket self-serve / pay-per-use: <?= X_QUERY_MAX ?> karakter per query. Kata yang disetujui dipakai mulai siklus cron berikutnya, hanya untuk post baru.</p>
    <?php foreach ($room as $t => $r): $pct = min(100, (int)round(100 * $r['len'] / X_QUERY_MAX)); ?>
      <div class="room<?= $r['left'] < 0 ? ' over' : ($r['left'] < 40 ? ' tight' : '') ?>">
        <div class="room-head"><b><?= $t === 'utama' ? 'Utama' : 'Terkait' ?></b>
          <span><?= $r['len'] ? $r['len'] . ' / ' . X_QUERY_MAX . ' karakter · sisa ' . $r['left'] : 'kosong (tidak dicari)' ?></span></div>
        <div class="bar" role="img" aria-label="<?= $pct ?> persen terpakai"><span style="width:<?= $pct ?>%"></span></div>
        <?php if ($r['left'] < 0): ?><p class="err">Melewati batas. Kelompok ini dilewati cron sampai beberapa kata dinonaktifkan.</p><?php endif; ?>
        <?php if ($isK && $r['query'] !== ''): ?><details><summary>Lihat query</summary><code class="q"><?= h($r['query']) ?></code></details><?php endif; ?>
      </div>
    <?php endforeach; ?>
  </section>

  <form method="post" class="panel sec stack" id="usul">
    <input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="act" value="usul">
    <h2>Usulkan kata kunci</h2>
    <p class="muted">Usulan masuk antrean dan <b>tidak memicu pencarian apa pun</b>. Grup Telegram mendapat satu pemberitahuan singkat.</p>
    <label>Kata atau frasa<input name="term" required maxlength="60" placeholder="mis. makelar art"></label>
    <label>Kelompok<select name="grp">
      <option value="utama">Utama: menyebut nama langsung</option>
      <option value="terkait_pemicu">Terkait, pemicu (mis. broker, makelar, semarang)</option>
      <option value="terkait_konteks">Terkait, konteks (mis. vgen, commission, artist)</option></select></label>
    <label>Alasan<textarea name="reason" rows="2" maxlength="500" placeholder="Kenapa kata ini perlu dipantau?"></textarea></label>
    <button class="btn-primary">Kirim usulan</button>
  </form>

  <section class="panel sec" id="menunggu">
    <h2>Menunggu persetujuan (<?= count($by['menunggu']) ?>)</h2>
    <?php if (!$by['menunggu']): ?><p class="muted">Tidak ada usulan.</p><?php endif; ?>
    <?php foreach ($by['menunggu'] as $k): ?>
      <div class="kw">
        <div class="kw-main"><b><?= h($k['term']) ?></b> <span class="tag"><?= h(KW_GROUP_LABEL[$k['grp']]) ?></span>
          <span class="muted small">diusulkan <?= h((string)$k['proposed_by']) ?> · <?= $fmt($k['proposed_at']) ?></span>
          <?php if ($k['reason']): ?><span class="small">Alasan: <?= h($k['reason']) ?></span><?php endif; ?></div>
        <?php if ($isK): ?>
          <div class="kw-act">
            <form method="post"><input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="act" value="setuju"><input type="hidden" name="id" value="<?= (int)$k['id'] ?>"><button class="btn-primary">Setujui</button></form>
            <form method="post" class="inline"><input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="act" value="tolak"><input type="hidden" name="id" value="<?= (int)$k['id'] ?>">
              <label class="sr" for="tn<?= (int)$k['id'] ?>">Alasan tolak</label><input id="tn<?= (int)$k['id'] ?>" name="note" maxlength="300" placeholder="Alasan (opsional)"><button class="btn-danger">Tolak</button></form>
          </div>
        <?php endif; ?>
      </div>
    <?php endforeach; ?>
  </section>

  <section class="panel sec" id="aktif">
    <h2>Aktif (<?= count($by['aktif']) ?>)</h2>
    <p class="muted">Temuan 7 &amp; 30 hari dan persentase yang diabaikan (30 hari). Kata dengan lebih dari 70% hasil diabaikan ditandai <b>kandidat dihapus</b>.</p>
    <?php foreach (KW_GROUP_LABEL as $grp => $gl): $list = array_filter($by['aktif'], fn($k) => $k['grp'] === $grp); if (!$list) continue; ?>
      <h3 class="kw-group"><?= h($gl) ?></h3>
      <div class="kw-table" role="table" aria-label="<?= h($gl) ?>">
        <div class="kw-row kw-th" role="row"><span role="columnheader">Kata</span><span role="columnheader">7 hari</span><span role="columnheader">30 hari</span><span role="columnheader">Diabaikan</span><span role="columnheader"></span></div>
        <?php foreach ($list as $k): $st = kw_stat_for($stats, $k['term']); ?>
          <div class="kw-row<?= $st['candidate_remove'] ? ' cand' : '' ?>" role="row">
            <span role="cell"><b><?= h($k['term']) ?></b><?= $st['candidate_remove'] ? ' <span class="tag t-cand">kandidat dihapus</span>' : '' ?></span>
            <span role="cell"><?= $st['d7'] ?></span><span role="cell"><?= $st['d30'] ?></span>
            <span role="cell"><?= $st['pct_ignored'] === null ? '–' : $st['pct_ignored'] . '%' ?></span>
            <span role="cell"><?php if ($isK): ?><form method="post"><input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="act" value="nonaktif"><input type="hidden" name="id" value="<?= (int)$k['id'] ?>"><button class="btn-ghost">Nonaktifkan</button></form><?php endif; ?></span>
          </div>
        <?php endforeach; ?>
      </div>
    <?php endforeach; ?>
    <p class="muted small">Utama juga selalu memantau semua balasan ke <?= kw_reply_account() ? h(handle_label(kw_reply_account())) : '(akun belum diatur)' ?>. Kata pengecualian (kripto, saham, dll.) diatur di config.php (x_exclude_terms).</p>
  </section>

  <?php foreach (['nonaktif' => 'Nonaktif', 'ditolak' => 'Ditolak'] as $sk => $sl): if (!$by[$sk]) continue; ?>
  <details class="panel sec">
    <summary><h2 class="inline-h"><?= $sl ?> (<?= count($by[$sk]) ?>)</h2></summary>
    <?php foreach ($by[$sk] as $k): ?>
      <div class="kw"><div class="kw-main"><b><?= h($k['term']) ?></b> <span class="tag"><?= h(KW_GROUP_LABEL[$k['grp']]) ?></span>
        <span class="muted small"><?= h((string)$k['decided_by']) ?> · <?= $fmt($k['decided_at']) ?><?= $k['decision_note'] ? ' · ' . h($k['decision_note']) : '' ?></span></div>
        <?php if ($sk === 'nonaktif' && $isK): ?><form method="post"><input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="act" value="setuju"><input type="hidden" name="id" value="<?= (int)$k['id'] ?>"><button class="btn-ghost">Aktifkan lagi</button></form><?php endif; ?>
      </div>
    <?php endforeach; ?>
  </details>
  <?php endforeach; ?>
</div>
</body></html>
