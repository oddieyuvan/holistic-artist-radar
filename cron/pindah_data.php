<?php
// Pindah data dari localhost (SQLite) ke server (MySQL), sekali saja saat pemasangan.
//   Di komputer lokal:  php cron/pindah_data.php ekspor  > radar-data.json
//   Di server:          php cron/pindah_data.php impor   < radar-data.json
// Yang dipindah: temuan + statusnya, daftar email (Akses), pemakaian X bulan ini, dan posisi pencarian (since_id),
// supaya server melanjutkan dari post terakhir tanpa membaca ulang (hemat kredit) dan tanpa notif ganda.
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
require_once __DIR__ . '/../src/bootstrap.php';

const PINDAH_TABEL = [
    'findings'      => 'tweet_id',
    'users'         => 'email',
    'usage_monthly' => 'month',
    'app_state'     => 'k',
];
// Hanya status pencarian yang dibawa; offset Telegram lokal, batas login per IP, dll. tidak.
function state_dibawa(string $k): bool { return (bool)preg_match('/^(since_id_|init_)/', $k) || in_array($k, ['budget_alert_month'], true); }

$mode = $argv[1] ?? '';
if ($mode === 'ekspor') {
    $out = ['dibuat' => now_utc(), 'tabel' => []];
    foreach (PINDAH_TABEL as $t => $pk) {
        $rows = db()->query("SELECT * FROM $t")->fetchAll();
        if ($t === 'app_state') $rows = array_values(array_filter($rows, fn($r) => state_dibawa((string)$r['k'])));
        $out['tabel'][$t] = $rows;
    }
    echo json_encode($out, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), "\n";
    fwrite(STDERR, implode(', ', array_map(fn($t) => "$t: " . count($out['tabel'][$t]), array_keys($out['tabel']))) . "\n");
    exit(0);
}
if ($mode === 'impor') {
    $data = json_decode((string)stream_get_contents(STDIN), true);
    if (!is_array($data['tabel'] ?? null)) { fwrite(STDERR, "Isi file bukan hasil ekspor.\n"); exit(1); }
    $pdo = db();
    $pdo->beginTransaction();
    try {
        foreach (PINDAH_TABEL as $t => $pk) {
            $n = 0;
            foreach ((array)($data['tabel'][$t] ?? []) as $row) {
                if ($t === 'app_state' && !state_dibawa((string)$row['k'])) continue;
                $cols = array_keys($row);
                foreach ($cols as $c) if (!preg_match('/^[a-z_]+$/', $c)) throw new RuntimeException("Kolom tidak dikenal: $c");
                $vals = array_values($row);
                // Sudah ada → perbarui; belum ada → tambah (aman dijalankan ulang)
                $set = implode(', ', array_map(fn($c) => "$c = ?", $cols));
                $u = $pdo->prepare("UPDATE $t SET $set WHERE $pk = ?");
                $u->execute([...$vals, $row[$pk]]);
                if ($u->rowCount() === 0) {
                    $pdo->prepare("INSERT INTO $t (" . implode(', ', $cols) . ') VALUES (' . implode(', ', array_fill(0, count($cols), '?')) . ')')->execute($vals);
                }
                $n++;
            }
            echo "$t: $n baris\n";
        }
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        fwrite(STDERR, 'Gagal, tidak ada yang diubah: ' . $e->getMessage() . "\n");
        exit(1);
    }
    exit(0);
}
fwrite(STDERR, "Pakai: php cron/pindah_data.php ekspor > radar-data.json   |   php cron/pindah_data.php impor < radar-data.json\n");
exit(1);
