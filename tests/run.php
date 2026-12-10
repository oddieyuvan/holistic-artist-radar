<?php
// Tes lokal Radar JRUHUB tanpa kredensial asli. Jalankan dari folder proyek:
//   php tests/run.php
// Memakai SQLite sementara + respons X/Telegram tiruan (tests/mock_http.php). Butuh ekstensi pdo_sqlite & curl.
// Opsi: --keep  → simpan folder tes dan jalankan server dashboard di http://127.0.0.1:8765 (Ctrl+C untuk berhenti).
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit;

$ROOT = dirname(__DIR__);
$PHP  = PHP_BINARY;
$KEEP = in_array('--keep', $argv, true);
$DIR  = sys_get_temp_dir() . '/radar_test_' . getmypid();
@mkdir($DIR, 0700, true);
$DB   = "$DIR/test.sqlite";
$PORT = $KEEP ? 8765 : 18000 + getmypid() % 1000;
$SECRET = 'tes_secret_ABCDEFGHIJKLMNOPQRSTUVWXYZ_123';
$CHAT   = '-1001234567890';

$example = require "$ROOT/config.example.php";
$cfg = $example;
$cfg['db'] = ['driver' => 'sqlite', 'path' => $DB];
$cfg['x_bearer'] = 'tes';
$cfg['tg_token'] = '123:TES';
$cfg['tg_chat_id'] = $CHAT;
$cfg['tg_webhook_secret'] = $SECRET;
$cfg['dashboard_url'] = "http://127.0.0.1:$PORT/";
$cfg['app_secret'] = str_repeat('t', 64);
$cfg['owner_email'] = 'admin@tes.local';
$cfg['admin_whatsapp'] = '6281200000000';
$cfg['mail'] = ['mode' => 'log', 'log_file' => "$DIR/mail.log"];
$cfg['hidden_terms'] = [];   // label kata kunci diuji utuh; penyembunyian nama diuji terpisah di bagian 8
$cfg['tg_send_delay_us'] = 0;
// Tes lama ditulis untuk since_id persis & tanpa warna minimal utama; fitur baru diuji di v2-12
$cfg['x_overlap_minutes'] = 0;
$cfg['utama_min_color'] = 'biasa';
$cfg['monthly_budget_usd'] = 25;   // tes anggaran dihitung dengan batas $25
// Daftar pengecualian lebih pendek supaya query terkait (dengan -<kata utama>) muat 512 karakter di tes
$cfg['x_exclude_terms'] = ['crypto', 'bitcoin', 'forex', 'saham', 'nft'];
$cfg['tg_bot_username'] = 'tes_bot';
$cfg['anthropic_api_key'] = 'sk-ant-tes';
$cfg['archive_dir'] = "$DIR/arsip";
$cfg['backup_dir'] = "$DIR/backup";
$cfg['backup_method'] = 'php';
file_put_contents("$DIR/config.php", '<?php return ' . var_export($cfg, true) . ';');
putenv("RADAR_CONFIG=$DIR/config.php");
putenv("RADAR_MOCK_DIR=$DIR");

// ---------- skema SQLite (setara schema.sql) ----------
$pdo = new PDO("sqlite:$DB", null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$pdo->exec(file_get_contents("$ROOT/schema.sqlite.sql"));
// v2: isi kata kunci (dari x_queries) dan aturan warna contoh lewat skrip migrasi, seperti di server
exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg("$ROOT/cron/migrate_v2.php") . ' 2>&1', $migOut, $migCode);
if ($migCode !== 0) { echo implode("\n", $migOut), "\n"; exit(1); }
// Bagian 2–5 (tes v1) memakai post yang harus terkirim langsung: jadikan kata-kata ini merah sementara.
$pdo->exec("UPDATE color_rules SET level = 'merah' WHERE phrase_norm = 'makelar'");
$pdo->exec("INSERT INTO color_rules (phrase, phrase_norm, level, active, created_by, created_at) VALUES ('jruhub', 'jruhub', 'merah', 1, 'tes', '2026-01-01 00:00:00'), ('jru hub', 'jru hub', 'merah', 1, 'tes', '2026-01-01 00:00:00')");

// ---------- alat bantu ----------
$pass = 0; $fail = 0;
function ok(bool $cond, string $label, string $detail = ''): void {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  \033[32m✓\033[0m $label\n"; }
    else { $fail++; echo "  \033[31m✗ $label\033[0m" . ($detail ? " — $detail" : '') . "\n"; }
}
function section(string $s): void { echo "\n\033[1m$s\033[0m\n"; }
function fetch_run(): array {
    global $PHP, $ROOT;
    $cmd = escapeshellarg($PHP) . ' -d auto_prepend_file=' . escapeshellarg("$ROOT/tests/mock_http.php") . ' '
         . escapeshellarg("$ROOT/cron/fetch.php") . ' 2>&1';
    exec($cmd, $out, $code);
    return [$code, implode("\n", $out)];
}
function log_reset(): void { global $DIR; @unlink("$DIR/log.jsonl"); }
function log_calls(?string $filter = null): array {
    global $DIR;
    if (!is_file("$DIR/log.jsonl")) return [];
    $rows = array_map(fn($l) => json_decode($l, true), file("$DIR/log.jsonl", FILE_IGNORE_NEW_LINES));
    return array_values(array_filter($rows, fn($r) => $filter === null || str_contains($r['url'], $filter)));
}
function tg_calls(string $method): array { return log_calls("/$method"); }
function x_calls(): array { return log_calls('api.x.com'); }
function x_queue(string $topic, array $responses): void {
    global $DIR;
    file_put_contents("$DIR/x_$topic.json", json_encode($responses));
}
function row(string $id): ?array {
    global $pdo;
    $s = $pdo->prepare('SELECT * FROM findings WHERE tweet_id = ?'); $s->execute([$id]);
    return $s->fetch() ?: null;
}
function q1(string $sql) { global $pdo; return $pdo->query($sql)->fetchColumn(); }

// Pembuat post tiruan sesuai bentuk respons X API v2
function iso(int $minAgo): string { return gmdate('Y-m-d\TH:i:s.000\Z', time() - $minAgo * 60); }
function user(string $id, string $username, string $name): array {
    return ['id' => $id, 'username' => $username, 'name' => $name, 'profile_image_url' => "https://pbs.twimg.com/profile_images/$id/a_normal.jpg"];
}
function tweet(string $id, string $authorId, string $text, int $minAgo, array $extra = []): array {
    $base = ['id' => $id, 'author_id' => $authorId, 'text' => $text, 'created_at' => iso($minAgo),
        'conversation_id' => $id, 'public_metrics' => ['like_count' => 3, 'retweet_count' => 1, 'reply_count' => 2, 'quote_count' => 0, 'bookmark_count' => 0, 'impression_count' => 50]];
    return array_replace($base, $extra);
}
function page(array $data, array $users, array $refTweets = [], array $media = [], ?string $next = null): array {
    $ids = array_column($data, 'id');
    usort($ids, fn($a, $b) => strlen($a) <=> strlen($b) ?: strcmp($a, $b));
    $meta = ['result_count' => count($data)];
    if ($ids) { $meta['newest_id'] = end($ids); $meta['oldest_id'] = $ids[0]; }
    if ($next) $meta['next_token'] = $next;
    $inc = ['users' => $users];
    if ($refTweets) $inc['tweets'] = $refTweets;
    if ($media) $inc['media'] = $media;
    return ['code' => 200, 'json' => ['data' => $data, 'includes' => $inc, 'meta' => $meta]];
}

$U = [
    'jru'   => user('10', 'jruhub', 'JRUHUB'),
    'ani'   => user('11', 'ani_draws', 'Ani <Draws>'),
    'budi'  => user('12', 'budi_art', 'Budi'),
    'citra' => user('13', 'citra_ych', 'Citra'),
    'dewi'  => user('14', 'dewi', 'Dewi'),
];

// =====================================================================
section('1. Panjang query di config.example.php (batas 512 karakter)');
require "$ROOT/src/bootstrap.php";
require "$ROOT/src/x_api.php";
require "$ROOT/src/telegram.php";
foreach ($example['x_queries'] as $t => $qq) {
    ok(x_query_problem($qq) === null, "query '$t' " . mb_strlen($qq) . ' karakter ≤ ' . X_QUERY_MAX);
}
ok(x_query_problem(str_repeat('a', 513)) !== null, 'query 513 karakter ditolak');
ok(query_terms($example['x_queries']['terkait']) === array_values(array_filter(query_terms($example['x_queries']['terkait']), fn($t) => $t !== 'jruhub')),
    "kata '-JRUHUB' (negasi) tidak dianggap kata kunci");
ok(in_array('to:jruhub', query_terms($example['x_queries']['utama']), true) && in_array('jaringan rumah usaha', query_terms($example['x_queries']['utama']), true),
    'operator to: dan frasa "..." terbaca dari query utama');

// =====================================================================
section('2. Run pertama: isi dashboard, tanpa notif per temuan');
x_queue('utama', [page(
    [tweet('1990000000000000001', '11', 'Ada yang pernah kerja sama JRUHUB?', 3000)],
    [$U['ani']])]);
x_queue('terkait', [page(
    [tweet('1990000000000000002', '12', 'Hati-hati broker open commission di semarang', 2900)],
    [$U['budi']])]);
log_reset();
[$code, $out] = fetch_run();
ok($code === 0, 'fetch.php selesai tanpa error', $out);
ok((int)q1('SELECT COUNT(*) FROM findings') === 2, '2 temuan tersimpan');
ok(count(tg_calls('sendPhoto')) === 0 && count(array_filter(tg_calls('sendMessage'), fn($c) => isset($c['body']['reply_markup']))) === 0,
    'tidak ada notif temuan di run pertama');
ok(count(array_filter(tg_calls('sendMessage'), fn($c) => str_contains($c['body']['text'], 'aktif'))) === 2, 'pesan "Pencarian ... aktif" terkirim untuk kedua kelompok');
ok(row('1990000000000000002')['topic'] === 'terkait', 'post broker+commission tercatat sebagai terkait');
parse_str((string)parse_url(x_calls()[0]['url'], PHP_URL_QUERY), $fq);
$age = time() - strtotime($fq['start_time'] ?? 'now');
ok(!isset($fq['since_id']) && $age > 2 * 86400 - 120 && $age <= 2 * 86400, 'run pertama hanya mencari 2 hari terakhir (start_time, tanpa since_id)', json_encode($fq['start_time'] ?? null));
echo "    output: " . str_replace("\n", "\n    ", $out) . "\n";

// =====================================================================
section('3. Run kedua: post, quote, balasan ke @jruhub, gambar, duplikat, cocok dua kelompok');
$parentQuoted = tweet('1980000000000000100', '13', 'Open YCH slot! VGen link di bio', 9000);
$parentReply  = tweet('1980000000000000200', '10', 'Pengumuman resmi JRUHUB minggu ini', 8000);
x_queue('utama', [page(
    [
        tweet('1990000000000000010', '11', 'Post biasa soal JRUHUB <script>alert(1)</script> & "kutip"', 30),
        tweet('1990000000000000011', '12', 'Ini studio jru hub yang dulu itu kan?', 25,
            ['referenced_tweets' => [['type' => 'quoted', 'id' => '1980000000000000100']]]),
        tweet('1990000000000000012', '14', '@jruhub kapan dibalas emailnya?', 20,
            ['referenced_tweets' => [['type' => 'replied_to', 'id' => '1980000000000000200']], 'in_reply_to_user_id' => '10']),
        tweet('1990000000000000013', '13', 'Screenshot chat dengan #JRUHUB ' . str_repeat('panjang sekali ', 120), 15,
            ['attachments' => ['media_keys' => ['3_1']]]),
        tweet('1990000000000000014', '12', 'JRUHUB itu broker artist ya? vgen', 10),   // juga cocok "terkait"
        tweet('1990000000000000001', '11', 'Ada yang pernah kerja sama JRUHUB?', 3000), // duplikat run 1
    ],
    [$U['ani'], $U['budi'], $U['dewi'], $U['citra'], $U['jru']],
    [$parentQuoted, $parentReply],
    [['media_key' => '3_1', 'type' => 'photo', 'url' => 'https://pbs.twimg.com/media/tes.jpg']]
)]);
x_queue('terkait', [page(
    [
        tweet('1990000000000000014', '12', 'JRUHUB itu broker artist ya? vgen', 10),
        tweet('1990000000000000015', '13', 'Ada makelar komisi dari Semarang di VGen, hati-hati', 5),
    ],
    [$U['budi'], $U['citra']])]);
log_reset();
[$code, $out] = fetch_run();
ok($code === 0, 'fetch.php selesai tanpa error', $out);
$xc = x_calls();
parse_str((string)parse_url($xc[0]['url'], PHP_URL_QUERY), $xq0);
parse_str((string)parse_url($xc[1]['url'], PHP_URL_QUERY), $xq1);
ok(!isset($xq0['start_time']) && ($xq0['since_id'] ?? '') === '1990000000000000001' && ($xq1['since_id'] ?? '') === '1990000000000000002', 'since_id per kelompok dikirim dari run sebelumnya');
ok(str_contains($xq0['tweet_fields'], 'note_tweet') && $xq0['max_results'] === '100', 'parameter X: max_results=100, tweet.fields berisi note_tweet');
ok(count(array_filter($xc, fn($c) => !str_starts_with($c['url'], 'https://api.x.com/2/tweets/search/recent?'))) === 0, 'hanya GET /2/tweets/search/recent yang dipanggil ke X');

$notified = array_merge(tg_calls('sendMessage'), tg_calls('sendPhoto'));
$notified = array_values(array_filter($notified, fn($c) => isset($c['body']['reply_markup'])));
$ids = array_map(fn($c) => explode('|', $c['body']['reply_markup']['inline_keyboard'][0][0]['callback_data'])[1], $notified);
sort($ids);
ok($ids === ['1990000000000000010', '1990000000000000011', '1990000000000000012', '1990000000000000013', '1990000000000000014', '1990000000000000015'],
    '6 temuan baru dinotifikasi, masing-masing sekali', json_encode($ids));
ok(!in_array('1990000000000000001', $ids, true), 'post dari run 1 yang datang lagi tidak dinotifikasi ulang');

$r = row('1990000000000000010');
ok($r['kind'] === 'post' && $r['topic'] === 'utama' && $r['matched'] === 'jruhub', 'post biasa: jenis post, utama, kata kunci "jruhub"', json_encode([$r['kind'], $r['topic'], $r['matched']]));
$r = row('1990000000000000011');
ok($r['kind'] === 'quote' && $r['parent_id'] === '1980000000000000100' && $r['parent_author'] === 'citra_ych' && str_contains($r['parent_text'], 'YCH'),
    'quote: jenis quote + post induk (@citra_ych, teks YCH)');
ok($r['matched'] === 'jru hub', 'quote: kata kunci "jru hub" (tanpa "jru" ganda)', (string)$r['matched']);
$r = row('1990000000000000012');
ok($r['kind'] === 'reply' && $r['parent_author'] === 'jruhub' && str_contains($r['parent_text'], 'Pengumuman'), 'balasan: jenis balasan + post induk @jruhub');
ok($r['matched'] === '@jruhub, balasan ke @jruhub', 'balasan: kata kunci "@jruhub, balasan ke @jruhub"', (string)$r['matched']);
$r = row('1990000000000000013');
ok($r['media_url'] === 'https://pbs.twimg.com/media/tes.jpg' && $r['matched'] === '#jruhub', 'post bergambar: media_url tersimpan, kata kunci "#jruhub"', (string)$r['matched']);
$r = row('1990000000000000014');
ok($r['topic'] === 'utama', 'post yang cocok di kedua kelompok tersimpan sebagai utama');
ok((int)q1("SELECT COUNT(*) FROM findings WHERE tweet_id = '1990000000000000014'") === 1, '...dan hanya sekali');
$r = row('1990000000000000015');
ok($r['topic'] === 'terkait' && $r['matched'] === 'makelar, semarang, vgen', 'terkait: kata kunci "makelar, semarang, vgen"', (string)$r['matched']);

$photo = tg_calls('sendPhoto');
ok(count($photo) === 1 && $photo[0]['body']['photo'] === 'https://pbs.twimg.com/media/tes.jpg', 'post bergambar dikirim dengan sendPhoto');
ok(tg_visible_len($photo[0]['body']['caption']) <= 1024, 'caption foto ≤ 1024 karakter (' . tg_visible_len($photo[0]['body']['caption']) . ')');
$byId = [];
foreach ($notified as $c) $byId[explode('|', $c['body']['reply_markup']['inline_keyboard'][0][0]['callback_data'])[1]] = $c['body']['text'] ?? $c['body']['caption'];
ok(str_contains($byId['1990000000000000010'], '&lt;script&gt;') && !str_contains($byId['1990000000000000010'], '<script>'), 'teks post di-escape untuk HTML Telegram');
ok(str_contains($byId['1990000000000000012'], 'membalas post @jruhub') && str_contains($byId['1990000000000000012'], 'Post @jruhub yang dibalas')
    && str_contains($byId['1990000000000000012'], 'Pengumuman resmi'), 'notif balasan: siapa membalas siapa + post yang dibalas', $byId['1990000000000000012']);
ok(str_contains($byId['1990000000000000011'], 'mengutip post @citra_ych') && str_contains($byId['1990000000000000011'], 'Open YCH'), 'notif quote: siapa mengutip siapa + post yang dikutip');
ok(str_contains($byId['1990000000000000015'], 'Kata kunci: makelar, semarang, vgen') && str_contains($byId['1990000000000000015'], 'TERKAIT'), 'notif terkait memuat label dan kata kunci');
ok(str_contains($byId['1990000000000000010'], '3 suka'), 'notif memuat jumlah interaksi');
$st = finding_story(['kind' => 'reply', 'author_username' => 'saya', 'parent_author' => 'jey', 'parent_text' => 'x', 'text' => "@jey @sandra zur Rait\nlanjut"]);
ok($st['headline'] === '@saya membalas post @jey' && $st['mentions'] === ['@sandra'] && $st['body'] === "zur Rait\nlanjut", 'balasan: mention otomatis di awal dipisah dari isi', json_encode($st));
$st = finding_story(['kind' => 'reply', 'author_username' => 'saya', 'parent_author' => 'jey', 'parent_text' => 'x', 'text' => '@jey']);
ok($st['body'] === '@jey', 'balasan yang isinya cuma mention tidak jadi kosong');
$kb = $notified[0]['body']['reply_markup']['inline_keyboard'];
ok(array_column($kb[0], 'text') === ['Ditinjau', 'Ditangani', 'Abaikan'] && str_starts_with($kb[2][0]['url'], 'https://x.com/i/status/')
    && str_contains($kb[2][1]['url'], 'detail.php?id=') && $kb[3][0]['callback_data'] === 'd|' . explode('|', $kb[0][0]['callback_data'])[1]
    && count($kb[1]) === 3 && str_starts_with($kb[1][0]['callback_data'], 'c|'),
    'tombol status, 3 tombol warna, Buka di X + dashboard, ✍️ Draf (tanpa tombol "Ambil")', json_encode($kb));
ok(!str_contains(json_encode($kb), 'Ambil'), 'tidak ada tombol Ambil');
ok(!array_key_exists('disable_web_page_preview', $notified[0]['body']) && ($notified[0]['body']['link_preview_options']['is_disabled'] ?? null) === true || isset($notified[0]['body']['photo']),
    'memakai link_preview_options (bukan disable_web_page_preview yang sudah usang)');
ok((int)q1("SELECT COUNT(*) FROM findings WHERE tg_message_id IS NULL AND found_at > '2000' AND tweet_id >= '1990000000000000010'") === 0, 'message_id Telegram tersimpan untuk tiap notif');

// =====================================================================
section('4. Id sama datang lagi + post terkait yang belakangan cocok utama');
x_queue('utama', [page([tweet('1990000000000000012', '14', '@jruhub kapan dibalas emailnya?', 20)], [$U['dewi']])]);
x_queue('terkait', [page([
    tweet('1990000000000000015', '13', 'Ada makelar komisi dari Semarang di VGen, hati-hati', 5),
    tweet('1990000000000000020', '14', 'calo art commission semarang, ternyata JRUHUB juga', 1),   // terkait dulu…
], [$U['citra'], $U['dewi']])]);
log_reset();
[$code, $out] = fetch_run();
$n = count(array_filter(array_merge(tg_calls('sendMessage'), tg_calls('sendPhoto')), fn($c) => isset($c['body']['reply_markup'])));
ok($code === 0 && $n === 1, 'hanya 1 notif (post 020 yang benar-benar baru)', "notif=$n $out");
x_queue('utama', [page([tweet('1990000000000000020', '14', 'calo art commission semarang, ternyata JRUHUB juga', 1)], [$U['dewi']])]);   // …lalu utama
log_reset();
[$code, $out] = fetch_run();
$n = count(array_filter(array_merge(tg_calls('sendMessage'), tg_calls('sendPhoto')), fn($c) => isset($c['body']['reply_markup'])));
ok($n === 0 && row('1990000000000000020')['topic'] === 'utama', 'post 020 dinaikkan jadi utama tanpa notif kedua', "notif=$n topic=" . row('1990000000000000020')['topic']);

// =====================================================================
section('5. Sinkron tombol Telegram ⇄ dashboard');
$envStr = 'RADAR_CONFIG=' . escapeshellarg("$DIR/config.php") . ' RADAR_MOCK_DIR=' . escapeshellarg($DIR);
$server = proc_open("$envStr exec " . escapeshellarg($PHP) . ' -d auto_prepend_file=' . escapeshellarg("$ROOT/tests/mock_http.php")
    . " -S 127.0.0.1:$PORT -t " . escapeshellarg("$ROOT/public"), [1 => ['file', "$DIR/server.log", 'a'], 2 => ['file', "$DIR/server.log", 'a']], $pipes);
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $PORT); $i++) usleep(100000);

$jar = "$DIR/cookies.txt";
function http(string $method, string $path, array $post = [], array $headers = [], ?string $raw = null): array {
    global $PORT, $jar;
    $ch = curl_init("http://127.0.0.1:$PORT/$path");
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar,
        CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HTTPHEADER => $headers, CURLOPT_HEADER => true]);
    if ($raw !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, $raw);
    elseif ($post) curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($post));
    $resp = (string)curl_exec($ch);
    $hs = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    return ['code' => curl_getinfo($ch, CURLINFO_HTTP_CODE), 'headers' => substr($resp, 0, $hs), 'body' => substr($resp, $hs)];
}
function cb(string $data, string $chat, int $mid = 1001): string {
    return json_encode(['update_id' => 1, 'callback_query' => ['id' => 'cb1', 'data' => $data, 'chat_instance' => 'x',
        'from' => ['id' => 5, 'is_bot' => false, 'first_name' => 'Rina', 'username' => 'rina_koor'],
        'message' => ['message_id' => $mid, 'date' => time(), 'chat' => ['id' => (int)$chat, 'type' => 'supergroup']]]]);
}
$H = ['Content-Type: application/json', "X-Telegram-Bot-Api-Secret-Token: $SECRET"];

$r = http('POST', 'webhook.php', [], ['Content-Type: application/json', 'X-Telegram-Bot-Api-Secret-Token: salah'], cb('s|1990000000000000010|ditangani', $CHAT));
ok($r['code'] === 403 && row('1990000000000000010')['status'] === 'baru', 'webhook dengan secret salah ditolak (403), status tidak berubah');
log_reset();
$r = http('POST', 'webhook.php', [], $H, cb('s|1990000000000000010|ditangani', '-100999'));
ok(row('1990000000000000010')['status'] === 'baru' && str_contains(json_encode(tg_calls('answerCallbackQuery')), 'Tidak diizinkan'), 'tombol dari grup lain ditolak');
$r = http('POST', 'webhook.php', [], $H, cb("s|1990000000000000010|' OR 1=1 --", $CHAT));
ok((int)q1("SELECT COUNT(*) FROM findings WHERE status <> 'baru'") === 0, 'callback_data aneh (injeksi) diabaikan');

log_reset();
$mid = (int)row('1990000000000000010')['tg_message_id'];
$r = http('POST', 'webhook.php', [], $H, cb('s|1990000000000000010|ditinjau', $CHAT, $mid));
$row10 = row('1990000000000000010');
ok($r['code'] === 200 && $row10['status'] === 'ditinjau' && $row10['pic'] === 'Rina (@rina_koor)', 'Telegram → DB: status Ditinjau, PIC "Rina (@rina_koor)"');
$edit = tg_calls('editMessageReplyMarkup');
ok($edit && $edit[0]['body']['reply_markup']['inline_keyboard'][0][0]['text'] === '✓ Ditinjau', 'tombol di pesan Telegram diberi ✓ Ditinjau');

$r = http('GET', '');
ok($r['code'] === 302 && str_contains($r['headers'], 'login.php'), 'dashboard tanpa login dialihkan ke login.php');
// Login tanpa password: email terdaftar → kode di email → masuk
function login_csrf(): string { preg_match('/name="csrf" value="([0-9a-f]+)"/', http('GET', 'login.php')['body'], $m); return $m[1] ?? ''; }
function last_code(): string { global $DIR; preg_match_all('/Kode masuk (?:Holistic )?Artist Radar: (\d{6})/', (string)@file_get_contents("$DIR/mail.log"), $m); return end($m[1]) ?: ''; }
$r = http('POST', 'login.php', ['csrf' => login_csrf(), 'act' => 'kirim', 'email' => 'orang.asing@tes.local']);
ok(str_contains($r['body'], 'belum terdaftar') && str_contains($r['body'], 'wa.me/6281200000000') && last_code() === '',
    'email belum terdaftar: ditolak, tombol WhatsApp Admin muncul, tidak ada kode dikirim');
$r = http('POST', 'login.php', ['csrf' => 'palsu', 'act' => 'kirim', 'email' => 'admin@tes.local']);
ok($r['code'] === 400 && last_code() === '', 'form login menolak token CSRF palsu');
$r = http('POST', 'login.php', ['csrf' => login_csrf(), 'act' => 'kirim', 'email' => ' Admin@Tes.local ']);
$code = last_code();
ok(strlen($code) === 6 && str_contains($r['body'], 'Kode 6 angka'), 'email terdaftar (Admin utama dari config): kode 6 angka dikirim');
ok(!str_contains((string)$pdo->query('SELECT code_hash FROM login_codes')->fetchColumn(), $code), 'kode tidak disimpan apa adanya di database');
$r = http('POST', 'login.php', ['csrf' => login_csrf(), 'act' => 'ulang']);
ok(str_contains($r['body'], 'Tunggu sekitar 1 menit') && last_code() === $code, 'minta ulang < 1 menit ditolak');
$wrong = $code === '000000' ? '111111' : '000000';
for ($i = 0; $i < 5; $i++) $r = http('POST', 'login.php', ['csrf' => login_csrf(), 'act' => 'masuk', 'kode' => $wrong]);
$r = http('POST', 'login.php', ['csrf' => login_csrf(), 'act' => 'masuk', 'kode' => $code]);
ok($r['code'] === 200 && str_contains($r['body'], 'Terlalu banyak salah'), 'setelah 5× salah, kode yang benar pun ditolak');
$pdo->exec("UPDATE login_codes SET created_at = '2000-01-01 00:00:00'");   // lewati jeda 1 menit
http('POST', 'login.php', ['csrf' => login_csrf(), 'act' => 'ulang']);
$code = last_code();
$pdo->exec("UPDATE login_codes SET expires_at = '2000-01-01 00:00:00'");
$r = http('POST', 'login.php', ['csrf' => login_csrf(), 'act' => 'masuk', 'kode' => $code]);
ok(str_contains($r['body'], 'kedaluwarsa'), 'kode kedaluwarsa ditolak');
$pdo->exec("UPDATE login_codes SET created_at = '2000-01-01 00:00:00'");
http('POST', 'login.php', ['csrf' => login_csrf(), 'act' => 'ulang']);
$r = http('POST', 'login.php', ['csrf' => login_csrf(), 'act' => 'masuk', 'kode' => last_code()]);
ok($r['code'] === 302, 'kode benar → masuk');
$r = http('POST', 'login.php', ['csrf' => login_csrf(), 'act' => 'masuk', 'kode' => last_code()]);
ok((int)$pdo->query('SELECT COUNT(*) FROM login_codes')->fetchColumn() === 0, 'kode hanya bisa dipakai sekali');
// Admin menambah anggota
$adm = http('GET', '')['body'];
$up = http('GET', 'users.php')['body'];
ok(str_contains($adm, 'Koordinator') && str_contains($adm, 'href="users.php"') && str_contains($adm, 'href="rules.php"') && str_contains($adm, 'href="log.php"')
    && preg_match('~name="csrf" value="([0-9a-f]+)"~', $up, $m) === 1 && str_contains($up, 'Tambah member'), 'koordinator: Menu berisi bagian Koordinator (akun, aturan warna, log, ekspor)');
http('POST', 'users.php', ['csrf' => $m[1] ?? '', 'act' => 'tambah', 'email' => 'Sari@Tes.local', 'name' => 'Sari', 'role' => 'member']);
ok($pdo->query("SELECT role FROM users WHERE email = 'sari@tes.local'")->fetchColumn() === 'member', 'koordinator menambah member di halaman Akun');
// Keluar, lalu masuk sebagai Sari (anggota)
http('GET', 'logout.php');
http('POST', 'login.php', ['csrf' => login_csrf(), 'act' => 'kirim', 'email' => 'sari@tes.local']);
$r = http('POST', 'login.php', ['csrf' => login_csrf(), 'act' => 'masuk', 'kode' => last_code()]);
ok($r['code'] === 302, 'anggota yang didaftarkan bisa masuk dengan kode');
// Link masuk di email (kode + link lewat email): GET hanya konfirmasi, POST masuk, sekali pakai
http('GET', 'logout.php');
$pdo->exec("DELETE FROM login_codes");
http('POST', 'login.php', ['csrf' => login_csrf(), 'act' => 'kirim', 'email' => 'sari@tes.local']);
preg_match_all('~login\.php\?t=([0-9a-f]{48})~', (string)file_get_contents("$DIR/mail.log"), $lm);
$tok = end($lm[1]) ?: '';
$g = http('GET', "login.php?t=$tok");
ok($tok !== '' && str_contains($g['body'], 'Masuk sebagai') && http('GET', '')['code'] === 302
    && (int)$pdo->query('SELECT COUNT(*) FROM login_codes')->fetchColumn() === 1, 'link di email: dibuka (GET) hanya menampilkan konfirmasi, belum masuk & link belum terpakai');
preg_match('/name="csrf" value="([0-9a-f]+)"/', $g['body'], $m);
$r = http('POST', "login.php?t=$tok", ['csrf' => $m[1] ?? '', 'act' => 'link', 't' => $tok]);
ok($r['code'] === 302 && http('GET', '')['code'] === 200, 'link di email → klik Masuk → masuk dashboard');
http('GET', 'logout.php');
ok(str_contains(http('GET', "login.php?t=$tok")['body'], 'tidak berlaku'), 'link masuk hanya bisa dipakai sekali');
ok(str_contains(http('GET', 'login.php?t=' . str_repeat('a', 48))['body'], 'tidak berlaku'), 'link palsu ditolak');
http('POST', 'login.php', ['csrf' => login_csrf(), 'act' => 'ganti']);
$pdo->exec("DELETE FROM login_codes");
http('POST', 'login.php', ['csrf' => login_csrf(), 'act' => 'kirim', 'email' => 'sari@tes.local']);
http('POST', 'login.php', ['csrf' => login_csrf(), 'act' => 'masuk', 'kode' => last_code()]);
ok(http('GET', 'users.php')['code'] === 403, 'anggota tidak bisa membuka halaman Akses');
$mp = http('GET', '')['body'];
ok(str_contains($mp, 'class="menu"') && str_contains($mp, 'Perlu ditinjau') && !str_contains($mp, 'href="users.php"') && !str_contains($mp, 'href="rules.php"') && !str_contains($mp, 'href="export.php'), 'member: tombol Menu ada, tanpa bagian Koordinator');
$page = http('GET', '?tab=semua')['body'];
preg_match('/id="f1990000000000000010".*?<\/article>/s', $page, $card);
ok(isset($card[0]) && str_contains($card[0], 'b-ditinjau') && str_contains($card[0], 's-ditinjau cur'), 'dashboard menampilkan status Ditinjau dari Telegram');
ok(str_contains($page, '&lt;script&gt;alert(1)&lt;/script&gt;') && !str_contains($page, '<script>alert(1)'), 'teks post di-escape di dashboard (XSS)');
preg_match('/name="csrf" value="([0-9a-f]+)"/', $page, $m);
$csrf = $m[1] ?? '';

log_reset();
$r = http('POST', 'action.php', ['csrf' => 'palsu', 'id' => '1990000000000000010', 'status' => 'ditangani', 'back' => './']);
ok($r['code'] === 400 && row('1990000000000000010')['status'] === 'ditinjau', 'action.php menolak token CSRF palsu');
$r = http('POST', 'action.php', ['csrf' => $csrf, 'id' => '1990000000000000010', 'status' => 'ditangani', 'back' => 'https://evil.example/']);
$row10 = row('1990000000000000010');
ok($row10['status'] === 'ditangani' && $row10['pic'] === 'Sari', 'dashboard → DB: status Ditangani, PIC "Sari" (nama dari daftar Akses)');
ok(preg_match('/Location: \.\/#f1990000000000000010/', $r['headers']) === 1, 'redirect "back" ke situs lain diganti ke ./');
$edit = tg_calls('editMessageReplyMarkup');
ok($edit && (int)$edit[0]['body']['message_id'] === $mid && $edit[0]['body']['reply_markup']['inline_keyboard'][0][1]['text'] === '✓ Ditangani',
    'dashboard → Telegram: tombol di pesan berubah jadi ✓ Ditangani');
http('POST', 'action.php', ['csrf' => $csrf, 'id' => '1990000000000000010', 'note' => 'Sudah dilaporkan <b>', 'back' => './?tab=semua']);
ok(row('1990000000000000010')['note'] === 'Sudah dilaporkan <b>', 'catatan tersimpan');
$page = http('GET', '?tab=semua')['body'];
ok(str_contains($page, 'Sudah dilaporkan &lt;b&gt;'), 'catatan di-escape di dashboard');
$page = http('GET', '?tab=selesai')['body'];
ok(str_contains($page, 'id="f1990000000000000010"'), 'temuan Ditangani pindah ke tab Selesai');

// Revisi Des 2026: room, status/warna tanpa muat ulang + Batalkan, angka interaksi tiap 12 jam
$rp = http('GET', 'room.php?k=ditangani');
ok($rp['code'] === 200 && str_contains($rp['body'], 'id="f1990000000000000010"') && str_contains($rp['body'], 'Ditangani 24 jam'), 'room Ditangani 24 jam hanya berisi temuan yang ditangani');
ok(str_contains(http('GET', 'room.php?k=perlu')['body'], 'Perlu ditinjau') && !str_contains(http('GET', 'room.php?k=perlu')['body'], 'id="f1990000000000000010"'), 'room Perlu ditinjau tidak memuat temuan yang sudah ditangani');
ok(preg_match('/Location: \.\//', http('GET', 'room.php?k=../../etc')['headers']) === 1, 'room tidak dikenal → kembali ke dashboard');
$before13 = row('1990000000000000013');
$r = http('POST', 'action.php', ['csrf' => $csrf, 'id' => '1990000000000000013', 'status' => 'ditinjau', 'ajax' => '1']);
$j = json_decode($r['body'], true);
ok(($j['ok'] ?? false) && ($j['now']['status'] ?? '') === 'ditinjau' && ($j['before']['status'] ?? '') === $before13['status'] && !empty($j['undo']), 'status lewat AJAX → JSON (status lama & baru, bisa dibatalkan)');
ok(str_contains(http('GET', '?tab=ditinjau')['body'], 'id="f1990000000000000013"') && !str_contains(http('GET', '?tab=perlu')['body'], 'id="f1990000000000000013"'), 'Ditinjau → pindah dari tab Perlu ditinjau ke tab Ditinjau');
$r = http('POST', 'action.php', ['csrf' => $csrf, 'id' => '1990000000000000013', 'undo' => '1', 'ajax' => '1']);
$a13 = row('1990000000000000013');
ok((json_decode($r['body'], true)['ok'] ?? false) && $a13['status'] === $before13['status'] && $a13['pic'] === $before13['pic'], 'Batalkan → status & PIC kembali seperti semula');
$j = json_decode(http('POST', 'action.php', ['csrf' => $csrf, 'id' => '1990000000000000013', 'undo' => '1', 'ajax' => '1'])['body'], true);
ok(($j['ok'] ?? true) === false, 'Batalkan dua kali → ditolak (tidak ada yang bisa dibatalkan)');
$colBefore = row('1990000000000000013');
http('POST', 'action.php', ['csrf' => $csrf, 'id' => '1990000000000000013', 'color' => $colBefore['color'] === 'biasa' ? 'kuning' : 'biasa', 'ajax' => '1']);
http('POST', 'action.php', ['csrf' => $csrf, 'id' => '1990000000000000013', 'undo' => '1', 'ajax' => '1']);
$colAfter = row('1990000000000000013');
ok($colAfter['color'] === $colBefore['color'] && $colAfter['color_source'] === $colBefore['color_source'], 'Batalkan warna → warna & sumber (otomatis/manual) kembali');
ok(str_contains(http('GET', '?tab=semua')['body'], 'class="xbtn"'), 'kartu: tombol Buka di X dengan logo');
file_put_contents("$DIR/x_metrics.json", json_encode(['1990000000000000010' => [42, 5, 3, 1]]));
$pdo->exec("DELETE FROM app_state WHERE k = 'metrics_at'");
log_reset();
[$code, $out] = fetch_run();
$m10 = row('1990000000000000010');
$mc = log_calls('api.x.com/2/tweets?');
ok($code === 0 && (int)$m10['like_count'] === 42 && (int)$m10['repost_count'] === 5 && (int)$m10['reply_count'] === 3 && (int)$m10['quote_count'] === 1 && count($mc) === 1,
    'angka interaksi diperbarui lewat GET /2/tweets?ids= (satu panggilan)', $out);
ok(str_contains(urldecode($mc[0]['url'] ?? ''), 'tweet.fields=public_metrics') && str_contains($out, 'Angka interaksi: 1 post diperbarui'), 'hanya minta public_metrics, ringkasan dicatat');
log_reset();
fetch_run();
ok(count(log_calls('api.x.com/2/tweets?')) === 0, 'belum 12 jam → angka tidak diambil lagi');
@unlink("$DIR/x_metrics.json");
$page = http('GET', '?tab=semua&topic=terkait')['body'];
ok(str_contains($page, 'id="f1990000000000000015"') && !str_contains($page, 'id="f1990000000000000010"'), 'filter kelompok Terkait bekerja');
$page = http('GET', '?tab=semua&q=' . urlencode('@citra_ych'))['body'];
ok(str_contains($page, 'id="f1990000000000000013"') && !str_contains($page, 'id="f1990000000000000012"'), 'cari @akun bekerja');
$page = http('GET', '?tab=semua&q=' . urlencode('100%_'))['body'];
ok(str_contains($page, 'Tidak ada temuan'), 'cari dengan % dan _ tidak dianggap wildcard');
$r = http('GET', '?tab[]=x&kind[]=y&d=2026-02-31');
ok($r['code'] === 200, 'parameter aneh (array, tanggal tidak valid) tidak membuat error');
$j = json_decode(http('GET', 'api.php?since=1990000000000000014')['body'], true);
ok(($j['new'] ?? null) === 2, 'api.php: 2 temuan lebih baru dari id 014', json_encode($j));
$r = http('GET', 'webhook.php');
ok($r['code'] === 405, 'webhook hanya menerima POST');

// Email dihapus dari daftar → sesi yang sedang aktif langsung tidak berlaku
$pdo->exec("DELETE FROM users WHERE email = 'sari@tes.local'");
$r = http('GET', '');
ok($r['code'] === 302 && str_contains($r['headers'], 'login.php'), 'email dihapus Admin → langsung keluar dari dashboard');
$pdo->exec("DELETE FROM app_state WHERE k LIKE 'login_%'");   // batas 20 percobaan/15 menit per IP: tes login di atas sudah banyak
http('POST', 'login.php', ['csrf' => login_csrf(), 'act' => 'kirim', 'email' => 'admin@tes.local']);
http('POST', 'login.php', ['csrf' => login_csrf(), 'act' => 'masuk', 'kode' => last_code()]);

// =====================================================================
section('6. Batas biaya');
$month = gmdate('Y-m');
// Sisa $0,31: halaman 1 hanya boleh 10 post (terburuk $0,30); halaman 2 dan kelompok terkait tidak muat lagi
$pdo->exec("DELETE FROM usage_monthly");
$pdo->exec('DELETE FROM x_billed');   // anggap hari baru: akun & post di bawah belum tertagih hari ini
$pdo->prepare('INSERT INTO usage_monthly (month, post_reads, user_reads) VALUES (?, ?, 0)')->execute([$month, 4938]);   // 4938 × $0,005 = $24,69 → sisa $0,31
x_queue('utama', [
    page([tweet('1990000000000000030', '11', 'JRUHUB lagi', 1)], [$U['ani']], [], [], 'NEXT1'),
    page([tweet('1990000000000000029', '11', 'JRUHUB lama', 2)], [$U['ani']]),
]);
x_queue('terkait', []);
log_reset();
[$code, $out] = fetch_run();
parse_str((string)parse_url(x_calls()[0]['url'] ?? '', PHP_URL_QUERY), $bq);
ok(($bq['max_results'] ?? '') === '10', 'sisa anggaran $0,31: max_results diperkecil jadi 10', json_encode($bq['max_results'] ?? null));
ok(count(x_calls()) === 1, 'sisa anggaran $0,31: hanya 1 permintaan X, halaman berikutnya dan kelompok terkait dilewati', count(x_calls()) . " panggilan\n$out");
ok(str_contains(json_encode(tg_calls('sendMessage')), 'Pemantauan berhenti'), 'peringatan "Pemantauan berhenti" terkirim');
log_reset();
[$code, $out] = fetch_run();
ok(count(x_calls()) === 0, 'run berikutnya: tidak ada permintaan ke X sama sekali');
ok(!str_contains(json_encode(tg_calls('sendMessage')), 'Pemantauan berhenti'), 'peringatan tidak dikirim ulang di bulan yang sama');
ok(str_contains($out, 'batas biaya'), 'output cron menyebut batas biaya');
$page = http('GET', '')['body'];
ok(str_contains($page, 'Berhenti: batas biaya'), 'dashboard menampilkan "Berhenti: batas biaya"', substr(strip_tags($page), 0, 300));
$pdo->exec("DELETE FROM usage_monthly");

// Sisa cukup besar: halaman terpotong tapi run berikutnya masih bisa jalan → belum ada peringatan
$pdo->exec("DELETE FROM app_state WHERE k = 'budget_alert_month'");
$pdo->prepare('INSERT INTO usage_monthly (month, post_reads, user_reads) VALUES (?, ?, 0)')->execute([$month, 4400]);   // $22 → sisa $3
x_queue('utama', [page([tweet('1990000000000000031', '11', 'JRUHUB lagi lagi', 1)], [$U['ani']], [], [], 'NEXT2'), page([], [])]);
log_reset(); [$code, $out] = fetch_run();
ok($code === 0 && !str_contains(json_encode(tg_calls('sendMessage')), 'Pemantauan berhenti'), 'sisa $3: tetap jalan tanpa peringatan berhenti', $out);
$pdo->exec("DELETE FROM usage_monthly");

// =====================================================================
section('7. Gagal 3× berturut-turut lalu pulih');
for ($i = 0; $i < 3; $i++) { x_queue('utama', [['code' => 503, 'raw' => 'Service Unavailable']]); log_reset(); [$code, $out] = fetch_run(); }
ok($code === 1 && str_contains(json_encode(tg_calls('sendMessage')), 'Pemantauan terganggu'), 'run ke-3 yang gagal mengirim "Pemantauan terganggu"');
x_queue('utama', [['code' => 503, 'raw' => 'x']]); log_reset(); fetch_run();
ok(!str_contains(json_encode(tg_calls('sendMessage')), 'terganggu'), 'gagal ke-4 tidak mengirim peringatan lagi');
x_queue('utama', []); x_queue('terkait', []); log_reset(); [$code, $out] = fetch_run();
ok($code === 0 && str_contains(json_encode(tg_calls('sendMessage')), 'kembali normal'), 'pulih → "Pemantauan kembali normal"');

// =====================================================================
section('8. Kasus lain');
// Telegram gagal kirim foto → tetap dikirim sebagai teks
touch("$DIR/tg_fail_sendPhoto");
x_queue('utama', [page([tweet('1990000000000000040', '11', 'JRUHUB foto', 1, ['attachments' => ['media_keys' => ['3_9']]])], [$U['ani']], [],
    [['media_key' => '3_9', 'type' => 'video', 'preview_image_url' => 'https://pbs.twimg.com/tes_video.jpg']])]);
log_reset(); fetch_run();
@unlink("$DIR/tg_fail_sendPhoto");
ok(row('1990000000000000040')['media_url'] === 'https://pbs.twimg.com/tes_video.jpg', 'video: preview_image_url dipakai sebagai gambar');
ok(count(array_filter(tg_calls('sendMessage'), fn($c) => isset($c['body']['reply_markup']))) === 1 && row('1990000000000000040')['tg_message_id'], 'sendPhoto gagal → dikirim sebagai teks, message_id tersimpan');
// Post panjang (note_tweet)
x_queue('utama', [page([tweet('1990000000000000041', '11', 'Awal teks terpotong…', 1, ['note_tweet' => ['text' => 'Awal teks lengkap. ' . str_repeat('x ', 200) . ' akhirnya menyebut jruhub']])], [$U['ani']])]);
log_reset(); fetch_run();
ok(str_contains(row('1990000000000000041')['text'], 'akhirnya menyebut jruhub') && row('1990000000000000041')['matched'] === 'jruhub', 'post panjang: teks lengkap dari note_tweet');
// since_id kedaluwarsa
x_queue('utama', [['code' => 400, 'raw' => '{"errors":[{"parameters":{"since_id":["1"]},"message":"Invalid \'since_id\'"}]}']]);
log_reset(); [$code] = fetch_run();
$st = $pdo->query("SELECT v FROM app_state WHERE k = 'since_id_utama'")->fetchColumn();
ok($code === 1 && ($st === null || $st === false), 'since_id ditolak X → direset supaya run berikutnya mulai ulang');
// Query terlalu panjang (kata aktif terlalu banyak): kelompok dilewati, X tidak dipanggil untuk kelompok itu, peringatan sekali
for ($i = 1; $i <= 45; $i++) $pdo->exec("INSERT INTO keywords (term, term_norm, grp, status, proposed_at) VALUES ('katapanjang$i', 'katapanjang$i', 'terkait_pemicu', 'aktif', '2026-01-01 00:00:00')");
log_reset(); [$code, $out] = fetch_run();
$utamaCalls = array_filter(x_calls(), fn($c) => str_contains(urldecode($c['url']), 'to:jruhub'));
$terkaitCalls = array_filter(x_calls(), fn($c) => !str_contains(urldecode($c['url']), 'to:jruhub'));
$alerts = array_filter(tg_calls('sendMessage'), fn($c) => str_contains($c['body']['text'] ?? '', 'dilewati'));
ok(count($terkaitCalls) === 0 && count($utamaCalls) === 1 && count($alerts) === 1 && str_contains($out, 'DILEWATI') && str_contains($out, "512"), "query > 512 karakter: terkait dilewati (X tidak dipanggil), utama tetap jalan, peringatan ke grup", json_encode([count($utamaCalls), count($alerts), $out]));
log_reset(); fetch_run();
ok(count(array_filter(tg_calls('sendMessage'), fn($c) => str_contains($c['body']['text'] ?? '', 'dilewati'))) === 0, 'peringatan query kepanjangan tidak diulang tiap 5 menit');
$pdo->exec("DELETE FROM keywords WHERE term_norm LIKE 'katapanjang%'");
// Localhost: tombol diambil lewat getUpdates (cron/tg_poll.php)
$upd = json_decode(cb('s|1990000000000000015|diabaikan', $CHAT, 1234), true); $upd['update_id'] = 500;
file_put_contents("$DIR/tg_updates.json", json_encode([$upd]));
log_reset();
exec(escapeshellarg($PHP) . ' -d auto_prepend_file=' . escapeshellarg("$ROOT/tests/mock_http.php") . ' ' . escapeshellarg("$ROOT/cron/tg_poll.php") . ' --once 2>&1', $po, $pc);
$edit = tg_calls('editMessageReplyMarkup');
ok($pc === 0 && row('1990000000000000015')['status'] === 'diabaikan' && $edit && $edit[0]['body']['reply_markup']['inline_keyboard'][0][2]['text'] === '✓ Abaikan',
    'tg_poll.php (localhost): tombol Abaikan → DB + tombol Telegram diberi ✓', implode("\n", $po));
exec(escapeshellarg($PHP) . ' -d auto_prepend_file=' . escapeshellarg("$ROOT/tests/mock_http.php") . ' ' . escapeshellarg("$ROOT/cron/tg_poll.php") . ' --once 2>&1', $po2);
ok(count(tg_calls('editMessageReplyMarkup')) === 1, 'tg_poll.php tidak memproses update yang sama dua kali (offset tersimpan)');
// Nama yang disembunyikan (hidden_terms) tidak tampil di label kata kunci
$GLOBALS['CFG']['hidden_terms'] = ['jru', 'jaringan rumah usaha'];
ok(matched_display(matched_terms('@jruhub jru hub broker', $example['x_queries']['utama'], 'jruhub')) === 'balasan ke akun pantauan'
    && matched_display(matched_terms('JRU broker di vgen', $example['x_queries']['terkait'])) === 'broker, vgen', 'hidden_terms: nama disembunyikan dari label kata kunci (saat tampil)');
ok(matched_terms('@jruhub jru hub broker', $example['x_queries']['utama'], 'jruhub') === 'jru hub, @jruhub, balasan ke @jruhub'
    && matched_terms('JRU broker di vgen', $example['x_queries']['terkait']) === 'broker, jru, vgen', 'hidden_terms: kata kunci tetap disimpan utuh (untuk statistik & /cari)',
    matched_terms('@jruhub jru hub broker', $example['x_queries']['utama'], 'jruhub') . ' | ' . matched_terms('JRU broker di vgen', $example['x_queries']['terkait']));
$hf = ['tweet_id' => '1990000000000000099', 'kind' => 'reply', 'topic' => 'utama', 'matched' => 'balasan ke akun pantauan',
    'author_name' => 'JRU HUB', 'author_username' => 'jruhub', 'author_avatar' => null, 'text' => 'isi post', 'media_url' => null,
    'parent_id' => '1', 'parent_author' => 'JRUHUB', 'parent_text' => 'post induk', 'like_count' => 0, 'repost_count' => 0,
    'reply_count' => 0, 'quote_count' => 0, 'url' => 'https://x.com/jruhub/status/1990000000000000099', 'created_at' => now_utc()];
$hh = tg_finding_html($hf, 4096);
ok(!preg_match('/jru/i', $hh) && str_contains($hh, 'akun pantauan') && handle_label('citra_ych') === '@citra_ych'
    && post_url('123') === 'https://x.com/i/status/123', 'hidden_terms: nama & @akun pantauan disamarkan di Telegram, link tanpa nama akun', $hh);
$GLOBALS['CFG']['hidden_terms'] = [];
// Pemeriksaan ketat "terkait": kedua kelompok kata kunci harus ada di teks post sendiri, bukan cuma di link
$tq = $example['x_queries']['terkait'];
ok(count(query_groups($tq)) === 2 && !text_matches_groups('https://t.co/Gb1bUWvYKu', $tq)
    && !text_matches_groups('Best crypto broker 2026 https://t.co/vgen', $tq)
    && text_matches_groups('I got scammed by a broker on VGen https://t.co/x', $tq)
    && text_matches_groups('dengan maraknya makelar di open komisi', $tq)
    && !text_matches_groups('broker saham hari ini', $tq),
    'terkait: post yang isinya hanya link / tanpa konteks gambar tidak dianggap relevan');
ok(str_contains($tq, '-crypto') && str_contains($tq, '-bitcoin') && x_query_problem($tq) === null, 'query terkait mengecualikan kripto/saham dan tetap ≤ 512 karakter');
foreach (['public/index.php', 'public/login.php', 'public/users.php', 'src/telegram.php', 'cron/summary.php', 'src/auth.php', 'src/mailer.php', 'cron/fetch.php'] as $f) {
    $noName[] = !preg_match('/jruhub|JRUHUB|Radar JRU|brotherhood/i', (string)preg_replace('#//.*#', '', file_get_contents("$ROOT/$f")));
}
ok(!in_array(false, $noName, true), 'tidak ada kata JRUHUB / Brotherhood di tampilan dashboard, login, Member, email, dan Telegram');
// Ringkasan harian
log_reset();
exec(escapeshellarg($PHP) . ' -d auto_prepend_file=' . escapeshellarg("$ROOT/tests/mock_http.php") . ' ' . escapeshellarg("$ROOT/cron/summary.php") . ' 2>&1', $o, $c);
$sum = tg_calls('sendMessage')[0]['body']['text'] ?? '';
ok($c === 0 && str_contains($sum, 'Rangkuman 24 jam') && str_contains($sum, 'Terkait:'), 'summary.php mengirim rangkuman');
// Akses web ke cron: ditolak
// Simulasi salah taruh: seluruh folder proyek bisa dibuka browser (server tanpa .htaccess)
$P2 = $PORT + 1;
$srv2 = proc_open("$envStr exec " . escapeshellarg($PHP) . " -S 127.0.0.1:$P2 -t " . escapeshellarg($ROOT), [1 => ['file', "$DIR/server2.log", 'a'], 2 => ['file', "$DIR/server2.log", 'a']], $pp);
for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $P2); $i++) usleep(100000);
$get = function (string $path) use ($P2) { $ch = curl_init("http://127.0.0.1:$P2/$path"); curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    $b = (string)curl_exec($ch); return [curl_getinfo($ch, CURLINFO_HTTP_CODE), $b]; };
[$c1, $b1] = $get('cron/fetch.php'); [$c2, $b2] = $get('cron/summary.php');
ok($c1 === 403 && $b1 === '' && $c2 === 403 && $b2 === '', 'cron/*.php dibuka dari browser → 403 tanpa menjalankan apa pun');
[$c3, $b3] = $get('src/bootstrap.php'); [$c4, $b4] = $get('src/telegram.php');
ok(trim($b3) === '' && trim($b4) === '', 'src/*.php dibuka dari browser tidak menampilkan isi/rahasia');

// =====================================================================
require __DIR__ . '/v2.php';
proc_terminate($srv2);

// =====================================================================
echo "\n" . ($fail ? "\033[31m$fail gagal\033[0m, " : '') . "\033[32m$pass lulus\033[0m\n";
if ($KEEP) {
    echo "\nDashboard tes: http://127.0.0.1:$PORT/  (login: admin@tes.local, kode ada di $DIR/mail.log). Folder tes: $DIR\nCtrl+C untuk berhenti.\n";
    while (true) sleep(3600);
}
proc_terminate($server);
exec('rm -rf ' . escapeshellarg($DIR));
exit($fail ? 1 : 0);
