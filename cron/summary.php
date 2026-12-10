<?php
// Rangkuman harian 08.00 WIB (01.00 UTC):  0 1 * * *  php /home/USER/radar-jruhub/cron/summary.php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }

require_once __DIR__ . '/../src/bootstrap.php';
require_once __DIR__ . '/../src/x_api.php';
require_once __DIR__ . '/../src/telegram.php';
require_once __DIR__ . '/../src/claude.php';

$since = ago_utc(86400);
$q = db()->prepare("SELECT
    COUNT(*) AS total,
    SUM(kind = 'post') AS post, SUM(kind = 'quote') AS quote, SUM(kind = 'reply') AS reply,
    SUM(topic = 'utama') AS utama, SUM(topic = 'terkait') AS terkait,
    SUM(color = 'merah') AS merah, SUM(color = 'kuning') AS kuning, SUM(color = 'biasa') AS biasa
    FROM findings WHERE created_at >= ?");
$q->execute([$since]);
$r = $q->fetch();
$open = (int)db()->query("SELECT COUNT(*) FROM findings WHERE status = 'baru'")->fetchColumn();
$openRed = (int)db()->query("SELECT COUNT(*) FROM findings WHERE color = 'merah' AND status IN ('baru','ditinjau')")->fetchColumn();
$d = db()->prepare("SELECT COUNT(*) FROM findings WHERE status IN ('ditangani','diabaikan') AND status_at >= ?");
$d->execute([$since]);
$done = (int)$d->fetchColumn();
$cost = usage_cost_this_month();

// Temuan biasa tidak dikirim satu per satu: di sini hanya beberapa contoh terbaru
$b = db()->prepare("SELECT * FROM findings WHERE color = 'biasa' AND created_at >= ? ORDER BY created_at DESC LIMIT 5");
$b->execute([$since]);
$samples = array_map(fn($f) => '• ' . tg_line($f, 70), $b->fetchAll());

tg_text(implode("\n", array_filter([
    '<b>Rangkuman 24 jam · ' . h(app_name()) . '</b>',
    'Temuan baru: <b>' . (int)$r['total'] . '</b> (post ' . (int)$r['post'] . ' · quote ' . (int)$r['quote'] . ' · balasan ' . (int)$r['reply'] . ')',
    '🔴 Merah ' . (int)$r['merah'] . ' · 🟡 Kuning ' . (int)$r['kuning'] . ' · ⚪ Biasa ' . (int)$r['biasa'],
    'Utama: ' . (int)$r['utama'] . ' · Terkait: ' . (int)$r['terkait'],
    "Belum ditinjau (total): <b>$open</b> · merah belum ditangani: <b>$openRed</b>",
    "Selesai 24 jam: $done",
    'Biaya X API bulan ini: $' . number_format($cost, 2) . ' dari $' . cfg('monthly_budget_usd'),
    'Biaya Claude API bulan ini: $' . number_format(claude_month_cost(), 2) . ' dari $' . number_format(claude_budget(), 2),
    $samples ? "\n<b>Contoh temuan biasa terbaru</b>\n" . implode("\n", $samples) : null,
    '',
    h(cfg('dashboard_url')),
    '#rangkuman',
], fn($x) => $x !== null)));
