<?php
// Ubah status / warna / catatan / tindakan dari dashboard. Status & warna juga tersinkron ke tombol di pesan Telegram.
declare(strict_types=1);
require __DIR__ . '/app_path.php';
require_once APP_ROOT . '/src/bootstrap.php';
require_once APP_ROOT . '/src/auth.php';
require_once APP_ROOT . '/src/telegram.php';
require_once APP_ROOT . '/src/colors.php';
require_login();
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); exit; }
csrf_check();

$str = fn(string $k): ?string => isset($_POST[$k]) && is_string($_POST[$k]) ? $_POST[$k] : null;
$id = $str('id') ?? '';
$st = $str('status') ?? '';
$col = $str('color') ?? '';
$note = $str('note') !== null ? mb_substr(trim($str('note')), 0, 1000) : null;
if (!ctype_digit($id) || strlen($id) > 25) { http_response_code(400); exit; }
$s = db()->prepare('SELECT * FROM findings WHERE tweet_id = ?'); $s->execute([$id]); $f = $s->fetch();
if (!$f) { http_response_code(404); exit('Temuan tidak ada.'); }
$actor = actor_label();
$ajax = $str('ajax') === '1';
$before = ['status' => $f['status'], 'color' => $f['color']];
$sync = function (array $f): void {
    if (!$f['tg_message_id']) return;
    try { tg('editMessageReplyMarkup', ['chat_id' => cfg('tg_chat_id'), 'message_id' => (int)$f['tg_message_id'], 'reply_markup' => tg_keyboard($f)]); }
    catch (Throwable $e) {}
};
$reply = function (array $out) use ($id): void {
    header('Content-Type: application/json');
    $s = db()->prepare('SELECT status, color FROM findings WHERE tweet_id = ?'); $s->execute([$id]);
    echo json_encode($out + ['ok' => true, 'now' => $s->fetch() ?: null]);
    exit;
};

// Batalkan perubahan status/warna terakhir untuk temuan ini (disimpan di sesi saat perubahan dibuat)
if ($str('undo') === '1') {
    $u = $_SESSION['undo'][$id] ?? null;
    unset($_SESSION['undo'][$id]);
    if (!$u) { if ($ajax) $reply(['ok' => false, 'msg' => 'Tidak ada yang bisa dibatalkan.']); header('Location: ./'); exit; }
    db()->prepare('UPDATE findings SET status = ?, pic = ?, status_at = ?, color = ?, color_source = ?, color_reason = ?, color_by = ?, color_at = ? WHERE tweet_id = ?')
        ->execute([$u['status'], $u['pic'], $u['status_at'], $u['color'], $u['color_source'], $u['color_reason'], $u['color_by'], $u['color_at'], $id]);
    log_activity($actor, 'batalkan', "temuan:$id", 'Dikembalikan ke ' . STATUS_LABEL[$u['status']] . ' · ' . COLOR_LABEL[$u['color']]);
    $sync(array_merge($f, $u));
    if ($ajax) $reply(['msg' => 'Dibatalkan.']);
    header('Location: ./#f' . $id); exit;
}
if (isset(STATUS_LABEL[$st]) || isset(COLOR_LABEL[$col])) {
    $_SESSION['undo'][$id] = array_intersect_key($f, array_flip(['status', 'pic', 'status_at', 'color', 'color_source', 'color_reason', 'color_by', 'color_at']));
    if (count($_SESSION['undo']) > 30) array_shift($_SESSION['undo']);
}

if (isset(STATUS_LABEL[$st])) {
    db()->prepare('UPDATE findings SET status = ?, pic = ?, status_at = ? WHERE tweet_id = ?')
        ->execute([$st, user_label(), now_utc(), $id]);
    log_activity($actor, 'status', "temuan:$id", STATUS_LABEL[$f['status']] . ' → ' . STATUS_LABEL[$st]);
    $f['status'] = $st;
    $sync($f);
}
if (isset(COLOR_LABEL[$col])) {
    color_set_manual($id, $col, actor_label());
}
if ($note !== null) {
    db()->prepare('UPDATE findings SET note = ? WHERE tweet_id = ?')->execute([$note, $id]);
    log_activity($actor, 'catatan', "temuan:$id", cut($note, 200));
}
// Tindakan & hasil (halaman detail)
if ($str('act') === 'tindakan') {
    $t = $str('tindakan') ?? ''; $hs = $str('hasil') ?? '';
    $t = isset(TINDAKAN_LABEL[$t]) ? $t : null;
    $hs = isset(HASIL_LABEL[$hs]) ? $hs : null;
    $hn = mb_substr(trim($str('hasil_note') ?? ''), 0, 2000);
    db()->prepare('UPDATE findings SET tindakan = ?, hasil = ?, hasil_note = ?, tindakan_by = ?, tindakan_at = ? WHERE tweet_id = ?')
        ->execute([$t, $hs, $hn !== '' ? $hn : null, user_label(), now_utc(), $id]);
    log_activity($actor, 'tindakan', "temuan:$id", ($t ? TINDAKAN_LABEL[$t] : '–') . ' / ' . ($hs ? HASIL_LABEL[$hs] : '–') . ($hn !== '' ? ' · ' . cut($hn, 200) : ''));
}

if ($ajax) $reply(['before' => $before, 'undo' => isset($_SESSION['undo'][$id])]);

// Hanya kembali ke halaman dashboard sendiri ("./", "./?...", "room.php?k=..." atau "detail.php?id=..."), bukan ke situs lain
$back = $str('back') ?? './';
if (!preg_match('~^(\./(\?[^#\s\\\\]*)?|detail\.php\?id=\d{1,25}|room\.php\?k=[a-z0-9]{1,12})$~', $back)) $back = './';
header('Location: ' . $back . (str_starts_with($back, 'detail.php') ? '' : '#f' . $id));
