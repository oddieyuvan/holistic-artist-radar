<?php
declare(strict_types=1);
// Potongan tampilan bersama untuk halaman dashboard (semua teks dari post / Claude selalu lewat h()).

function asset_url(string $file): string {
    $v = (int)@filemtime(APP_ROOT_DIR . '/public/assets/' . $file);
    return 'assets/' . $file . '?v=' . $v;
}
function css_link(): string {
    return '<link rel="stylesheet" href="' . asset_url('style.css') . '"><script src="' . asset_url('app.js') . '" defer></script>';
}

function page_start(string $title, string $bodyClass = ''): void {
    echo '<!doctype html><html lang="id"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">'
        . '<meta name="robots" content="noindex, nofollow"><title>' . h($title) . '</title>' . css_link() . app_head() . '</head><body'
        . ($bodyClass ? ' class="' . h($bodyClass) . '"' : '') . '>';
}

// ---------------------------------------------------------------------
// Ikon garis (24×24, stroke currentColor). Dibuat sendiri, gaya outline.
// ---------------------------------------------------------------------
const ICON_PATHS = [
    'radar'    => '<circle cx="12" cy="12" r="9"/><circle cx="12" cy="12" r="5"/><path d="M12 12 18.5 5.5"/><circle cx="12" cy="12" r="1" fill="currentColor"/>',
    'alert'    => '<path d="M10.3 3.9 2.4 17.6A2 2 0 0 0 4.1 20.6h15.8a2 2 0 0 0 1.7-3L13.7 3.9a2 2 0 0 0-3.4 0Z"/><path d="M12 9v4"/><path d="M12 17h.01"/>',
    'eye'      => '<path d="M2 12s3.6-7 10-7 10 7 10 7-3.6 7-10 7S2 12 2 12Z"/><circle cx="12" cy="12" r="3"/>',
    'check'    => '<path d="M20 6 9 17l-5-5"/>',
    'check2'   => '<circle cx="12" cy="12" r="9"/><path d="m8.5 12.5 2.5 2.5 5-5.5"/>',
    'x'        => '<path d="M18 6 6 18M6 6l12 12"/>',
    'slash'    => '<circle cx="12" cy="12" r="9"/><path d="m5.7 5.7 12.6 12.6"/>',
    'search'   => '<circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/>',
    'calendar' => '<rect x="3" y="4.5" width="18" height="16" rx="2.5"/><path d="M3 9.5h18M8 2.5v4M16 2.5v4"/>',
    'filter'   => '<path d="M3 5h18l-7 8.5V19l-4 2v-7.5L3 5Z"/>',
    'home'     => '<path d="M3 10.5 12 3l9 7.5"/><path d="M5 9v11h5v-6h4v6h5V9"/>',
    'key'      => '<circle cx="7.5" cy="15.5" r="4.5"/><path d="m10.7 12.3 9.8-9.8M17 6l3 3M14.5 8.5l2 2"/>',
    'sliders'  => '<path d="M4 6h10M18 6h2M4 12h4M12 12h8M4 18h12M20 18h0"/><circle cx="16" cy="6" r="2"/><circle cx="10" cy="12" r="2"/><circle cx="18" cy="18" r="2"/>',
    'users'    => '<circle cx="9" cy="8" r="3.5"/><path d="M2.5 20c0-3.6 2.9-6 6.5-6s6.5 2.4 6.5 6"/><path d="M16 4.6a3.5 3.5 0 0 1 0 6.8M18 14.3c2.1.7 3.5 2.8 3.5 5.7"/>',
    'scroll'   => '<path d="M8 3h11a2 2 0 0 1 2 2v1H10"/><path d="M19 6v13a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2v-1h11v1a2 2 0 0 0 2 2"/><path d="M8 3a2 2 0 0 0-2 2v13M10 10h6M10 14h6"/>',
    'download' => '<path d="M12 3v12M7 10l5 5 5-5"/><path d="M4 17v2a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2v-2"/>',
    'send'     => '<path d="M21.5 2.5 10.5 13.5"/><path d="M21.5 2.5 14.5 21.5l-4-8-8-4 19-7Z"/>',
    'link'     => '<path d="M10 14a4.5 4.5 0 0 0 6.4 0l3.2-3.2a4.5 4.5 0 0 0-6.4-6.4L11.5 6"/><path d="M14 10a4.5 4.5 0 0 0-6.4 0l-3.2 3.2a4.5 4.5 0 0 0 6.4 6.4l1.7-1.7"/>',
    'user'     => '<circle cx="12" cy="8" r="4"/><path d="M4 21c0-4.4 3.6-7 8-7s8 2.6 8 7"/>',
    'logout'   => '<path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><path d="m16 17 5-5-5-5M21 12H9"/>',
    'grid'     => '<rect x="3.5" y="3.5" width="7" height="7" rx="2"/><rect x="13.5" y="3.5" width="7" height="7" rx="2"/><rect x="3.5" y="13.5" width="7" height="7" rx="2"/><rect x="13.5" y="13.5" width="7" height="7" rx="2"/>',
    'back'     => '<path d="m15 18-6-6 6-6"/>',
    'next'     => '<path d="m9 18 6-6-6-6"/>',
    'out'      => '<path d="M7 17 17 7M8 7h9v9"/>',
    'heart'    => '<path d="M12 20s-7.5-4.6-9.2-9.3C1.7 7.6 3.8 4.5 7 4.5c2 0 3.5 1.1 5 3 1.5-1.9 3-3 5-3 3.2 0 5.3 3.1 4.2 6.2C19.5 15.4 12 20 12 20Z"/>',
    'repeat'   => '<path d="m17 2 4 4-4 4"/><path d="M3 11V9a3 3 0 0 1 3-3h15M7 22l-4-4 4-4"/><path d="M21 13v2a3 3 0 0 1-3 3H3"/>',
    'reply'    => '<path d="M21 11.5a8.5 8.5 0 0 1-12.6 7.4L3 20.5l1.6-5.2A8.5 8.5 0 1 1 21 11.5Z"/>',
    'quote'    => '<path d="M4 18v-5.5C4 8.4 6 6 9.5 5.5M14 18v-5.5c0-4.1 2-6.5 5.5-7"/><path d="M4 13h5v5H4zM14 13h5v5h-5z"/>',
    'pen'      => '<path d="M15.5 4.5 19.5 8.5 8 20H4v-4L15.5 4.5Z"/><path d="M13 7l4 4"/>',
    'more'     => '<circle cx="5" cy="12" r="1.6" fill="currentColor"/><circle cx="12" cy="12" r="1.6" fill="currentColor"/><circle cx="19" cy="12" r="1.6" fill="currentColor"/>',
    'note'     => '<path d="M5 3h10l4 4v14H5z"/><path d="M14 3v5h5M8.5 12.5h7M8.5 16.5h5"/>',
    'zap'      => '<path d="M13 2 4 14h7l-1 8 9-12h-7l1-8Z"/>',
    'sparkle'  => '<path d="M12 3c.6 4.2 2.8 6.4 7 7-4.2.6-6.4 2.8-7 7-.6-4.2-2.8-6.4-7-7 4.2-.6 6.4-2.8 7-7Z"/><path d="M19 15.5c.2 1.4.9 2.1 2.3 2.3-1.4.2-2.1.9-2.3 2.3-.2-1.4-.9-2.1-2.3-2.3 1.4-.2 2.1-.9 2.3-2.3Z"/>',
    'inbox'    => '<path d="M3 13h5l1.5 3h5L16 13h5"/><path d="M5.5 5h13L21 13v6a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-6l2.5-8Z"/>',
    'list'     => '<path d="M8 6h13M8 12h13M8 18h13"/><circle cx="3.5" cy="6" r="1" fill="currentColor"/><circle cx="3.5" cy="12" r="1" fill="currentColor"/><circle cx="3.5" cy="18" r="1" fill="currentColor"/>',
    'done'     => '<path d="M3 12.5 7.5 17 17 7.5"/><path d="m11.5 15.5 1.5 1.5L22.5 7.5"/>',
    'clock'    => '<circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/>',
    'megaphone'=> '<path d="M3 10v4a1 1 0 0 0 1 1h2l5 4V5L6 9H4a1 1 0 0 0-1 1Z"/><path d="M15.5 8.5a5 5 0 0 1 0 7M18.5 5.5a9 9 0 0 1 0 13"/>',
    'flag'     => '<path d="M4 22V4"/><path d="M4 4h12l-2 4 2 4H4"/>',
    'scale'    => '<path d="M12 3v18M7 21h10M5 7h14"/><path d="M5 7 2 14a3 3 0 0 0 6 0L5 7ZM19 7l-3 7a3 3 0 0 0 6 0l-3-7Z"/>',
    'mute'     => '<path d="M11 5 6 9H3v6h3l5 4V5Z"/><path d="m16 9 6 6M22 9l-6 6"/>',
    'trash'    => '<path d="M3 6h18M8 6V4h8v2M6 6l1 15h10l1-15"/><path d="M10 11v6M14 11v6"/>',
    'minus'    => '<circle cx="12" cy="12" r="9"/><path d="M8 12h8"/>',
    'help'     => '<circle cx="12" cy="12" r="9"/><path d="M9.5 9.5a2.5 2.5 0 1 1 3.5 2.3c-.6.3-1 .9-1 1.6v.6"/><path d="M12 17h.01"/>',
    'layers'   => '<path d="m12 3 9 5-9 5-9-5 9-5Z"/><path d="m3 13 9 5 9-5"/>',
    'undo'     => '<path d="M9 14 4 9l5-5"/><path d="M4 9h11a5 5 0 0 1 0 10h-3"/>',
    'pin'      => '<path d="M12 21s-7-6.1-7-11.5a7 7 0 0 1 14 0C19 14.9 12 21 12 21Z"/><circle cx="12" cy="9.5" r="2.5"/>',
    'archive'  => '<rect x="3" y="4" width="18" height="5" rx="1.5"/><path d="M5 9v10a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V9"/><path d="M10 13h4"/>',
    'lock'     => '<rect x="4.5" y="10.5" width="15" height="10" rx="2.5"/><path d="M8 10.5V7.5a4 4 0 0 1 8 0v3"/>',
    'dollar'   => '<circle cx="12" cy="12" r="9"/><path d="M15 9c-.5-1.2-1.7-2-3-2-1.7 0-3 1-3 2.5s1.3 2 3 2.5 3 1 3 2.5-1.3 2.5-3 2.5c-1.3 0-2.5-.8-3-2M12 5.5v1.5M12 17v1.5"/>',
];

/** Ikon SVG inline. */
function icon(string $name, int $size = 20, string $class = ''): string {
    $p = ICON_PATHS[$name] ?? ICON_PATHS['help'];
    return '<svg class="ic' . ($class ? ' ' . h($class) : '') . '" width="' . $size . '" height="' . $size . '" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">' . $p . '</svg>';
}

/** Logo X (huruf X putih). */
function x_logo_svg(int $size = 16): string {
    return '<svg class="x-logo" width="' . $size . '" height="' . $size . '" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path fill="currentColor" d="M17.8 2.5h3.2l-7 8 8.2 11h-6.4l-5-6.6-5.8 6.6H1.8l7.5-8.6L1.4 2.5H8l4.6 6.1 5.2-6.1Zm-1.1 17h1.8L7.4 4.4H5.5l11.2 15.1Z"/></svg>';
}

// ---------------------------------------------------------------------
// Room: halaman berisi satu kelompok temuan (dibuka dari kartu angka).
// ---------------------------------------------------------------------
const ROOMS = [
    '24jam'     => ['title' => 'Temuan 24 jam',          'icon' => 'radar', 'tone' => 'accent', 'desc' => 'Semua temuan yang masuk dalam 24 jam terakhir.'],
    'merah'     => ['title' => 'Merah belum ditangani',  'icon' => 'alert', 'tone' => 'red',    'desc' => 'Temuan merah yang belum ditangani atau diabaikan.'],
    'perlu'     => ['title' => 'Perlu ditinjau',         'icon' => 'eye',   'tone' => 'warn',   'desc' => 'Temuan baru yang belum ditinjau siapa pun.'],
    'ditangani' => ['title' => 'Ditangani 24 jam',       'icon' => 'check2','tone' => 'ok',     'desc' => 'Temuan yang ditandai ditangani dalam 24 jam terakhir.'],
];

/** [where SQL, args, order SQL] untuk satu room. */
function room_where(string $k): array {
    switch ($k) {
        case '24jam':     return ['created_at >= ?', [ago_utc(86400)], 'created_at DESC, tweet_id DESC'];
        case 'merah':     return ["status IN ('baru','ditinjau') AND color = 'merah'", [], 'created_at DESC, tweet_id DESC'];
        case 'perlu':     return ["status = 'baru'", [], 'created_at DESC, tweet_id DESC'];
        case 'ditangani': return ["status = 'ditangani' AND status_at >= ?", [ago_utc(86400)], 'status_at DESC, tweet_id DESC'];
    }
    throw new InvalidArgumentException('room');
}
function room_count(string $k): int {
    [$w, $a] = room_where($k);
    $s = db()->prepare("SELECT COUNT(*) FROM findings WHERE $w");
    $s->execute($a);
    return (int)$s->fetchColumn();
}

/** Empat kartu angka (bisa diklik → room). */
function kpi_cards(?string $current = null): string {
    $o = '<div class="kpis' . ($current ? ' compact' : '') . '">';
    foreach (ROOMS as $k => $r) {
        $on = $current === $k;
        $o .= '<a class="kpi t-' . $r['tone'] . ($on ? ' on' : '') . '" href="room.php?k=' . $k . '"' . ($on ? ' aria-current="page"' : '') . '>'
            . '<span class="kpi-ic">' . icon($r['icon'], 20) . '</span>'
            . '<span class="kpi-lbl">' . h($r['title']) . '</span>'
            . '<b class="kpi-n" data-room="' . $k . '">' . room_count($k) . '</b>'
            . '<span class="kpi-go">' . icon('next', 16) . '</span></a>';
    }
    return $o . '</div>';
}

/** Chip status pemantauan + biaya. */
function status_chips(): string {
    require_once __DIR__ . '/x_api.php';
    require_once __DIR__ . '/claude.php';
    $last = db()->query("SELECT ran_at, ok, error FROM fetch_log ORDER BY id DESC LIMIT 1")->fetch();
    $healthy = $last && $last['ok'] && (time() - strtotime($last['ran_at'] . ' UTC')) < 15 * 60;
    $lastMin = $last ? (int)floor((time() - strtotime($last['ran_at'] . ' UTC')) / 60) : null;
    $budgetStop = $last && !$last['ok'] && str_starts_with((string)$last['error'], 'Batas biaya');
    $cost = usage_cost_this_month();
    $xb = (float)cfg('monthly_budget_usd');
    $cc = claude_month_cost(); $cb = claude_budget();
    $bar = fn(float $v, float $max) => '<i class="mini-bar"><i style="width:' . ($max > 0 ? min(100, round($v / $max * 100)) : 0) . '%"></i></i>';
    return '<div class="chips">'
        . '<span class="live ' . ($healthy ? 'ok' : 'bad') . '"' . ((!$healthy && $last && $last['error']) ? ' title="' . h($last['error']) . '"' : '') . '>'
        . '<span class="pulse"></span>' . ($healthy ? 'Aktif' : ($budgetStop ? 'Berhenti: batas biaya' : ($last ? 'Terganggu' : 'Belum pernah jalan')))
        . ($lastMin !== null ? '<span class="chip-sub">dicek ' . $lastMin . ' mnt lalu</span>' : '') . '</span>'
        . '<span class="chip">' . x_logo_svg(13) . '<span>API</span><b>$' . number_format($cost, 2) . '</b><span class="chip-sub">/ $' . h(rtrim(rtrim(number_format($xb, 2), '0'), '.')) . '</span>' . $bar($cost, $xb) . '</span>'
        . '<span class="chip">' . icon('sparkle', 15) . '<span>Claude</span><b>$' . number_format($cc, 2) . '</b><span class="chip-sub">/ $' . number_format($cb, 2) . '</span>' . $bar($cc, $cb) . '</span>'
        . '</div>';
}

/** Link undangan grup Telegram dari config (hanya https://t.me/...). */
function tg_invite_url(): string {
    $u = trim((string)(cfg('tg_invite_url') ?? ''));
    return preg_match('~^https://t\.me/[A-Za-z0-9_+/-]{2,100}$~', $u) ? $u : '';
}

/** Logo Telegram (lingkaran + pesawat kertas) sebagai SVG inline. */
function tg_logo_svg(int $size = 26): string {
    return '<svg class="tg-logo" width="' . $size . '" height="' . $size . '" viewBox="0 0 240 240" aria-hidden="true" focusable="false">'
        . '<circle cx="120" cy="120" r="120" fill="#2AABEE"/>'
        . '<path fill="#fff" d="M54.3 118.8c35-15.2 58.3-25.3 70-30.2 33.3-13.9 40.3-16.3 44.8-16.4 1 0 3.2.2 4.7 1.4 1.2 1 1.5 2.3 1.7 3.3.2 1 .4 3.1.2 4.7-1.8 19-9.6 65.1-13.6 86.3-1.7 9-5 12-8.2 12.3-7 .6-12.3-4.6-19-9-10.6-6.9-16.5-11.2-26.8-18-11.9-7.8-4.2-12.1 2.6-19.1 1.8-1.8 32.5-29.8 33.1-32.3.1-.3.1-1.5-.6-2.1-.7-.6-1.7-.4-2.5-.2-1.1.2-17.8 11.3-50.3 33.3-4.8 3.3-9.1 4.9-13 4.8-4.3-.1-12.5-2.4-18.6-4.4-7.5-2.4-13.5-3.7-12.9-7.9.3-2.2 3.3-4.4 8.9-6.7z"/></svg>';
}

/** Tombol "Gabung grup Telegram" (hanya untuk yang sudah login, hanya kalau tg_invite_url diisi). */
function tg_join_button(string $extraClass = ''): string {
    $u = tg_invite_url();
    if ($u === '') return '';
    return '<a class="tg-join ' . h($extraClass) . '" href="' . h($u) . '" target="_blank" rel="noopener noreferrer">'
        . tg_logo_svg() . '<span>Gabung grup Telegram</span></a>';
}

/** Satu kotak fitur di menu "Semua Fitur". */
function menu_tile(string $href, string $icon, string $label, bool $on = false, string $badge = '', string $extra = ''): string {
    return '<a class="tile' . ($on ? ' on' : '') . '" href="' . h($href) . '"' . ($on ? ' aria-current="page"' : '') . $extra . '>'
        . '<span class="tile-ic">' . icon($icon, 26) . '</span><span class="tile-lbl">' . h($label) . '</span>'
        . ($badge !== '' ? '<span class="tile-badge">' . h($badge) . '</span>' : '') . '</a>';
}
/** Satu seksi menu. $tiles = HTML hasil menu_tile(). */
function menu_section(string $title, string $tiles, string $class = ''): string {
    return '<section class="msec ' . h($class) . '"><h3>' . h($title) . '</h3><div class="tiles">' . $tiles . '</div></section>';
}

/** Header + Menu "Semua Fitur". $extra = HTML seksi tambahan (filter dashboard). */
function app_header(string $subtitle, string $extra = ''): void {
    $u = current_user();
    $k = is_koordinator();
    $self = basename($_SERVER['SCRIPT_NAME'] ?? 'index.php');
    $room = $self === 'room.php' && is_string($_GET['k'] ?? null) ? $_GET['k'] : '';
    $pendingKw = $k ? (int)db()->query("SELECT COUNT(*) FROM keywords WHERE status = 'menunggu'")->fetchColumn() : 0;
    $redN = room_count('merah');
    $perluN = room_count('perlu');
    $goneN = (int)db()->query("SELECT COUNT(*) FROM findings WHERE archived_at IS NOT NULL AND post_state = 'dihapus'")->fetchColumn();

    $pages = menu_tile('./', 'home', 'Dashboard', $self === 'index.php')
        . menu_tile('room.php?k=merah', 'alert', 'Merah', $room === 'merah', $redN ? (string)$redN : '')
        . menu_tile('room.php?k=perlu', 'eye', 'Perlu ditinjau', $room === 'perlu', $perluN ? (string)$perluN : '')
        . menu_tile('room.php?k=24jam', 'radar', 'Temuan 24 jam', $room === '24jam')
        . menu_tile('room.php?k=ditangani', 'check2', 'Ditangani', $room === 'ditangani')
        . menu_tile('arsip.php', 'archive', 'Arsip bukti', $self === 'arsip.php', $goneN ? $goneN . ' dihapus' : '')
        . menu_tile('keywords.php', 'key', 'Kata kunci', $self === 'keywords.php', $pendingKw ? $pendingKw . ' baru' : '');
    $admin = $k ? menu_section('Koordinator',
        menu_tile('rules.php', 'sliders', 'Aturan warna', $self === 'rules.php')
        . menu_tile('users.php', 'users', 'Kelola member', $self === 'users.php')
        . menu_tile('log.php', 'scroll', 'Log aktivitas', $self === 'log.php')
        . menu_tile('export.php', 'download', 'Ekspor draf', $self === 'export.php'), 'admin-area') : '';
    $tgUrl = tg_invite_url();
    $tg = ($tgUrl !== '' ? menu_tile($tgUrl, 'send', 'Grup Telegram', false, '', ' target="_blank" rel="noopener noreferrer"') : '')
        . menu_tile('akun.php', 'link', 'Tautkan Telegram', $self === 'akun.php', !empty($u['tg_user_id']) ? '✓' : '');
    ?>
<header class="top">
  <div class="top-row">
    <a class="brand" href="./">
      <img class="logo" src="assets/icons/icon-192.png" width="42" height="42" alt="">
      <div><strong><?= h(app_name()) ?></strong><span><?= h($subtitle) ?></span></div>
    </a>
    <div class="top-act">
      <a class="round-btn" href="room.php?k=merah" aria-label="Merah belum ditangani (<?= $redN ?>)" title="Merah belum ditangani"><?= icon('alert', 21) ?><?= $redN ? '<span class="dot-n">' . ($redN > 99 ? '99+' : $redN) . '</span>' : '' ?></a>
      <details class="menu">
        <summary class="round-btn accent" aria-label="Buka menu semua fitur" title="Semua fitur"><?= icon('grid', 21) ?></summary>
        <div class="menu-panel" role="dialog" aria-label="Semua fitur">
          <div class="menu-inner">
            <div class="menu-head">
              <button type="button" class="round-btn" data-close-menu aria-label="Tutup menu"><?= icon('back', 22) ?></button>
              <img class="logo sm" src="assets/icons/icon-192.png" width="32" height="32" alt=""><span class="menu-brand"><?= h(app_name()) ?></span>
            </div>
            <h2 class="menu-title">Semua Fitur</h2>
            <?= menu_section('Halaman', $pages) ?>
            <?= $extra ?>
            <?= $admin ?>
            <?= menu_section('Telegram', $tg) ?>
            <section class="msec"><h3>Akun</h3>
              <div class="acct"><span class="acct-ic"><?= icon('user', 22) ?></span>
                <div><strong><?= h($u['name'] ?: $u['email']) ?></strong><span><?= h($u['email']) ?> · <?= h(ROLE_LABEL[$u['role']] ?? $u['role']) ?></span></div>
                <a class="btn-ghost sm" href="logout.php"><?= icon('logout', 18) ?><span>Keluar</span></a></div>
            </section>
          </div>
        </div>
      </details>
    </div>
  </div>
</header>
<nav class="bottom-nav" aria-label="Navigasi cepat">
  <a href="./"<?= $self === 'index.php' ? ' class="on"' : '' ?>><?= icon('home', 22) ?><span>Beranda</span></a>
  <a href="room.php?k=merah"<?= $room === 'merah' ? ' class="on"' : '' ?>><?= icon('alert', 22) ?><span>Merah</span><?= $redN ? '<em>' . ($redN > 99 ? '99+' : $redN) . '</em>' : '' ?></a>
  <a href="room.php?k=perlu"<?= $room === 'perlu' ? ' class="on"' : '' ?>><?= icon('eye', 22) ?><span>Tinjau</span></a>
  <a href="keywords.php"<?= $self === 'keywords.php' ? ' class="on"' : '' ?>><?= icon('key', 22) ?><span>Kata kunci</span></a>
  <button type="button" data-open-menu><?= icon('grid', 22) ?><span>Menu</span></button>
</nav>
<?php
}

function color_badge(string $c, string $source = ''): string {
    return '<span class="cbadge c-' . h($c) . '"><i class="cdot-i"></i>' . COLOR_LABEL[$c] . ($source === 'manual' ? ' · manual' : '') . '</span>';
}
const STATUS_ICON = ['baru' => 'sparkle', 'ditinjau' => 'eye', 'ditangani' => 'check', 'diabaikan' => 'slash'];
function status_badge(string $st): string {
    return '<span class="badge b-' . h($st) . '">' . icon(STATUS_ICON[$st] ?? 'help', 13) . STATUS_LABEL[$st] . '</span>';
}

/** Keterangan arti warna (bagian atas dashboard). */
function color_legend(): string {
    $items = [
        'merah'  => ['alert', 'Merah', 'Tuduhan serius · langsung ke grup'],
        'kuning' => ['eye', 'Kuning', 'Mulai waspada · ringkasan per jam'],
        'biasa'  => ['minus', 'Biasa', 'Netral · dashboard & rangkuman harian'],
    ];
    $o = '<div class="legend" role="note" aria-label="Arti warna">';
    foreach ($items as $c => [$ic, $t, $d]) {
        $o .= '<div class="lg c-' . $c . '"><span class="lg-ic">' . icon($ic, 18) . '</span><div><b>' . $t . '</b><span>' . $d . '</span></div></div>';
    }
    return $o . '</div>';
}

/** Form tombol kecil POST ke action.php (CSRF). */
function action_form(string $id, string $back, string $inner, string $class = ''): string {
    return '<form method="post" action="action.php" class="' . h($class) . '"><input type="hidden" name="csrf" value="' . h(csrf_token()) . '">'
        . '<input type="hidden" name="id" value="' . h($id) . '"><input type="hidden" name="back" value="' . h($back) . '">' . $inner . '</form>';
}

/** Angka ringkas: 1234 → 1,2 rb. */
function num_short(int $n): string {
    if ($n >= 1000000) return rtrim(rtrim(number_format($n / 1000000, 1, ',', ''), '0'), ',') . ' jt';
    if ($n >= 10000) return (string)round($n / 1000) . ' rb';
    if ($n >= 1000) return rtrim(rtrim(number_format($n / 1000, 1, ',', ''), '0'), ',') . ' rb';
    return (string)$n;
}

/** Card satu temuan (dashboard, room & detail). */
function finding_card(array $f, string $back, bool $detail = false): string {
    $t = to_local($f['created_at'])->format('d M, H.i') . ' WIB';
    $st = finding_story($f);
    $id = (string)$f['tweet_id'];
    $color = $f['color'] ?? 'biasa';
    $stats = [['heart', 'like_count', 'suka'], ['repeat', 'repost_count', 'repost'], ['reply', 'reply_count', 'balasan'], ['quote', 'quote_count', 'kutipan']];
    ob_start(); ?>
<article class="card c-<?= h($color) ?>" id="f<?= h($id) ?>" data-id="<?= h($id) ?>" data-status="<?= h($f['status']) ?>" data-color="<?= h($color) ?>">
  <header>
    <?php if ($f['author_avatar']): ?><img class="avatar" src="<?= h($f['author_avatar']) ?>" alt="" loading="lazy" referrerpolicy="no-referrer" onerror="this.style.visibility='hidden'"><?php else: ?><span class="avatar"></span><?php endif; ?>
    <div class="who"><strong><?= h($st['headline']) ?></strong><span><?= h(name_label($f['author_name'])) ?> · <?= $t ?></span></div>
    <?= status_badge($f['status']) ?>
  </header>
  <div class="cline"><?= color_badge($color, (string)($f['color_source'] ?? '')) ?>
    <?php if (!empty($f['color_reason'])): ?><span class="creason">karena: <?= h((string)$f['color_reason']) ?></span><?php endif; ?>
    <?php if (($f['color_source'] ?? '') === 'manual' && !empty($f['color_by'])): ?><span class="creason">diubah oleh <?= h((string)$f['color_by']) ?></span><?php endif; ?>
    <?php if (in_array($f['post_state'] ?? null, ['dihapus', 'tidak_tersedia'], true)): ?><a class="pstate ps-<?= h($f['post_state']) ?>" href="detail.php?id=<?= h(rawurlencode($id)) ?>#arsip" title="<?= h((string)($f['post_state_note'] ?? '')) ?>"><?= icon($f['post_state'] === 'dihapus' ? 'trash' : 'lock', 13) ?><?= $f['post_state'] === 'dihapus' ? 'Sudah dihapus · bukti diarsip' : 'Tidak tersedia · bukti diarsip' ?></a><?php endif; ?>
  </div>
  <?php if ($st['mentions']): ?><p class="mentions">Ikut disebut: <?= h(implode(', ', $st['mentions'])) ?></p><?php endif; ?>
  <p class="label"><?= h($st['body_label']) ?></p>
  <p class="text post-body"><?= nl2br(h($st['body'])) ?></p>
  <?php if ($f['media_url']): ?><img class="media" src="<?= h($f['media_url']) ?>" alt="Gambar dari post" loading="lazy" referrerpolicy="no-referrer" onerror="this.remove()"><?php endif; ?>
  <?php if ($st['parent_label']): ?>
    <div class="quote"><span><?= h(trim(preg_replace('/^\S+\s/u', '', $st['parent_label']))) ?></span><span class="post-body"><?= nl2br(h($detail ? (string)$f['parent_text'] : cut((string)$f['parent_text'], 280))) ?></span></div>
  <?php endif; ?>
  <?php $md = matched_display($f['matched'] ?? null); if (($f['topic'] ?? 'utama') === 'terkait' || $md): ?>
    <div class="tags"><?php if (($f['topic'] ?? '') === 'terkait'): ?><span class="tag t-terkait">Terkait</span><?php endif; ?>
      <?php foreach (array_filter(explode(', ', (string)$md)) as $m): ?><span class="tag"><?= h($m) ?></span><?php endforeach; ?></div>
  <?php endif; ?>
  <div class="meta">
    <div class="stats"><?php foreach ($stats as [$ic, $col, $lbl]): $n = (int)$f[$col]; ?><span class="stat<?= $n > 0 ? ' has' : '' ?> s-<?= $ic ?>" title="<?= $n ?> <?= $lbl ?>"><?= icon($ic, 16) ?><b><?= num_short($n) ?></b><span class="sr"> <?= $lbl ?></span></span><?php endforeach; ?></div>
    <a class="xbtn" href="<?= h(post_url($id)) ?>" target="_blank" rel="noopener" title="Buka post di X"><?= x_logo_svg(14) ?><span>Buka</span><?= icon('out', 14) ?></a>
  </div>
  <?php if ($f['pic'] || $f['note'] || !empty($f['tindakan'])): ?>
    <div class="pic">
      <?php if ($f['pic']): ?><span><?= icon('user', 14) ?><?= h($f['pic']) ?></span><?php endif; ?>
      <?php if (!empty($f['tindakan'])): ?><span><?= icon('flag', 14) ?><?= h(TINDAKAN_LABEL[$f['tindakan']] ?? '') ?><?= !empty($f['hasil']) ? ' → ' . h(HASIL_LABEL[$f['hasil']] ?? '') : '' ?></span><?php endif; ?>
      <?php if ($f['note']): ?><span class="pic-note"><?= icon('note', 14) ?><?= h($f['note']) ?></span><?php endif; ?>
    </div>
  <?php endif; ?>
  <?php
    // Status (ikon) + warna (titik) dalam satu baris
    $sb = '<div class="seg seg-status" role="group" aria-label="Status">';
    foreach (['ditinjau' => ['eye', 'Ditinjau'], 'ditangani' => ['check', 'Ditangani'], 'diabaikan' => ['slash', 'Abaikan']] as $sv => [$ic, $sl]) {
        $on = $f['status'] === $sv;
        $sb .= '<button name="status" value="' . $sv . '" class="sbtn s-' . $sv . ($on ? ' cur' : '') . '" aria-pressed="' . ($on ? 'true' : 'false') . '" title="' . $sl . '" aria-label="' . $sl . '">' . icon($ic, 18) . '<span>' . $sl . '</span></button>';
    }
    $sb .= '</div><div class="seg seg-color" role="group" aria-label="Warna">';
    foreach (COLOR_LABEL as $cv => $cl) {
        $on = $color === $cv;
        $sb .= '<button name="color" value="' . $cv . '" class="cbtn cb-' . $cv . ($on ? ' cur' : '') . '" aria-pressed="' . ($on ? 'true' : 'false') . '" title="Jadikan ' . $cl . '" aria-label="Jadikan ' . $cl . '"><i></i></button>';
    }
    $sb .= '</div>';
    echo action_form($id, $back, $sb, 'tbar');
    $dis = claude_disabled_reason();
  ?>
  <div class="tools">
    <form method="post" action="draft.php" class="draft-btn"><input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>"><input type="hidden" name="act" value="buat"><input type="hidden" name="id" value="<?= h($id) ?>">
      <button class="tool"<?= $dis ? ' disabled title="' . h($dis) . '"' : ' title="Buat draf respons dengan Claude"' ?>><?= icon('pen', 17) ?><span>Draf</span></button></form>
    <?php if (!$detail): ?><a class="tool" href="detail.php?id=<?= h(rawurlencode($id)) ?>" title="Detail &amp; tindakan"><?= icon('more', 17) ?><span>Detail</span></a><?php endif; ?>
    <button type="button" class="tool" data-note-toggle aria-expanded="false" title="Catatan"><?= icon('note', 17) ?><span>Catatan</span></button>
  </div>
  <div class="note-box" hidden>
    <?= action_form($id, $back, '<textarea name="note" rows="2" maxlength="1000" aria-label="Catatan" placeholder="Tulis catatan untuk tim…">' . h($f['note'] ?? '') . '</textarea><button class="btn-primary sm">Simpan catatan</button>') ?>
  </div>
</article>
<?php return (string)ob_get_clean();
}

/** Baris ringkas (hari sebelumnya) dengan penanda warna. */
function finding_row(array $f, string $back): string {
    $color = $f['color'] ?? 'biasa';
    return '<details class="row c-' . h($color) . '" id="r' . h($f['tweet_id']) . '" data-id="' . h($f['tweet_id']) . '"><summary>'
        . '<span class="cdot c-' . h($color) . '" title="' . COLOR_LABEL[$color] . '"><i class="cdot-i"></i><span class="sr">' . COLOR_LABEL[$color] . '</span></span>'
        . ($f['author_avatar'] ? '<img class="avatar sm" src="' . h($f['author_avatar']) . '" alt="" loading="lazy" referrerpolicy="no-referrer" onerror="this.style.visibility=\'hidden\'">' : '<span class="avatar sm"></span>')
        . '<span class="row-main"><span class="row-meta">' . h(handle_label($f['author_username'])) . ' · ' . to_local($f['created_at'])->format('H.i') . ' · ' . KIND_LABEL[$f['kind']]
        . (($f['topic'] ?? '') === 'terkait' ? ' · Terkait' : '') . '</span><span class="row-text post-body">' . h(cut($f['text'], 140)) . '</span></span>'
        . status_badge($f['status']) . icon('next', 16, 'row-go') . '</summary>' . finding_card($f, $back) . '</details>';
}
