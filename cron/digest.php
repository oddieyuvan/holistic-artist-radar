<?php
// Ringkasan KUNING per jam:  0 * * * *  php /home/USER/radar-jruhub/cron/digest.php
// Satu pesan berisi maks. digest_max (default 15) baris. Balasan di thread yang sama digabung.
// Biasa tidak pernah masuk ringkasan ini (hanya dashboard + rangkuman harian). Merah sudah dikirim langsung.
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
require_once __DIR__ . '/../src/bootstrap.php';
require_once __DIR__ . '/../src/telegram.php';

$rows = db()->query("SELECT * FROM findings WHERE color = 'kuning' AND digest_at IS NULL AND red_sent_at IS NULL ORDER BY created_at, tweet_id")->fetchAll();
[$html, $ids] = tg_digest_html($rows, max(1, (int)(cfg('digest_max') ?? 15)));
if ($html === null) { echo "Tidak ada temuan kuning baru.\n"; exit(0); }
try {
    tg_text($html);
} catch (Throwable $e) {
    fwrite(STDERR, 'Gagal kirim ringkasan: ' . $e->getMessage() . "\n");
    exit(1);   // digest_at belum diisi → dicoba lagi jam berikutnya
}
$up = db()->prepare('UPDATE findings SET digest_at = ? WHERE tweet_id = ?');
foreach ($ids as $id) $up->execute([now_utc(), $id]);
echo count($ids) . " temuan kuning dirangkum.\n";
