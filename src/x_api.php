<?php
declare(strict_types=1);

// Batas panjang query recent search untuk akses self-serve (termasuk pay-per-use): 512 karakter.
// Sumber: docs.x.com/x-api/posts/search/integrate/build-a-query (Enterprise 4.096).
const X_QUERY_MAX = 512;
const X_PAGE_SIZE = 100;   // maks. max_results recent search
const X_PAGE_MIN  = 10;    // min. max_results recent search

/** Pesan kesalahan kalau query tidak valid, atau null kalau aman. */
function x_query_problem(string $query): ?string {
    $n = mb_strlen($query);
    if ($n === 0) return 'query kosong';
    if ($n > X_QUERY_MAX) return "query $n karakter, lebih dari batas " . X_QUERY_MAX;
    return null;
}

/**
 * Biaya terburuk per post hasil: post itu + post induknya (includes) + 2 profil (penulis + penulis induk).
 * X menghitung ulang sumber yang sama hanya sekali per hari UTC, jadi biaya asli biasanya jauh lebih kecil.
 */
function x_worst_cost_per_result(): float {
    return 2 * (float)cfg('price_post_read') + 2 * (float)cfg('price_user_read');
}

/** max_results yang aman untuk sisa anggaran (0 = tidak cukup untuk halaman terkecil). */
function x_safe_page_size(float $left): int {
    $n = (int)floor($left / x_worst_cost_per_result() + 1e-9);
    return $n < X_PAGE_MIN ? 0 : min(X_PAGE_SIZE, $n);
}

/**
 * Recent search X API v2 (GET /2/tweets/search/recent, satu-satunya endpoint yang dipakai).
 * Mengembalikan [findings[], newest_id|null, post_reads, user_reads, stopped_by_budget].
 * Hanya mengambil data publik post yang cocok. Tidak ada lookup profil/follower terpisah.
 * $budgetLeft: sisa anggaran USD; halaman berikutnya hanya diambil kalau biaya terburuknya masih muat.
 */
function x_search_new(string $query, string $topic, ?string $sinceId, float $budgetLeft = INF): array {
    if ($p = x_query_problem($query)) throw new RuntimeException("Query '$topic' tidak valid: $p");
    $base = 'https://api.x.com/2/tweets/search/recent';
    $params = [
        'query'        => $query,
        'max_results'  => X_PAGE_SIZE,
        'tweet.fields' => 'created_at,public_metrics,conversation_id,referenced_tweets,attachments,author_id,note_tweet,lang',
        'expansions'   => 'author_id,attachments.media_keys,referenced_tweets.id,referenced_tweets.id.author_id',
        'user.fields'  => 'name,username,profile_image_url',
        'media.fields' => 'type,url,preview_image_url',
    ];
    // X menerima since_id ATAU start_time, tidak keduanya. Tanpa since_id (run pertama), batasi ke N hari terakhir
    // supaya kredit tidak habis untuk post lama (recent search maks. 7 hari).
    if ($sinceId) {
        $params['since_id'] = x_overlap_since_id($sinceId);
    } else {
        $days = max(1, min(7, (int)(cfg('first_run_days') ?? 2)));
        $params['start_time'] = gmdate('Y-m-d\TH:i:s\Z', time() - $days * 86400 + 60);
    }

    $all = []; $newest = null; $postReads = 0; $userReads = 0; $next = null; $stopped = false;
    $spent = 0.0;
    for ($page = 0; $page < (int)cfg('x_max_pages_per_run'); $page++) {
        // Ukuran halaman menyesuaikan sisa anggaran, jadi biaya terburuk pun tidak pernah melewati batas
        $size = x_safe_page_size($budgetLeft - $spent);
        if ($size === 0) { $stopped = true; break; }
        $p = $params;
        $p['max_results'] = $size;
        if ($next) $p['next_token'] = $next;
        $r = http_json('GET', $base . '?' . http_build_query($p, '', '&', PHP_QUERY_RFC3986), ['Authorization: Bearer ' . cfg('x_bearer')]);
        if ($r['code'] === 429) throw new RuntimeException('X API rate limit (429)');
        if ($r['code'] === 400 && $sinceId && stripos($r['raw'], 'since_id') !== false) {
            throw new XSinceIdExpired('since_id kedaluwarsa (lebih dari 7 hari): ' . substr($r['raw'], 0, 200));
        }
        if ($r['code'] !== 200 || !$r['json']) throw new RuntimeException('X API ' . $r['code'] . ': ' . substr($r['raw'], 0, 300));

        $j = $r['json'];
        // Respons 200 bisa berisi "errors" parsial (mis. post induk dihapus) di samping data → tetap dipakai.
        $data = $j['data'] ?? [];
        $inc = $j['includes'] ?? [];
        // Hanya sumber yang belum tertagih hari ini (UTC) yang dihitung; pembacaan ulang karena overlap gratis
        [$pr, $ur] = x_billable(array_merge(array_column($data, 'id'), array_column($inc['tweets'] ?? [], 'id')),
                                array_column($inc['users'] ?? [], 'id'));
        $postReads += $pr; $userReads += $ur;
        $spent += $pr * (float)cfg('price_post_read') + $ur * (float)cfg('price_user_read');
        if ($page === 0) $newest = $j['meta']['newest_id'] ?? null;

        $users = [];  foreach ($inc['users'] ?? [] as $u) $users[$u['id']] = $u;
        $media = [];  foreach ($inc['media'] ?? [] as $m) $media[$m['media_key']] = $m;
        $refs  = [];  foreach ($inc['tweets'] ?? [] as $t) $refs[$t['id']] = $t;

        foreach ($data as $t) $all[] = x_to_finding($t, $users, $media, $refs, $topic, $query);

        $next = $j['meta']['next_token'] ?? null;
        if (!$next) break;
    }
    return [$all, $newest, $postReads, $userReads, $stopped];
}

class XSinceIdExpired extends RuntimeException {}

const X_EPOCH_MS = 1288834974657;   // epoch Snowflake X: id >> 22 = milidetik sejak epoch ini

/**
 * since_id yang dimundurkan x_overlap_minutes (default 30) dari waktu post terbaru.
 * X kadang terlambat mengindeks post; tanpa overlap, post yang terindeks setelah post yang lebih baru
 * tidak pernah terambil. Post yang sudah ada di database dilewati oleh fetch.php, dan X tidak menagih
 * ulang sumber yang sama dalam satu hari UTC, jadi overlap hampir tanpa biaya.
 */
function x_overlap_since_id(?string $sinceId): ?string {
    if ($sinceId === null || !ctype_digit($sinceId)) return $sinceId;
    $min = (int)(cfg('x_overlap_minutes') ?? 30);
    if ($min <= 0) return $sinceId;
    $ms = ((int)$sinceId >> 22) + X_EPOCH_MS;
    $floor = (time() - 7 * 86400 + 600) * 1000;          // recent search maks. 7 hari ke belakang
    if ($ms < $floor) return $sinceId;                    // sudah terlalu tua: biarkan X yang menolak (since_id kedaluwarsa)
    $ms = max($floor, $ms - $min * 60000);
    return (string)(($ms - X_EPOCH_MS) << 22);
}

/**
 * Hitung pembacaan yang benar-benar tertagih: post/profil yang sama hanya dihitung sekali per hari UTC
 * (docs.x.com/x-api/getting-started/pricing → Deduplication, dicek 4 Des 2026). Mengembalikan [post, profil].
 */
function x_billable(array $postIds, array $userIds): array {
    $day = gmdate('Y-m-d');
    $ins = db()->prepare((db_driver() === 'sqlite' ? 'INSERT OR IGNORE' : 'INSERT IGNORE') . ' INTO x_billed (day, rid) VALUES (?, ?)');
    $n = ['p' => 0, 'u' => 0];
    foreach (['p' => $postIds, 'u' => $userIds] as $k => $ids) {
        foreach (array_unique(array_map('strval', $ids)) as $id) {
            if ($id === '') continue;
            $ins->execute([$day, "$k:$id"]);
            if ($ins->rowCount() > 0) $n[$k]++;
        }
    }
    return [$n['p'], $n['u']];
}

/** Hapus catatan tagihan hari-hari sebelumnya. */
function x_billed_cleanup(): void {
    db()->prepare('DELETE FROM x_billed WHERE day < ?')->execute([gmdate('Y-m-d')]);
}

/** Teks lengkap post: post panjang (>280) menaruh teks utuhnya di note_tweet.text. */
function x_full_text(?array $t): ?string {
    if (!$t) return null;
    $txt = $t['note_tweet']['text'] ?? $t['text'] ?? null;
    // X mengirim & < > sebagai &amp; &lt; &gt;. Dikembalikan ke aslinya; saat ditampilkan di-escape lagi (h()).
    return $txt === null ? null : htmlspecialchars_decode($txt, ENT_NOQUOTES);
}

function x_to_finding(array $t, array $users, array $media, array $refs, string $topic = 'utama', string $query = ''): array {
    $kind = 'post'; $parentId = null;
    foreach ($t['referenced_tweets'] ?? [] as $ref) {
        if ($ref['type'] === 'replied_to') { $kind = 'reply'; $parentId = $ref['id']; }
        if ($ref['type'] === 'quoted' && $kind !== 'reply') { $kind = 'quote'; $parentId = $ref['id']; }
    }
    $u = $users[$t['author_id'] ?? ''] ?? [];
    $parent = $parentId ? ($refs[$parentId] ?? null) : null;
    $parentAuthor = $parent ? ($users[$parent['author_id'] ?? '']['username'] ?? null) : null;

    $mediaUrl = null;
    foreach ($t['attachments']['media_keys'] ?? [] as $k) {
        $m = $media[$k] ?? null;
        // foto → url; video/GIF → preview_image_url (gambar diam)
        if ($m) { $mediaUrl = $m['url'] ?? $m['preview_image_url'] ?? null; if ($mediaUrl) break; }
    }
    $text = x_full_text($t) ?? '';
    // Potongan respons asli X yang menyangkut post ini (disimpan apa adanya untuk arsip bukti)
    $rawMedia = [];
    foreach ($t['attachments']['media_keys'] ?? [] as $k) if (isset($media[$k])) $rawMedia[] = $media[$k];
    $rawUsers = array_values(array_filter([$u ?: null, $parent ? ($users[$parent['author_id'] ?? ''] ?? null) : null]));
    $raw = ['data' => $t, 'includes' => array_filter(['users' => $rawUsers, 'tweets' => $parent ? [$parent] : [], 'media' => $rawMedia])];
    $pm = $t['public_metrics'] ?? [];
    $username = $u['username'] ?? 'i';
    return [
        'tweet_id'        => (string)$t['id'],
        'kind'            => $kind,
        'topic'           => $topic,
        'matched'         => matched_terms($text, $query, $kind === 'reply' ? $parentAuthor : null),
        'author_name'     => isset($u['name']) ? mb_substr($u['name'], 0, 100) : null,
        'author_username' => $u['username'] ?? null,
        'author_avatar'   => $u['profile_image_url'] ?? null,
        'text'            => $text,
        'media_url'       => $mediaUrl,
        'parent_id'       => $parentId,
        'parent_author'   => $parentAuthor,
        'parent_text'     => x_full_text($parent),
        'like_count'      => (int)($pm['like_count'] ?? 0),
        'repost_count'    => (int)($pm['retweet_count'] ?? 0),
        'reply_count'     => (int)($pm['reply_count'] ?? 0),
        'quote_count'     => (int)($pm['quote_count'] ?? 0),
        'url'             => "https://x.com/{$username}/status/{$t['id']}",
        'created_at'      => gmdate('Y-m-d H:i:s', strtotime($t['created_at'] ?? 'now')),
        'conversation_id' => isset($t['conversation_id']) ? (string)$t['conversation_id'] : null,
        'lang'            => isset($t['lang']) ? mb_substr((string)$t['lang'], 0, 10) : null,
        'raw_json'        => json_encode($raw, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
    ];
}

/**
 * Ambil kata kunci positif dari query X: kata biasa, "frasa", #hashtag, @akun, dan to:akun.
 * Bagian yang dinegasikan (-kata, -"frasa", -(...)) dan operator lain (is:, lang:, dll.) dilewati.
 */
function query_terms(string $query): array {
    preg_match_all('/-?"[^"]*"|-?\(|\)|[^\s()]+/u', $query, $m);
    $terms = []; $negDepth = 0; $depth = 0;
    foreach ($m[0] as $tok) {
        if ($tok === '(' || $tok === '-(') {
            $depth++;
            if ($tok === '-(' && $negDepth === 0) $negDepth = $depth;
            continue;
        }
        if ($tok === ')') { if ($negDepth === $depth) $negDepth = 0; $depth--; continue; }
        if ($negDepth || $tok[0] === '-' || $tok === 'OR' || $tok === 'AND') continue;
        if ($tok[0] === '"') { $terms[] = mb_strtolower(trim($tok, '"')); continue; }
        if (preg_match('/^to:(\w+)$/i', $tok, $mm)) { $terms[] = 'to:' . strtolower($mm[1]); continue; }
        if (str_contains($tok, ':')) continue; // operator lain
        $terms[] = mb_strtolower($tok);
    }
    return array_values(array_unique($terms));
}

/** Kelompok "( ... OR ... )" positif di level teratas query, masing-masing berisi daftar kata kuncinya. */
function query_groups(string $query): array {
    preg_match_all('/-?\((?:[^()"]|"[^"]*")*\)/u', $query, $m);
    $groups = [];
    foreach ($m[0] as $g) {
        if ($g[0] === '-') continue;
        $t = array_values(array_filter(query_terms($g), fn($x) => !str_starts_with($x, 'to:')));
        if ($t) $groups[] = $t;
    }
    return $groups;
}

/**
 * Pemeriksaan ketat: setiap kelompok kata kunci harus benar-benar muncul di TEKS post sendiri
 * (link dibuang dulu). X juga mencocokkan kata di dalam link/kartu link, sehingga post yang isinya
 * hanya link (mis. berita kripto/saham) ikut terambil. Post seperti itu tidak disimpan dan tidak dikirim.
 */
function text_matches_groups(string $text, string $query): bool {
    $plain = preg_replace('~https?://\S+~u', ' ', $text);
    foreach (query_groups($query) as $terms) {
        $hit = false;
        foreach ($terms as $term) {
            if (preg_match('/(?<![\p{L}\p{N}_])' . preg_quote($term, '/') . '(?![\p{L}\p{N}_])/iu', $plain)) { $hit = true; break; }
        }
        if (!$hit) return false;
    }
    return true;
}

/**
 * Kata kunci query yang muncul di teks post (huruf besar/kecil diabaikan, utuh per kata).
 * "to:akun" dianggap cocok kalau post membalas akun itu (disimpan "balasan ke @akun").
 * Hasilnya disimpan apa adanya; untuk tampilan pakai matched_display().
 */
function matched_terms(string $text, string $query = '', ?string $replyTo = null): ?string {
    $terms = array_unique(array_merge(query_terms($query), array_map('mb_strtolower', (array)cfg('highlight_terms'))));
    $hit = [];
    foreach ($terms as $term) {
        if (str_starts_with($term, 'to:')) {
            if ($replyTo !== null && strcasecmp($replyTo, substr($term, 3)) === 0) {
                $hit[] = 'balasan ke @' . substr($term, 3);
            }
            continue;
        }
        // Kata biasa tidak dihitung kalau menempel pada # atau @ (itu dicocokkan oleh term #/@ sendiri)
        $pre = ($term[0] === '#' || $term[0] === '@') ? '(?<![\p{L}\p{N}_])' : '(?<![\p{L}\p{N}_#@])';
        if (preg_match('/' . $pre . preg_quote($term, '/') . '(?![\p{L}\p{N}_])/iu', $text)) $hit[] = $term;
    }
    // Disimpan UTUH (termasuk hidden_terms) supaya statistik kata kunci & /cari benar.
    // Penyamaran nama dilakukan saat ditampilkan, lewat matched_display().
    // Kata tunggal yang sudah tercakup frasa yang cocok tidak ditampilkan dua kali ("jru" di dalam "jru hub")
    $phrases = array_filter($hit, fn($t) => str_contains($t, ' ') && !str_starts_with($t, 'balasan ke '));
    $hit = array_filter($hit, function ($t) use ($phrases) {
        if (in_array($t, $phrases, true) || str_starts_with($t, 'balasan ke ')) return true;
        foreach ($phrases as $p) if (in_array($t, explode(' ', $p), true)) return false;
        return true;
    });
    return $hit ? mb_substr(implode(', ', $hit), 0, 200) : null;
}

function usage_add(int $postReads, int $userReads): void {
    if ($postReads === 0 && $userReads === 0) return;
    $month = gmdate('Y-m');
    $u = db()->prepare('UPDATE usage_monthly SET post_reads = post_reads + ?, user_reads = user_reads + ? WHERE month = ?');
    $u->execute([$postReads, $userReads, $month]);
    if ($u->rowCount() === 0) {
        db()->prepare('INSERT INTO usage_monthly (month, post_reads, user_reads) VALUES (?, ?, ?)')->execute([$month, $postReads, $userReads]);
    }
}

/**
 * Perkiraan biaya bulan ini (konservatif: tidak memperhitungkan potongan duplikat harian dari X).
 * Bulan dihitung per bulan kalender UTC; periode tagihan di console X bisa berbeda, jadi pasang juga spending limit di sana.
 */
function usage_cost_this_month(): float {
    $s = db()->prepare('SELECT post_reads, user_reads FROM usage_monthly WHERE month = ?');
    $s->execute([gmdate('Y-m')]);
    $r = $s->fetch() ?: ['post_reads' => 0, 'user_reads' => 0];
    return $r['post_reads'] * (float)cfg('price_post_read') + $r['user_reads'] * (float)cfg('price_user_read');
}

/**
 * Perbarui angka suka / repost / balasan / kutipan untuk temuan yang sudah ada (GET /2/tweets?ids=, 100 id per panggilan).
 * Jalan paling cepat tiap metrics_refresh_hours (default 12 jam), hanya untuk post metrics_refresh_days hari terakhir
 * (default 3) dan maks. metrics_refresh_max post (default 40). Biaya ikut dihitung ke anggaran X bulanan, dan
 * pembaruan dilewati kalau sisa anggaran sesudahnya kurang dari 30%. Mengembalikan ringkasan teks atau null kalau belum waktunya.
 */
function x_refresh_metrics(float $budget, bool $force = false): ?string {
    $hours = (float)(cfg('metrics_refresh_hours') ?? 12);
    if ($hours <= 0) return null;
    $last = state_get('metrics_at');
    if (!$force && $last && time() - (int)$last < $hours * 3600) return null;
    $days = max(1, (int)(cfg('metrics_refresh_days') ?? 3));
    $max = max(1, min(500, (int)(cfg('metrics_refresh_max') ?? 40)));

    $s = db()->prepare("SELECT tweet_id FROM findings WHERE created_at >= ? ORDER BY created_at DESC LIMIT $max");
    $s->execute([ago_utc($days * 86400)]);
    $ids = $s->fetchAll(PDO::FETCH_COLUMN);
    state_set('metrics_at', (string)time());
    if (!$ids) return 'Angka interaksi: tidak ada post untuk diperbarui.';

    $price = (float)cfg('price_post_read');
    $after = $budget - usage_cost_this_month() - count($ids) * $price;
    if ($after < $budget * 0.3) return 'Angka interaksi: dilewati, sisa anggaran X tinggal sedikit.';

    $upd = db()->prepare('UPDATE findings SET like_count = ?, repost_count = ?, reply_count = ?, quote_count = ? WHERE tweet_id = ?');
    $n = 0; $reads = 0;
    foreach (array_chunk($ids, 100) as $chunk) {
        $url = 'https://api.x.com/2/tweets?' . http_build_query(['ids' => implode(',', $chunk), 'tweet.fields' => 'public_metrics'], '', '&', PHP_QUERY_RFC3986);
        $r = http_json('GET', $url, ['Authorization: Bearer ' . cfg('x_bearer')]);
        if ($r['code'] === 429) throw new RuntimeException('X API rate limit (429) saat memperbarui angka');
        if ($r['code'] !== 200 || !$r['json']) throw new RuntimeException('X API ' . $r['code'] . ' (angka interaksi): ' . substr($r['raw'], 0, 200));
        $data = $r['json']['data'] ?? [];
        [$pr] = x_billable(array_column($data, 'id'), []);
        $reads += $pr;
        foreach ($data as $t) {
            $m = $t['public_metrics'] ?? null;
            if (!$m) continue;
            $upd->execute([(int)($m['like_count'] ?? 0), (int)($m['retweet_count'] ?? 0), (int)($m['reply_count'] ?? 0), (int)($m['quote_count'] ?? 0), (string)$t['id']]);
            $n++;
        }
    }
    usage_add($reads, 0);
    return "Angka interaksi: $n post diperbarui, baca $reads post (\$" . number_format($reads * $price, 3) . ').';
}
