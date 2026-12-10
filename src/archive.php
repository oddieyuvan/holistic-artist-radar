<?php
declare(strict_types=1);

// Arsip bukti di folder NON-publik (archive_dir, default <proyek>/arsip).
// Isi tiap arsip: x_response.json (potongan respons asli X), post.json (teks, akun, metrik, waktu post & arsip),
// gambar yang diunduh (bukan hanya URL), dan SHA256SUMS.txt (hash SHA-256 setiap file).
// Mengunduh gambar tidak memakai X API → tidak ada biaya X tambahan.

/** Hanya host gambar X yang boleh diunduh (cegah server diarahkan mengunduh alamat lain). */
function archive_allowed_url(string $url): bool {
    $p = parse_url($url);
    return ($p['scheme'] ?? '') === 'https' && in_array($p['host'] ?? '', ['pbs.twimg.com', 'video.twimg.com', 'ton.twimg.com'], true);
}

/** Semua URL gambar milik post (foto + gambar pratinjau video) dari raw_json, plus media_url. */
function archive_media_urls(array $f): array {
    $urls = [];
    $raw = json_decode((string)($f['raw_json'] ?? ''), true);
    foreach (($raw['includes']['media'] ?? []) as $m) {
        foreach (['url', 'preview_image_url'] as $k) if (!empty($m[$k])) $urls[] = (string)$m[$k];
    }
    if (!empty($f['media_url'])) $urls[] = (string)$f['media_url'];
    return array_values(array_unique(array_filter($urls, 'archive_allowed_url')));
}

/**
 * Buat arsip satu temuan. Mengembalikan id arsip.
 * $reason: merah_otomatis / merah_manual / manual.
 */
function archive_finding(string $id, string $by, string $reason): int {
    $s = db()->prepare('SELECT * FROM findings WHERE tweet_id = ?'); $s->execute([$id]); $f = $s->fetch();
    if (!$f) throw new RuntimeException('Temuan tidak ada.');
    $root = data_dir('archive_dir');
    $rel = $id . '/' . gmdate('Ymd-His') . '-' . bin2hex(random_bytes(3));
    $dir = "$root/$rel";
    // Arsip dibuat oleh cron (pengguna server) dan oleh web (www-data): folder & file bisa dibaca/ditulis grup, tidak oleh orang lain
    if (!@mkdir($dir, 02770, true) && !is_dir($dir)) throw new RuntimeException('Folder arsip tidak bisa dibuat.');
    @chmod("$root/$id", 02770); @chmod($dir, 02770);

    $files = [];
    $put = function (string $name, string $data) use ($dir, &$files): void {
        file_put_contents("$dir/$name", $data);
        @chmod("$dir/$name", 0660);
        $files[$name] = ['sha256' => hash('sha256', $data), 'size' => strlen($data)];
    };
    $json = JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;

    // 1. Respons JSON asli dari X (potongan yang menyangkut post ini, persis seperti diterima)
    $put('x_response.json', $f['raw_json'] ? (string)$f['raw_json'] : json_encode(['catatan' => 'Temuan dari v1: respons asli X tidak tersimpan saat itu.'], $json));

    // 2. Data post yang mudah dibaca
    $imgNotes = [];
    $post = [
        'tweet_id' => $f['tweet_id'], 'url' => post_url($f['tweet_id']), 'url_asli' => $f['url'],
        'akun' => ['username' => $f['author_username'], 'nama' => $f['author_name']],
        'jenis' => $f['kind'], 'kelompok' => $f['topic'], 'warna' => $f['color'], 'alasan_warna' => $f['color_reason'],
        'teks' => $f['text'],
        'post_induk' => $f['parent_id'] ? ['tweet_id' => $f['parent_id'], 'akun' => $f['parent_author'], 'teks' => $f['parent_text']] : null,
        'metrik' => ['suka' => (int)$f['like_count'], 'repost' => (int)$f['repost_count'], 'balasan' => (int)$f['reply_count'], 'kutipan' => (int)$f['quote_count']],
        'waktu_post_utc' => $f['created_at'], 'waktu_ditemukan_utc' => $f['found_at'], 'waktu_arsip_utc' => now_utc(),
        'diarsipkan_oleh' => $by, 'alasan_arsip' => $reason,
    ];

    // 3. Gambar (diunduh, bukan hanya URL)
    $n = 0;
    foreach (archive_media_urls($f) as $url) {
        $n++;
        try {
            // Minta ukuran asli untuk foto pbs.twimg.com/media
            $get = (str_contains($url, 'pbs.twimg.com/media/') && !str_contains($url, '?')) ? $url . '?name=orig' : $url;
            $r = http_raw($get);
            if ($r['code'] !== 200 || $r['body'] === '') { $imgNotes[] = "$url → gagal (HTTP {$r['code']})"; continue; }
            $ext = match (true) {
                str_starts_with($r['body'], "\xFF\xD8") => 'jpg',
                str_starts_with($r['body'], "\x89PNG") => 'png',
                str_starts_with($r['body'], 'GIF8') => 'gif',
                str_starts_with($r['body'], 'RIFF') => 'webp',
                default => 'bin',
            };
            $put(sprintf('gambar-%02d.%s', $n, $ext), $r['body']);
            $imgNotes[] = "$url → " . sprintf('gambar-%02d.%s', $n, $ext);
        } catch (Throwable $e) {
            $imgNotes[] = "$url → gagal: " . $e->getMessage();
        }
    }
    $post['gambar'] = $imgNotes;
    $put('post.json', json_encode($post, $json));

    // 4. Hash SHA-256 semua file
    $sums = '';
    foreach ($files as $name => $meta) $sums .= $meta['sha256'] . '  ' . $name . "\n";
    file_put_contents("$dir/SHA256SUMS.txt", $sums);
    @chmod("$dir/SHA256SUMS.txt", 0660);

    db()->prepare('INSERT INTO archives (tweet_id, path, reason, created_by, created_at, files_json) VALUES (?, ?, ?, ?, ?, ?)')
        ->execute([$id, $rel, $reason, $by, now_utc(), json_encode($files)]);
    $aid = (int)db()->lastInsertId();
    db()->prepare('UPDATE findings SET archived_at = ? WHERE tweet_id = ?')->execute([now_utc(), $id]);
    log_activity($by, 'arsip', "temuan:$id", "Arsip #$aid ($reason): " . count($files) . ' file');
    return $aid;
}

function archive_get(int $aid): ?array {
    $s = db()->prepare('SELECT * FROM archives WHERE id = ?'); $s->execute([$aid]);
    return $s->fetch() ?: null;
}

/** Buat file .zip sementara berisi satu arsip. Pemanggil menghapus filenya setelah dikirim. */
function archive_zip(array $a): string {
    if (!class_exists('ZipArchive')) throw new RuntimeException('Ekstensi PHP zip belum aktif di server.');
    $root = realpath(data_dir('archive_dir'));
    $dir = realpath($root . '/' . $a['path']);
    if (!$root || !$dir || !str_starts_with($dir, $root . '/')) throw new RuntimeException('Folder arsip tidak ditemukan.');
    $tmp = tempnam(sys_get_temp_dir(), 'arsip');
    $zip = new ZipArchive();
    if ($zip->open($tmp, ZipArchive::OVERWRITE) !== true) throw new RuntimeException('Zip tidak bisa dibuat.');
    foreach (scandir($dir) as $name) {
        if ($name[0] === '.' || !is_file("$dir/$name")) continue;
        $zip->addFile("$dir/$name", "arsip-{$a['tweet_id']}-{$a['id']}/$name");
    }
    $zip->close();
    return $tmp;
}

// ---------------------------------------------------------------------
// Kondisi post yang diarsipkan: masih ada, dihapus, atau tidak tersedia (akun dikunci/ditangguhkan).
// ---------------------------------------------------------------------
const POST_STATE_LABEL = ['ada' => 'Masih ada', 'dihapus' => 'Sudah dihapus', 'tidak_tersedia' => 'Tidak tersedia'];
const ARCHIVE_REASON_LABEL = ['merah_otomatis' => 'Merah (otomatis)', 'merah_manual' => 'Merah (manual)', 'manual' => 'Manual'];

/** Arti satu entri "errors" dari GET /2/tweets: [state, keterangan]. */
function archive_x_error_state(array $e): array {
    $type = (string)($e['type'] ?? '');
    if (str_contains($type, 'resource-not-found')) return ['dihapus', 'Post tidak ditemukan di X (dihapus pemiliknya atau oleh X).'];
    $t = trim((string)($e['title'] ?? 'Tidak tersedia'));
    return ['tidak_tersedia', mb_substr('Tidak bisa dibuka (akun dikunci atau ditangguhkan). X: ' . $t, 0, 200)];
}

/**
 * Cek apakah post yang diarsipkan masih ada di X (GET /2/tweets?ids=, 100 id per panggilan).
 * Jalan paling cepat tiap archive_check_hours (default 3), untuk arsip archive_check_days hari terakhir (default 30),
 * maks. archive_check_max post per run (default 100, yang paling lama belum dicek lebih dulu). Post yang sudah
 * terdeteksi dihapus tidak dicek lagi. X hanya menagih post yang masih ada, sekali per post per hari UTC; post yang
 * dihapus tidak mengembalikan data. Dilewati kalau sisa anggaran X sesudahnya kurang dari 30%.
 * Post yang baru terdeteksi hilang: dicatat di log, dikabarkan ke grup Telegram, dan kalau sudah ada tindakan
 * dengan hasil kosong / "Belum diketahui", hasilnya diisi "Post dihapus".
 * Mengembalikan ringkasan teks atau null kalau belum waktunya.
 */
function archive_check_posts(float $budget, bool $force = false, string $actor = 'sistem'): ?string {
    $hours = (float)(cfg('archive_check_hours') ?? 3);
    if ($hours <= 0 && !$force) return null;
    $last = state_get('archive_check_at');
    if (!$force && $last && time() - (int)$last < $hours * 3600) return null;
    $days = max(1, (int)(cfg('archive_check_days') ?? 30));
    $max = max(1, min(500, (int)(cfg('archive_check_max') ?? 100)));

    $s = db()->prepare("SELECT tweet_id, post_state, tindakan, hasil, author_username, color FROM findings
        WHERE archived_at IS NOT NULL AND archived_at >= ? AND (post_state IS NULL OR post_state <> 'dihapus')
        ORDER BY CASE WHEN post_checked_at IS NULL THEN 0 ELSE 1 END, post_checked_at, archived_at DESC LIMIT $max");
    $s->execute([ago_utc($days * 86400)]);
    $rows = [];
    foreach ($s->fetchAll() as $r) $rows[(string)$r['tweet_id']] = $r;
    state_set('archive_check_at', (string)time());
    if (!$rows) return 'Kondisi arsip: tidak ada post untuk dicek.';

    $price = (float)cfg('price_post_read');
    if ($budget - usage_cost_this_month() - count($rows) * $price < $budget * 0.3) return 'Kondisi arsip: dilewati, sisa anggaran X tinggal sedikit.';

    $now = now_utc();
    $live = db()->prepare("UPDATE findings SET post_state = 'ada', post_state_note = NULL, post_checked_at = ?,
        like_count = ?, repost_count = ?, reply_count = ?, quote_count = ? WHERE tweet_id = ?");
    $gone = db()->prepare('UPDATE findings SET post_state = ?, post_state_note = ?, post_checked_at = ?, post_gone_at = COALESCE(post_gone_at, ?) WHERE tweet_id = ?');
    $hasil = db()->prepare("UPDATE findings SET hasil = 'post_dihapus' WHERE tweet_id = ? AND tindakan IS NOT NULL AND (hasil IS NULL OR hasil = 'belum_diketahui')");
    $n = ['ada' => 0, 'dihapus' => 0, 'tidak_tersedia' => 0]; $reads = 0; $changed = [];

    foreach (array_chunk(array_keys($rows), 100) as $chunk) {
        $url = 'https://api.x.com/2/tweets?' . http_build_query(['ids' => implode(',', $chunk), 'tweet.fields' => 'public_metrics'], '', '&', PHP_QUERY_RFC3986);
        $r = http_json('GET', $url, ['Authorization: Bearer ' . cfg('x_bearer')]);
        if ($r['code'] === 429) throw new RuntimeException('X API rate limit (429) saat mengecek kondisi arsip');
        if ($r['code'] !== 200 || !is_array($r['json'])) throw new RuntimeException('X API ' . $r['code'] . ' (kondisi arsip): ' . substr($r['raw'], 0, 200));
        $data = $r['json']['data'] ?? [];
        [$pr] = x_billable(array_column($data, 'id'), []);
        $reads += $pr;
        foreach ($data as $t) {
            $id = (string)$t['id'];
            if (!isset($rows[$id])) continue;
            $m = $t['public_metrics'] ?? [];
            $live->execute([$now, (int)($m['like_count'] ?? 0), (int)($m['retweet_count'] ?? 0), (int)($m['reply_count'] ?? 0), (int)($m['quote_count'] ?? 0), $id]);
            $n['ada']++;
            if (($rows[$id]['post_state'] ?? null) === 'tidak_tersedia') $changed[] = [$id, 'ada', 'Bisa dibuka lagi.'];
        }
        foreach ($r['json']['errors'] ?? [] as $e) {
            $id = (string)($e['resource_id'] ?? $e['value'] ?? '');
            if (!isset($rows[$id]) || ($e['resource_type'] ?? 'tweet') !== 'tweet') continue;
            [$state, $note] = archive_x_error_state($e);
            $gone->execute([$state, $note, $now, $now, $id]);
            $n[$state]++;
            if (($rows[$id]['post_state'] ?? null) !== $state) {
                $changed[] = [$id, $state, $note];
                if ($state === 'dihapus') $hasil->execute([$id]);
            }
        }
    }
    usage_add($reads, 0);

    foreach ($changed as [$id, $state, $note]) {
        log_activity($actor, 'kondisi_post', "temuan:$id", POST_STATE_LABEL[$state] . '. ' . $note);
    }
    $alert = array_values(array_filter($changed, fn($c) => $c[1] !== 'ada'));
    if ($alert) {
        $lines = [];
        foreach (array_slice($alert, 0, 10) as [$id, $state]) {
            $lines[] = ($state === 'dihapus' ? '🗑️' : '🔒') . ' ' . h(handle_label($rows[$id]['author_username'])) . ': ' . POST_STATE_LABEL[$state]
                . ' · <a href="' . h(detail_url($id)) . '">detail</a>';
        }
        if (count($alert) > 10) $lines[] = '… dan ' . (count($alert) - 10) . ' lainnya.';
        try {
            tg_text('📦 <b>Kondisi post yang diarsipkan berubah</b>' . "\n" . implode("\n", $lines)
                . "\nBukti tetap tersimpan di arsip: " . h(dash_url('arsip.php')));
        } catch (Throwable $e) { error_log('Telegram kondisi arsip: ' . $e->getMessage()); }
    }
    return "Kondisi arsip: " . count($rows) . " dicek, {$n['ada']} masih ada, {$n['dihapus']} dihapus, {$n['tidak_tersedia']} tidak tersedia"
        . ($alert ? ', ' . count($alert) . ' baru berubah' : '') . ", baca $reads post (\$" . number_format($reads * $price, 3) . ').';
}
