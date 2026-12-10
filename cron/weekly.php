<?php
// Rangkuman mingguan untuk koordinator (Senin 08.00 WIB):  0 1 * * 1  php /home/USER/radar-jruhub/cron/weekly.php
// Jumlah merah, tindakan yang diambil, dan hasilnya (7 hari terakhir). Dikirim ke grup.
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
require_once __DIR__ . '/../src/bootstrap.php';
require_once __DIR__ . '/../src/telegram.php';

$since = ago_utc(7 * 86400);
$one = function (string $sql, array $a = []): int { $s = db()->prepare($sql); $s->execute($a); return (int)$s->fetchColumn(); };
$red = $one("SELECT COUNT(*) FROM findings WHERE color = 'merah' AND created_at >= ?", [$since]);
$redOpen = $one("SELECT COUNT(*) FROM findings WHERE color = 'merah' AND status IN ('baru','ditinjau')");
$lines = ['<b>Rangkuman mingguan koordinator · ' . h(app_name()) . '</b>', "🔴 Merah 7 hari: <b>$red</b> · masih terbuka (total): <b>$redOpen</b>", '', '<b>Tindakan (diisi 7 hari terakhir)</b>'];
$t = db()->prepare('SELECT tindakan, COUNT(*) AS n FROM findings WHERE tindakan IS NOT NULL AND tindakan_at >= ? GROUP BY tindakan');
$t->execute([$since]);
$tind = $t->fetchAll();
foreach ($tind as $r) $lines[] = '• ' . h(TINDAKAN_LABEL[$r['tindakan']] ?? $r['tindakan']) . ': ' . (int)$r['n'];
if (!$tind) $lines[] = '• belum ada';
$lines[] = '';
$lines[] = '<b>Hasil</b>';
$h = db()->prepare('SELECT hasil, COUNT(*) AS n FROM findings WHERE hasil IS NOT NULL AND tindakan_at >= ? GROUP BY hasil');
$h->execute([$since]);
$has = $h->fetchAll();
foreach ($has as $r) $lines[] = '• ' . h(HASIL_LABEL[$r['hasil']] ?? $r['hasil']) . ': ' . (int)$r['n'];
if (!$has) $lines[] = '• belum ada';
$noAction = $one("SELECT COUNT(*) FROM findings WHERE color = 'merah' AND created_at >= ? AND tindakan IS NULL", [$since]);
if ($noAction) $lines[] = "\n⚠️ $noAction temuan merah minggu ini belum diberi tindakan.";
$lines[] = '';
$lines[] = h(dash_url('?tab=semua&color=merah'));
$lines[] = '#mingguan';
tg_text(implode("\n", $lines));
echo "Rangkuman mingguan terkirim.\n";
