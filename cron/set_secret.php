<?php
// Isi rahasia ke config.php tanpa terlihat di layar (dijalankan SENDIRI oleh pemilik di terminal server).
//   php cron/set_secret.php generate      → buat app_secret dan tg_webhook_secret acak (kalau masih GANTI)
//   php cron/set_secret.php db            → password database MySQL (dicek dulu bisa tersambung)
//   php cron/set_secret.php x             → Bearer Token X API (developer.x.com → app → Keys and tokens)
//   php cron/set_secret.php telegram      → token bot dari @BotFather (dicek dulu ke Telegram lewat getMe)
//   php cron/set_secret.php telegram-chat → cari id grup koordinator (bot sudah masuk grup + ada pesan baru di grup)
//                                           Kalau bot ada di beberapa grup: tambahkan --chat=-100xxxx
// Kunci Claude API: php cron/set_anthropic_key.php. App Password Gmail: php cron/set_mail_pass.php.
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
require_once __DIR__ . '/../src/bootstrap.php';

function secret_prompt(string $label): string {
    echo "Tempel $label (tidak tampil di layar), lalu Enter: ";
    $tty = stream_isatty(STDIN);
    if ($tty) system('stty -echo');
    $v = trim((string)fgets(STDIN));
    if ($tty) system('stty echo');
    echo "\n";
    return $v;
}
function secret_fail(string $msg): never { fwrite(STDERR, $msg . " Tidak ada yang diubah.\n"); exit(1); }
function secret_unset(string $v): bool { return $v === '' || str_contains($v, 'GANTI'); }

$mode = $argv[1] ?? '';
$opt = [];
foreach (array_slice($argv, 2) as $a) if (preg_match('/^--(\w+)=(.*)$/', $a, $m)) $opt[$m[1]] = $m[2];

try {
    switch ($mode) {
        case 'generate':
            $done = [];
            if (secret_unset((string)cfg('app_secret'))) { config_set_string('app_secret', bin2hex(random_bytes(32))); $done[] = 'app_secret'; }
            if (secret_unset((string)cfg('tg_webhook_secret'))) { config_set_string('tg_webhook_secret', bin2hex(random_bytes(24))); $done[] = 'tg_webhook_secret'; }
            echo $done ? 'Dibuat acak dan tersimpan: ' . implode(', ', $done) . ".\n" : "app_secret dan tg_webhook_secret sudah terisi, tidak diubah.\n";
            break;

        case 'db':
            $db = (array)cfg('db');
            if (($db['driver'] ?? 'mysql') !== 'mysql') secret_fail('Config memakai SQLite, tidak perlu password.');
            $pass = secret_prompt('password database MySQL');
            if ($pass === '' || str_contains($pass, "'") || str_contains($pass, '\\')) secret_fail("Password kosong atau berisi ' / \\ (ganti password di hPanel).");
            try {
                new PDO('mysql:host=' . ($db['host'] ?? 'localhost') . ';dbname=' . ($db['name'] ?? '') . ';charset=utf8mb4', (string)($db['user'] ?? ''), $pass,
                    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 10]);
            } catch (PDOException $e) {
                secret_fail('Tidak bisa tersambung ke database ' . ($db['name'] ?? '?') . ' (cek nama database, user, dan password).');
            }
            $src = (string)file_get_contents($cfgFile);
            $new = preg_replace_callback("/'db'\s*=>\s*\[[^\]]*\]/s", fn($m) => preg_replace("/('pass'\s*=>\s*)'[^']*'/", "\${1}'$pass'", $m[0], 1), $src, 1);
            if ($new === null || $new === $src) secret_fail("Baris 'pass' di blok 'db' config.php tidak ditemukan.");
            file_put_contents($cfgFile, $new, LOCK_EX);
            echo "Tersambung ke database. Password tersimpan di config.php.\n";
            break;

        case 'x':
            $t = rawurldecode(secret_prompt('Bearer Token X API'));
            if (!preg_match('/^[A-Za-z0-9%_\-=+\/]{40,}$/', $t)) secret_fail('Format Bearer Token tidak dikenali (salin "Bearer Token", bukan API Key/Secret).');
            config_set_string('x_bearer', $t);
            echo "Bearer Token tersimpan di config.php. Dicek saat cron/fetch.php pertama jalan (cek: php cron/fetch.php).\n";
            break;

        case 'telegram':
            $t = secret_prompt('token bot dari @BotFather');
            if (!preg_match('/^\d{5,15}:[A-Za-z0-9_\-]{30,}$/', $t)) secret_fail('Format token tidak dikenali (contoh bentuk: 123456789:AA...).');
            $r = http_json('POST', "https://api.telegram.org/bot$t/getMe", [], []);
            if (!($r['json']['ok'] ?? false)) secret_fail('Token ditolak Telegram.');
            config_set_string('tg_token', $t);
            $u = (string)($r['json']['result']['username'] ?? '');
            if ($u !== '') config_set_string('tg_bot_username', $u);
            echo "Token valid untuk bot @$u dan tersimpan di config.php.\n"
               . "Berikutnya: masukkan @$u ke grup koordinator, jadikan admin, kirim satu pesan di grup, lalu: php cron/set_secret.php telegram-chat\n";
            break;

        case 'telegram-chat':
            require_once __DIR__ . '/../src/telegram.php';
            if (secret_unset((string)cfg('tg_token'))) secret_fail('Isi token bot dulu: php cron/set_secret.php telegram.');
            if (($w = tg('getWebhookInfo', [])['url'] ?? '') !== '') secret_fail('Webhook sudah terpasang, jadi pesan grup tidak bisa dibaca di sini. Isi tg_chat_id manual atau hapus webhook dulu.');
            $groups = []; $private = [];
            foreach (tg('getUpdates', ['timeout' => 0, 'allowed_updates' => ['message', 'my_chat_member']]) as $u) {
                $chat = $u['message']['chat'] ?? $u['my_chat_member']['chat'] ?? null;
                if (!$chat) continue;
                if (in_array($chat['type'] ?? '', ['group', 'supergroup'], true)) $groups[(string)$chat['id']] = (string)($chat['title'] ?? '');
                if (($chat['type'] ?? '') === 'private') $private[(string)$chat['id']] = trim(($chat['first_name'] ?? '') . ' ' . ($chat['last_name'] ?? ''));
            }
            $pick = $opt['chat'] ?? (count($groups) === 1 ? (string)array_key_first($groups) : null);
            if ($pick === null) {
                if (!$groups) secret_fail('Belum ada grup. Masukkan bot ke grup, kirim satu pesan di grup (mis. /bantuan@' . cfg('tg_bot_username') . '), lalu jalankan ulang.');
                echo "Bot ada di beberapa grup:\n";
                foreach ($groups as $id => $title) echo "  $id  $title\n";
                secret_fail('Pilih salah satu: php cron/set_secret.php telegram-chat --chat=<id>.');
            }
            if (!preg_match('/^-\d+$/', $pick)) secret_fail('Id grup harus angka negatif (mis. -1001234567890).');
            config_set_string('tg_chat_id', $pick);
            echo "Grup " . ($groups[$pick] ?? $pick) . " ($pick) tersimpan sebagai tg_chat_id.\n";
            if (count($private) === 1 && secret_unset((string)cfg('tg_owner_chat_id'))) {
                $pid = (string)array_key_first($private);
                config_set_string('tg_owner_chat_id', $pid);
                echo "Chat pribadi dengan bot ($pid) tersimpan sebagai tg_owner_chat_id (untuk kiriman file backup).\n";
            }
            echo "Berikutnya: php cron/tg_setup.php --webhook --commands\n";
            break;

        default:
            fwrite(STDERR, "Pakai: php cron/set_secret.php generate | db | x | telegram | telegram-chat [--chat=<id>]\n");
            exit(1);
    }
} catch (Throwable $e) { fwrite(STDERR, $e->getMessage() . "\n"); exit(1); }
