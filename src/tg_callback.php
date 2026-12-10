<?php
declare(strict_types=1);

// Logika tombol & perintah dari Telegram. Dipakai webhook.php (server) dan cron/tg_poll.php (localhost).
require_once __DIR__ . '/colors.php';
require_once __DIR__ . '/archive.php';
require_once __DIR__ . '/claude.php';

function tg_answer(string $cbId, string $text = ''): void {
    try { tg('answerCallbackQuery', ['callback_query_id' => $cbId] + ($text !== '' ? ['text' => $text] : [])); }
    catch (Throwable $e) { error_log('answerCallbackQuery: ' . $e->getMessage()); }
}

/** Nama Telegram seperti di v1: "Rina (@rina_koor)". */
function tg_from_name(array $from): string {
    $n = trim(($from['first_name'] ?? '') . ' ' . ($from['last_name'] ?? ''));
    if (!empty($from['username'])) $n .= ' (@' . $from['username'] . ')';
    return mb_substr($n ?: 'Telegram', 0, 100);
}

/** Akun web yang ditautkan ke akun Telegram ini, atau null. */
function tg_linked_user(array $from): ?array {
    if (!isset($from['id'])) return null;
    $s = db()->prepare('SELECT email, name, role FROM users WHERE tg_user_id = ?');
    $s->execute([(int)$from['id']]);
    return $s->fetch() ?: null;
}

/** Label pelaku: nama akun web kalau sudah ditautkan, kalau belum nama Telegram (seperti v1). */
function tg_actor(array $from): string {
    $u = tg_linked_user($from);
    return $u ? ($u['name'] ?: $u['email']) : tg_from_name($from);
}

/** Proses satu callback_query. Mengembalikan ringkasan singkat (untuk log). */
function tg_handle_callback(array $cb): string {
    if (!isset($cb['id'])) return 'abaikan: tanpa id';
    $cbId = (string)$cb['id'];

    $chatId = (string)($cb['message']['chat']['id'] ?? '');
    if ($chatId !== (string)cfg('tg_chat_id')) { tg_answer($cbId, 'Tidak diizinkan.'); return "tolak: grup $chatId"; }

    [$tag, $id, $val] = array_pad(explode('|', (string)($cb['data'] ?? '')), 3, '');
    if (!in_array($tag, ['s', 'c', 'd'], true) || !ctype_digit($id) || strlen($id) > 25) { tg_answer($cbId); return 'abaikan: data tidak dikenal'; }
    if ($tag === 's' && !isset(STATUS_LABEL[$val])) { tg_answer($cbId); return 'abaikan: status tidak dikenal'; }
    if ($tag === 'c' && !isset(COLOR_LABEL[$val])) { tg_answer($cbId); return 'abaikan: warna tidak dikenal'; }

    $from = $cb['from'] ?? [];
    $actor = tg_actor($from);
    $mid = isset($cb['message']['message_id']) ? (int)$cb['message']['message_id'] : 0;

    $s = db()->prepare('SELECT * FROM findings WHERE tweet_id = ?'); $s->execute([$id]); $f = $s->fetch();
    if (!$f) { tg_answer($cbId, 'Temuan tidak ada di database.'); return "abaikan: $id tidak ada"; }

    try {
        if ($tag === 's') {
            db()->prepare('UPDATE findings SET status = ?, pic = ?, status_at = ? WHERE tweet_id = ?')->execute([$val, $actor, now_utc(), $id]);
            log_activity("$actor (Telegram)", 'status', "temuan:$id", STATUS_LABEL[$f['status']] . ' → ' . STATUS_LABEL[$val]);
            $f['status'] = $val;
            tg_answer($cbId, 'Status: ' . STATUS_LABEL[$val]);
        } elseif ($tag === 'c') {
            [, $msg] = color_set_manual($id, $val, "$actor (Telegram)");
            $f['color'] = $val;
            tg_answer($cbId, $msg);
        } else {   // d = buat draf (hanya atas permintaan manusia)
            $by = ($u = tg_linked_user($from)) ? $u['email'] : 'tg:' . (int)($from['id'] ?? 0);
            [$ok, $msg, $draftId] = draft_request($id, $by, 'telegram', $actor, (int)$chatId, $mid ?: null);
            tg_answer($cbId, $msg);
            if ($ok && $draftId) {
                // Jawab Telegram dulu, baru panggil Claude (bisa puluhan detik), supaya webhook tidak dikirim ulang
                $GLOBALS['TG_AFTER_RESPONSE'][] = fn() => draft_run_and_reply($draftId);
            }
            return "$id → draf ($msg) oleh $actor";
        }
    } catch (Throwable $e) {
        error_log('callback: ' . $e->getMessage());
        tg_answer($cbId, 'Gagal menyimpan, coba lagi.');
        return 'gagal: ' . $e->getMessage();
    }

    if ($mid) {
        try { tg('editMessageReplyMarkup', ['chat_id' => $chatId, 'message_id' => $mid, 'reply_markup' => tg_keyboard($f)]); }
        catch (Throwable $e) { /* tombol sudah sama ("message is not modified") → abaikan */ }
    }
    return "$id → $tag:$val oleh $actor";
}

// ---------------------------------------------------------------------
// Perintah bot: hanya MEMBACA database (tanpa X API), hanya di grup terdaftar.
// Dengan privacy mode aktif, bot tetap menerima "/perintah@namabot" (menu perintah Telegram
// menambahkan @namabot otomatis di grup) dan semua pesan kalau bot dijadikan admin.
// ---------------------------------------------------------------------

function tg_bot_username(): string {
    $u = (string)(cfg('tg_bot_username') ?? '');
    if ($u !== '') return ltrim($u, '@');
    $u = (string)(state_get('tg_bot_username') ?? '');
    if ($u === '') {
        try { $u = (string)(tg('getMe', [])['username'] ?? ''); if ($u !== '') state_set('tg_bot_username', $u); }
        catch (Throwable $e) { error_log('getMe: ' . $e->getMessage()); }
    }
    return $u;
}

const TG_HELP = "<b>Perintah Holistic Artist Radar</b>\n"
    . "/cari &lt;kata atau @akun&gt; — 10 temuan terbaru yang cocok\n"
    . "/merah — semua temuan merah yang belum ditangani\n"
    . "/kuning — 10 temuan kuning terbaru yang belum ditangani\n"
    . "/tautkan &lt;kode&gt; — tautkan akun Telegram ke akun dashboard (kode dari Menu dashboard)\n"
    . "/bantuan — daftar perintah ini\n\n"
    . "Semua perintah hanya membaca database dashboard. Tidak ada pencarian baru ke X.";

/** Proses satu pesan. Mengembalikan ringkasan untuk log. */
function tg_handle_message(array $msg): string {
    $text = trim((string)($msg['text'] ?? ''));
    if ($text === '' || $text[0] !== '/') return 'abaikan: bukan perintah';
    if (!preg_match('/^\/([a-z_]+)(?:@(\w+))?(?:\s+([\s\S]*))?$/i', $text, $m)) return 'abaikan: format';
    $cmd = strtolower($m[1]);
    $target = $m[2] ?? '';
    $arg = trim($m[3] ?? '');
    if ($target !== '' && strcasecmp($target, tg_bot_username()) !== 0) return 'abaikan: untuk bot lain';

    $chatId = (string)($msg['chat']['id'] ?? '');
    $chatType = (string)($msg['chat']['type'] ?? '');
    $replyTo = (int)($msg['message_id'] ?? 0) ?: null;

    // /tautkan boleh lewat chat pribadi dengan bot (kode tidak terlihat orang lain)
    if ($cmd === 'tautkan') {
        if ($chatId !== (string)cfg('tg_chat_id') && $chatType !== 'private') return 'abaikan: grup tidak terdaftar';
        $res = tg_link_account($arg, $msg['from'] ?? []);
        tg_text(h($res), $chatId, $replyTo);
        return "tautkan: $res";
    }
    if ($chatId !== (string)cfg('tg_chat_id')) return "tolak: chat $chatId tidak terdaftar";

    switch ($cmd) {
        case 'cari':
            if ($arg === '') { tg_text('Tulis kata atau @akun setelah /cari, mis. <code>/cari broker</code> atau <code>/cari @akun</code>.', $chatId, $replyTo); return 'cari: kosong'; }
            $rows = tg_search($arg, 10);
            $title = '🔎 <b>' . count($rows) . ' temuan terbaru untuk "' . h(cut($arg, 50)) . '"</b>';
            tg_send_list($title, $rows, $chatId, $replyTo, false, 'Tidak ada temuan yang cocok di dashboard.');
            return 'cari: ' . count($rows);
        case 'merah':
            $rows = tg_by_color('merah', 50);
            tg_send_list('🔴 <b>' . count($rows) . ' temuan merah belum ditangani</b>', $rows, $chatId, $replyTo, false, 'Tidak ada temuan merah yang belum ditangani. 👍');
            return 'merah: ' . count($rows);
        case 'kuning':
            $rows = tg_by_color('kuning', 10);
            tg_send_list('🟡 <b>' . count($rows) . ' temuan kuning terbaru belum ditangani</b>', $rows, $chatId, $replyTo, true, 'Tidak ada temuan kuning yang belum ditangani.');
            return 'kuning: ' . count($rows);
        case 'bantuan': case 'help': case 'start':
            tg_text(TG_HELP, $chatId, $replyTo);
            return 'bantuan';
    }
    return "abaikan: /$cmd tidak dikenal";
}

/** Cari di database (bukan X): kata di teks/nama/post induk, atau @akun. */
function tg_search(string $q, int $limit): array {
    $q = mb_substr($q, 0, 100);
    $esc = fn(string $s) => '%' . strtr($s, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
    if ($q[0] === '@') {
        $s = db()->prepare("SELECT * FROM findings WHERE author_username LIKE ? ESCAPE '!' ORDER BY created_at DESC LIMIT " . (int)$limit);
        $s->execute([$esc(ltrim($q, '@'))]);
    } else {
        $like = $esc($q);
        $s = db()->prepare("SELECT * FROM findings WHERE (text LIKE ? ESCAPE '!' OR author_username LIKE ? ESCAPE '!' OR author_name LIKE ? ESCAPE '!' OR parent_text LIKE ? ESCAPE '!' OR matched LIKE ? ESCAPE '!')
            ORDER BY created_at DESC LIMIT " . (int)$limit);
        $s->execute([$like, $like, $like, $like, $like]);
    }
    return $s->fetchAll();
}

function tg_by_color(string $color, int $limit): array {
    $s = db()->prepare("SELECT * FROM findings WHERE color = ? AND status IN ('baru','ditinjau') ORDER BY created_at DESC LIMIT " . (int)$limit);
    $s->execute([$color]);
    return $s->fetchAll();
}

/** Kirim daftar temuan bernomor + tombol Buka di X / Buka di dashboard (10 pertama). */
function tg_send_list(string $title, array $rows, string $chatId, ?int $replyTo, bool $redButton, string $empty): void {
    if (!$rows) { tg_text($title . "\n\n" . h($empty), $chatId, $replyTo); return; }
    $lines = [];
    foreach ($rows as $i => $f) $lines[] = ($i + 1) . '. ' . tg_line($f, 70) . ' · ' . to_local($f['created_at'])->format('d M H.i');
    $html = $title . "\n\n" . implode("\n", $lines);
    while (tg_visible_len($html) > TG_TEXT_MAX - 200 && count($lines) > 1) {
        array_pop($lines);
        $html = $title . "\n\n" . implode("\n", $lines) . "\n…lainnya di dashboard.";
    }
    if (count($rows) > 10) $html .= "\n\nTombol hanya untuk 10 teratas. Semua: " . h(dash_url('?tab=perlu'));
    tg_text($html, $chatId, $replyTo, tg_links_keyboard($rows, $redButton));
}

/** Tautkan akun Telegram ke akun web memakai kode sekali pakai dari dashboard. */
function tg_link_account(string $code, array $from): string {
    $code = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $code));
    if (!preg_match('/^[A-Z0-9]{6}$/', $code) || !isset($from['id'])) return 'Kode tidak valid. Buka Menu → Tautkan Telegram di dashboard untuk kode baru.';
    $k = 'tglink_' . substr(hash_hmac('sha256', $code, app_secret()), 0, 40);
    $v = state_get($k);
    if (!$v) return 'Kode tidak dikenal atau sudah dipakai.';
    [$email, $exp] = explode('|', $v) + ['', '0'];
    state_set($k, null);
    if ((int)$exp < time()) return 'Kode sudah kedaluwarsa. Buat kode baru di dashboard.';
    db()->prepare('UPDATE users SET tg_user_id = NULL, tg_name = NULL WHERE tg_user_id = ?')->execute([(int)$from['id']]);
    db()->prepare('UPDATE users SET tg_user_id = ?, tg_name = ? WHERE email = ?')->execute([(int)$from['id'], tg_from_name($from), $email]);
    log_activity($email, 'tautkan_telegram', 'akun:' . $email, tg_from_name($from));
    return 'Akun Telegram ' . tg_from_name($from) . ' sekarang tertaut ke akun dashboard. Tombol yang kamu tekan di grup tercatat atas nama akun itu.';
}

/** Buat kode tautan (berlaku 15 menit) untuk akun web. */
function tg_link_code(string $email): string {
    $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    $code = '';
    for ($i = 0; $i < 6; $i++) $code .= $alphabet[random_int(0, strlen($alphabet) - 1)];
    state_set('tglink_' . substr(hash_hmac('sha256', $code, app_secret()), 0, 40), $email . '|' . (time() + 900));
    return $code;
}

/** Jalankan pekerjaan yang ditunda sampai respons ke Telegram selesai (mis. membuat draf). */
function tg_run_after_response(): void {
    $jobs = $GLOBALS['TG_AFTER_RESPONSE'] ?? [];
    $GLOBALS['TG_AFTER_RESPONSE'] = [];
    foreach ($jobs as $job) { try { $job(); } catch (Throwable $e) { error_log('after-response: ' . $e->getMessage()); } }
}
