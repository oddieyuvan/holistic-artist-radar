<?php
// Draf respons Claude: buat (atas permintaan, tombol), simpan versi final, nilai, tandai dipakai.
declare(strict_types=1);
require __DIR__ . '/app_path.php';
require_once APP_ROOT . '/src/bootstrap.php';
require_once APP_ROOT . '/src/auth.php';
require_once APP_ROOT . '/src/telegram.php';
require_once APP_ROOT . '/src/claude.php';
require_login();
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); exit; }
csrf_check();

$str = fn(string $k): string => is_string($_POST[$k] ?? null) ? $_POST[$k] : '';
$act = $str('act');
$me = current_user();
$go = function (string $tweetId, string $frag, string $msg = '', string $err = ''): never {
    $q = 'detail.php?id=' . rawurlencode($tweetId) . ($msg !== '' ? '&msg=' . rawurlencode($msg) : '') . ($err !== '' ? '&err=' . rawurlencode($err) : '');
    header('Location: ' . $q . $frag); exit;
};

if ($act === 'buat') {
    $id = $str('id');
    if (!ctype_digit($id) || strlen($id) > 25) { http_response_code(400); exit; }
    [$ok, $msg, $draftId] = draft_request($id, $me['email'], 'web', actor_label());
    if (!$ok) $go($id, '#draf', '', $msg);
    $d = draft_run($draftId);
    if (($d['status'] ?? '') === 'selesai') $go($id, "#draf-$draftId", "Draf #$draftId selesai. Ini hanya draf: edit, salin, lalu posting sendiri.");
    $go($id, "#draf-$draftId", '', "Draf #$draftId gagal: " . ($d['error'] ?? 'tidak diketahui'));
}

$did = (int)$str('draft');
$s = db()->prepare('SELECT * FROM drafts WHERE id = ?'); $s->execute([$did]); $d = $s->fetch();
if (!$d) { http_response_code(404); exit('Draf tidak ada.'); }
$tid = (string)$d['tweet_id'];

if ($act === 'simpan') {
    if ($d['status'] !== 'selesai') $go($tid, "#draf-$did", '', 'Draf belum selesai.');
    $orig = json_decode((string)$d['output_json'], true);
    $thread = is_array($_POST['thread'] ?? null) ? array_values(array_filter(array_map(fn($t) => is_string($t) ? trim(mb_substr($t, 0, 2000)) : '', $_POST['thread']), fn($t) => $t !== '')) : [];
    $final = [
        'balasan_singkat' => trim(mb_substr($str('balasan_singkat'), 0, 2000)),
        'thread' => array_slice($thread, 0, 5),
        'pernyataan_resmi' => trim(mb_substr($str('pernyataan_resmi'), 0, 10000)),
        // Bagian yang tidak diedit di form ikut dari versi asli, supaya ekspor final lengkap
        'klaim_dibantah' => $orig['klaim_dibantah'] ?? [], 'perlu_data' => $orig['perlu_data'] ?? [], 'catatan_risiko' => $orig['catatan_risiko'] ?? '',
    ];
    db()->prepare('UPDATE drafts SET final_json = ?, final_by = ?, final_at = ? WHERE id = ?')
        ->execute([json_encode($final, JSON_UNESCAPED_UNICODE), $me['email'], now_utc(), $did]);
    log_activity(actor_label(), 'draf_final', "temuan:$tid", "Draf #$did: versi final disimpan");
    $go($tid, "#draf-$did", 'Versi final disimpan.' . (mb_strlen($final['balasan_singkat']) > 280 ? ' Perhatian: balasan singkat masih lebih dari 280 karakter.' : ''));
}
if ($act === 'nilai') {
    $r = $str('rating') === '1' ? 1 : ($str('rating') === '-1' ? -1 : null);
    if ($r === null) $go($tid, "#draf-$did", '', 'Pilih 👍 atau 👎.');
    db()->prepare('UPDATE drafts SET rating = ?, rating_note = ?, rated_by = ?, rated_at = ? WHERE id = ?')
        ->execute([$r, mb_substr(trim($str('rating_note')), 0, 1000) ?: null, $me['email'], now_utc(), $did]);
    log_activity(actor_label(), 'draf_nilai', "temuan:$tid", "Draf #$did: " . ($r > 0 ? '👍' : '👎') . ($str('rating_note') !== '' ? ' · ' . cut($str('rating_note'), 150) : ''));
    $go($tid, "#draf-$did", 'Penilaian disimpan. Terima kasih, ini bahan melatih skill klarifikasi.');
}
if ($act === 'pakai') {
    $used = in_array($str('used'), ['dipakai', 'tidak_dipakai'], true) ? $str('used') : 'belum';
    $url = trim($str('x_url'));
    if ($url !== '' && !preg_match('~^https://(x|twitter)\.com/\w{1,15}/status/\d{5,25}(\?\S*)?$~', $url)) $go($tid, "#draf-$did", '', 'Link X tidak valid. Contoh: https://x.com/akun/status/123…');
    db()->prepare('UPDATE drafts SET used = ?, x_url = ? WHERE id = ?')->execute([$used, $url !== '' ? $url : null, $did]);
    log_activity(actor_label(), 'draf_pakai', "temuan:$tid", "Draf #$did: $used" . ($url !== '' ? " · $url" : ''));
    $go($tid, "#draf-$did", $used === 'dipakai' ? 'Ditandai sudah dipakai.' : 'Status pemakaian disimpan.');
}
http_response_code(400);
