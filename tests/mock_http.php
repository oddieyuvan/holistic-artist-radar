<?php
// Dimuat lewat: php -d auto_prepend_file=tests/mock_http.php ...
// Menggantikan semua panggilan HTTP ke X, Telegram, Anthropic, dan unduhan gambar. Tidak ada kredensial asli, tidak ada koneksi keluar.
// Antrean respons X ada di $RADAR_MOCK_DIR/x_<kelompok>.json, semua permintaan dicatat di log.jsonl.
declare(strict_types=1);

$GLOBALS['HTTP_MOCK'] = function (string $method, string $url, array $headers, ?array $body): array {
    $dir = getenv('RADAR_MOCK_DIR');
    if (!$dir) throw new RuntimeException('RADAR_MOCK_DIR belum diisi');
    file_put_contents("$dir/log.jsonl", json_encode(['method' => $method, 'url' => $url, 'body' => $body],
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n", FILE_APPEND | LOCK_EX);

    if (str_starts_with($url, 'https://api.x.com/2/tweets/search/recent?')) {
        parse_str((string)parse_url($url, PHP_URL_QUERY), $q);
        $topic = str_contains((string)$q['query'], 'to:jruhub') ? 'utama' : 'terkait';
        $f = "$dir/x_$topic.json";
        $queue = is_file($f) ? json_decode(file_get_contents($f), true) : [];
        $resp = array_shift($queue) ?? ['code' => 200, 'json' => ['meta' => ['result_count' => 0]]];
        file_put_contents($f, json_encode($queue));
        $raw = $resp['raw'] ?? json_encode($resp['json'] ?? null);
        return ['code' => $resp['code'], 'json' => $resp['json'] ?? null, 'raw' => $raw];
    }

    // Angka interaksi (GET /2/tweets?ids=): angka dari x_metrics.json {id: [suka, repost, balasan, kutipan]}, kalau tidak ada → kosong
    if (str_starts_with($url, 'https://api.x.com/2/tweets?')) {
        parse_str((string)parse_url($url, PHP_URL_QUERY), $q);
        $m = is_file("$dir/x_metrics.json") ? json_decode(file_get_contents("$dir/x_metrics.json"), true) : [];
        $data = [];
        foreach (explode(',', (string)$q['ids']) as $id) {
            if (isset($m[$id])) $data[] = ['id' => $id, 'text' => '', 'public_metrics' => ['like_count' => $m[$id][0], 'retweet_count' => $m[$id][1], 'reply_count' => $m[$id][2], 'quote_count' => $m[$id][3]]];
        }
        // Post yang hilang: x_gone.json {id: "notfound" | "auth"} → entri "errors" seperti respons asli X
        $gone = is_file("$dir/x_gone.json") ? json_decode(file_get_contents("$dir/x_gone.json"), true) : [];
        $errors = [];
        foreach (explode(',', (string)$q['ids']) as $id) {
            if (($gone[$id] ?? '') === 'notfound') $errors[] = ['value' => $id, 'detail' => "Could not find tweet with ids: [$id].", 'title' => 'Not Found Error',
                'resource_type' => 'tweet', 'parameter' => 'ids', 'resource_id' => $id, 'type' => 'https://api.twitter.com/2/problems/resource-not-found'];
            if (($gone[$id] ?? '') === 'auth') $errors[] = ['value' => $id, 'detail' => "Sorry, you are not authorized to see the Tweet with ids: [$id].", 'title' => 'Authorization Error',
                'resource_type' => 'tweet', 'parameter' => 'ids', 'resource_id' => $id, 'type' => 'https://api.twitter.com/2/problems/not-authorized-for-resource'];
        }
        $json = array_filter(['data' => $data, 'errors' => $errors]) ?: ['errors' => []];
        return ['code' => 200, 'json' => $json, 'raw' => json_encode($json)];
    }

    // Unduhan gambar untuk arsip bukti
    if (preg_match('#^https://(pbs|video|ton)\.twimg\.com/#', $url)) {
        if (is_file("$dir/img_fail")) return ['code' => 404, 'json' => null, 'raw' => ''];
        return ['code' => 200, 'json' => null, 'raw' => "\xFF\xD8\xFF\xE0MOCKJPEG:" . $url, 'type' => 'image/jpeg'];
    }

    // Anthropic Messages API: antrean di anthropic.json (tiap item {code, json} atau {code, text, stop_reason})
    if ($url === 'https://api.anthropic.com/v1/models') {
        $ok = !is_file("$dir/anthropic_key_bad");
        return $ok ? ['code' => 200, 'json' => ['data' => [['id' => 'claude-sonnet-5-5'], ['id' => 'claude-opus-5-5']]], 'raw' => '{}']
                   : ['code' => 401, 'json' => ['type' => 'error'], 'raw' => '{}'];
    }
    if ($url === 'https://api.anthropic.com/v1/messages') {
        $f = "$dir/anthropic.json";
        $queue = is_file($f) ? json_decode(file_get_contents($f), true) : [];
        $resp = array_shift($queue);
        file_put_contents($f, json_encode($queue));
        if ($resp === null) return ['code' => 500, 'json' => ['type' => 'error', 'error' => ['type' => 'api_error', 'message' => 'antrean mock kosong']], 'raw' => '{}'];
        if (!isset($resp['json'])) {
            $resp['json'] = ['id' => 'msg_mock', 'type' => 'message', 'role' => 'assistant', 'model' => $body['model'] ?? 'mock',
                'content' => [['type' => 'text', 'text' => $resp['text'] ?? '']],
                'stop_reason' => $resp['stop_reason'] ?? 'end_turn',
                'usage' => $resp['usage'] ?? ['input_tokens' => 1200, 'output_tokens' => 800, 'cache_creation_input_tokens' => 3000, 'cache_read_input_tokens' => 0]];
        }
        return ['code' => $resp['code'] ?? 200, 'json' => $resp['json'], 'raw' => json_encode($resp['json'])];
    }

    if (preg_match('#^https://api\.telegram\.org/bot[^/]+/(\w+)$#', $url, $m)) {
        $method = $m[1];
        if (is_file("$dir/tg_fail_$method")) {
            return ['code' => 400, 'json' => ['ok' => false, 'error_code' => 400, 'description' => 'Bad Request: mock gagal'], 'raw' => '{"ok":false}'];
        }
        $cf = "$dir/tg_counter";
        $n = (int)@file_get_contents($cf) + 1;
        file_put_contents($cf, (string)$n);
        if ($method === 'getMe') return ['code' => 200, 'json' => ['ok' => true, 'result' => ['id' => 1, 'is_bot' => true, 'username' => 'tes_bot']], 'raw' => '{}'];
        if ($method === 'getChatMember') return ['code' => 200, 'json' => ['ok' => true, 'result' => ['status' => 'administrator', 'can_invite_users' => is_file("$dir/tg_can_invite")]], 'raw' => '{}'];
        if ($method === 'createChatInviteLink') return ['code' => 200, 'json' => ['ok' => true, 'result' => ['invite_link' => 'https://t.me/+MockUndangan123', 'creates_join_request' => true]], 'raw' => '{}'];
        if ($method === 'getWebhookInfo') return ['code' => 200, 'json' => ['ok' => true, 'result' => ['url' => '']], 'raw' => '{}'];
        if ($method === 'getUpdates') {
            $ups = is_file("$dir/tg_updates.json") ? json_decode(file_get_contents("$dir/tg_updates.json"), true) : [];
            $off = (int)($body['offset'] ?? 0);
            return ['code' => 200, 'json' => ['ok' => true, 'result' => array_values(array_filter($ups, fn($u) => $u['update_id'] >= $off))], 'raw' => '{}'];
        }
        $result = in_array($method, ['sendMessage', 'sendPhoto', 'sendDocument'], true)
            ? ['message_id' => 1000 + $n, 'chat' => ['id' => (int)($body['chat_id'] ?? 0)]]
            : true;
        return ['code' => 200, 'json' => ['ok' => true, 'result' => $result], 'raw' => '{"ok":true}'];
    }
    throw new RuntimeException("Mock: URL tidak dikenal: $url");
};
