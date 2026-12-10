<?php
// Aturan warna otomatis (koordinator): frasa → merah/kuning, aktif/nonaktif. Tanpa AI.
declare(strict_types=1);
require __DIR__ . '/app_path.php';
require_once APP_ROOT . '/src/bootstrap.php';
require_once APP_ROOT . '/src/auth.php';
require_once APP_ROOT . '/src/telegram.php';
require_once APP_ROOT . '/src/colors.php';
require_once APP_ROOT . '/src/claude.php';
require_once APP_ROOT . '/src/ui.php';
require_koordinator();

$msg = ''; $err = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $p = fn(string $k): string => is_string($_POST[$k] ?? null) ? trim($_POST[$k]) : '';
    $act = $p('act');
    $level = in_array($p('level'), ['merah', 'kuning'], true) ? $p('level') : '';
    if ($act === 'tambah') {
        $ph = trim(preg_replace('/\s+/u', ' ', $p('phrase')));
        if ($e = color_phrase_invalid($ph)) $err = $e;
        elseif (!$level) $err = 'Pilih level.';
        else {
            $s = db()->prepare('SELECT 1 FROM color_rules WHERE phrase_norm = ?'); $s->execute([mb_strtolower($ph)]);
            if ($s->fetchColumn()) $err = "Frasa \"$ph\" sudah ada.";
            else {
                db()->prepare('INSERT INTO color_rules (phrase, phrase_norm, level, active, created_by, created_at) VALUES (?, ?, ?, 1, ?, ?)')
                    ->execute([$ph, mb_strtolower($ph), $level, actor_label(), now_utc()]);
                log_activity(actor_label(), 'aturan_tambah', 'aturan', "$ph → $level");
                $msg = "Aturan \"$ph\" → " . COLOR_LABEL[$level] . ' ditambahkan. Berlaku untuk temuan baru.';
            }
        }
    } else {
        $id = (int)$p('id');
        $s = db()->prepare('SELECT * FROM color_rules WHERE id = ?'); $s->execute([$id]); $r = $s->fetch();
        if (!$r) $err = 'Aturan tidak ada.';
        elseif ($act === 'toggle') {
            db()->prepare('UPDATE color_rules SET active = ?, updated_by = ?, updated_at = ? WHERE id = ?')->execute([$r['active'] ? 0 : 1, actor_label(), now_utc(), $id]);
            log_activity(actor_label(), 'aturan_' . ($r['active'] ? 'nonaktif' : 'aktif'), 'aturan', $r['phrase']);
            $msg = "\"{$r['phrase']}\" " . ($r['active'] ? 'dinonaktifkan.' : 'diaktifkan.');
        } elseif ($act === 'level' && $level) {
            db()->prepare('UPDATE color_rules SET level = ?, updated_by = ?, updated_at = ? WHERE id = ?')->execute([$level, actor_label(), now_utc(), $id]);
            log_activity(actor_label(), 'aturan_level', 'aturan', "{$r['phrase']}: {$r['level']} → $level");
            $msg = "\"{$r['phrase']}\" sekarang " . COLOR_LABEL[$level] . '.';
        } elseif ($act === 'hapus') {
            db()->prepare('DELETE FROM color_rules WHERE id = ?')->execute([$id]);
            log_activity(actor_label(), 'aturan_hapus', 'aturan', "{$r['phrase']} ({$r['level']})");
            $msg = "\"{$r['phrase']}\" dihapus.";
        }
    }
}
$rules = db()->query("SELECT * FROM color_rules ORDER BY level = 'merah' DESC, phrase_norm")->fetchAll();
$csrf = h(csrf_token());
page_start('Aturan warna · ' . app_name());
?>
<div class="wrap narrow">
  <?php app_header('Aturan warna otomatis'); ?>
  <?php if ($msg): ?><p class="ok-msg" role="status"><?= h($msg) ?></p><?php endif; ?>
  <?php if ($err): ?><p class="err" role="alert"><?= h($err) ?></p><?php endif; ?>
  <?= color_legend() ?>
  <section class="panel sec">
    <h2>Cara kerja</h2>
    <p>Warna dihitung dari teks post saat ditemukan (tanpa AI). Level = level tertinggi dari frasa yang cocok. <b>Kuning naik jadi merah</b> kalau suka + repost + kutipan ≥ <?= color_reach_threshold() ?> (atur di config.php: <code>color_reach_threshold</code>). Post yang menyebut nama langsung (kelompok <b>utama</b>) minimal <b><?= h(COLOR_LABEL[utama_min_color()]) ?></b>. Tambahkan <code>*</code> di akhir frasa untuk mencocokkan awalan kata: <code>scamm*</code> cocok dengan <i>scammed, scammer, scammy</i>. Perubahan aturan berlaku untuk temuan baru; temuan lama bisa diubah manual dengan satu tombol.</p>
  </section>
  <form method="post" class="panel sec stack">
    <input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="act" value="tambah">
    <h2>Tambah aturan</h2>
    <label>Frasa<input name="phrase" required maxlength="60" placeholder="mis. penipuan atau scamm*"></label>
    <label>Level<select name="level"><option value="merah">🔴 Merah</option><option value="kuning">🟡 Kuning</option></select></label>
    <button class="btn-primary">Tambah</button>
  </form>
  <section class="panel sec">
    <h2>Semua aturan (<?= count($rules) ?>)</h2>
    <?php foreach ($rules as $r): ?>
      <div class="kw rule c-<?= h($r['level']) ?><?= $r['active'] ? '' : ' off' ?>">
        <div class="kw-main"><b><?= h($r['phrase']) ?></b> <?= color_badge($r['level']) ?><?= $r['active'] ? '' : ' <span class="tag">nonaktif</span>' ?></div>
        <div class="kw-act">
          <form method="post"><input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="act" value="level"><input type="hidden" name="id" value="<?= (int)$r['id'] ?>">
            <input type="hidden" name="level" value="<?= $r['level'] === 'merah' ? 'kuning' : 'merah' ?>"><button class="btn-ghost">Jadikan <?= $r['level'] === 'merah' ? 'kuning' : 'merah' ?></button></form>
          <form method="post"><input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="act" value="toggle"><input type="hidden" name="id" value="<?= (int)$r['id'] ?>"><button class="btn-ghost"><?= $r['active'] ? 'Nonaktifkan' : 'Aktifkan' ?></button></form>
          <form method="post" onsubmit="return confirm('Hapus aturan ini?')"><input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="act" value="hapus"><input type="hidden" name="id" value="<?= (int)$r['id'] ?>"><button class="btn-danger">Hapus</button></form>
        </div>
      </div>
    <?php endforeach; ?>
  </section>
</div>
</body></html>
