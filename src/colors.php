<?php
declare(strict_types=1);

// Marker warna otomatis TANPA AI: tabel color_rules (frasa → merah/kuning) yang diatur koordinator.
// Level = level tertinggi dari frasa yang cocok di teks post. Kuning naik ke merah kalau
// like + repost + quote ≥ color_reach_threshold (default 50).

const COLOR_RULES_DEFAULT = [
    'merah'  => ['scam', 'penipuan', 'penipu', 'fraud', 'eksploitasi', 'exploit', 'underage', 'minor labor', 'di bawah umur', 'trafficking', 'ancaman', 'alamat', 'ktp'],
    'kuning' => ['broker', 'makelar', 'boikot', 'boycott', 'avoid', 'hindari', 'unethical', 'cancel'],
];

function color_reach_threshold(): int { return max(1, (int)(cfg('color_reach_threshold') ?? 50)); }

/** Aturan aktif (di-cache per proses; panggil dengan $reload=true setelah aturan diubah). */
function color_rules_active(bool $reload = false): array {
    static $rules = null;
    if ($rules === null || $reload) $rules = db()->query('SELECT phrase, level FROM color_rules WHERE active = 1 ORDER BY id')->fetchAll();
    return $rules;
}

/**
 * Frasa cocok utuh per kata (huruf besar/kecil diabaikan). Tanda * di AKHIR frasa = awalan kata:
 * "scamm*" cocok dengan scammed, scammer, scammers, scammy, scamming. Tanda kutip miring (’) disamakan dengan '.
 */
function phrase_in_text(string $phrase, string $text): bool {
    $p = str_replace('’', "'", trim($phrase));
    $prefix = str_ends_with($p, '*');
    $p = rtrim($p, '*');
    if ($p === '') return false;
    $text = str_replace('’', "'", $text);
    return (bool)preg_match('/(?<![\p{L}\p{N}_])' . preg_quote($p, '/') . ($prefix ? '' : '(?![\p{L}\p{N}_])') . '/iu', $text);
}

/** Pesan kesalahan kalau frasa aturan warna tidak valid, atau null. */
function color_phrase_invalid(string $ph): ?string {
    if ($ph === '' || mb_strlen($ph) > 60) return 'Frasa 1–60 karakter.';
    if (str_contains(rtrim($ph, '*'), '*')) return 'Tanda * hanya boleh di akhir frasa (mis. scamm*).';
    if (mb_strlen(rtrim($ph, '*')) < 3) return 'Frasa minimal 3 huruf (tanpa *), supaya tidak terlalu banyak yang cocok.';
    return null;
}

/** Warna minimal untuk post kelompok utama (menyebut nama / membalas akun pantauan). Config: utama_min_color. */
function utama_min_color(): string {
    $c = (string)(cfg('utama_min_color') ?? 'kuning');
    return isset(COLOR_RANK[$c]) ? $c : 'kuning';
}

/**
 * Warna otomatis untuk satu post. $f butuh text, like_count, repost_count, quote_count.
 * Mengembalikan ['color' => ..., 'reason' => 'scam, ktp' / 'kuning + jangkauan 63'].
 */
function color_auto(array $f, ?array $rules = null): array {
    $rules ??= color_rules_active();
    $text = preg_replace('~https?://\S+~u', ' ', (string)$f['text']);   // frasa di dalam link tidak dihitung
    $level = 'biasa'; $hits = ['merah' => [], 'kuning' => []];
    foreach ($rules as $r) {
        if (phrase_in_text($r['phrase'], $text)) {
            $hits[$r['level']][] = mb_strtolower($r['phrase']);
            if (COLOR_RANK[$r['level']] > COLOR_RANK[$level]) $level = $r['level'];
        }
    }
    $reach = (int)($f['like_count'] ?? 0) + (int)($f['repost_count'] ?? 0) + (int)($f['quote_count'] ?? 0);
    $reason = implode(', ', array_merge($hits['merah'], $hits['kuning']));
    // Post yang menyebut nama langsung (kelompok utama) tidak pernah di bawah utama_min_color (default kuning)
    if (($f['topic'] ?? '') === 'utama' && COLOR_RANK[utama_min_color()] > COLOR_RANK[$level]) {
        $level = utama_min_color();
        $reason = ($reason !== '' ? "$reason · " : '') . 'menyebut nama (utama)';
    }
    if ($level === 'kuning' && $reach >= color_reach_threshold()) {
        $level = 'merah';
        $reason .= " · jangkauan $reach ≥ " . color_reach_threshold();
    }
    return ['color' => $level, 'reason' => $reason !== '' ? mb_substr($reason, 0, 200) : null];
}

/** Isi aturan contoh kalau tabel masih kosong (instalasi baru / migrasi). */
function color_seed_defaults(): int {
    if ((int)db()->query('SELECT COUNT(*) FROM color_rules')->fetchColumn() > 0) return 0;
    $ins = db()->prepare("INSERT INTO color_rules (phrase, phrase_norm, level, active, created_by, created_at) VALUES (?, ?, ?, 1, 'contoh awal', ?)");
    $n = 0;
    foreach (COLOR_RULES_DEFAULT as $lvl => $list) foreach ($list as $p) { $ins->execute([$p, mb_strtolower($p), $lvl, now_utc()]); $n++; }
    return $n;
}

/**
 * Ubah warna secara manual (web atau Telegram). Dicatat sebagai manual + oleh siapa.
 * Kalau menjadi merah: pesan merah dikirim saat itu juga (sekali saja seumur temuan) dan arsip bukti dibuat.
 * Mengembalikan [ok, pesan].
 */
function color_set_manual(string $id, string $color, string $actor): array {
    if (!isset(COLOR_LABEL[$color])) return [false, 'Warna tidak dikenal.'];
    $s = db()->prepare('SELECT * FROM findings WHERE tweet_id = ?'); $s->execute([$id]); $f = $s->fetch();
    if (!$f) return [false, 'Temuan tidak ada.'];
    if ($f['color'] === $color && $f['color_source'] === 'manual') return [true, 'Warna sudah ' . COLOR_LABEL[$color] . '.'];
    db()->prepare("UPDATE findings SET color = ?, color_source = 'manual', color_by = ?, color_at = ? WHERE tweet_id = ?")
        ->execute([$color, mb_substr($actor, 0, 100), now_utc(), $id]);
    log_activity($actor, 'warna', "temuan:$id", COLOR_LABEL[$f['color']] . ' → ' . COLOR_LABEL[$color] . ' (manual)');
    $f['color'] = $color; $f['color_source'] = 'manual'; $f['color_by'] = $actor;

    if ($color === 'merah') {
        require_once __DIR__ . '/telegram.php';
        require_once __DIR__ . '/archive.php';
        if (empty($f['red_sent_at'])) {
            try { tg_send_red($f); } catch (Throwable $e) { error_log('Kirim merah manual: ' . $e->getMessage()); }
        }
        if (empty($f['archived_at'])) {
            try { archive_finding($id, $actor, 'merah_manual'); } catch (Throwable $e) { error_log('Arsip merah manual: ' . $e->getMessage()); }
        }
    } elseif (!empty($f['tg_message_id'])) {
        // Pesan merah lama di grup: perbarui tombolnya supaya warna baru terlihat
        require_once __DIR__ . '/telegram.php';
        try { tg('editMessageReplyMarkup', ['chat_id' => cfg('tg_chat_id'), 'message_id' => (int)$f['tg_message_id'], 'reply_markup' => tg_keyboard($f)]); }
        catch (Throwable $e) { /* pesan sama / sudah dihapus */ }
    }
    return [true, 'Warna diubah jadi ' . COLOR_LABEL[$color] . '.'];
}
