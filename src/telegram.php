<?php
declare(strict_types=1);

const KIND_LABEL   = ['post' => 'Post', 'quote' => 'Quote', 'reply' => 'Balasan'];
const TOPIC_LABEL  = ['utama' => 'Utama', 'terkait' => 'Terkait'];
const STATUS_LABEL = ['baru' => 'Baru', 'ditinjau' => 'Ditinjau', 'ditangani' => 'Ditangani', 'diabaikan' => 'Diabaikan'];
const KIND_TAG     = ['post' => 'post', 'quote' => 'quote', 'reply' => 'balasan'];

// Batas Bot API (core.telegram.org/bots/api): caption 1024, teks 4096 karakter setelah entitas diurai.
const TG_CAPTION_MAX = 1024;
const TG_TEXT_MAX    = 4096;

/** Panggil Bot API. Kalau kena flood control (429), tunggu retry_after sekali lalu ulangi. */
function tg(string $method, array $params, int $timeout = 20): array {
    for ($try = 0; $try < 2; $try++) {
        $r = http_json('POST', 'https://api.telegram.org/bot' . cfg('tg_token') . '/' . $method, [], $params, $timeout);
        if ($r['json']['ok'] ?? false) return is_array($r['json']['result']) ? $r['json']['result'] : ['value' => $r['json']['result']];
        $wait = (int)($r['json']['parameters']['retry_after'] ?? 0);
        if ($try === 0 && ($r['json']['error_code'] ?? 0) === 429 && $wait > 0 && $wait <= 30) { sleep($wait); continue; }
        break;
    }
    throw new RuntimeException("Telegram $method gagal: " . substr($r['raw'], 0, 300));
}

/** Kirim teks HTML ke grup (atau chat lain). Mengembalikan message_id. */
function tg_text(string $html, ?string $chatId = null, ?int $replyTo = null, ?array $keyboard = null): int {
    $p = ['chat_id' => $chatId ?? cfg('tg_chat_id'), 'text' => $html, 'parse_mode' => 'HTML', 'link_preview_options' => ['is_disabled' => true]];
    if ($replyTo) $p['reply_parameters'] = ['message_id' => $replyTo, 'allow_sending_without_reply' => true];
    if ($keyboard) $p['reply_markup'] = $keyboard;
    return (int)(tg('sendMessage', $p)['message_id'] ?? 0);
}

function cut(string $s, int $n): string { return mb_strlen($s) > $n ? mb_substr($s, 0, $n - 1) . '…' : $s; }

/** Panjang teks seperti dihitung Telegram (tanpa tag HTML, entitas diurai). */
function tg_visible_len(string $html): int { return mb_strlen(html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8')); }

/** Satu kata → hashtag Telegram (huruf kecil, tanpa spasi/tanda baca). '' kalau tidak bisa. */
function hashtag(string $s): string {
    $t = preg_replace('/[^\p{L}\p{N}_]/u', '', mb_strtolower($s));
    if ($t === '' || preg_match('/^\d+$/', $t)) return '';
    return '#' . $t;
}

/** Hashtag di akhir pesan temuan: warna, jenis, kelompok, dan satu per kata kunci yang cocok. */
function tg_hashtags(array $f): string {
    $tags = ['#' . ($f['color'] ?? 'biasa'), '#' . KIND_TAG[$f['kind']], '#' . ($f['topic'] ?? 'utama')];
    foreach (array_filter(array_map('trim', explode(',', (string)matched_display($f['matched'] ?? null)))) as $m) {
        if (str_starts_with($m, 'balasan ke ')) continue;
        $t = hashtag($m);
        if ($t !== '' && !in_array($t, $tags, true)) $tags[] = $t;
    }
    return implode(' ', $tags);
}

/** Tombol di pesan temuan: status, warna (satu ketuk), link, dan draf. callback_data maks. 64 byte. */
function tg_keyboard(array $f): array {
    $id = (string)$f['tweet_id'];
    $cur = (string)($f['status'] ?? 'baru');
    $col = (string)($f['color'] ?? 'biasa');
    $row = [];
    foreach (['ditinjau', 'ditangani', 'diabaikan'] as $st) {
        $label = ($st === 'diabaikan' ? 'Abaikan' : STATUS_LABEL[$st]);
        $row[] = ['text' => ($st === $cur ? '✓ ' : '') . $label, 'callback_data' => "s|$id|$st"];
    }
    $colors = [];
    foreach (COLOR_LABEL as $c => $lbl) $colors[] = ['text' => ($c === $col ? '✓ ' : '') . COLOR_EMOJI[$c] . ' ' . $lbl, 'callback_data' => "c|$id|$c"];
    return ['inline_keyboard' => [
        $row,
        $colors,
        [['text' => 'Buka di X', 'url' => post_url($id)], ['text' => 'Buka di dashboard', 'url' => detail_url($id)]],
        [['text' => '✍️ Draf', 'callback_data' => "d|$id"]],
    ]];
}

/** Tombol untuk hasil pencarian /cari, /merah, /kuning: Buka di X + Buka di dashboard per temuan. */
function tg_links_keyboard(array $rows, bool $redButton = false): ?array {
    $kb = [];
    foreach (array_slice($rows, 0, 10) as $i => $f) {
        $n = $i + 1;
        $line = [['text' => "$n · Buka di X", 'url' => post_url($f['tweet_id'])], ['text' => "$n · Dashboard", 'url' => detail_url($f['tweet_id'])]];
        if ($redButton) $line[] = ['text' => "$n · 🔴", 'callback_data' => "c|{$f['tweet_id']}|merah"];
        $kb[] = $line;
    }
    return $kb ? ['inline_keyboard' => $kb] : null;
}

/** Susun pesan HTML satu temuan. Teks post dipotong (bukan HTML-nya) supaya muat di batas $max. */
function tg_finding_html(array $f, int $max): string {
    $s = finding_story($f);
    $topic = $f['topic'] ?? 'utama';
    $color = $f['color'] ?? 'biasa';
    $kindWord = ['post' => 'POST BARU', 'reply' => 'BALASAN', 'quote' => 'KUTIPAN'][$f['kind']] ?? 'POST';

    $head = [COLOR_EMOJI[$color] . ' <b>' . mb_strtoupper(COLOR_LABEL[$color]) . ' · ' . mb_strtoupper(TOPIC_LABEL[$topic]) . " · $kindWord</b>", ''];
    $head[] = '👤 <b>' . h($s['headline']) . '</b>';
    if ($s['mentions']) $head[] = '👥 Ikut disebut: ' . h(implode(', ', $s['mentions']));
    $head[] = '🕒 ' . to_local($f['created_at'])->format('d M Y, H.i') . ' WIB';
    $head[] = '';
    $head[] = '<b>📝 ' . $s['body_label'] . '</b>';

    $build = function (int $n) use ($f, $s, $head, $color): string {
        $out = $head;
        $out[] = '<blockquote>' . h(cut($s['body'], $n)) . '</blockquote>';
        if ($s['parent_label']) {
            $out[] = '';
            $out[] = '<b>' . $s['parent_label'] . '</b>';
            $out[] = '<blockquote expandable>' . h(cut((string)$f['parent_text'], min($n, 400))) . '</blockquote>';
        }
        $out[] = '';
        $out[] = 'Nama akun: ' . h(cut(name_label($f['author_name']), 60));
        if ($md = matched_display($f['matched'] ?? null)) $out[] = 'Kata kunci: ' . h(cut($md, 120));
        if (!empty($f['color_reason'])) $out[] = 'Alasan warna: ' . h(cut((string)$f['color_reason'], 120));
        if (($f['color_source'] ?? '') === 'manual' && !empty($f['color_by'])) $out[] = 'Warna diubah manual oleh ' . h(cut((string)$f['color_by'], 60));
        $out[] = "Respons: {$f['like_count']} suka · {$f['repost_count']} repost · {$f['reply_count']} balasan · {$f['quote_count']} kutipan";
        $out[] = '';
        $out[] = tg_hashtags($f);
        return implode("\n", $out);
    };
    $n = 1500;
    $html = $build($n);
    while (tg_visible_len($html) > $max && $n > 50) { $n -= 50; $html = $build($n); }
    return $html;
}

/**
 * Susunan "siapa melakukan apa ke siapa" untuk satu temuan.
 * Mention di awal balasan (otomatis ditambahkan X) dipisah dari isi supaya isinya langsung terbaca.
 */
function finding_story(array $f): array {
    $who = handle_label($f['author_username']);
    $parent = handle_label($f['parent_author'] ?? '');
    $text = (string)$f['text'];
    $mentions = [];
    if ($f['kind'] === 'reply' && preg_match('/^((?:@\w+\s+)+)(\S[\s\S]*)$/u', $text, $m)) {
        $text = $m[2];
        foreach (preg_split('/\s+/', trim($m[1])) as $u) {
            $lbl = handle_label(ltrim($u, '@'));
            if ($lbl !== $parent && !in_array($lbl, $mentions, true)) $mentions[] = $lbl;
        }
    }
    $hasParent = !empty($f['parent_author']);
    return match ($f['kind']) {
        'reply' => ['headline' => ucfirst($who) . ($hasParent ? " membalas post $parent" : ' membalas sebuah post'),
                    'body_label' => "Isi balasan $who", 'body' => $text, 'mentions' => $mentions,
                    'parent_label' => $f['parent_text'] ? "↩️ Post $parent yang dibalas" : ''],
        'quote' => ['headline' => ucfirst($who) . ($hasParent ? " mengutip post $parent" : ' mengutip sebuah post'),
                    'body_label' => "Komentar $who", 'body' => $text, 'mentions' => [],
                    'parent_label' => $f['parent_text'] ? "🔁 Post $parent yang dikutip" : ''],
        default => ['headline' => ucfirst($who) . ' membuat post baru',
                    'body_label' => "Isi post $who", 'body' => $text, 'mentions' => [], 'parent_label' => ''],
    };
}

/** Pesan Telegram terakhir dari thread X yang sama (untuk reply), atau null. */
function tg_thread_message(?string $conversationId): ?int {
    if (!$conversationId) return null;
    $s = db()->prepare('SELECT message_id FROM tg_threads WHERE conversation_id = ?');
    $s->execute([$conversationId]);
    $v = $s->fetchColumn();
    return $v === false ? null : (int)$v;
}

function tg_thread_remember(?string $conversationId, int $messageId): void {
    if (!$conversationId || !$messageId) return;
    $u = db()->prepare('UPDATE tg_threads SET message_id = ?, updated_at = ? WHERE conversation_id = ?');
    $u->execute([$messageId, now_utc(), $conversationId]);
    if ($u->rowCount() === 0) {
        try { db()->prepare('INSERT INTO tg_threads (conversation_id, message_id, updated_at) VALUES (?, ?, ?)')->execute([$conversationId, $messageId, now_utc()]); }
        catch (Throwable $e) { /* balapan insert: abaikan */ }
    }
}

/**
 * Kirim satu temuan MERAH ke grup (langsung, satu pesan per post).
 * Kalau thread X-nya sudah pernah dikirim, pesan ini menjadi reply ke pesan thread itu.
 * Hanya sekali per temuan (red_sent_at). Mengembalikan message_id (0 kalau sudah pernah dikirim).
 */
function tg_send_red(array $f): int {
    $chk = db()->prepare('SELECT red_sent_at FROM findings WHERE tweet_id = ?');
    $chk->execute([$f['tweet_id']]);
    if ($chk->fetchColumn()) return 0;

    $kb = tg_keyboard($f);
    $replyTo = tg_thread_message($f['conversation_id'] ?? null);
    $base = ['chat_id' => cfg('tg_chat_id'), 'parse_mode' => 'HTML', 'reply_markup' => $kb];
    if ($replyTo) $base['reply_parameters'] = ['message_id' => $replyTo, 'allow_sending_without_reply' => true];
    $mid = 0;
    if (!empty($f['media_url'])) {
        try {
            $mid = (int)tg('sendPhoto', $base + ['photo' => $f['media_url'], 'caption' => tg_finding_html($f, TG_CAPTION_MAX)])['message_id'];
        } catch (Throwable $e) {
            error_log('Telegram sendPhoto gagal, kirim teks saja: ' . $e->getMessage());
        }
    }
    if (!$mid) {
        $mid = (int)tg('sendMessage', $base + ['text' => tg_finding_html($f, TG_TEXT_MAX), 'link_preview_options' => ['is_disabled' => true]])['message_id'];
    }
    db()->prepare('UPDATE findings SET tg_message_id = ?, red_sent_at = ? WHERE tweet_id = ?')->execute([$mid, now_utc(), $f['tweet_id']]);
    tg_thread_remember($f['conversation_id'] ?? null, $mid);
    return $mid;
}

/** Satu baris ringkas untuk ringkasan kuning / hasil perintah bot. */
function tg_line(array $f, int $snip = 90): string {
    $body = finding_story($f)['body'];
    return COLOR_EMOJI[$f['color'] ?? 'biasa'] . ' <b>' . h(handle_label($f['author_username'])) . '</b> · ' . KIND_LABEL[$f['kind']]
        . ' · ' . h(cut(preg_replace('/\s+/u', ' ', $body), $snip))
        . ' · <a href="' . h(post_url($f['tweet_id'])) . '">X</a> · <a href="' . h(detail_url($f['tweet_id'])) . '">detail</a>';
}

/**
 * Ringkasan kuning per jam: maks. $max baris. Balasan di thread yang sama digabung jadi satu baris
 * "N balasan baru di thread @akun: …". Mengembalikan [html, id yang tercakup] atau [null, []] kalau kosong.
 */
function tg_digest_html(array $items, int $max = 15): array {
    if (!$items) return [null, []];
    $groups = [];   // urutan dipertahankan: key thread atau id post
    foreach ($items as $f) {
        $key = ($f['kind'] === 'reply' && !empty($f['conversation_id'])) ? 'c:' . $f['conversation_id'] : 'p:' . $f['tweet_id'];
        $groups[$key][] = $f;
    }
    $lines = []; $ids = []; $shown = 0;
    foreach ($groups as $key => $list) {
        if ($shown >= $max) break;
        if (count($list) > 1) {
            $first = $list[0];
            $who = handle_label($first['parent_author'] ?? null);
            $snips = array_map(fn($f) => handle_label($f['author_username']) . ': ' . cut(preg_replace('/\s+/u', ' ', finding_story($f)['body']), 50), array_slice($list, 0, 3));
            $lines[] = '🟡 <b>' . count($list) . ' balasan baru di thread ' . h($who) . '</b>: ' . h(implode(' | ', $snips))
                . ' · <a href="' . h(post_url($first['conversation_id'])) . '">X</a> · <a href="' . h(detail_url(end($list)['tweet_id'])) . '">detail</a>';
        } else {
            $lines[] = tg_line($list[0]);
        }
        foreach ($list as $f) $ids[] = $f['tweet_id'];
        $shown++;
    }
    $rest = count($items) - count($ids);
    $html = '🟡 <b>Ringkasan kuning · ' . count($items) . ' temuan dalam 1 jam terakhir</b>' . "\n\n" . implode("\n\n", $lines);
    if ($rest > 0) $html .= "\n\n…dan $rest temuan kuning lain.";
    $html .= "\n\nLihat semua: " . h(dash_url('?tab=perlu&color=kuning')) . "\n\n#kuning #ringkasan";
    // Batas 4096: buang baris dari belakang sampai muat
    while (tg_visible_len($html) > TG_TEXT_MAX && count($lines) > 1) {
        array_pop($lines);
        $html = '🟡 <b>Ringkasan kuning · ' . count($items) . ' temuan dalam 1 jam terakhir</b>' . "\n\n" . implode("\n\n", $lines)
            . "\n\n…sebagian tidak muat. Lihat semua: " . h(dash_url('?tab=perlu&color=kuning')) . "\n\n#kuning #ringkasan";
    }
    return [$html, $items ? array_column($items, 'tweet_id') : []];
}
