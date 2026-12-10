<?php
// Membuat ikon Artist Radar (radar ungu) untuk app/home screen, favicon, dan logo header.
//   php tools/make_icons.php
// Hasil: public/assets/icons/*.png (semua ukuran digambar proporsional, lalu diperhalus 4x).
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }

function radar_icon(int $S, bool $bg = true): GdImage {
    $k = 4; $W = $S * $k; $c = $W / 2;
    $im = imagecreatetruecolor($W, $W);
    imagealphablending($im, false);
    imagefill($im, 0, 0, imagecolorallocatealpha($im, 0, 0, 0, 127));
    imagealphablending($im, true);
    if ($bg) {
        // latar: ungu gelap dengan cahaya lembut di tengah
        for ($r = (int)($W * 0.75); $r > 0; $r -= max(2, (int)($W / 400))) {
            $t = min(1, $r / ($W * 0.62));
            imagefilledellipse($im, (int)$c, (int)$c, $r * 2, $r * 2, imagecolorallocate($im,
                (int)(0x13 + (0x34 - 0x13) * (1 - $t)), (int)(0x10 + (0x22 - 0x10) * (1 - $t)), (int)(0x1F + (0x5E - 0x1F) * (1 - $t))));
        }
    }
    $A = [0xA7, 0x8B, 0xFA];
    $R = $W * 0.36;
    // sapuan radar: makin terang mendekati garis
    for ($i = 0; $i < 70; $i++) {
        imagefilledarc($im, (int)$c, (int)$c, (int)($R * 2), (int)($R * 2), 260 + $i, 261 + $i,
            imagecolorallocatealpha($im, $A[0], $A[1], $A[2], 127 - (int)(85 * ($i / 70))), IMG_ARC_PIE);
    }
    // cincin (tebal proporsional)
    $ring = function (float $rr, float $w, int $alpha) use ($im, $c, $A) {
        $col = imagecolorallocatealpha($im, $A[0], $A[1], $A[2], $alpha);
        for ($d = -$w / 2; $d <= $w / 2; $d += 1) imageellipse($im, (int)$c, (int)$c, (int)(($rr + $d) * 2), (int)(($rr + $d) * 2), $col);
    };
    $ring($R, $W * 0.022, 0);
    $ring($R * 0.64, $W * 0.014, 70);
    $ring($R * 0.30, $W * 0.014, 70);
    // garis sapuan
    $col = imagecolorallocate($im, 0xC4, 0xB5, 0xFD);
    imagesetthickness($im, (int)($W * 0.026));
    $a = deg2rad(330);
    imageline($im, (int)$c, (int)$c, (int)($c + cos($a) * $R * 0.98), (int)($c + sin($a) * $R * 0.98), $col);
    imagesetthickness($im, 1);
    imagefilledellipse($im, (int)$c, (int)$c, (int)($W * 0.06), (int)($W * 0.06), $col);
    // titik temuan
    $glow = imagecolorallocatealpha($im, $A[0], $A[1], $A[2], 60);
    $white = imagecolorallocate($im, 0xF5, 0xF3, 0xFF);
    foreach ([[300, 0.66, 1.0], [205, 0.52, 0.85], [25, 0.80, 0.85]] as [$d, $f, $sz]) {
        $x = (int)($c + cos(deg2rad($d)) * $R * $f); $y = (int)($c + sin(deg2rad($d)) * $R * $f);
        imagefilledellipse($im, $x, $y, (int)($W * 0.11 * $sz), (int)($W * 0.11 * $sz), $glow);
        imagefilledellipse($im, $x, $y, (int)($W * 0.055 * $sz), (int)($W * 0.055 * $sz), $white);
    }
    $out = imagecreatetruecolor($S, $S);
    imagealphablending($out, false); imagesavealpha($out, true);
    imagefill($out, 0, 0, imagecolorallocatealpha($out, 0, 0, 0, 127));
    imagecopyresampled($out, $im, 0, 0, 0, 0, $S, $S, $W, $W);
    return $out;
}

$dir = dirname(__DIR__) . '/public/assets/icons';
if (!is_dir($dir)) mkdir($dir, 0755, true);
foreach (['apple-touch-icon.png' => 180, 'icon-192.png' => 192, 'icon-512.png' => 512, 'favicon-32.png' => 32] as $n => $s) {
    imagepng(radar_icon($s), "$dir/$n", 9);
}
echo "Ikon dibuat di $dir\n";
