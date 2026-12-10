<?php
// Ekspor semua draf (asli + final + penilaian + konteks post) ke JSONL dan CSV. Khusus koordinator.
declare(strict_types=1);
require __DIR__ . '/app_path.php';
require_once APP_ROOT . '/src/bootstrap.php';
require_once APP_ROOT . '/src/auth.php';
require_once APP_ROOT . '/src/telegram.php';
require_once APP_ROOT . '/src/claude.php';
require_once APP_ROOT . '/src/ui.php';
require_koordinator();

/** Satu baris ekspor per draf. */
function export_rows(): array {
    $rows = db()->query('SELECT d.*, f.text AS f_text, f.kind AS f_kind, f.color AS f_color, f.matched AS f_matched, f.lang AS f_lang,
        f.parent_text AS f_parent_text, f.like_count, f.repost_count, f.reply_count, f.quote_count, f.created_at AS f_created_at, f.tindakan, f.hasil
        FROM drafts d LEFT JOIN findings f ON f.tweet_id = d.tweet_id ORDER BY d.id')->fetchAll();
    $out = [];
    foreach ($rows as $r) {
        $ctx = json_decode((string)$r['context_json'], true);
        if (!is_array($ctx)) $ctx = ['jenis' => $r['f_kind'], 'warna' => $r['f_color'], 'kata_kunci_cocok' => matched_display($r['f_matched']), 'bahasa_post' => $r['f_lang'],
            'teks_post' => $r['f_text'], 'post_induk_atau_dikutip' => $r['f_parent_text'] ? ['teks' => $r['f_parent_text']] : null,
            'metrik' => ['suka' => (int)$r['like_count'], 'repost' => (int)$r['repost_count'], 'balasan' => (int)$r['reply_count'], 'kutipan' => (int)$r['quote_count']],
            'waktu_post_utc' => $r['f_created_at']];
        $out[] = [
            'draft_id' => (int)$r['id'], 'tweet_id' => $r['tweet_id'], 'post_url' => post_url((string)$r['tweet_id']),
            'status' => $r['status'], 'via' => $r['via'], 'dibuat_oleh' => $r['created_by'], 'dibuat_utc' => $r['created_at'],
            'model' => $r['model'], 'output_version' => (int)$r['output_version'], 'prompt_hash' => $r['prompt_hash'], 'knowledge_hash' => $r['knowledge_hash'],
            'token' => ['input' => (int)$r['input_tokens'], 'output' => (int)$r['output_tokens'], 'cache_tulis' => (int)$r['cache_write_tokens'], 'cache_baca' => (int)$r['cache_read_tokens']],
            'biaya_usd' => round((float)$r['cost_usd'], 5),
            'konteks_post' => $ctx,
            'output_asli' => json_decode((string)$r['output_json'], true),
            'output_final' => json_decode((string)$r['final_json'], true),
            'final_oleh' => $r['final_by'], 'final_utc' => $r['final_at'],
            'peringatan' => json_decode((string)$r['warnings'], true) ?: [],
            'error' => $r['error'],
            'penilaian' => $r['rating'] === null ? null : ((int)$r['rating'] > 0 ? 'bagus' : 'kurang'),
            'alasan_penilaian' => $r['rating_note'], 'dinilai_oleh' => $r['rated_by'],
            'pemakaian' => $r['used'], 'link_x_klarifikasi' => $r['x_url'],
            'tindakan_temuan' => $r['tindakan'], 'hasil_temuan' => $r['hasil'],
        ];
    }
    return $out;
}

/** Sel CSV aman: cegah formula Excel/Sheets (=, +, -, @) dari isi post atau output Claude. */
function csv_cell(mixed $v): string {
    if (is_array($v)) $v = json_encode($v, JSON_UNESCAPED_UNICODE);
    $v = (string)($v ?? '');
    if ($v !== '' && strpbrk($v[0], "=+-@\t\r") !== false) $v = "'" . $v;
    return $v;
}

$fmt = is_string($_GET['format'] ?? null) ? $_GET['format'] : '';
if ($fmt === 'jsonl' || $fmt === 'csv') {
    $rows = export_rows();
    log_activity(actor_label(), 'ekspor_draf', 'draf', strtoupper($fmt) . ': ' . count($rows) . ' draf');
    $name = 'draf-klarifikasi-' . gmdate('Ymd-His') . '.' . $fmt;
    header('Content-Disposition: attachment; filename="' . $name . '"');
    if ($fmt === 'jsonl') {
        header('Content-Type: application/x-ndjson; charset=utf-8');
        foreach ($rows as $r) echo json_encode($r, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), "\n";
        exit;
    }
    header('Content-Type: text/csv; charset=utf-8');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");   // BOM supaya Excel membaca UTF-8
    $cols = ['draft_id', 'tweet_id', 'post_url', 'status', 'via', 'dibuat_oleh', 'dibuat_utc', 'model', 'output_version', 'prompt_hash', 'knowledge_hash',
        'token_input', 'token_output', 'token_cache_tulis', 'token_cache_baca', 'biaya_usd', 'jenis', 'warna', 'bahasa_post', 'kata_kunci_cocok', 'teks_post', 'post_induk',
        'balasan_singkat_asli', 'balasan_singkat_final', 'thread_asli', 'thread_final', 'pernyataan_resmi_asli', 'pernyataan_resmi_final',
        'klaim_dibantah', 'perlu_data', 'catatan_risiko', 'peringatan', 'penilaian', 'alasan_penilaian', 'pemakaian', 'link_x_klarifikasi', 'tindakan_temuan', 'hasil_temuan', 'error'];
    fputcsv($out, $cols, ',', '"', '');
    foreach ($rows as $r) {
        $o = $r['output_asli'] ?? []; $f = $r['output_final'] ?? []; $c = $r['konteks_post'];
        fputcsv($out, array_map('csv_cell', [
            $r['draft_id'], $r['tweet_id'], $r['post_url'], $r['status'], $r['via'], $r['dibuat_oleh'], $r['dibuat_utc'], $r['model'], $r['output_version'], $r['prompt_hash'], $r['knowledge_hash'],
            $r['token']['input'], $r['token']['output'], $r['token']['cache_tulis'], $r['token']['cache_baca'], $r['biaya_usd'],
            $c['jenis'] ?? '', $c['warna'] ?? '', $c['bahasa_post'] ?? '', $c['kata_kunci_cocok'] ?? '', $c['teks_post'] ?? '', $c['post_induk_atau_dikutip']['teks'] ?? '',
            $o['balasan_singkat'] ?? '', $f['balasan_singkat'] ?? '', $o['thread'] ?? [], $f['thread'] ?? [], $o['pernyataan_resmi'] ?? '', $f['pernyataan_resmi'] ?? '',
            $o['klaim_dibantah'] ?? [], $o['perlu_data'] ?? [], $o['catatan_risiko'] ?? '', $r['peringatan'], $r['penilaian'], $r['alasan_penilaian'],
            $r['pemakaian'], $r['link_x_klarifikasi'], $r['tindakan_temuan'], $r['hasil_temuan'], $r['error'],
        ]), ',', '"', '');
    }
    fclose($out);
    exit;
}

$one = fn(string $sql) => (int)db()->query($sql)->fetchColumn();
page_start('Ekspor draf · ' . app_name());
?>
<div class="wrap narrow">
  <?php app_header('Ekspor draf'); ?>
  <section class="panel sec stack">
    <h2>Ekspor draf klarifikasi</h2>
    <p>Berisi semua draf: output asli Claude, versi final yang diedit member, penilaian 👍/👎 dan alasannya, status pemakaian, link post klarifikasi di X, hash prompt &amp; knowledge, token &amp; biaya, serta konteks post. Bahan untuk membangun skill klarifikasi.</p>
    <p class="muted"><?= $one('SELECT COUNT(*) FROM drafts') ?> draf · <?= $one("SELECT COUNT(*) FROM drafts WHERE final_json IS NOT NULL") ?> punya versi final · <?= $one('SELECT COUNT(*) FROM drafts WHERE rating IS NOT NULL') ?> sudah dinilai · <?= $one("SELECT COUNT(*) FROM drafts WHERE used = 'dipakai'") ?> dipakai</p>
    <a class="btn-primary" href="export.php?format=jsonl">Unduh JSONL</a>
    <a class="btn-secondary" href="export.php?format=csv">Unduh CSV (Excel / Google Sheets)</a>
  </section>
</div>
</body></html>
