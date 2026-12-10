<?php
// Arsip bukti: unduh .zip (semua pengguna yang login) dan arsip manual (koordinator).
declare(strict_types=1);
require __DIR__ . '/app_path.php';
require_once APP_ROOT . '/src/bootstrap.php';
require_once APP_ROOT . '/src/auth.php';
require_once APP_ROOT . '/src/archive.php';
require_login();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    require_koordinator();
    $id = is_string($_POST['tweet_id'] ?? null) ? $_POST['tweet_id'] : '';
    if (!ctype_digit($id) || strlen($id) > 25) { http_response_code(400); exit; }
    try { $aid = archive_finding($id, actor_label(), 'manual'); $q = '&msg=' . rawurlencode("Arsip #$aid dibuat."); }
    catch (Throwable $e) { $q = '&err=' . rawurlencode('Arsip gagal: ' . $e->getMessage()); }
    header('Location: detail.php?id=' . $id . $q . '#arsip'); exit;
}

$aid = (int)($_GET['id'] ?? 0);
$a = $aid > 0 ? archive_get($aid) : null;
if (!$a) { http_response_code(404); exit('Arsip tidak ada.'); }
try { $zip = archive_zip($a); }
catch (Throwable $e) { http_response_code(500); exit(h($e->getMessage())); }
log_activity(actor_label(), 'arsip_unduh', 'temuan:' . $a['tweet_id'], "Arsip #$aid diunduh");
header('Content-Type: application/zip');
header('Content-Disposition: attachment; filename="arsip-' . $a['tweet_id'] . '-' . $aid . '.zip"');
header('Content-Length: ' . filesize($zip));
readfile($zip);
@unlink($zip);
