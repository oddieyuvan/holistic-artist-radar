<?php
// Webhook bot Telegram: tombol (callback_query) dan perintah (/cari, /merah, /kuning, /bantuan, /tautkan).
declare(strict_types=1);
require __DIR__ . '/app_path.php';
require_once APP_ROOT . '/src/bootstrap.php';
require_once APP_ROOT . '/src/telegram.php';
require_once APP_ROOT . '/src/tg_callback.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); exit; }

// Secret: 1–256 karakter A-Z a-z 0-9 _ - (syarat setWebhook). Tolak kalau masih contoh/terlalu pendek.
$secret = (string)cfg('tg_webhook_secret');
if (strlen($secret) < 24 || str_contains($secret, 'GANTI') || !preg_match('/^[A-Za-z0-9_-]{1,256}$/', $secret)
    || !hash_equals($secret, (string)($_SERVER['HTTP_X_TELEGRAM_BOT_API_SECRET_TOKEN'] ?? ''))) {
    http_response_code(403); exit;
}

// Mulai dari sini selalu jawab 200, supaya Telegram tidak mengirim ulang update yang sama berkali-kali.
$u = json_decode(file_get_contents('php://input') ?: '', true);
if (is_array($u)) {
    try {
        if (is_array($u['callback_query'] ?? null)) tg_handle_callback($u['callback_query']);
        elseif (is_array($u['message'] ?? null)) tg_handle_message($u['message']);
    } catch (Throwable $e) { error_log('webhook: ' . $e->getMessage()); }
}
echo 'ok';
// Pekerjaan lama (membuat draf Claude) dikerjakan SETELAH Telegram menerima jawaban.
if (!empty($GLOBALS['TG_AFTER_RESPONSE'])) { finish_response(); tg_run_after_response(); }
