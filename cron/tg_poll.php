<?php
// KHUSUS LOCALHOST: Telegram tidak bisa mengirim webhook ke komputer lokal, jadi tombol status diambil lewat getUpdates.
// Di server (Hostinger) JANGAN dipakai; di sana pakai webhook.php. getUpdates tidak jalan selama webhook terpasang.
//
//   php cron/tg_poll.php --chats   → tampilkan id grup yang pernah menambahkan bot (untuk tg_chat_id)
//   php cron/tg_poll.php           → terus jalan, memproses tombol Ditinjau/Ditangani/Abaikan (Ctrl+C untuk berhenti)
//   php cron/tg_poll.php --once    → proses sekali lalu keluar
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }

require_once __DIR__ . '/../src/bootstrap.php';
require_once __DIR__ . '/../src/telegram.php';
require_once __DIR__ . '/../src/tg_callback.php';

$args = array_slice($argv, 1);

try {
    $me = tg('getMe', []);
    echo 'Bot: @' . ($me['username'] ?? '?') . "\n";
    $wh = tg('getWebhookInfo', []);
    if (!empty($wh['url'])) {
        fwrite(STDERR, "Webhook masih terpasang ke {$wh['url']}. getUpdates tidak bisa dipakai bersamaan.\n"
            . "Kalau memang mau mencoba di localhost, hapus dulu: php cron/tg_poll.php --hapus-webhook\n");
        if (!in_array('--hapus-webhook', $args, true)) exit(1);
        tg('deleteWebhook', []);
        echo "Webhook dihapus. Pasang lagi saat pindah ke server (README langkah Webhook).\n";
    }
} catch (Throwable $e) { fwrite(STDERR, 'Token bot salah atau Telegram tidak bisa dihubungi: ' . $e->getMessage() . "\n"); exit(1); }

if (in_array('--chats', $args, true)) {
    // Tidak memakai offset, jadi update tidak "dihabiskan"
    $ups = tg('getUpdates', ['allowed_updates' => ['message', 'my_chat_member', 'callback_query'], 'timeout' => 0]);
    $chats = [];
    foreach ($ups as $u) {
        foreach (['message', 'my_chat_member'] as $k) {
            if (isset($u[$k]['chat'])) { $c = $u[$k]['chat']; $chats[$c['id']] = ($c['title'] ?? $c['username'] ?? $c['first_name'] ?? '') . " ({$c['type']})"; }
        }
        if (isset($u['callback_query']['message']['chat'])) { $c = $u['callback_query']['message']['chat']; $chats[$c['id']] = ($c['title'] ?? '') . " ({$c['type']})"; }
    }
    if (!$chats) { echo "Belum ada. Tambahkan bot ke grup koordinator, kirim pesan /start@{$me['username']} di grup, lalu jalankan lagi.\n"; exit(0); }
    foreach ($chats as $id => $name) echo str_pad((string)$id, 18) . " $name\n";
    echo "Salin id grup (angka negatif, mis. -100… atau -5…) ke 'tg_chat_id' di config.php.\n";
    exit(0);
}

$once = in_array('--once', $args, true);
echo $once ? "Memproses tombol sekali…\n" : "Menunggu tombol dari grup… (Ctrl+C untuk berhenti)\n";
do {
    try {
        $offset = (int)(state_get('tg_offset') ?? 0);
        $ups = tg('getUpdates', ['offset' => $offset, 'timeout' => $once ? 0 : 25, 'allowed_updates' => ['callback_query', 'message']], 40);
        foreach ($ups as $u) {
            if (isset($u['callback_query'])) echo date('H:i:s') . ' ' . tg_handle_callback($u['callback_query']) . "\n";
            elseif (isset($u['message'])) echo date('H:i:s') . ' ' . tg_handle_message($u['message']) . "\n";
            tg_run_after_response();
            state_set('tg_offset', (string)($u['update_id'] + 1));
        }
    } catch (Throwable $e) {
        fwrite(STDERR, date('H:i:s') . ' ' . $e->getMessage() . "\n");
        if (!$once) sleep(5);
    }
} while (!$once);
