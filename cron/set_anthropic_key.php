<?php
// Isi kunci Claude API (Anthropic) ke config.php tanpa terlihat di layar, lalu cek kuncinya ke Anthropic.
//   php cron/set_anthropic_key.php
// Kunci dibuat di https://console.anthropic.com → API Keys (diawali sk-ant-). Pasang juga spend limit di console.
// Pengecekan memakai daftar model (GET /v1/models): tidak membuat draf dan tidak memakai token.
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
require_once __DIR__ . '/../src/bootstrap.php';
require_once __DIR__ . '/../src/claude.php';

echo 'Tempel kunci Claude API (tidak tampil di layar), lalu Enter: ';
$tty = stream_isatty(STDIN);
if ($tty) system('stty -echo');
$key = trim((string)fgets(STDIN));
if ($tty) system('stty echo');
echo "\n";
if (!preg_match('/^sk-ant-[A-Za-z0-9_\-]{20,}$/', $key)) { fwrite(STDERR, "Format kunci tidak dikenali (harus diawali sk-ant-). Tidak ada yang diubah.\n"); exit(1); }

$r = http_json('GET', 'https://api.anthropic.com/v1/models', ['x-api-key: ' . $key, 'anthropic-version: ' . CLAUDE_API_VERSION]);
if ($r['code'] === 401 || $r['code'] === 403) { fwrite(STDERR, "Kunci ditolak Anthropic (HTTP {$r['code']}). Tidak ada yang diubah.\n"); exit(1); }
if ($r['code'] !== 200) { fwrite(STDERR, "Anthropic belum bisa dihubungi (HTTP {$r['code']}). Tidak ada yang diubah, coba lagi nanti.\n"); exit(1); }

config_set_string('anthropic_api_key', $key);
$model = (string)(cfg('claude_model') ?: 'claude-sonnet-5-5');
$ids = array_column((array)($r['json']['data'] ?? []), 'id');
echo "Kunci valid dan tersimpan di config.php.\n";
echo in_array($model, $ids, true) ? "Model $model tersedia untuk kunci ini.\n" : "Perhatian: model $model tidak ada di daftar model kunci ini. Cek claude_model di config.php.\n";
echo "Tombol ✍️ Draf sekarang aktif (batas biaya $" . (cfg('claude_monthly_budget_usd') ?? 10) . "/bulan).\n";
