<?php
// Pasang bot Telegram (sekali saja, atau setelah upgrade ke v2):
//   php cron/tg_setup.php --commands   → daftarkan perintah (/cari, /merah, /kuning, /bantuan) ke menu Telegram (setMyCommands)
//   php cron/tg_setup.php --webhook    → pasang webhook ke <dashboard_url>/webhook.php (tombol + perintah)
//   php cron/tg_setup.php --info       → tampilkan status bot & webhook
//   php cron/tg_setup.php --invite     → buat link undangan grup (perlu persetujuan admin) dan isi tg_invite_url di config.php
//                                        Bot harus admin dengan izin "Undang pengguna lewat link". Link lama tidak dicabut.
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
require_once __DIR__ . '/../src/bootstrap.php';
require_once __DIR__ . '/../src/telegram.php';

$args = array_slice($argv, 1);
if (!$args) $args = ['--info'];
try {
    $me = tg('getMe', []);
    echo 'Bot: @' . ($me['username'] ?? '?') . "\n";
    if (!empty($me['username'])) state_set('tg_bot_username', $me['username']);
    if (in_array('--commands', $args, true)) {
        $cmds = [
            ['command' => 'cari', 'description' => 'Cari temuan: /cari kata atau @akun'],
            ['command' => 'merah', 'description' => 'Temuan merah yang belum ditangani'],
            ['command' => 'kuning', 'description' => '10 temuan kuning terbaru yang belum ditangani'],
            ['command' => 'bantuan', 'description' => 'Daftar perintah'],
        ];
        // Hanya muncul di grup koordinator (scope chat). Perintah tetap dicek ulang di server.
        tg('setMyCommands', ['commands' => $cmds, 'scope' => ['type' => 'chat', 'chat_id' => cfg('tg_chat_id')]]);
        tg('setMyCommands', ['commands' => [['command' => 'tautkan', 'description' => 'Tautkan akun Telegram: /tautkan KODE']], 'scope' => ['type' => 'all_private_chats']]);
        echo "Perintah terdaftar untuk grup " . cfg('tg_chat_id') . " (+ /tautkan di chat pribadi).\n";
    }
    if (in_array('--webhook', $args, true)) {
        $url = dash_url('webhook.php');
        if (!str_starts_with($url, 'https://')) { fwrite(STDERR, "dashboard_url harus https:// untuk webhook.\n"); exit(1); }
        tg('setWebhook', ['url' => $url, 'secret_token' => cfg('tg_webhook_secret'), 'allowed_updates' => ['callback_query', 'message'], 'drop_pending_updates' => false]);
        echo "Webhook dipasang: $url (callback_query + message)\n";
    }
    if (in_array('--invite', $args, true)) {
        $m = tg('getChatMember', ['chat_id' => cfg('tg_chat_id'), 'user_id' => $me['id']]);
        if (($m['status'] ?? '') !== 'administrator' || empty($m['can_invite_users'])) {
            fwrite(STDERR, "Bot belum boleh membuat link. Di Telegram: grup → Kelola grup → Administrator → @" . ($me['username'] ?? 'bot')
                . " → aktifkan \"Undang pengguna lewat link\", lalu jalankan ulang.\n");
            exit(1);
        }
        // Link tambahan (bukan link utama grup, jadi link lama tidak dicabut). Yang bergabung lewat link ini
        // harus disetujui admin dulu, supaya link yang bocor ke luar tim tidak langsung membuka grup.
        $l = tg('createChatInviteLink', ['chat_id' => cfg('tg_chat_id'), 'name' => 'Dashboard ' . app_name(), 'creates_join_request' => true]);
        $link = (string)($l['invite_link'] ?? '');
        if (!str_starts_with($link, 'https://t.me/')) throw new RuntimeException('Telegram tidak mengembalikan link undangan.');
        config_set_string('tg_invite_url', $link);
        echo "Link undangan dibuat dan disimpan ke config.php (tg_invite_url). Yang bergabung lewat link ini perlu persetujuan admin grup.\n";
    }
    $wh = tg('getWebhookInfo', []);
    echo 'Webhook: ' . (($wh['url'] ?? '') ?: '(belum)') . "\n";
    if (!empty($wh['allowed_updates'])) echo 'allowed_updates: ' . implode(', ', $wh['allowed_updates']) . "\n";
    if (!empty($wh['last_error_message'])) echo 'Error terakhir: ' . $wh['last_error_message'] . "\n";
    echo "Catatan privacy mode: di grup, bot menerima /perintah@" . ($me['username'] ?? 'bot') . " (menu perintah menambahkannya otomatis).\n"
       . "Kalau bot dijadikan admin grup, /perintah tanpa @nama juga diterima.\n";
} catch (Throwable $e) { fwrite(STDERR, $e->getMessage() . "\n"); exit(1); }
