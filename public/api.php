<?php
// Dipakai dashboard untuk cek "ada temuan baru?" tiap 60 detik.
declare(strict_types=1);
require __DIR__ . '/app_path.php';
require_once APP_ROOT . '/src/bootstrap.php';
require_once APP_ROOT . '/src/auth.php';
require_login();
header('Content-Type: application/json');

$since = is_string($_GET['since'] ?? null) ? $_GET['since'] : '';
if ($since === '' || !ctype_digit($since) || strlen($since) > 25) { echo json_encode(['new' => 0]); exit; }
// Perbandingan id post secara numerik (id X berurutan waktu)
$s = db()->prepare('SELECT COUNT(*) FROM findings WHERE ' . sql_id_gt());
$s->execute([$since, $since, $since]);
echo json_encode(['new' => (int)$s->fetchColumn()]);
