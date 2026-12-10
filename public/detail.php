<?php
// Halaman detail satu temuan: isi lengkap, warna & riwayatnya, tindakan & hasil, arsip bukti, dan draf respons Claude.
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

$id = is_string($_GET['id'] ?? null) ? $_GET['id'] : '';
if (!ctype_digit($id) || strlen($id) > 25) { http_response_code(400); exit('Id tidak valid.'); }
$s = db()->prepare('SELECT * FROM findings WHERE tweet_id = ?'); $s->execute([$id]); $f = $s->fetch();
if (!$f) { http_response_code(404); exit('Temuan tidak ditemukan.'); }
$back = 'detail.php?id=' . $id;
$msg = is_string($_GET['msg'] ?? null) ? mb_substr($_GET['msg'], 0, 300) : '';
$err = is_string($_GET['err'] ?? null) ? mb_substr($_GET['err'], 0, 300) : '';

$hist = db()->prepare("SELECT at, actor, action, detail FROM activity_log WHERE target = ? ORDER BY id DESC LIMIT 50");
$hist->execute(["temuan:$id"]);
$hist = $hist->fetchAll();
$arch = db()->prepare('SELECT * FROM archives WHERE tweet_id = ? ORDER BY id DESC'); $arch->execute([$id]); $arch = $arch->fetchAll();
$drs = db()->prepare('SELECT * FROM drafts WHERE tweet_id = ? ORDER BY id DESC'); $drs->execute([$id]); $drs = $drs->fetchAll();
$fmt = fn(?string $t) => $t ? to_local($t)->format('d M Y, H.i') . ' WIB' : '–';
$csrf = h(csrf_token());
$disabled = claude_disabled_reason();

/** Satu kotak teks + tombol Salin. */
function copy_area(string $name, string $value, string $label, int $rows, int $draftId, bool $counter = false): string {
    $id = 'd' . $draftId . '-' . preg_replace('/\W/', '-', $name);
    return '<div class="field"><div class="field-head"><label for="' . $id . '">' . h($label) . '</label>'
        . ($counter ? '<span class="counter" data-for="' . $id . '" data-max="280"></span>' : '')
        . '<button type="button" class="btn-ghost copy" data-copy="' . $id . '">Salin</button></div>'
        . '<textarea id="' . $id . '" name="' . h($name) . '" rows="' . $rows . '">' . h($value) . '</textarea></div>';
}

page_start('Detail temuan · ' . app_name());
?>
<div class="wrap narrow">
  <?php app_header('Detail temuan'); ?>
  <a class="back" href="./">← Kembali ke dashboard</a>
  <?php if ($msg): ?><p class="ok-msg" role="status"><?= h($msg) ?></p><?php endif; ?>
  <?php if ($err): ?><p class="err" role="alert"><?= h($err) ?></p><?php endif; ?>

  <?= finding_card($f, $back, true) ?>

  <section class="panel sec" id="tindakan">
    <h2>Tindakan &amp; hasil</h2>
    <form method="post" action="action.php" class="stack">
      <input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="id" value="<?= h($id) ?>">
      <input type="hidden" name="back" value="<?= h($back) ?>"><input type="hidden" name="act" value="tindakan">
      <label>Tindakan<select name="tindakan"><option value="">– belum ada –</option>
        <?php foreach (TINDAKAN_LABEL as $k => $l): ?><option value="<?= $k ?>"<?= $f['tindakan'] === $k ? ' selected' : '' ?>><?= h($l) ?></option><?php endforeach; ?></select></label>
      <label>Hasil<select name="hasil"><option value="">– belum diisi –</option>
        <?php foreach (HASIL_LABEL as $k => $l): ?><option value="<?= $k ?>"<?= $f['hasil'] === $k ? ' selected' : '' ?>><?= h($l) ?></option><?php endforeach; ?></select></label>
      <label>Catatan hasil<textarea name="hasil_note" rows="2" maxlength="2000"><?= h($f['hasil_note'] ?? '') ?></textarea></label>
      <button class="btn-primary">Simpan tindakan</button>
      <?php if ($f['tindakan_at']): ?><p class="muted">Terakhir diisi <?= h((string)$f['tindakan_by']) ?> · <?= $fmt($f['tindakan_at']) ?></p><?php endif; ?>
    </form>
  </section>

  <section class="panel sec" id="arsip">
    <h2>Arsip bukti</h2>
    <p class="muted">Temuan merah diarsipkan otomatis (respons JSON asli X, data post, gambar yang diunduh, dan hash SHA-256). File disimpan di folder server yang tidak bisa dibuka dari browser.</p>
    <?php if ($arch || $f['post_state']): $ps = $f['post_state'] ?? null; ?>
      <p class="pstate-line"><span class="pstate ps-<?= h($ps ?? 'belum') ?>"><?= icon(['ada' => 'check2', 'dihapus' => 'trash', 'tidak_tersedia' => 'lock'][$ps] ?? 'clock', 14) ?><?= h(POST_STATE_LABEL[$ps] ?? 'Belum dicek') ?></span>
        <span class="muted small">Kondisi post di X<?= $f['post_checked_at'] ? ', dicek ' . $fmt($f['post_checked_at']) : '' ?><?= $f['post_gone_at'] ? ' · hilang sejak ' . $fmt($f['post_gone_at']) : '' ?><?= $f['post_state_note'] ? '. ' . h((string)$f['post_state_note']) : '' ?></span></p>
    <?php endif; ?>
    <?php foreach ($arch as $a): $files = json_decode($a['files_json'], true) ?: []; ?>
      <div class="arch">
        <div><strong>Arsip #<?= (int)$a['id'] ?></strong> · <?= h(ARCHIVE_REASON_LABEL[$a['reason']] ?? $a['reason']) ?> · <?= $fmt($a['created_at']) ?> · <?= h((string)$a['created_by']) ?></div>
        <ul class="hashes"><?php foreach ($files as $n => $m): ?><li><code><?= h($n) ?></code> <span class="muted"><?= number_format((int)$m['size']) ?> byte · SHA-256 <code class="hash"><?= h($m['sha256']) ?></code></span></li><?php endforeach; ?></ul>
        <a class="btn-primary" href="archive.php?id=<?= (int)$a['id'] ?>">Unduh arsip (.zip)</a>
      </div>
    <?php endforeach; ?>
    <?php if (!$arch): ?><p>Belum ada arsip.</p><?php endif; ?>
    <a class="chip-link" href="arsip.php"><?= icon('archive', 16) ?>&nbsp;Lihat semua arsip bukti</a>
    <?php if (is_koordinator()): ?>
      <form method="post" action="archive.php"><input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="act" value="buat"><input type="hidden" name="tweet_id" value="<?= h($id) ?>">
        <button class="btn-ghost">Arsipkan sekarang (koordinator)</button></form>
    <?php endif; ?>
  </section>

  <section class="panel sec" id="draf">
    <h2>Draf respons (Claude)</h2>
    <p class="muted">Hanya draf. Sistem tidak pernah memposting ke X: salin, edit, lalu posting sendiri. Biaya Claude bulan ini $<?= number_format(claude_month_cost(), 2) ?> dari $<?= number_format(claude_budget(), 2) ?>.</p>
    <form method="post" action="draft.php"><input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="act" value="buat"><input type="hidden" name="id" value="<?= h($id) ?>">
      <button class="btn-primary"<?= $disabled ? ' disabled' : '' ?>>✍️ Buat draf respons</button></form>
    <?php if ($disabled): ?><p class="err"><?= h($disabled) ?></p><?php endif; ?>

    <?php foreach ($drs as $d):
      $o = json_decode((string)$d['output_json'], true);
      $fin = json_decode((string)$d['final_json'], true);
      $cur = is_array($fin) ? $fin + (array)$o : $o;
      $warn = json_decode((string)$d['warnings'], true) ?: [];
      $did = (int)$d['id'];
    ?>
      <article class="draft" id="draf-<?= $did ?>">
        <header class="draft-head">
          <strong>Draf #<?= $did ?></strong>
          <span class="badge b-<?= $d['status'] === 'selesai' ? 'ditangani' : ($d['status'] === 'gagal' ? 'gagal' : 'ditinjau') ?>"><?= h(ucfirst($d['status'])) ?></span>
          <?php if ($d['used'] === 'dipakai'): ?><span class="badge b-baru">Sudah dipakai</span><?php elseif ($d['used'] === 'tidak_dipakai'): ?><span class="badge b-diabaikan">Tidak dipakai</span><?php endif; ?>
          <?php if ($d['rating'] !== null): ?><span><?= (int)$d['rating'] > 0 ? '👍' : '👎' ?></span><?php endif; ?>
        </header>
        <p class="muted small"><?= h((string)$d['created_by']) ?> · <?= $fmt($d['created_at']) ?> · via <?= h($d['via']) ?> · <?= h((string)$d['model']) ?>
          · token in <?= (int)$d['input_tokens'] ?> / out <?= (int)$d['output_tokens'] ?> / cache <?= (int)$d['cache_read_tokens'] ?> baca, <?= (int)$d['cache_write_tokens'] ?> tulis · $<?= number_format((float)$d['cost_usd'], 4) ?>
          · prompt <code><?= h(substr((string)$d['prompt_hash'], 0, 10)) ?></code> · knowledge <code><?= h(substr((string)$d['knowledge_hash'], 0, 10)) ?></code></p>
        <?php if ($d['status'] === 'gagal'): ?><p class="err"><?= h((string)$d['error']) ?></p><?php endif; ?>
        <?php if (in_array($d['status'], ['antre', 'proses'], true)): ?><p>Sedang dibuat… muat ulang halaman ini sebentar lagi.</p><?php endif; ?>
        <?php if ($warn): ?><ul class="warns"><?php foreach ($warn as $w): ?><li>⚠️ <?= h((string)$w) ?></li><?php endforeach; ?></ul><?php endif; ?>

        <?php if (is_array($o)): ?>
        <div class="dtabs" role="tablist" aria-label="Jenis output draf #<?= $did ?>">
          <?php foreach (['singkat' => 'Balasan singkat', 'thread' => 'Thread', 'resmi' => 'Pernyataan resmi', 'klaim' => 'Klaim dibantah (' . count($o['klaim_dibantah']) . ')', 'perlu' => 'Perlu data (' . count($o['perlu_data']) . ')', 'risiko' => 'Catatan risiko'] as $tk => $tl): ?>
            <button type="button" role="tab" class="dtab" data-panel="p<?= $did ?>-<?= $tk ?>" aria-selected="<?= $tk === 'singkat' ? 'true' : 'false' ?>"><?= h($tl) ?></button>
          <?php endforeach; ?>
        </div>
        <form method="post" action="draft.php" class="draft-form">
          <input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="act" value="simpan"><input type="hidden" name="draft" value="<?= $did ?>">
          <div class="dpanel" id="p<?= $did ?>-singkat" role="tabpanel"><?= copy_area('balasan_singkat', (string)$cur['balasan_singkat'], 'Balasan singkat (maks. 280 karakter)', 4, $did, true) ?></div>
          <div class="dpanel" id="p<?= $did ?>-thread" role="tabpanel">
            <?php $th = (array)$cur['thread']; for ($i = 0; $i < 5; $i++): if ($i >= count($th) && $i >= 2) break; ?>
              <?= copy_area("thread[$i]", (string)($th[$i] ?? ''), 'Post ' . ($i + 1), 3, $did, true) ?>
            <?php endfor; ?>
            <?php if (count($th) < 5): ?><?= copy_area('thread[' . max(2, count($th)) . ']', '', 'Post tambahan (opsional)', 2, $did, true) ?><?php endif; ?>
          </div>
          <div class="dpanel" id="p<?= $did ?>-resmi" role="tabpanel"><?= copy_area('pernyataan_resmi', (string)$cur['pernyataan_resmi'], 'Pernyataan resmi', 8, $did) ?></div>
          <div class="dpanel" id="p<?= $did ?>-klaim" role="tabpanel">
            <?php if (!$o['klaim_dibantah']): ?><p class="muted">Tidak ada klaim yang bisa dijawab dari knowledge/.</p><?php endif; ?>
            <ul class="claims"><?php foreach ($o['klaim_dibantah'] as $k): ?><li><b><?= h($k['klaim']) ?></b><br><?= h($k['jawaban']) ?><br><span class="muted">Sumber: <code><?= h($k['sumber']) ?></code></span></li><?php endforeach; ?></ul>
          </div>
          <div class="dpanel" id="p<?= $did ?>-perlu" role="tabpanel">
            <?php if (!$o['perlu_data']): ?><p class="muted">Kosong.</p><?php endif; ?>
            <ul class="claims"><?php foreach ($o['perlu_data'] as $k): ?><li><?= h((string)$k) ?></li><?php endforeach; ?></ul>
            <p class="muted">Klaim ini belum bisa dijawab. Tambahkan faktanya ke folder knowledge/ di server, lalu buat draf baru.</p>
          </div>
          <div class="dpanel" id="p<?= $did ?>-risiko" role="tabpanel"><p><?= $o['catatan_risiko'] !== '' ? nl2br(h($o['catatan_risiko'])) : '<span class="muted">Tidak ada catatan.</span>' ?></p></div>
          <button class="btn-primary">Simpan versi final</button>
          <?php if ($d['final_at']): ?><span class="muted small">Final terakhir disimpan <?= h((string)$d['final_by']) ?> · <?= $fmt($d['final_at']) ?></span><?php endif; ?>
        </form>

        <?php if (is_array($fin)): ?>
          <details class="diff"><summary>Perbedaan final vs. draf asli</summary>
            <?php foreach (['balasan_singkat' => 'Balasan singkat', 'pernyataan_resmi' => 'Pernyataan resmi'] as $fk => $fl): ?>
              <h4><?= $fl ?></h4><p class="difftext"><?= diff_html((string)$o[$fk], (string)($fin[$fk] ?? '')) ?></p>
            <?php endforeach; ?>
            <h4>Thread</h4><p class="difftext"><?= diff_html(implode("\n\n", (array)$o['thread']), implode("\n\n", (array)($fin['thread'] ?? []))) ?></p>
          </details>
        <?php endif; ?>

        <div class="draft-actions">
          <form method="post" action="draft.php" class="rate"><input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="act" value="nilai"><input type="hidden" name="draft" value="<?= $did ?>">
            <label class="grow">Alasan penilaian<input name="rating_note" maxlength="1000" value="<?= h((string)$d['rating_note']) ?>" placeholder="Mis. nada terlalu kaku, fakta kurang"></label>
            <button name="rating" value="1" class="btn-ghost<?= (int)$d['rating'] === 1 ? ' cur' : '' ?>" aria-label="Bagus">👍</button>
            <button name="rating" value="-1" class="btn-ghost<?= (int)$d['rating'] === -1 ? ' cur' : '' ?>" aria-label="Kurang">👎</button>
          </form>
          <form method="post" action="draft.php" class="rate"><input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="act" value="pakai"><input type="hidden" name="draft" value="<?= $did ?>">
            <label class="grow">Link post klarifikasi di X (kalau sudah diposting)<input name="x_url" type="url" maxlength="300" value="<?= h((string)$d['x_url']) ?>" placeholder="https://x.com/…/status/…"></label>
            <button name="used" value="dipakai" class="btn-primary">Tandai sudah dipakai</button>
            <button name="used" value="tidak_dipakai" class="btn-ghost">Tidak dipakai</button>
          </form>
        </div>
        <?php endif; ?>
      </article>
    <?php endforeach; ?>
  </section>

  <section class="panel sec">
    <h2>Riwayat</h2>
    <p class="muted">Ditemukan <?= $fmt($f['found_at']) ?> · warna awal otomatis<?= $f['red_sent_at'] ? ' · pesan merah ke grup ' . $fmt($f['red_sent_at']) : '' ?></p>
    <ul class="hist"><?php foreach ($hist as $hh): ?><li><span class="muted"><?= $fmt($hh['at']) ?></span> · <b><?= h($hh['actor']) ?></b> · <?= h($hh['action']) ?><?= $hh['detail'] ? ': ' . h($hh['detail']) : '' ?></li><?php endforeach; ?>
      <?php if (!$hist): ?><li class="muted">Belum ada perubahan.</li><?php endif; ?></ul>
  </section>
</div>
<script>
(function () {
  // Tab per jenis output (tanpa JS semua panel tampil berurutan)
  document.querySelectorAll('.draft').forEach(function (d) {
    var tabs = d.querySelectorAll('.dtab'), panels = d.querySelectorAll('.dpanel');
    if (!tabs.length) return;
    function show(id) {
      panels.forEach(function (p) { p.hidden = p.id !== id; });
      tabs.forEach(function (t) { t.setAttribute('aria-selected', t.dataset.panel === id ? 'true' : 'false'); });
    }
    tabs.forEach(function (t) { t.addEventListener('click', function () { show(t.dataset.panel); }); });
    show(tabs[0].dataset.panel);
  });
  document.querySelectorAll('.copy').forEach(function (b) {
    b.addEventListener('click', function () {
      var el = document.getElementById(b.dataset.copy);
      (navigator.clipboard ? navigator.clipboard.writeText(el.value) : Promise.reject()).catch(function () { el.select(); document.execCommand('copy'); });
      b.textContent = 'Tersalin ✓'; setTimeout(function () { b.textContent = 'Salin'; }, 1500);
    });
  });
  document.querySelectorAll('.counter').forEach(function (c) {
    var el = document.getElementById(c.dataset.for), max = +c.dataset.max;
    function upd() { var n = Array.from(el.value).length; c.textContent = n + '/' + max; c.classList.toggle('over', n > max); }
    el.addEventListener('input', upd); upd();
  });
})();
</script>
</body></html>
