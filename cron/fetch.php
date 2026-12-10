<?php
// Dijalankan cron tiap 5 menit:  php /home/USER/radar-jruhub/cron/fetch.php
// Query dibangun dari kata kunci AKTIF di database (halaman Kata kunci). Usulan yang belum disetujui tidak dipakai.
// Pengiriman Telegram v2: merah langsung (satu pesan per post), kuning lewat cron/digest.php (per jam),
// biasa hanya di dashboard + rangkuman harian.
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }

require_once __DIR__ . '/../src/bootstrap.php';
require_once __DIR__ . '/../src/x_api.php';
require_once __DIR__ . '/../src/telegram.php';
require_once __DIR__ . '/../src/keywords.php';
require_once __DIR__ . '/../src/colors.php';
require_once __DIR__ . '/../src/archive.php';
require_once __DIR__ . '/../src/claude.php';

// Cegah dua proses jalan bersamaan
$lock = fopen(sys_get_temp_dir() . '/artist_radar_fetch_' . md5(__DIR__) . '.lock', 'c');
if (!flock($lock, LOCK_EX | LOCK_NB)) { echo "Proses lain masih berjalan, lewati.\n"; exit(0); }

foreach (['x_bearer', 'tg_token', 'tg_chat_id'] as $k) {
    if (str_contains((string)cfg($k), 'GANTI')) { fwrite(STDERR, "Isi dulu '$k' di config.php.\n"); exit(1); }
}

$budget = (float)cfg('monthly_budget_usd');

/** Kirim peringatan batas biaya sekali per bulan. */
function budget_stop(float $cost, float $budget): void {
    db()->prepare('INSERT INTO fetch_log (ran_at, ok, new_count, error) VALUES (?, 0, 0, ?)')
        ->execute([now_utc(), 'Batas biaya tercapai ($' . number_format($cost, 2) . ' dari $' . $budget . ')']);
    if (state_get('budget_alert_month') !== gmdate('Y-m')) {
        try {
            tg_text('⚠️ <b>Pemantauan berhenti</b>: biaya X API bulan ini sudah $' . number_format($cost, 2)
                . ' (batas $' . $budget . '). Naikkan batas di config.php atau tunggu bulan depan.');
            state_set('budget_alert_month', gmdate('Y-m'));
        } catch (Throwable $e) { fwrite(STDERR, $e->getMessage() . "\n"); }
    }
    echo 'Berhenti: batas biaya tercapai ($' . number_format($cost, 2) . " dari \$$budget).\n";
}

// Draf Claude yang masih antre (server yang tidak bisa bekerja setelah respons webhook). Tidak memanggil X.
try { draft_process_pending(); } catch (Throwable $e) { fwrite(STDERR, 'Draf antre: ' . $e->getMessage() . "\n"); }

// 1. Batas biaya: berhenti kalau halaman terkecil (10 post) dengan biaya terburuk pun sudah tidak muat
$cost = usage_cost_this_month();
if (x_safe_page_size($budget - $cost) === 0) { budget_stop($cost, $budget); exit(0); }

try {
    $get = db()->prepare('SELECT topic FROM findings WHERE tweet_id = ?');
    $ins = db()->prepare('INSERT INTO findings
        (tweet_id, kind, topic, matched, author_name, author_username, author_avatar, text, media_url, parent_id, parent_author, parent_text,
         like_count, repost_count, reply_count, quote_count, url, created_at, found_at,
         color, color_source, color_reason, color_at, conversation_id, lang, raw_json, red_sent_at, digest_at)
        VALUES (:tweet_id, :kind, :topic, :matched, :author_name, :author_username, :author_avatar, :text, :media_url, :parent_id, :parent_author, :parent_text,
         :like_count, :repost_count, :reply_count, :quote_count, :url, :created_at, :found_at,
         :color, \'otomatis\', :color_reason, :color_at, :conversation_id, :lang, :raw_json, :red_sent_at, :digest_at)');
    $upgrade = db()->prepare("UPDATE findings SET topic = 'utama', matched = ? WHERE tweet_id = ?");
    // Naik ke utama: warna otomatis 'biasa' ikut naik ke warna minimal utama dan masuk ringkasan berikutnya
    $upgradeColor = db()->prepare("UPDATE findings SET color = ?, color_reason = ?, color_at = ?, digest_at = NULL
        WHERE tweet_id = ? AND color = 'biasa' AND color_source = 'otomatis'");
    $new = 0; $stoppedByBudget = false; $report = []; $anyFirstRun = false;
    $rules = color_rules_active(true);

    // Query dibangun dari kata AKTIF saat ini ("utama" selalu diproses dulu)
    $queries = kw_build_queries();
    $utamaTerms = kw_active()['utama'];
    if (!$queries) $report[] = 'Tidak ada kata kunci aktif. Setujui kata di halaman Kata kunci.';

    foreach ($queries as $topic => $query) {
        // Query terlalu panjang (mis. daftar pengecualian di config diubah): lewati kelompok ini, beri tahu sekali
        if ($p = x_query_problem($query)) {
            $report[] = "$topic: DILEWATI, $p";
            $key = 'query_alert_' . $topic;
            if (state_get($key) !== md5($query)) {
                try { tg_text('⚠️ Pencarian <b>' . h(TOPIC_LABEL[$topic]) . '</b> dilewati: ' . h($p) . ". Nonaktifkan beberapa kata di halaman Kata kunci.\n" . h(dash_url('keywords.php'))); } catch (Throwable $e) {}
                state_set($key, md5($query));
            }
            continue;
        }
        state_set('query_alert_' . $topic, null);
        $stateKey = 'since_id_' . $topic;
        $sinceId = state_get($stateKey);
        $firstRun = state_get('init_' . $topic) === null;   // belum pernah berhasil → isi dashboard tanpa notif

        try {
            [$items, $newest, $postReads, $userReads, $stopped] =
                x_search_new($query, $topic, $sinceId, $budget - usage_cost_this_month());
        } catch (XSinceIdExpired $e) {
            // Server mati > 7 hari: mulai ulang dari first_run_days terakhir, tanpa membanjiri grup
            state_set($stateKey, null); state_set('init_' . $topic, null);
            throw $e;
        }
        usage_add($postReads, $userReads);
        $stoppedByBudget = $stoppedByBudget || $stopped;

        // Lama → baru, supaya urutan pesan di Telegram sesuai waktu
        usort($items, fn($a, $b) => strcmp($a['created_at'] . str_pad($a['tweet_id'], 20, '0', STR_PAD_LEFT),
                                           $b['created_at'] . str_pad($b['tweet_id'], 20, '0', STR_PAD_LEFT)));

        $newHere = 0; $sent = 0; $skipped = 0; $byColor = ['merah' => 0, 'kuning' => 0, 'biasa' => 0];
        foreach ($items as $f) {
            // Terkait: kata kunci harus ada di teks post sendiri, bukan cuma di link (cegah post kripto/saham berisi link)
            if ($topic === 'terkait' && !text_matches_groups((string)$f['text'], $query)) { $skipped++; continue; }
            $get->execute([$f['tweet_id']]);
            $existing = $get->fetchColumn();
            $get->closeCursor();
            if ($existing !== false) {
                // Sudah ada → tidak dikirim ulang. Kalau dulu masuk "terkait" dan kini cocok "utama", naikkan jadi utama.
                if ($existing === 'terkait' && $topic === 'utama') {
                    $upgrade->execute([$f['matched'], $f['tweet_id']]);
                    $c = color_auto($f, $rules);
                    if ($c['color'] === 'kuning') $upgradeColor->execute(['kuning', $c['reason'], now_utc(), $f['tweet_id']]);
                }
                continue;
            }
            // Akun sendiri: hanya post orang lain yang bernada negatif, selalu merah
            $sf = $topic === 'utama' ? self_filter($f, $utamaTerms, $rules) : null;
            if ($sf === false) { $skipped++; continue; }
            $c = $sf ?? color_auto($f, $rules);
            $f['color'] = $c['color']; $f['color_reason'] = $c['reason']; $f['color_source'] = 'otomatis';
            $now = now_utc();
            // Run pertama: semua dianggap sudah "terkirim" (tidak ada notif per temuan, tidak masuk ringkasan kuning)
            $ins->execute(array_intersect_key($f, array_flip(['tweet_id', 'kind', 'topic', 'matched', 'author_name', 'author_username', 'author_avatar', 'text',
                'media_url', 'parent_id', 'parent_author', 'parent_text', 'like_count', 'repost_count', 'reply_count', 'quote_count', 'url', 'created_at',
                'color', 'color_reason', 'conversation_id', 'lang', 'raw_json'])) + [
                'found_at' => $now, 'color_at' => $now,
                'red_sent_at' => $firstRun ? $now : null,
                'digest_at' => ($firstRun || $c['color'] === 'biasa') ? $now : null,   // biasa tidak pernah masuk ringkasan per jam
            ]);
            $newHere++;
            $byColor[$c['color']]++;
            if ($c['color'] === 'merah') {
                try { archive_finding($f['tweet_id'], 'sistem', 'merah_otomatis'); } catch (Throwable $e) { error_log('Arsip: ' . $e->getMessage()); }
                if (!$firstRun) {
                    try {
                        $f['status'] = 'baru';
                        tg_send_red($f);
                        $sent++;
                        usleep((int)(cfg('tg_send_delay_us') ?? 1100000)); // batas Telegram ±20 pesan/menit per grup
                    } catch (Throwable $e) {
                        error_log('Telegram: ' . $e->getMessage());
                    }
                }
            }
        }
        $new += $newHere;
        $anyFirstRun = $anyFirstRun || $firstRun;
        // Overlap bisa mengembalikan post lama saja: since_id hanya boleh maju, tidak mundur
        if ($newest && ($sinceId === null || strlen($newest) > strlen($sinceId) || (strlen($newest) === strlen($sinceId) && strcmp($newest, $sinceId) > 0))) {
            state_set($stateKey, $newest);
        }
        state_set('init_' . $topic, '1');
        $report[] = "$topic: " . count($items) . " diambil, $newHere baru (merah {$byColor['merah']}, kuning {$byColor['kuning']}, biasa {$byColor['biasa']}), $sent merah dikirim ke Telegram"
            . ($skipped ? ", $skipped dilewati (tidak relevan)" : '')
            . ($firstRun ? ' (run pertama, tanpa notif)' : '') . ", baca $postReads post + $userReads profil";
        if ($firstRun) {
            tg_text('✅ Pencarian <b>' . h(TOPIC_LABEL[$topic]) . "</b> aktif. <b>$newHere</b> temuan " . (int)(cfg('first_run_days') ?? 2) . " hari terakhir sudah dimuat ke dashboard.\n" . h(cfg('dashboard_url')));
        }
    }

    // 2. Pulih dari gangguan
    if ((int)state_get('fail_count') >= 3) tg_text('✅ Pemantauan kembali normal.');
    state_set('fail_count', '0');
    db()->prepare('INSERT INTO fetch_log (ran_at, ok, new_count) VALUES (?, 1, ?)')->execute([now_utc(), $new]);

    // 3. Lonjakan (tidak dicek saat run pertama, karena temuan beberapa hari masuk sekaligus)
    if (!$anyFirstRun) check_spike();

    // 4. Angka suka/repost/balasan/kutipan diperbarui tiap metrics_refresh_hours (gagal tidak menggagalkan pencarian)
    try { if ($m = x_refresh_metrics($budget)) $report[] = $m; }
    catch (Throwable $e) { $report[] = 'Angka interaksi gagal: ' . $e->getMessage(); }

    // 5. Kondisi post yang diarsipkan (masih ada / dihapus / tidak tersedia) tiap archive_check_hours
    try { if ($m = archive_check_posts($budget)) $report[] = $m; }
    catch (Throwable $e) { $report[] = 'Kondisi arsip gagal: ' . $e->getMessage(); }

    $cost = usage_cost_this_month();
    echo implode("\n", $report) . "\nBiaya bulan ini (perkiraan): $" . number_format($cost, 3) . " dari \$$budget\n";
    // Halaman terpotong karena anggaran; peringatan baru dikirim kalau run berikutnya benar-benar tidak bisa jalan
    if ($stoppedByBudget && x_safe_page_size($budget - $cost) === 0) budget_stop($cost, $budget);
} catch (Throwable $e) {
    $fails = (int)state_get('fail_count') + 1;
    state_set('fail_count', (string)$fails);
    db()->prepare('INSERT INTO fetch_log (ran_at, ok, new_count, error) VALUES (?, 0, 0, ?)')->execute([now_utc(), substr($e->getMessage(), 0, 500)]);
    if ($fails === 3) {
        try { tg_text('⚠️ <b>Pemantauan terganggu</b> (3× gagal berturut-turut): ' . h(substr($e->getMessage(), 0, 200))); } catch (Throwable $_) {}
    }
    fwrite(STDERR, 'Gagal: ' . $e->getMessage() . "\n");
    exit(1);
}

// Hapus log lebih dari 30 hari, dan catatan tagihan X hari-hari sebelumnya
db()->prepare('DELETE FROM fetch_log WHERE ran_at < ?')->execute([ago_utc(30 * 86400)]);
x_billed_cleanup();

function check_spike(): void {
    $c = db()->prepare('SELECT COUNT(*) FROM findings WHERE created_at >= ?');
    $c->execute([ago_utc(3600)]);   $lastHour = (int)$c->fetchColumn();
    $c->execute([ago_utc(7 * 86400)]); $week = (int)$c->fetchColumn();
    $avg = $week / (7 * 24);
    if ($lastHour >= (int)cfg('spike_min') && $lastHour >= $avg * (float)cfg('spike_factor')) {
        $hourKey = gmdate('Y-m-d H');
        if (state_get('spike_alert_hour') !== $hourKey) {
            tg_text("📈 <b>Lonjakan</b>: $lastHour temuan dalam 1 jam terakhir (rata-rata " . number_format($avg, 1) . "/jam).\n" . h(cfg('dashboard_url')));
            state_set('spike_alert_hour', $hourKey);
        }
    }
}
