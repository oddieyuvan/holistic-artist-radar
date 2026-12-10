<?php
declare(strict_types=1);
require_once __DIR__ . '/x_api.php';
require_once __DIR__ . '/colors.php';

// Kata kunci dikelola dari web (tabel keywords). Cron membangun query X dari kata yang statusnya 'aktif'.
// Usulan (status 'menunggu') TIDAK pernah memicu pencarian; kata baru dipakai mulai siklus cron berikutnya,
// hanya untuk post baru (since_id per kelompok tetap jalan, tidak ada pencarian ke belakang).

const KW_GROUP_LABEL  = ['utama' => 'Utama', 'terkait_pemicu' => 'Terkait: pemicu', 'terkait_konteks' => 'Terkait: konteks'];
const KW_STATUS_LABEL = ['menunggu' => 'Menunggu', 'aktif' => 'Aktif', 'ditolak' => 'Ditolak', 'nonaktif' => 'Nonaktif'];

function kw_norm(string $t): string { return mb_strtolower(trim(preg_replace('/\s+/u', ' ', $t))); }

/** Pesan kesalahan kalau kata tidak boleh dipakai sebagai kata kunci, atau null. */
function kw_invalid(string $term): ?string {
    $t = trim($term);
    if ($t === '') return 'Kata kunci kosong.';
    if (mb_strlen($t) > 60) return 'Kata kunci maksimal 60 karakter.';
    if (preg_match('/["()]/u', $t)) return 'Tanda kutip dan kurung tidak boleh dipakai. Frasa cukup ditulis dengan spasi, mis. jru hub.';
    if ($t[0] === '-') return 'Kata kunci tidak boleh diawali tanda minus.';
    if (preg_match('/^(OR|AND)$/i', $t)) return 'OR/AND bukan kata kunci.';
    if (str_contains($t, ':')) return 'Operator X (mis. from:, to:, is:) tidak boleh dipakai di sini.';
    if (preg_match('/^[#@]$/', $t)) return 'Kata kunci terlalu pendek.';
    return null;
}

/** Bentuk satu kata di query X: frasa dikutip. */
function kw_token(string $term): string { return str_contains($term, ' ') ? '"' . $term . '"' : $term; }

/** Kata negatif tambahan untuk kelompok terkait (kripto, saham, dll.). Dari config; kalau tidak ada, ambil dari query v1. */
function kw_exclude_terms(): array {
    $ex = cfg('x_exclude_terms');
    if (is_array($ex)) return array_values(array_filter(array_map('trim', $ex), fn($x) => $x !== ''));
    $old = (string)(cfg('x_queries')['terkait'] ?? '');
    preg_match_all('/(?<=\s|^)-("[^"]+"|[^\s()":]+)(?=\s|$)/u', $old, $m);
    return array_values(array_map(fn($x) => trim($x, '"'), $m[1]));
}

/** Akun yang semua balasannya ikut dipantau di kelompok utama (to:akun). */
function kw_reply_account(): string {
    $a = (string)(cfg('x_reply_to') ?? '');
    if ($a === '' && preg_match('/\bto:(\w+)/', (string)(cfg('x_queries')['utama'] ?? ''), $m)) $a = $m[1];
    return preg_match('/^\w{1,15}$/', $a) ? $a : '';
}

/** Username akun sendiri (config self_accounts), tanpa @, huruf kecil. Username tidak valid dilewati. */
function self_accounts(): array {
    $out = [];
    foreach ((array)(cfg('self_accounts') ?? []) as $u) {
        $u = mb_strtolower(ltrim(trim((string)$u), '@'));
        if (preg_match('/^\w{1,15}$/', $u)) $out[] = $u;
    }
    return array_values(array_unique($out));
}

/** Kata kunci nama akun sendiri (config self_terms), huruf kecil. */
function self_terms(): array {
    return array_values(array_unique(array_filter(array_map(fn($t) => kw_norm((string)$t), (array)(cfg('self_terms') ?? [])))));
}

/**
 * Saringan temuan utama yang menyangkut akun sendiri (config self_accounts + self_terms).
 *   false = lewati: post dari akun sendiri, balasan ke akun sendiri, atau menyebut akun sendiri tanpa nada negatif
 *   array = temuan akun sendiri yang negatif → selalu merah ['color' => 'merah', 'reason' => ...]
 *   null  = bukan urusan akun sendiri (mis. juga menyebut kata utama lain) → warna biasa lewat color_auto
 * "Negatif" = cocok dengan aturan warna merah/kuning, kecuali aturan yang mencocokkan nama akun itu sendiri.
 * $utamaTerms: kata utama aktif; $rules: aturan warna aktif.
 */
function self_filter(array $f, array $utamaTerms, array $rules): array|false|null {
    $accounts = self_accounts();
    $selfTerms = self_terms();
    if (!$accounts && !$selfTerms) return null;
    $author = mb_strtolower((string)($f['author_username'] ?? ''));
    $parent = mb_strtolower((string)($f['parent_author'] ?? ''));
    if ($author !== '' && in_array($author, $accounts, true)) return false;
    if (($f['kind'] ?? '') === 'reply' && $parent !== '' && in_array($parent, $accounts, true)) return false;

    $text = preg_replace('~https?://\S+~u', ' ', (string)$f['text']);
    // Balasan: @mention di awal teks hanya penanda siapa yang dibalas, bukan pembahasan
    if (($f['kind'] ?? '') === 'reply') $text = preg_replace('/^(\s*@\w+)+/u', ' ', $text);
    $hitSelf = false;
    foreach ($utamaTerms as $t) {
        if (!phrase_in_text(ltrim((string)$t, '#@'), $text)) continue;
        if (in_array(kw_norm(ltrim((string)$t, '#@')), $selfTerms, true) || in_array(kw_norm((string)$t), $selfTerms, true)) $hitSelf = true;
        else return null;   // juga menyebut kata utama lain → perlakukan biasa
    }
    $reply = kw_reply_account();
    if ($reply !== '' && ($f['kind'] ?? '') === 'reply' && strcasecmp($parent, $reply) === 0) return null;
    if (!$hitSelf) {
        // Nama akun sendiri hanya ada di @mention awal balasan (= membalas utas akun sendiri) → lewati
        $raw = (string)$f['text'];
        foreach ($selfTerms as $st) if (phrase_in_text($st, $raw)) return false;
        return null;
    }
    $neg = array_values(array_filter($rules, function ($r) use ($selfTerms) {
        foreach ($selfTerms as $st) if (phrase_in_text($r['phrase'], $st)) return false;   // aturan nama akun sendiri tidak dihitung
        return true;
    }));
    $c = color_auto(['text' => $text, 'topic' => ''] + $f, $neg);
    if ($c['color'] === 'biasa') return false;
    return ['color' => 'merah', 'reason' => mb_substr('akun sendiri, negatif: ' . (string)$c['reason'], 0, 200)];
}

/** Daftar kata aktif per kelompok (atau daftar $override untuk simulasi persetujuan). */
function kw_active(?array $override = null): array {
    if ($override !== null) return $override;
    $out = ['utama' => [], 'terkait_pemicu' => [], 'terkait_konteks' => []];
    foreach (db()->query("SELECT term, grp FROM keywords WHERE status = 'aktif' ORDER BY id")->fetchAll() as $r) $out[$r['grp']][] = $r['term'];
    return $out;
}

/**
 * Bangun query X dari kata aktif.
 *   utama   : (k1 OR k2 OR … OR to:akun) -is:retweet
 *   terkait : (pemicu…) (konteks…) -<kata utama> -<kata pengecualian> -is:retweet
 * Kelompok yang kosong tidak dicari sama sekali.
 */
function kw_build_queries(?array $active = null): array {
    $a = kw_active($active);
    $q = [];
    $utama = array_map('kw_token', $a['utama']);
    if ($acc = kw_reply_account()) $utama[] = 'to:' . $acc;
    // Config 'self_accounts' (akun sendiri): post DARI akun ini dan balasan KE akun ini tidak dicari,
    // hanya post orang lain yang membahasnya
    $self = '';
    foreach (self_accounts() as $u) $self .= "-from:$u -to:$u ";
    if ($utama) $q['utama'] = '(' . implode(' OR ', $utama) . ') ' . $self . '-is:retweet';
    if ($a['terkait_pemicu'] && $a['terkait_konteks']) {
        $neg = [];
        // Config 'terkait_negate_utama' (daftar kata) membatasi kata utama yang dikecualikan, supaya query muat 512 karakter.
        // Tidak diisi = semua kata utama dikecualikan.
        $only = cfg('terkait_negate_utama');
        $utamaNeg = is_array($only)
            ? array_values(array_filter($a['utama'], fn($t) => in_array(kw_norm($t), array_map('kw_norm', $only), true)))
            : $a['utama'];
        foreach (array_merge($utamaNeg, kw_exclude_terms()) as $t) {
            $tok = '-' . kw_token($t);
            if (!in_array(mb_strtolower($tok), array_map('mb_strtolower', $neg), true)) $neg[] = $tok;
        }
        $q['terkait'] = '(' . implode(' OR ', array_map('kw_token', $a['terkait_pemicu'])) . ') ('
            . implode(' OR ', array_map('kw_token', $a['terkait_konteks'])) . ') '
            . ($neg ? implode(' ', $neg) . ' ' : '') . '-is:retweet';
    }
    return $q;
}

/** Sisa karakter tiap query terhadap batas X (512). */
function kw_query_room(?array $active = null): array {
    $out = [];
    foreach (['utama', 'terkait'] as $t) {
        $q = kw_build_queries($active)[$t] ?? '';
        $out[$t] = ['len' => mb_strlen($q), 'left' => X_QUERY_MAX - mb_strlen($q), 'query' => $q];
    }
    return $out;
}

function kw_find(string $term): ?array {
    $s = db()->prepare('SELECT * FROM keywords WHERE term_norm = ?');
    $s->execute([kw_norm($term)]);
    return $s->fetch() ?: null;
}

/**
 * Member mengusulkan kata. Hanya menyimpan ke antrean 'menunggu' + satu pesan singkat ke grup.
 * TIDAK ada pemanggilan X API di sini. Mengembalikan [ok, pesan].
 */
function kw_propose(string $term, string $grp, string $reason, string $by): array {
    $term = trim(preg_replace('/\s+/u', ' ', $term));
    if (!isset(KW_GROUP_LABEL[$grp])) return [false, 'Kelompok tidak dikenal.'];
    if ($e = kw_invalid($term)) return [false, $e];
    $ex = kw_find($term);
    if ($ex && $ex['status'] !== 'ditolak') return [false, "Kata \"$term\" sudah ada (status: " . KW_STATUS_LABEL[$ex['status']] . ').'];
    $reason = mb_substr(trim($reason), 0, 500);
    if ($ex) {   // pernah ditolak → boleh diusulkan lagi
        db()->prepare("UPDATE keywords SET term = ?, grp = ?, status = 'menunggu', proposed_by = ?, reason = ?, proposed_at = ?, decided_by = NULL, decided_at = NULL, decision_note = NULL WHERE id = ?")
            ->execute([$term, $grp, $by, $reason, now_utc(), $ex['id']]);
        $id = (int)$ex['id'];
    } else {
        db()->prepare("INSERT INTO keywords (term, term_norm, grp, status, proposed_by, reason, proposed_at) VALUES (?, ?, ?, 'menunggu', ?, ?, ?)")
            ->execute([$term, kw_norm($term), $grp, $by, $reason, now_utc()]);
        $id = (int)db()->lastInsertId();
    }
    log_activity($by, 'kata_usul', "kata:$id", "$term (" . KW_GROUP_LABEL[$grp] . ')' . ($reason !== '' ? " · alasan: $reason" : ''));
    try {
        require_once __DIR__ . '/telegram.php';
        $shown = term_hidden($term) ? '(kata disamarkan)' : '<b>' . h($term) . '</b>';
        tg_text("💡 Usulan kata kunci baru: $shown · " . h(KW_GROUP_LABEL[$grp]) . "\nOleh " . h($by) . ". Belum dipakai mencari sampai disetujui koordinator.\n"
            . h(dash_url('keywords.php#menunggu')));
    } catch (Throwable $e) { error_log('Notif usulan kata: ' . $e->getMessage()); }
    return [true, "Usulan \"$term\" masuk antrean. Koordinator akan menyetujui atau menolaknya."];
}

/** Koordinator menyetujui. Ditolak dengan pesan jelas kalau query jadi terlalu panjang atau kata sudah aktif. */
function kw_approve(int $id, string $by): array {
    $s = db()->prepare('SELECT * FROM keywords WHERE id = ?'); $s->execute([$id]); $k = $s->fetch();
    if (!$k) return [false, 'Kata tidak ditemukan.'];
    if ($k['status'] === 'aktif') return [false, "Kata \"{$k['term']}\" sudah aktif."];
    if ($e = kw_invalid($k['term'])) return [false, $e];
    $active = kw_active();
    foreach ($active as $list) foreach ($list as $t) if (kw_norm($t) === $k['term_norm']) return [false, "Kata \"{$k['term']}\" sudah ada."];
    $sim = $active; $sim[$k['grp']][] = $k['term'];
    foreach (kw_build_queries($sim) as $topic => $q) {
        if ($p = x_query_problem($q)) {
            return [false, "Tidak bisa disetujui: query " . ($topic === 'utama' ? 'Utama' : 'Terkait') . " akan menjadi " . mb_strlen($q)
                . " karakter, melewati batas X " . X_QUERY_MAX . " karakter. Nonaktifkan kata lain dulu atau pilih kata yang lebih pendek."];
        }
    }
    db()->prepare("UPDATE keywords SET status = 'aktif', decided_by = ?, decided_at = ? WHERE id = ?")->execute([$by, now_utc(), $id]);
    log_activity($by, 'kata_setuju', "kata:$id", $k['term'] . ' (' . KW_GROUP_LABEL[$k['grp']] . ')');
    return [true, "\"{$k['term']}\" disetujui. Dipakai mulai siklus cron berikutnya, hanya untuk post baru."];
}

function kw_set_status(int $id, string $status, string $by, string $note = ''): array {
    if (!in_array($status, ['ditolak', 'nonaktif'], true)) return [false, 'Status tidak dikenal.'];
    $s = db()->prepare('SELECT * FROM keywords WHERE id = ?'); $s->execute([$id]); $k = $s->fetch();
    if (!$k) return [false, 'Kata tidak ditemukan.'];
    if ($status === 'ditolak' && $k['status'] !== 'menunggu') return [false, 'Hanya usulan yang menunggu yang bisa ditolak.'];
    if ($status === 'nonaktif' && $k['status'] !== 'aktif') return [false, 'Hanya kata aktif yang bisa dinonaktifkan.'];
    db()->prepare('UPDATE keywords SET status = ?, decided_by = ?, decided_at = ?, decision_note = ? WHERE id = ?')
        ->execute([$status, $by, now_utc(), mb_substr($note, 0, 500) ?: null, $id]);
    log_activity($by, $status === 'ditolak' ? 'kata_tolak' : 'kata_nonaktif', "kata:$id", $k['term'] . ($note !== '' ? " · $note" : ''));
    return [true, "\"{$k['term']}\" " . ($status === 'ditolak' ? 'ditolak.' : 'dinonaktifkan. Tidak dipakai lagi mulai siklus berikutnya.')];
}

/** Statistik kurasi per kata: temuan 7 & 30 hari dan persentase yang diabaikan (30 hari). */
function kw_stats(): array {
    $s = db()->prepare('SELECT matched, status, created_at FROM findings WHERE created_at >= ? AND matched IS NOT NULL');
    $s->execute([ago_utc(30 * 86400)]);
    $d7 = ago_utc(7 * 86400);
    $out = [];
    foreach ($s->fetchAll() as $r) {
        foreach (array_filter(array_map('trim', explode(',', (string)$r['matched']))) as $m) {
            $m = mb_strtolower($m);
            $out[$m] ??= ['d7' => 0, 'd30' => 0, 'ignored' => 0];
            $out[$m]['d30']++;
            if ($r['created_at'] >= $d7) $out[$m]['d7']++;
            if ($r['status'] === 'diabaikan') $out[$m]['ignored']++;
        }
    }
    return $out;
}

/** Statistik untuk satu kata (matched menyimpan kata dalam huruf kecil; frasa tanpa kutip). */
function kw_stat_for(array $stats, string $term): array {
    $st = $stats[mb_strtolower($term)] ?? ['d7' => 0, 'd30' => 0, 'ignored' => 0];
    $st['pct_ignored'] = $st['d30'] ? (int)round(100 * $st['ignored'] / $st['d30']) : null;
    // Kandidat dihapus: > 70% hasilnya diabaikan (minimal 5 temuan, supaya tidak bereaksi pada 1–2 post)
    $st['candidate_remove'] = $st['d30'] >= 5 && $st['ignored'] / $st['d30'] > 0.7;
    return $st;
}

/** Migrasi kata kunci v1 (config x_queries) → tabel keywords sebagai 'aktif'. Hanya kalau tabel masih kosong. */
function kw_seed_from_config(): int {
    if ((int)db()->query('SELECT COUNT(*) FROM keywords')->fetchColumn() > 0) return 0;
    $qs = (array)cfg('x_queries');
    $rows = [];
    foreach (query_terms((string)($qs['utama'] ?? '')) as $t) if (!str_starts_with($t, 'to:')) $rows[] = [$t, 'utama'];
    $groups = query_groups((string)($qs['terkait'] ?? ''));
    foreach ($groups[0] ?? [] as $t) $rows[] = [$t, 'terkait_pemicu'];
    foreach ($groups[1] ?? [] as $t) $rows[] = [$t, 'terkait_konteks'];
    $n = 0;
    $ins = db()->prepare("INSERT INTO keywords (term, term_norm, grp, status, proposed_by, reason, proposed_at, decided_by, decided_at) VALUES (?, ?, ?, 'aktif', 'migrasi v1', 'Kata kunci dari config.php v1', ?, 'migrasi v1', ?)");
    foreach ($rows as [$t, $g]) {
        if (kw_find($t)) continue;
        $ins->execute([$t, kw_norm($t), $g, now_utc(), now_utc()]);
        $n++;
    }
    return $n;
}
