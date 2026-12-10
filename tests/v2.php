<?php
// Tes fitur v2. Dimuat dari tests/run.php (memakai variabel & helper yang sama: $pdo, $DIR, $ROOT, http(), ok(), dst.).
declare(strict_types=1);

require_once "$ROOT/tests/mock_http.php";   // panggilan HTTP di proses tes ini juga lewat mock
foreach (['keywords', 'colors', 'archive', 'claude', 'tg_callback'] as $m) require_once "$ROOT/src/$m.php";

function write_cfg(array $c): void {
    global $DIR;
    file_put_contents("$DIR/config.php", '<?php return ' . var_export($c, true) . ';');
    $GLOBALS['CFG'] = $c;   // proses tes ini memakai config yang sama
}
function cli(string $script, array $args = [], string $env = ''): array {
    global $PHP, $ROOT;
    $cmd = $env . escapeshellarg($PHP) . ' -d auto_prepend_file=' . escapeshellarg("$ROOT/tests/mock_http.php") . ' '
         . escapeshellarg("$ROOT/$script") . ' ' . implode(' ', array_map('escapeshellarg', $args)) . ' 2>&1';
    exec($cmd, $o, $c);
    return [$c, implode("\n", $o)];
}
/** Pesan temuan (merah) yang dikirim langsung: punya tombol status s|id|… */
function red_msgs(): array {
    $all = array_merge(tg_calls('sendMessage'), tg_calls('sendPhoto'));
    return array_values(array_filter($all, fn($c) => str_starts_with($c['body']['reply_markup']['inline_keyboard'][0][0]['callback_data'] ?? '', 's|')));
}
function red_ids(): array {
    $ids = array_map(fn($c) => explode('|', $c['body']['reply_markup']['inline_keyboard'][0][0]['callback_data'])[1], red_msgs());
    sort($ids);
    return $ids;
}
function text_of(array $c): string { return (string)($c['body']['text'] ?? $c['body']['caption'] ?? ''); }
function msgs_containing(string $needle): array {
    return array_values(array_filter(tg_calls('sendMessage'), fn($c) => str_contains(text_of($c), $needle)));
}
function x_query_for(string $topic): ?string {
    foreach (x_calls() as $c) {
        parse_str((string)parse_url($c['url'], PHP_URL_QUERY), $q);
        $isUtama = str_contains($q['query'], 'to:jruhub');
        if (($topic === 'utama') === $isUtama) return $q['query'];
    }
    return null;
}
function add_finding(string $id, array $o = []): void {
    global $pdo;
    $now = gmdate('Y-m-d H:i:s');
    $row = $o + ['tweet_id' => $id, 'kind' => 'post', 'topic' => 'utama', 'matched' => 'jruhub', 'author_name' => 'Tes', 'author_username' => 'tes_akun',
        'text' => 'teks tes', 'url' => "https://x.com/i/status/$id", 'created_at' => $now, 'found_at' => $now, 'color' => 'biasa', 'conversation_id' => $id,
        'red_sent_at' => $now, 'digest_at' => $now];
    $cols = array_keys($row);
    $pdo->prepare('INSERT INTO findings (' . implode(',', $cols) . ') VALUES (' . implode(',', array_fill(0, count($cols), '?')) . ')')->execute(array_values($row));
}
function login_as(string $email): void {
    global $pdo;
    http('GET', 'logout.php');
    $pdo->exec("DELETE FROM login_codes");
    $pdo->exec("DELETE FROM app_state WHERE k LIKE 'login_%'");
    http('POST', 'login.php', ['csrf' => login_csrf(), 'act' => 'kirim', 'email' => $email]);
    http('POST', 'login.php', ['csrf' => login_csrf(), 'act' => 'masuk', 'kode' => last_code()]);
}
function csrf_in(string $html): string { preg_match('/name="csrf" value="([0-9a-f]+)"/', $html, $m); return $m[1] ?? ''; }
function msg_update(string $text, string $chat, string $type = 'supergroup', int $uid = 5): string {
    return json_encode(['update_id' => random_int(1000, 999999), 'message' => ['message_id' => 77, 'date' => time(), 'text' => $text,
        'from' => ['id' => $uid, 'is_bot' => false, 'first_name' => 'Rina', 'username' => 'rina_koor'],
        'chat' => ['id' => (int)$chat, 'type' => $type]]]);
}
function claude_ok(array $over = []): array {
    return ['text' => json_encode($over + [
        'balasan_singkat' => 'Terima kasih sudah bertanya. Info resmi ada di kanal kami.',
        'thread' => ['Post 1 klarifikasi.', 'Post 2 klarifikasi.'],
        'pernyataan_resmi' => 'Pernyataan resmi paragraf satu.',
        'klaim_dibantah' => [
            ['klaim' => 'Pembayaran tidak pernah dikirim', 'jawaban' => 'Pembayaran dikirim tiap tanggal 5.', 'sumber' => 'fakta.md'],
            ['klaim' => 'Studio tutup tahun lalu', 'jawaban' => 'Tidak benar.', 'sumber' => 'ingatan pribadi'],
        ],
        'perlu_data' => [],
        'catatan_risiko' => 'Hindari menyebut nama orang.',
    ], JSON_UNESCAPED_UNICODE)];
}
function anthropic_queue(array $items): void { global $DIR; file_put_contents("$DIR/anthropic.json", json_encode($items)); }

// ---------- persiapan v2 ----------
$pdo->exec("DELETE FROM color_rules WHERE created_by = 'tes'");
$pdo->exec("UPDATE color_rules SET level = 'kuning' WHERE phrase_norm = 'makelar'");
color_rules_active(true);
$pdo->exec("DELETE FROM users WHERE email = 'mira@tes.local'");
$pdo->exec("INSERT INTO users (email, name, role, created_at) VALUES ('mira@tes.local', 'Mira', 'member', '2026-01-01 00:00:00')");
@mkdir("$DIR/knowledge", 0700, true);
file_put_contents("$DIR/knowledge/fakta.md", "# Fakta\nPembayaran ke artist dikirim tiap tanggal 5.\n");
file_put_contents("$DIR/knowledge/README.md", "tidak ikut dikirim");
file_put_contents("$DIR/prompt.md", "Gaya: tenang dan sopan.");
$cfg['claude_knowledge_dir'] = "$DIR/knowledge";
$cfg['claude_prompt_file'] = "$DIR/prompt.md";
$cfg['claude_drafts_per_hour'] = 4;
write_cfg($cfg);

// =====================================================================
section('v2-1. Kata kunci: usulan, persetujuan, validasi, statistik');
log_reset();
[$okp, $mp] = kw_propose('penipu komisi', 'terkait_pemicu', 'banyak laporan', 'Mira <mira@tes.local>');
ok($okp && count(x_calls()) === 0 && count(msgs_containing('Usulan kata kunci')) === 1
    && q1("SELECT status FROM keywords WHERE term_norm = 'penipu komisi'") === 'menunggu', 'usulan: status menunggu, satu notif ke grup, X API tidak dipanggil', $mp);
ok(!str_contains(kw_build_queries()['terkait'], 'penipu komisi'), 'kata yang masih menunggu tidak masuk query');
$kid = (int)q1("SELECT id FROM keywords WHERE term_norm = 'penipu komisi'");
log_reset();
[$oka, $ma] = kw_approve($kid, 'Admin <admin@tes.local>');
ok($oka && count(x_calls()) === 0, 'menyetujui kata tidak memanggil X saat itu juga', $ma);
log_reset(); fetch_run();
ok(str_contains((string)x_query_for('terkait'), '"penipu komisi"'), 'kata yang disetujui muncul di query cron berikutnya', (string)x_query_for('terkait'));
$allNeg = $cfg; unset($allNeg['terkait_negate_utama']); $GLOBALS['CFG'] = $allNeg;
$qAll = kw_build_queries()['terkait'];
$GLOBALS['CFG'] = $cfg;
ok(str_contains(strtolower($qAll), '-jruhub -#jruhub -"jru hub"') && !str_contains(strtolower((string)x_query_for('terkait')), '-#jruhub')
    && str_contains(strtolower((string)x_query_for('terkait')), '-jruhub'), 'terkait: default semua kata utama dikecualikan; terkait_negate_utama membatasinya');
ok(str_contains(strtolower((string)x_query_for('terkait')), '-jruhub') && str_contains((string)x_query_for('utama'), 'to:jruhub')
    && str_ends_with((string)x_query_for('utama'), '-is:retweet'), 'bentuk query: utama + to:akun, terkait mengecualikan kata utama, -is:retweet');
$selfCfg = $cfg; $selfCfg['self_accounts'] = ['@akunstudio_a', 'akunstudio_b', 'bukan akun!']; $selfCfg['self_terms'] = ['studioa', 'akunstudio_a', 'studiob', 'akunstudio_b', 'studioa studio'];
$GLOBALS['CFG'] = $selfCfg;
$qSelf = kw_build_queries()['utama'];
$ut = ['jruhub', 'studioa', 'akunstudio_a', 'studiob', 'akunstudio_b', 'studioa studio'];
$rl = [['phrase' => 'scam', 'level' => 'merah'], ['phrase' => 'avoid', 'level' => 'kuning'], ['phrase' => 'studioa*', 'level' => 'merah'], ['phrase' => 'studiob*', 'level' => 'merah']];
$sf = fn(array $f) => self_filter($f + ['kind' => 'post', 'author_username' => 'orang', 'parent_author' => null], $ut, $rl);
$neg = $sf(['text' => 'Avoid studioa studio, they ghosted me']);
$cases = [
    $sf(['text' => 'studioa is a scam', 'author_username' => 'Akunstudio_A']) === false,                                  // post dari akun sendiri
    $sf(['text' => '@akunstudio_b this is a scam', 'kind' => 'reply', 'parent_author' => 'akunstudio_b']) === false,     // balasan ke akun sendiri
    $sf(['text' => '@akunstudio_a @lain scam lol', 'kind' => 'reply', 'parent_author' => 'lain']) === false,              // hanya @mention awal balasan (utas akun sendiri)
    $sf(['text' => 'Studioa studio art is so pretty']) === false,                                                        // menyebut, tapi tidak negatif
    is_array($neg) && $neg['color'] === 'merah' && str_contains($neg['reason'], 'avoid') && !str_contains($neg['reason'], 'studioa'),
    $sf(['text' => '@lain watch out, studiob is a scam', 'kind' => 'reply', 'parent_author' => 'lain']) !== false,       // balasan ke orang lain yang membahas
    $sf(['text' => 'jruhub and studioa collab']) === null,                                                                // juga menyebut kata utama lain → biasa
];
$GLOBALS['CFG'] = $cfg;
ok(str_ends_with($qSelf, ') -from:akunstudio_a -to:akunstudio_a -from:akunstudio_b -to:akunstudio_b -is:retweet')
    && !array_filter(query_terms($qSelf), fn($t) => str_contains($t, 'from:') || str_contains($t, 'to:studioa'))
    && !str_contains((string)x_query_for('utama'), '-from:'), 'self_accounts: query mengecualikan post dari & balasan ke akun sendiri', $qSelf);
ok(!in_array(false, $cases, true), 'self_filter: hanya post orang lain yang negatif masuk (merah); dari/balasan ke akun sendiri & yang tidak negatif dilewati', json_encode($cases));
[$o1, $m1] = kw_propose(str_repeat('a', 61), 'utama', '', 'x');
[$o2, $m2] = kw_propose('VGen', 'terkait_konteks', '', 'x');
[$o3, $m3] = kw_propose('from:someone', 'utama', '', 'x');
ok(!$o1 && !$o2 && str_contains($m2, 'sudah ada') && !$o3, 'validasi: > 60 karakter, duplikat, dan operator X ditolak');
// Isi utama sampai hampir penuh, lalu setujui kata panjang → ditolak karena query > 512
$i = 0;
while (kw_query_room()['utama']['left'] > 50 && $i < 80) {
    $i++; $pdo->exec("INSERT INTO keywords (term, term_norm, grp, status, proposed_at) VALUES ('isian$i', 'isian$i', 'utama', 'aktif', '2026-01-01 00:00:00')");
}
kw_propose('frasa yang sangat panjang sekali untuk menguji batas query', 'utama', '', 'x');
$lid = (int)q1("SELECT id FROM keywords WHERE term_norm = 'frasa yang sangat panjang sekali untuk menguji batas query'");
[$o4, $m4] = kw_approve($lid, 'Admin');
ok(!$o4 && str_contains($m4, 'melewati batas') && q1("SELECT status FROM keywords WHERE id = $lid") === 'menunggu', 'persetujuan ditolak kalau query akan melewati 512 karakter', $m4);
$pdo->exec("DELETE FROM keywords WHERE term_norm LIKE 'isian%' OR id = $lid");
// Statistik kurasi: > 70% diabaikan (min. 5 temuan / 30 hari) → kandidat dihapus
for ($j = 1; $j <= 6; $j++) add_finding("30000000000000000$j", ['matched' => 'zzuji', 'status' => $j <= 5 ? 'diabaikan' : 'baru']);
$st = kw_stat_for(kw_stats(), 'zzuji');
ok($st['d30'] === 6 && $st['pct_ignored'] === 83 && $st['candidate_remove'], 'statistik 7/30 hari + % diabaikan; > 70% → kandidat dihapus', json_encode($st));
$pdo->exec("DELETE FROM findings WHERE matched = 'zzuji'");

// =====================================================================
section('v2-2. Warna: otomatis, jangkauan, manual; merah langsung, kuning per jam, biasa tidak dikirim');
$ca = fn(string $t, int $likes = 0) => color_auto(['text' => $t, 'like_count' => $likes, 'repost_count' => 0, 'quote_count' => 0]);
ok($ca('awas penipuan di sini')['color'] === 'merah' && $ca('ada broker di sini')['color'] === 'kuning' && $ca('karya bagus')['color'] === 'biasa',
    'aturan frasa: penipuan → merah, broker → kuning, lainnya → biasa');
ok($ca('ada broker di sini', 49)['color'] === 'kuning' && $ca('ada broker di sini', 50)['color'] === 'merah' && str_contains((string)$ca('ada broker', 50)['reason'], 'jangkauan'),
    'kuning naik ke merah saat suka+repost+kutipan ≥ 50');
ok($ca('lihat https://x.com/scam/penipuan')['color'] === 'biasa' && $ca('PENIPUAN!')['color'] === 'merah' && $ca('penipuannya')['color'] === 'biasa',
    'frasa di dalam link tidak dihitung; huruf besar/kecil sama; harus kata utuh');
x_queue('utama', [page([
    tweet('2000000000000000001', '11', 'JRUHUB penipuan, ini buktinya', 30, ['attachments' => ['media_keys' => ['3_9']]]),
    tweet('2000000000000000002', '12', 'JRUHUB itu broker ya?', 25),
    tweet('2000000000000000003', '13', 'JRUHUB keren <script>alert(9)</script>', 20),
    tweet('2000000000000000004', '14', 'boikot JRUHUB', 15, ['public_metrics' => ['like_count' => 45, 'retweet_count' => 4, 'reply_count' => 0, 'quote_count' => 1, 'bookmark_count' => 0, 'impression_count' => 900]]),
], [$U['ani'], $U['budi'], $U['citra'], $U['dewi']], [], [['media_key' => '3_9', 'type' => 'photo', 'url' => 'https://pbs.twimg.com/media/bukti.jpg']])]);
log_reset();
[$code, $out] = fetch_run();
ok($code === 0 && row('2000000000000000001')['color'] === 'merah' && row('2000000000000000002')['color'] === 'kuning'
    && row('2000000000000000003')['color'] === 'biasa' && row('2000000000000000004')['color'] === 'merah', 'warna tersimpan: merah, kuning, biasa, kuning→merah (jangkauan 50)', $out);
ok(red_ids() === ['2000000000000000001', '2000000000000000004'], 'hanya merah yang langsung dikirim ke grup', json_encode(red_ids()));
ok(str_contains(row('2000000000000000004')['color_reason'], 'jangkauan 50'), 'alasan warna mencatat kenaikan karena jangkauan');
log_reset();
[$c, $o] = cli('cron/digest.php');
$dg = tg_calls('sendMessage');
ok($c === 0 && count($dg) === 1 && str_contains(text_of($dg[0]), 'Ringkasan kuning') && str_contains(text_of($dg[0]), '2000000000000000002')
    && !str_contains(text_of($dg[0]), '2000000000000000003') && !str_contains(text_of($dg[0]), '2000000000000000001'), 'digest per jam: hanya kuning, biasa & merah tidak ikut', $o);
log_reset();
[$c, $o] = cli('cron/digest.php');
ok(count(tg_calls('sendMessage')) === 0, 'kuning yang sudah dirangkum tidak dikirim lagi');
// Ubah manual dari Telegram: biasa → merah (kirim pesan merah sekali + arsip)
$H = ['Content-Type: application/json', "X-Telegram-Bot-Api-Secret-Token: $SECRET"];
log_reset();
http('POST', 'webhook.php', [], $H, cb('c|2000000000000000003|merah', $CHAT, 555));
$r3 = row('2000000000000000003');
ok($r3['color'] === 'merah' && $r3['color_source'] === 'manual' && str_contains($r3['color_by'], 'Rina') && red_ids() === ['2000000000000000003']
    && str_contains(text_of(red_msgs()[0]), 'Warna diubah manual oleh'), 'Telegram: ubah ke merah → tercatat siapa, pesan merah terkirim sekali');
ok($r3['archived_at'] !== null, 'ubah manual ke merah → arsip bukti dibuat');
log_reset();
login_as('mira@tes.local');
$pg = http('GET', 'detail.php?id=2000000000000000003')['body'];
http('POST', 'action.php', ['csrf' => csrf_in($pg), 'id' => '2000000000000000003', 'color' => 'kuning', 'back' => 'detail.php?id=2000000000000000003']);
http('POST', 'action.php', ['csrf' => csrf_in($pg), 'id' => '2000000000000000003', 'color' => 'merah', 'back' => './']);
ok(row('2000000000000000003')['color'] === 'merah' && count(red_msgs()) === 0 && count(tg_calls('editMessageReplyMarkup')) >= 1,
    'dashboard: ubah warna satu tombol; merah lagi tidak mengirim ulang, tombol pesan lama diperbarui');
ok((int)q1("SELECT COUNT(*) FROM activity_log WHERE action = 'warna' AND target = 'temuan:2000000000000000003' AND actor LIKE '%mira@tes.local%'") === 2, 'perubahan warna tercatat di log aktivitas atas nama member');
$home = http('GET', '?tab=perlu')['body'];
$posRed = strpos($home, 'id="f2000000000000000001"'); $posYel = strpos($home, 'id="f2000000000000000002"');
ok($posRed !== false && $posYel !== false && $posRed < $posYel && str_contains($home, 'class="legend"'), 'Perlu ditinjau: merah selalu di atas, keterangan warna tampil');
$fk = http('GET', '?tab=semua&color=kuning')['body'];
ok(str_contains($fk, 'id="f2000000000000000002"') && !str_contains($fk, 'id="f2000000000000000001"'), 'filter warna kuning bekerja');
ok(!preg_match('/#(0?ff|00ffff|22d3ee|06b6d4)\b/i', (string)file_get_contents("$ROOT/public/assets/style.css")) && str_contains((string)file_get_contents("$ROOT/public/assets/style.css"), '--brand:#FF3A3B'),
    'CSS: warna brand Holistic #FF3A3B, tanpa cyan');

// =====================================================================
section('v2-3. Thread: balasan non-merah digabung, merah di-reply ke pesan thread');
x_queue('utama', [page([tweet('2000000000000000010', '11', 'JRUHUB scam thread pembuka', 10, ['conversation_id' => '2000000000000000010'])], [$U['ani']])]);
log_reset(); fetch_run();
$threadMid = (int)row('2000000000000000010')['tg_message_id'];
$parent = tweet('2000000000000000010', '11', 'JRUHUB scam thread pembuka', 10);
x_queue('utama', [page([
    tweet('2000000000000000011', '12', '@ani_draws @jruhub ini penipuan juga', 5, ['conversation_id' => '2000000000000000010', 'referenced_tweets' => [['type' => 'replied_to', 'id' => '2000000000000000010']]]),
    tweet('2000000000000000012', '13', '@ani_draws @jruhub broker semua', 4, ['conversation_id' => '2000000000000000010', 'referenced_tweets' => [['type' => 'replied_to', 'id' => '2000000000000000010']]]),
    tweet('2000000000000000013', '14', '@ani_draws @jruhub broker lagi', 3, ['conversation_id' => '2000000000000000010', 'referenced_tweets' => [['type' => 'replied_to', 'id' => '2000000000000000010']]]),
], [$U['budi'], $U['citra'], $U['dewi'], $U['ani']], [$parent])]);
log_reset(); fetch_run();
$rm = red_msgs();
ok($threadMid > 0 && count($rm) === 1 && ($rm[0]['body']['reply_parameters']['message_id'] ?? 0) === $threadMid
    && ($rm[0]['body']['reply_parameters']['allow_sending_without_reply'] ?? false) === true, 'balasan merah dikirim sebagai reply ke pesan thread sebelumnya', json_encode($rm[0]['body']['reply_parameters'] ?? null));
log_reset(); cli('cron/digest.php');
$dg = text_of(tg_calls('sendMessage')[0] ?? []);
ok(str_contains($dg, '2 balasan baru di thread @ani_draws') && substr_count($dg, 'detail.php') === 1, 'dua balasan kuning di thread yang sama digabung jadi satu baris', $dg);

// =====================================================================
section('v2-4. Hashtag dan perintah bot');
ok(tg_hashtags(['color' => 'kuning', 'kind' => 'post', 'topic' => 'terkait', 'matched' => 'makelar, semarang, art commission']) === '#kuning #post #terkait #makelar #semarang #artcommission',
    'hashtag: warna, jenis, kelompok, satu per kata kunci');
ok(tg_hashtags(['color' => 'merah', 'kind' => 'reply', 'topic' => 'utama', 'matched' => '@jruhub, balasan ke @jruhub']) === '#merah #balasan #utama #jruhub', 'hashtag balasan: tanpa duplikat, tanpa "balasan ke"');
$sentRed = text_of(red_msgs()[0] ?? ['body' => ['text' => '']]);
log_reset(); fetch_run();
ok(str_ends_with(trim(strip_tags(tg_finding_html(row('2000000000000000001'), TG_TEXT_MAX))), '#merah #post #utama #jruhub'), 'pesan temuan diakhiri hashtag');
log_reset();
http('POST', 'webhook.php', [], $H, msg_update('/cari penipuan', $CHAT));
$m = tg_calls('sendMessage');
ok(count($m) === 1 && str_contains(text_of($m[0]), '2000000000000000001') && count(x_calls()) === 0 && ($m[0]['body']['reply_parameters']['message_id'] ?? 0) === 77,
    '/cari membaca database (tanpa X), dibalas ke pesan perintah');
log_reset();
http('POST', 'webhook.php', [], $H, msg_update('/merah@tes_bot', $CHAT));
$m = tg_calls('sendMessage');
ok(count($m) === 1 && str_contains(text_of($m[0]), 'temuan merah') && str_contains(text_of($m[0]), '2000000000000000004'), '/merah@namabot (privacy mode) menampilkan merah belum ditangani');
log_reset();
http('POST', 'webhook.php', [], $H, msg_update('/kuning', $CHAT));
$m = tg_calls('sendMessage');
ok(count($m) === 1 && str_contains(text_of($m[0]), '2000000000000000002') && str_contains(json_encode($m[0]['body']['reply_markup'] ?? []), '|merah'), '/kuning menampilkan kuning + tombol 🔴 jadikan merah');
log_reset();
http('POST', 'webhook.php', [], $H, msg_update('/cari penipuan', '-100999'));
http('POST', 'webhook.php', [], $H, msg_update('/merah', '42', 'private'));
http('POST', 'webhook.php', [], $H, msg_update('/merah@bot_lain', $CHAT));
ok(count(tg_calls('sendMessage')) === 0, 'perintah dari grup lain, chat pribadi, atau untuk bot lain diabaikan');
log_reset();
$before = (int)q1('SELECT COUNT(*) FROM findings');
http('POST', 'webhook.php', [], $H, msg_update("/cari ' OR 1=1 --", $CHAT));
http('POST', 'webhook.php', [], $H, msg_update('/cari %', $CHAT));
ok((int)q1('SELECT COUNT(*) FROM findings') === $before && str_contains(text_of(tg_calls('sendMessage')[0] ?? []), '0 temuan'), '/cari aman dari SQL injection dan wildcard');
log_reset();
[$c, $o] = cli('cron/tg_setup.php', ['--commands']);
$sc = tg_calls('setMyCommands');
ok($c === 0 && count($sc) >= 1 && in_array('chat', array_map(fn($x) => $x['body']['scope']['type'] ?? '', $sc), true)
    && str_contains(json_encode($sc), '"cari"') && str_contains(json_encode($sc), '"kuning"'), 'setMyCommands terdaftar untuk grup', $o);

// =====================================================================
section('v2-5. Arsip bukti merah');
$aid = (int)q1("SELECT id FROM archives WHERE tweet_id = '2000000000000000001' ORDER BY id LIMIT 1");
$a = $aid ? archive_get($aid) : null;
$files = $a ? json_decode($a['files_json'], true) : [];
$names = array_map(fn($x) => $x['name'] ?? $x, is_array($files) ? array_values($files) : []);
$names = $files && !array_is_list($files) ? array_keys($files) : $names;
$apath = $a ? "$DIR/arsip/" . $a['path'] : '';
ok($a && in_array('x_response.json', $names, true) && in_array('post.json', $names, true) && is_file("$apath/SHA256SUMS.txt")
    && (bool)preg_grep('/^gambar-01\.jpe?g$/', $names), 'merah otomatis → arsip berisi JSON X asli, data, gambar, SHA256SUMS', json_encode($names));
$okHash = false;
if ($a && is_file("$apath/SHA256SUMS.txt")) {
    $okHash = true;
    foreach (file("$apath/SHA256SUMS.txt", FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $l) {
        [$h, $n] = preg_split('/\s+\*?/', trim($l), 2);
        if (!is_file("$apath/$n") || hash_file('sha256', "$apath/$n") !== $h) $okHash = false;
    }
}
ok($okHash, 'hash SHA-256 cocok dengan isi file');
ok($a && str_starts_with((string)realpath($apath), (string)realpath("$DIR/arsip")) && is_file("$DIR/arsip/.htaccess"), 'arsip disimpan di folder non-publik (dengan .htaccess deny)');
$xr = $a ? json_decode((string)file_get_contents("$apath/x_response.json"), true) : null;
ok(($xr['data']['id'] ?? '') === '2000000000000000001', 'x_response.json berisi data asli dari X');
$z = http('GET', "archive.php?id=$aid");
ok($z['code'] === 200 && str_starts_with($z['body'], 'PK') && str_contains($z['headers'], 'application/zip'), 'pengguna login bisa mengunduh .zip');
$jarSave = $jar; $jar = "$DIR/cookies_anon.txt";
$z2 = http('GET', "archive.php?id=$aid");
ok($z2['code'] === 302 && !str_starts_with($z2['body'], 'PK'), 'tanpa login: unduhan arsip dialihkan ke login');
$jar = $jarSave;
ok(http('GET', 'archive.php?id=999999')['code'] === 404, 'id arsip tidak dikenal → 404');
$pg = http('GET', 'detail.php?id=2000000000000000002')['body'];
$r = http('POST', 'archive.php', ['csrf' => csrf_in($pg), 'tweet_id' => '2000000000000000002']);
ok($r['code'] === 403 && (int)q1("SELECT COUNT(*) FROM archives WHERE tweet_id = '2000000000000000002'") === 0, 'member tidak bisa membuat arsip manual');

// =====================================================================
section('v2-5b. Halaman Arsip bukti + cek kondisi post berkala');
file_put_contents("$DIR/x_metrics.json", json_encode(['2000000000000000001' => [70, 7, 2, 1]]));
file_put_contents("$DIR/x_gone.json", json_encode(['2000000000000000004' => 'notfound', '2000000000000000003' => 'auth']));
$pdo->exec("UPDATE findings SET tindakan = 'report_x', hasil = NULL WHERE tweet_id = '2000000000000000004'");
$pdo->exec("DELETE FROM app_state WHERE k = 'archive_check_at'");
log_reset();
[$c, $o] = fetch_run();
$chk = array_values(array_filter(log_calls('api.x.com/2/tweets?'), fn($r) => str_contains(urldecode($r['url']), '2000000000000000004')));
$r1 = row('2000000000000000001'); $r3 = row('2000000000000000003'); $r4 = row('2000000000000000004');
ok($c === 0 && $chk && str_contains($o, 'Kondisi arsip: '), 'cron memanggil GET /2/tweets untuk post yang diarsipkan', $o);
ok($r1['post_state'] === 'ada' && (int)$r1['like_count'] === 70 && $r1['post_checked_at'] !== null && $r1['post_gone_at'] === null, 'post yang masih ada: kondisi "ada", angka diperbarui');
ok($r4['post_state'] === 'dihapus' && $r4['post_gone_at'] !== null && $r3['post_state'] === 'tidak_tersedia' && str_contains((string)$r3['post_state_note'], 'Authorization'),
    'resource-not-found → dihapus; not-authorized → tidak tersedia (dengan keterangan)', json_encode([$r3['post_state'], $r4['post_state']]));
ok($r4['hasil'] === 'post_dihapus', 'sudah ada tindakan & hasil kosong → hasil otomatis "Post dihapus"');
$tgk = msgs_containing('Kondisi post yang diarsipkan berubah');
ok(count($tgk) === 1 && str_contains(text_of($tgk[0]), 'Sudah dihapus') && str_contains(text_of($tgk[0]), 'Tidak tersedia'), 'perubahan kondisi dikabarkan sekali ke grup Telegram');
ok((int)q1("SELECT COUNT(*) FROM activity_log WHERE action = 'kondisi_post' AND target = 'temuan:2000000000000000004'") === 1, 'perubahan kondisi tercatat di log aktivitas');
log_reset(); fetch_run();
ok(!array_filter(log_calls('api.x.com/2/tweets?'), fn($r) => str_contains(urldecode($r['url']), '2000000000000000004')), 'belum 3 jam → run berikutnya tidak mengecek arsip lagi');
login_as('mira@tes.local');
$pg = http('GET', 'arsip.php');
ok($pg['code'] === 200 && str_contains($pg['body'], 'Arsip bukti') && str_contains($pg['body'], 'Sudah dihapus') && str_contains($pg['body'], 'archive.php?id='),
    'member bisa membuka halaman Arsip bukti (kondisi + tombol unduh)');
ok(str_contains(http('GET', './')['body'], 'href="arsip.php"'), 'menu Semua Fitur berisi Arsip bukti');
$pd = http('GET', 'arsip.php?k=dihapus')['body'];
ok(str_contains($pd, 'detail.php?id=2000000000000000004') && !str_contains($pd, 'detail.php?id=2000000000000000001#arsip'), 'filter kondisi "Sudah dihapus" hanya menampilkan post yang hilang');
ok(!str_contains(http('GET', "arsip.php?q=%25'%20OR%201=1")['body'], 'detail.php?id=2000000000000000001#arsip'), 'pencarian arsip aman dari wildcard/SQL injection');
ok(str_contains(http('GET', 'detail.php?id=2000000000000000004')['body'], 'hilang sejak'), 'halaman detail menampilkan kondisi post');
$rp = http('POST', 'arsip.php', ['csrf' => csrf_in(http('GET', 'detail.php?id=2000000000000000001')['body'])]);
ok($rp['code'] === 403 && !str_contains($pg['body'], 'Cek sekarang'), 'member tidak bisa menjalankan "Cek sekarang"');
login_as('admin@tes.local');
$pg = http('GET', 'arsip.php')['body'];
log_reset();
$rp = http('POST', 'arsip.php', ['csrf' => csrf_in($pg)]);
$calls = log_calls('api.x.com/2/tweets?');
ok($rp['code'] === 302 && count($calls) === 1 && !str_contains(urldecode($calls[0]['url']), '2000000000000000004') && str_contains(urldecode($calls[0]['url']), '2000000000000000003'),
    'koordinator: "Cek sekarang" langsung mengecek; post yang sudah dihapus tidak dicek lagi');
@unlink("$DIR/x_gone.json");
login_as('mira@tes.local');

// =====================================================================
section('v2-6. Backup mingguan + rotasi 8');
@mkdir("$DIR/backup", 0700, true);
for ($j = 1; $j <= 9; $j++) file_put_contents(sprintf('%s/backup/radar-20200101-0000%02d.sql.gz', $DIR, $j), gzencode('lama'));
log_reset();
[$c, $o] = cli('cron/backup.php');
$bk = glob("$DIR/backup/radar-*.sql.gz");
rsort($bk);
$dump = $bk ? (string)gzdecode((string)file_get_contents($bk[0])) : '';
ok($c === 0 && count($bk) === 8 && !in_array("$DIR/backup/radar-20200101-000001.sql.gz", $bk, true), 'backup dibuat dan hanya 8 terbaru yang disimpan', $o);
ok(str_contains($dump, 'INSERT INTO "findings"') && str_contains($dump, '2000000000000000001') && str_contains($dump, 'CREATE TABLE'), 'isi backup: struktur + data');
ok(count(tg_calls('sendMessage')) === 0 && count(tg_calls('sendDocument')) === 0, 'default: file backup tidak dikirim ke mana pun');
$cfg2 = $cfg; $cfg2['backup_send_to_owner'] = true; $cfg2['tg_owner_chat_id'] = '777';
write_cfg($cfg2);
log_reset(); sleep(1);
[$c, $o] = cli('cron/backup.php');
$sd = tg_calls('sendDocument');
ok($c === 0 && count($sd) === 1 && (string)$sd[0]['body']['chat_id'] === '777', 'opsi backup_send_to_owner: file dikirim ke chat pribadi koordinator, bukan grup', $o);
file_put_contents("$DIR/bukan_folder", 'x');
$cfg3 = $cfg; $cfg3['backup_dir'] = "$DIR/bukan_folder/db";
write_cfg($cfg3);
log_reset();
[$c, $o] = cli('cron/backup.php');
ok($c === 1 && count(msgs_containing('Backup database gagal')) === 1, 'backup gagal → laporan ke grup', $o);
write_cfg($cfg);

// =====================================================================
section('v2-7. Draf Claude');
ok((int)q1('SELECT COUNT(*) FROM drafts') === 0 && count(log_calls('api.anthropic.com')) === 0, 'setelah semua fetch, belum ada draf: tidak pernah otomatis');
anthropic_queue([claude_ok(['balasan_singkat' => 'Halo <img src=x onerror=alert(1)> resmi'])]);
log_reset();
$pg = http('GET', 'detail.php?id=2000000000000000001')['body'];
ok(str_contains($pg, 'Buat draf respons'), 'halaman detail punya tombol Buat draf');
$r = http('POST', 'draft.php', ['csrf' => csrf_in($pg), 'act' => 'buat', 'id' => '2000000000000000001']);
$d1 = $pdo->query('SELECT * FROM drafts ORDER BY id DESC LIMIT 1')->fetch();
$req = log_calls('api.anthropic.com')[0]['body'] ?? [];
ok($d1 && $d1['status'] === 'selesai' && $d1['created_by'] === 'mira@tes.local' && $d1['prompt_hash'] && $d1['knowledge_hash'] && (float)$d1['cost_usd'] > 0,
    'tombol → satu draf selesai, hash prompt & knowledge + biaya token tersimpan', json_encode($d1['error'] ?? null));
ok(($req['model'] ?? '') === 'claude-sonnet-5-5' && ($req['system'][2]['cache_control']['type'] ?? '') === 'ephemeral'
    && ($req['output_config']['format']['type'] ?? '') === 'json_schema' && str_contains($req['system'][2]['text'] ?? '', 'tanggal 5')
    && !str_contains($req['system'][2]['text'] ?? '', 'tidak ikut dikirim') && str_contains($req['system'][1]['text'] ?? '', 'tenang dan sopan'),
    'permintaan: model Sonnet, prompt caching di knowledge, output JSON schema, README knowledge tidak ikut');
ok(!str_contains(json_encode($req['messages'] ?? []), 'Ani') && !str_contains(json_encode($req['messages'] ?? []), 'ani_draws'), 'konteks ke Claude tanpa nama/akun penulis post');
$o1 = json_decode((string)$d1['output_json'], true);
ok(count($o1['klaim_dibantah']) === 1 && $o1['klaim_dibantah'][0]['sumber'] === 'fakta.md' && in_array('Studio tutup tahun lalu', $o1['perlu_data'], true),
    'klaim tanpa sumber di knowledge/ dipindah ke perlu_data');
$pg = http('GET', 'detail.php?id=2000000000000000001')['body'];
ok(str_contains($pg, '&lt;img src=x onerror=alert(1)&gt;') && !str_contains($pg, '<img src=x'), 'output Claude di-escape di halaman (XSS)');
ok(str_contains($pg, 'Salin') && str_contains($pg, 'role="tab"'), 'UI draf: tab dan tombol Salin');
// Simpan final + diff, nilai, dipakai
http('POST', 'draft.php', ['csrf' => csrf_in($pg), 'act' => 'simpan', 'draft' => $d1['id'], 'balasan_singkat' => 'Halo, ini versi final resmi', 'thread' => ['A', 'B'], 'pernyataan_resmi' => 'P']);
http('POST', 'draft.php', ['csrf' => csrf_in($pg), 'act' => 'nilai', 'draft' => $d1['id'], 'rating' => '1', 'rating_note' => 'bagus']);
$bad = http('POST', 'draft.php', ['csrf' => csrf_in($pg), 'act' => 'pakai', 'draft' => $d1['id'], 'used' => 'dipakai', 'x_url' => 'javascript:alert(1)']);
http('POST', 'draft.php', ['csrf' => csrf_in($pg), 'act' => 'pakai', 'draft' => $d1['id'], 'used' => 'dipakai', 'x_url' => 'https://x.com/akun/status/123456789']);
$d1 = $pdo->query("SELECT * FROM drafts WHERE id = {$d1['id']}")->fetch();
$pg = http('GET', 'detail.php?id=2000000000000000001')['body'];
ok(json_decode((string)$d1['final_json'], true)['balasan_singkat'] === 'Halo, ini versi final resmi' && (int)$d1['rating'] === 1 && $d1['used'] === 'dipakai'
    && $d1['x_url'] === 'https://x.com/akun/status/123456789' && str_contains($bad['headers'], 'err='), 'final, 👍 + catatan, dipakai + link X tersimpan; link bukan X ditolak');
ok(str_contains($pg, '<del>') && str_contains($pg, '<ins>'), 'diff asli vs final tampil');
// JSON tidak valid, refusal
anthropic_queue([['text' => 'ini bukan json {'], ['text' => '', 'stop_reason' => 'refusal']]);
$pg = http('GET', 'detail.php?id=2000000000000000001')['body'];
http('POST', 'draft.php', ['csrf' => csrf_in($pg), 'act' => 'buat', 'id' => '2000000000000000001']);
$d2 = $pdo->query('SELECT * FROM drafts ORDER BY id DESC LIMIT 1')->fetch();
http('POST', 'draft.php', ['csrf' => csrf_in($pg), 'act' => 'buat', 'id' => '2000000000000000001']);
$d3 = $pdo->query('SELECT * FROM drafts ORDER BY id DESC LIMIT 1')->fetch();
ok($d2['status'] === 'gagal' && str_contains($d2['error'], 'bukan JSON') && (float)$d2['cost_usd'] > 0, 'JSON tidak valid → draf gagal dengan pesan jelas, token tetap dihitung');
ok($d3['status'] === 'gagal' && str_contains($d3['error'], 'menolak'), 'refusal ditangani');
// Rate limit: 4 draf/jam per member (sudah 3)
anthropic_queue([claude_ok(), claude_ok()]);
log_reset();
http('POST', 'draft.php', ['csrf' => csrf_in($pg), 'act' => 'buat', 'id' => '2000000000000000001']);
$r = http('POST', 'draft.php', ['csrf' => csrf_in($pg), 'act' => 'buat', 'id' => '2000000000000000001']);
ok(count(log_calls('api.anthropic.com')) === 1 && str_contains(urldecode($r['headers']), 'Batas 4 draf per jam'), 'batas draf per member per jam berjalan');
// Batas biaya bulanan
$pdo->exec("INSERT INTO drafts (tweet_id, status, via, created_by, created_at, cost_usd) VALUES ('2000000000000000001', 'selesai', 'web', 'lain@tes.local', '" . gmdate('Y-m-d H:i:s', time() - 7200) . "', 9.90)");
login_as('admin@tes.local');
log_reset();
$pg = http('GET', 'detail.php?id=2000000000000000001')['body'];
$r = http('POST', 'draft.php', ['csrf' => csrf_in($pg), 'act' => 'buat', 'id' => '2000000000000000001']);
ok(count(log_calls('api.anthropic.com')) === 0 && str_contains(urldecode($r['headers']), 'Batas biaya Claude') && str_contains($pg, 'disabled'), 'batas biaya $10/bulan: tombol mati, Claude tidak dipanggil');
$pdo->exec("DELETE FROM drafts WHERE created_by = 'lain@tes.local'");
// Tombol ✍️ Draf di Telegram → draf dibalas ke pesan itu
anthropic_queue([claude_ok(['balasan_singkat' => '=HYPERLINK("http://evil")'])]);
log_reset();
http('POST', 'webhook.php', [], $H, cb('d|2000000000000000001|', $CHAT, 4321));
$dt = $pdo->query("SELECT * FROM drafts WHERE via = 'telegram' ORDER BY id DESC LIMIT 1")->fetch();
$rep = msgs_containing('Draf #');
ok($dt && $dt['status'] === 'selesai' && count($rep) === 1 && ($rep[0]['body']['reply_parameters']['message_id'] ?? 0) === 4321 && str_contains(text_of($rep[0]), 'hanya draf'),
    'tombol ✍️ Draf di Telegram → draf dibalas (reply) ke pesan temuan', json_encode($dt['error'] ?? null));
// Ekspor
$ej = http('GET', 'export.php?format=jsonl');
$lines = array_values(array_filter(explode("\n", $ej['body'])));
$first = json_decode($lines[0] ?? '{}', true);
ok($ej['code'] === 200 && count($lines) >= 4 && isset($first['output_asli'], $first['prompt_hash'], $first['knowledge_hash'], $first['token']) && array_key_exists('output_final', $first) && array_key_exists('penilaian', $first) && array_key_exists('link_x_klarifikasi', $first),
    'ekspor JSONL: satu draf per baris dengan output, final, rating, hash', $lines[0] ?? '');
$ec = http('GET', 'export.php?format=csv');
ok($ec['code'] === 200 && str_starts_with($ec['body'], "\xEF\xBB\xBF") && str_contains($ec['body'], "'=HYPERLINK") && !preg_match('/(^|,)"?=HYPERLINK/m', $ec['body']),
    'ekspor CSV: BOM untuk Excel, sel diawali = dinetralkan (formula injection)');

// =====================================================================
section('v2-8. Hak akses peran (member)');
login_as('mira@tes.local');
$kwp = http('GET', 'keywords.php')['body'];
$cs = csrf_in($kwp);
$pend = (int)q1("SELECT id FROM keywords WHERE status = 'menunggu' LIMIT 1") ?: 0;
if (!$pend) { kw_propose('kata uji peran', 'utama', '', 'x'); $pend = (int)q1("SELECT id FROM keywords WHERE status = 'menunggu' LIMIT 1"); }
$r = http('POST', 'keywords.php', ['csrf' => $cs, 'act' => 'setuju', 'id' => $pend]);
ok($r['code'] === 403 && q1("SELECT status FROM keywords WHERE id = $pend") === 'menunggu' && !str_contains($kwp, 'value="setuju"'), 'member tidak bisa menyetujui kata kunci (tombol pun tidak tampil)');
$r = http('POST', 'keywords.php', ['csrf' => $cs, 'act' => 'usul', 'term' => "o'brien art", 'grp' => 'terkait_konteks', 'reason' => 'tes']);
ok(q1("SELECT status FROM keywords WHERE term_norm = 'o''brien art'") === 'menunggu', 'member bisa mengusulkan kata (tanda kutip tersimpan apa adanya)');
$nRules = (int)q1('SELECT COUNT(*) FROM color_rules');
$r1 = http('GET', 'rules.php'); $r2 = http('POST', 'rules.php', ['csrf' => $cs, 'act' => 'tambah', 'phrase' => 'iseng', 'level' => 'merah']);
ok($r1['code'] === 403 && $r2['code'] === 403 && (int)q1('SELECT COUNT(*) FROM color_rules') === $nRules, 'member tidak bisa mengubah aturan warna');
$r1 = http('GET', 'users.php'); $r2 = http('POST', 'users.php', ['csrf' => $cs, 'act' => 'tambah', 'email' => 'x@tes.local', 'role' => 'koordinator']);
ok($r1['code'] === 403 && $r2['code'] === 403 && !q1("SELECT 1 FROM users WHERE email = 'x@tes.local'"), 'member tidak bisa mengelola akun');
ok(http('GET', 'export.php?format=jsonl')['code'] === 403 && http('GET', 'export.php')['code'] === 403, 'member tidak bisa mengekspor');
ok(http('GET', 'log.php')['code'] === 403, 'member tidak bisa membuka log aktivitas');
login_as('admin@tes.local');
$lg = http('GET', 'log.php')['body'];
ok(str_contains($lg, 'mira@tes.local') && str_contains($lg, 'warna'), 'koordinator melihat log aktivitas (siapa, apa)');

// =====================================================================
section('v2-9. Keamanan');
$r = http('GET', '?tab=semua&q=' . urlencode("' OR 1=1 --") . '&color=' . urlencode("merah' --"));
ok($r['code'] === 200 && str_contains($r['body'], 'Tidak ada temuan'), 'dashboard: input SQL injection dianggap teks biasa');
ok(in_array(http('GET', 'detail.php?id=' . urlencode('1 OR 1=1'))['code'], [400, 404], true), 'detail.php menolak id bukan angka');
$pg = http('GET', 'detail.php?id=2000000000000000003')['body'];
ok(str_contains($pg, '&lt;script&gt;alert(9)&lt;/script&gt;') && !str_contains($pg, '<script>alert(9)'), 'teks post di-escape di halaman detail (XSS)');
$posts = ['draft.php' => ['act' => 'buat', 'id' => '2000000000000000001'], 'keywords.php' => ['act' => 'usul', 'term' => 'csrfuji', 'grp' => 'utama'],
    'rules.php' => ['act' => 'tambah', 'phrase' => 'csrfuji', 'level' => 'merah'], 'archive.php' => ['tweet_id' => '2000000000000000002'],
    'action.php' => ['id' => '2000000000000000002', 'color' => 'merah']];
$csrfOk = true;
foreach ($posts as $p => $body) { $rr = http('POST', $p, $body + ['csrf' => 'palsu']); if ($rr['code'] !== 400) $csrfOk = false; }
ok($csrfOk && !q1("SELECT 1 FROM keywords WHERE term_norm = 'csrfuji'") && row('2000000000000000002')['color'] === 'kuning', 'CSRF: semua form POST v2 menolak token palsu');
$r = http('POST', 'webhook.php', [], ['Content-Type: application/json'], msg_update('/merah', $CHAT));
$r2 = http('POST', 'webhook.php', [], ['Content-Type: application/json', 'X-Telegram-Bot-Api-Secret-Token: salah'], cb('c|2000000000000000002|merah', $CHAT));
ok($r['code'] === 403 && $r2['code'] === 403 && row('2000000000000000002')['color'] === 'kuning', 'webhook tanpa / dengan secret salah ditolak (pesan & tombol)');
$deny = true;
foreach (['prompts', 'knowledge', 'src', 'cron', 'tests'] as $d) if (!preg_match('/Require all denied/', (string)@file_get_contents("$ROOT/$d/.htaccess"))) $deny = false;
$root = (string)file_get_contents("$ROOT/.htaccess");
ok($deny && preg_match('/prompts\|knowledge\|arsip\|cadangan/', $root) && str_contains($root, 'config\.php') && is_file("$DIR/backup/.htaccess"),
    'folder non-publik (prompts, knowledge, src, cron, arsip, backup) diblok .htaccess');
[$c5, $b5] = $get('knowledge/README.md');
ok(!is_dir("$ROOT/public/knowledge") && !is_dir("$ROOT/public/prompts") && !is_dir("$ROOT/public/arsip"), 'tidak ada folder rahasia di dalam public/');
foreach (glob("$ROOT/public/*.php") as $pf) {
    $src = (string)file_get_contents($pf);
    if (preg_match('/->(query|exec)\(\s*"[^"]*\$_(GET|POST)/', $src)) { ok(false, 'input mentah di SQL: ' . basename($pf)); }
}
ok(true, 'tidak ada $_GET/$_POST yang disisipkan langsung ke SQL di public/*.php');
ok(!preg_match('~api\.x\.com/2/(?!tweets/search/recent|tweets\?)~', implode('', array_map('file_get_contents', glob("$ROOT/{src,cron,public}/*.php", GLOB_BRACE)))),
    'kode hanya memanggil GET /2/tweets/search/recent dan GET /2/tweets?ids= (angka interaksi) ke X');
ok(!preg_match('~(statuses/update|/2/tweets[\'"]|/2/users/)~', implode('', array_map('file_get_contents', glob("$ROOT/{src,cron,public}/*.php", GLOB_BRACE)))), 'tidak ada kode untuk memposting ke X atau memprofil akun');

// =====================================================================
section('v2-11. Pengisian kunci & link undangan lewat terminal');
$cfgBefore = (string)file_get_contents("$DIR/config.php");
log_reset();
[$c, $o] = cli('cron/tg_setup.php', ['--invite']);
ok($c === 1 && str_contains($o, 'Undang pengguna lewat link') && count(tg_calls('createChatInviteLink')) === 0 && file_get_contents("$DIR/config.php") === $cfgBefore,
    'tanpa izin undang: berhenti dengan petunjuk, config tidak diubah', $o);
touch("$DIR/tg_can_invite");
log_reset();
[$c, $o] = cli('cron/tg_setup.php', ['--invite']);
$cl = tg_calls('createChatInviteLink');
$nc = require "$DIR/config.php";
ok($c === 0 && count($cl) === 1 && ($cl[0]['body']['creates_join_request'] ?? false) === true && count(tg_calls('exportChatInviteLink')) === 0
    && $nc['tg_invite_url'] === 'https://t.me/+MockUndangan123' && $nc['tg_token'] === $cfg['tg_token'], 'izin ada: link baru (perlu persetujuan admin) tersimpan, link lama tidak dicabut, isi config lain utuh', $o);
[$c, $o] = cli('cron/set_anthropic_key.php', [], 'echo bukan-kunci | ');
ok($c === 1 && ((require "$DIR/config.php")['anthropic_api_key']) === $cfg['anthropic_api_key'], 'kunci format salah ditolak, config tidak diubah');
touch("$DIR/anthropic_key_bad");
[$c, $o] = cli('cron/set_anthropic_key.php', [], 'echo sk-ant-api03-TESKUNCIPALSU_abcdefghijklmnop | ');
ok($c === 1 && str_contains($o, 'ditolak') && ((require "$DIR/config.php")['anthropic_api_key']) === $cfg['anthropic_api_key'], 'kunci ditolak Anthropic → config tidak diubah');
unlink("$DIR/anthropic_key_bad");
[$c, $o] = cli('cron/set_anthropic_key.php', [], "echo \"sk-ant-api03-it's_ok\\\\x-abcdefghijklmnop\" | ");
ok($c === 1, 'kunci dengan karakter aneh ditolak sebelum menyentuh config');
[$c, $o] = cli('cron/set_anthropic_key.php', [], 'echo sk-ant-api03-TESKUNCIBARU_abcdefghijklmnop | ');
$nc = require "$DIR/config.php";
ok($c === 0 && $nc['anthropic_api_key'] === 'sk-ant-api03-TESKUNCIBARU_abcdefghijklmnop' && !str_contains($o, 'TESKUNCIBARU') && str_contains($o, 'tersedia')
    && $nc['tg_invite_url'] === 'https://t.me/+MockUndangan123', 'kunci valid tersimpan, tidak dicetak ke layar, nilai lain tetap', $o);
write_cfg($cfg);

// set_secret.php: rahasia diisi lewat terminal tanpa tampil, dicek dulu
write_cfg(array_merge($cfg, ['app_secret' => 'GANTI_64_KARAKTER_ACAK', 'tg_webhook_secret' => 'GANTI_STRING_ACAK_PANJANG']));
[$c, $o] = cli('cron/set_secret.php', ['generate']);
$nc = require "$DIR/config.php";
ok($c === 0 && preg_match('/^[0-9a-f]{64}$/', $nc['app_secret']) && preg_match('/^[0-9a-f]{48}$/', $nc['tg_webhook_secret']) && $nc['tg_token'] === $cfg['tg_token'],
    'set_secret generate: app_secret & tg_webhook_secret acak terisi, nilai lain tetap', $o);
[$c2, $o2] = cli('cron/set_secret.php', ['generate']);
ok($c2 === 0 && (require "$DIR/config.php")['app_secret'] === $nc['app_secret'], 'generate tidak menimpa rahasia yang sudah terisi', $o2);
[$c, $o] = cli('cron/set_secret.php', ['telegram'], 'echo bukan-token | ');
ok($c === 1 && (require "$DIR/config.php")['tg_token'] === $nc['tg_token'], 'token Telegram format salah ditolak, config tidak diubah', $o);
[$c, $o] = cli('cron/set_secret.php', ['telegram'], 'echo 123456789:AAtesTokenPalsu_abcdefghijklmnopqrstuv | ');
$nc = require "$DIR/config.php";
ok($c === 0 && $nc['tg_token'] === '123456789:AAtesTokenPalsu_abcdefghijklmnopqrstuv' && $nc['tg_bot_username'] === 'tes_bot' && !str_contains($o, 'AAtesTokenPalsu'),
    'token Telegram valid (getMe) tersimpan + username bot, token tidak dicetak', $o);
file_put_contents("$DIR/tg_updates.json", json_encode([
    ['update_id' => 1, 'message' => ['chat' => ['id' => -1009876543210, 'type' => 'supergroup', 'title' => 'Koordinator Tes'], 'text' => 'halo']],
    ['update_id' => 2, 'message' => ['chat' => ['id' => 55501, 'type' => 'private', 'first_name' => 'Ani'], 'text' => '/start']],
]));
[$c, $o] = cli('cron/set_secret.php', ['telegram-chat']);
$nc = require "$DIR/config.php";
ok($c === 0 && $nc['tg_chat_id'] === '-1009876543210', 'telegram-chat: id grup ditemukan dari getUpdates dan tersimpan', $o);
@unlink("$DIR/tg_updates.json");
[$c, $o] = cli('cron/set_secret.php', ['x'], 'echo AAAAAAAAAAAAAAAAAAAAATesBearerPalsu%3Dabcdefghijklmnopqrstuvwxyz | ');
$nc = require "$DIR/config.php";
ok($c === 0 && $nc['x_bearer'] === 'AAAAAAAAAAAAAAAAAAAAATesBearerPalsu=abcdefghijklmnopqrstuvwxyz' && !str_contains($o, 'TesBearerPalsu'), 'Bearer Token X tersimpan (di-decode), tidak dicetak', $o);
[$c, $o] = cli('cron/set_secret.php', ['x'], 'echo pendek | ');
ok($c === 1 && (require "$DIR/config.php")['x_bearer'] === $nc['x_bearer'], 'Bearer Token format salah ditolak', $o);
write_cfg($cfg);

// =====================================================================
section('v2-12. Kepekaan warna, warna minimal utama, kata kunci utuh, overlap pencarian');
$cr = fn(array $ph) => array_map(fn($p) => ['phrase' => $p[0], 'level' => $p[1]], $ph);
$rules12 = $cr([['scam', 'merah'], ['scammed me', 'merah'], ['scamm*', 'kuning'], ['don\'t trust', 'kuning'], ['broker', 'kuning']]);
$c12 = fn(string $t, string $topic = 'terkait') => color_auto(['text' => $t, 'topic' => $topic, 'like_count' => 0, 'repost_count' => 0, 'quote_count' => 0], $rules12);
ok($c12('two brokers scammed me')['color'] === 'merah' && $c12('so many scammers here')['color'] === 'kuning' && $c12('scammy brokers')['color'] === 'kuning'
    && $c12('a scam!')['color'] === 'merah' && $c12('scampi pasta')['color'] === 'biasa' && $c12('the scamm')['color'] === 'kuning',
    'awalan kata (scamm*): scammers/scammy → kuning; frasa korban "scammed me" → merah; "scampi" tidak cocok');
ok($c12('I don’t trust vgen')['color'] === 'kuning', 'tanda kutip miring (’) disamakan dengan \'');
ok(phrase_in_text('scamm*', 'https://x.co') === false && color_phrase_invalid('sc*am') !== null && color_phrase_invalid('ab*') !== null && color_phrase_invalid('scamm*') === null,
    'validasi frasa: * hanya di akhir, minimal 3 huruf');
$GLOBALS['CFG']['utama_min_color'] = 'kuning';
$u12 = $c12('JRUHUB is still a thing?', 'utama');
ok($u12['color'] === 'kuning' && str_contains((string)$u12['reason'], 'utama') && $c12('JRUHUB is still a thing?', 'terkait')['color'] === 'biasa'
    && $c12('jruhub scam', 'utama')['color'] === 'merah', 'post utama minimal kuning (terkait tidak); merah tetap merah', json_encode($u12));
$GLOBALS['CFG']['utama_min_color'] = 'biasa';
// Overlap since_id: mundur 30 menit dari waktu post terbaru, tidak lebih tua dari batas 7 hari
$GLOBALS['CFG']['x_overlap_minutes'] = 30;
$recentMs = (time() - 3600) * 1000;
$sid = (string)(($recentMs - X_EPOCH_MS) << 22);
$ov = x_overlap_since_id($sid);
$ovMs = ((int)$ov >> 22) + X_EPOCH_MS;
ok(abs(($recentMs - $ovMs) - 30 * 60000) < 2 && (int)$ov < (int)$sid, 'since_id dimundurkan 30 menit', "$sid → $ov");
ok(x_overlap_since_id('1990000000000000001') === '1990000000000000001' && x_overlap_since_id(null) === null, 'since_id yang sudah > 7 hari tidak diubah (X yang menolak, lalu direset)');
$GLOBALS['CFG']['x_overlap_minutes'] = 0;
ok(x_overlap_since_id($sid) === $sid, 'x_overlap_minutes = 0 → since_id persis');
// Tagihan: post/profil yang sama hanya dihitung sekali per hari UTC
$pdo->exec('DELETE FROM x_billed');
$b1 = x_billable(['9001', '9002', '9002'], ['u1']);
$b2 = x_billable(['9001', '9003'], ['u1', 'u2']);
ok($b1 === [2, 1] && $b2 === [1, 1], 'x_billable: pembacaan ulang di hari yang sama tidak dihitung', json_encode([$b1, $b2]));
$pdo->exec("UPDATE x_billed SET day = '2000-01-01'");
x_billed_cleanup();
ok((int)$pdo->query('SELECT COUNT(*) FROM x_billed')->fetchColumn() === 0 && x_billable(['9001'], []) === [1, 0], 'hari baru (UTC) → dihitung lagi; catatan lama dibersihkan');

// =====================================================================
section('v2-10. Migrasi v1 → v2 (dua kali, data lama utuh)');
$mdb = "$DIR/v1.sqlite";
$v1 = new PDO("sqlite:$mdb", null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$v1->exec(file_get_contents("$ROOT/tests/fixtures/schema_v1.sqlite.sql"));
$v1->exec("INSERT INTO findings (tweet_id, kind, topic, matched, author_username, text, url, created_at, found_at, status, note, tg_message_id)
           VALUES ('1111', 'post', 'utama', 'jruhub', 'lama', 'post lama soal penipuan', 'https://x.com/i/status/1111', '2026-11-20 00:00:00', '2026-11-20 00:00:00', 'ditangani', 'catatan lama', 99)");
$v1->exec("INSERT INTO users (email, name, role, created_at) VALUES ('boss@tes.local', 'Boss', 'admin', '2026-01-01 00:00:00'), ('m@tes.local', 'M', 'member', '2026-01-01 00:00:00')");
$v1 = null;
$mc = $cfg; $mc['db'] = ['driver' => 'sqlite', 'path' => $mdb];
file_put_contents("$DIR/config_v1.php", '<?php return ' . var_export($mc, true) . ';');
$env = 'RADAR_CONFIG=' . escapeshellarg("$DIR/config_v1.php") . ' ';
[$c1, $o1] = cli('cron/migrate_v2.php', [], $env);
[$c2, $o2] = cli('cron/migrate_v2.php', [], $env);
$m = new PDO("sqlite:$mdb", null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$old = $m->query("SELECT * FROM findings WHERE tweet_id = '1111'")->fetch();
ok($c1 === 0 && $c2 === 0, 'migrate_v2.php jalan dua kali tanpa error', $o1 . "\n---\n" . $o2);
ok($old && $old['status'] === 'ditangani' && $old['note'] === 'catatan lama' && (int)$old['tg_message_id'] === 99, 'data temuan v1 utuh');
ok($old['color'] === 'merah' && $old['red_sent_at'] !== null && $old['digest_at'] !== null, 'temuan lama diwarnai, ditandai sudah terkirim (tidak dikirim ulang)');
ok($m->query("SELECT role FROM users WHERE email = 'boss@tes.local'")->fetchColumn() === 'koordinator' && $m->query("SELECT role FROM users WHERE email = 'm@tes.local'")->fetchColumn() === 'member', 'peran admin → koordinator');
$nk = (int)$m->query('SELECT COUNT(*) FROM keywords')->fetchColumn();
ok($nk > 10 && (int)$m->query("SELECT COUNT(*) FROM keywords WHERE status = 'aktif'")->fetchColumn() === $nk && (int)$m->query('SELECT COUNT(*) FROM color_rules')->fetchColumn() > 0,
    "kata kunci v1 dipindah ke database ($nk kata aktif), aturan warna contoh terisi");
$m = null;
