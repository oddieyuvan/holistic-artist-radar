<?php
declare(strict_types=1);

/**
 * Kirim email teks biasa.
 * mail.mode = 'smtp' → lewat SMTP (mis. email domain Hostinger: smtp.hostinger.com, port 465, ssl).
 * mail.mode = 'log'  → KHUSUS LOCALHOST: email ditulis ke file log (mail.log_file), tidak benar-benar dikirim.
 */
function send_mail(string $to, string $subject, string $body): void {
    $m = (array)cfg('mail');
    $mode = $m['mode'] ?? 'log';
    if ($mode === 'log') {
        if (!is_local_request()) throw new RuntimeException("mail.mode 'log' hanya boleh di localhost. Isi pengaturan SMTP di config.php.");
        $file = $m['log_file'] ?? (APP_ROOT_DIR . '/radar-mail.log');
        file_put_contents($file, '[' . date('Y-m-d H:i:s') . " UTC] Kepada: $to\nSubjek: $subject\n$body\n" . str_repeat('-', 40) . "\n", FILE_APPEND | LOCK_EX);
        error_log("Email (mode log) ke $to ditulis ke $file");
        return;
    }
    if ($mode !== 'smtp') throw new RuntimeException("mail.mode tidak dikenal: $mode");
    smtp_send($m, $to, $subject, $body);
}

/** Apakah permintaan ini dari komputer sendiri (localhost)? CLI dianggap lokal. */
function is_local_request(): bool {
    if (PHP_SAPI === 'cli') return true;
    $host = strtolower(preg_replace('/:\d+$/', '', (string)($_SERVER['HTTP_HOST'] ?? '')));
    $ip = (string)($_SERVER['REMOTE_ADDR'] ?? '');
    return in_array($host, ['localhost', '127.0.0.1', '[::1]'], true) && in_array($ip, ['127.0.0.1', '::1'], true);
}

function smtp_send(array $m, string $to, string $subject, string $body): void {
    foreach (['host', 'port', 'user', 'pass', 'from'] as $k) {
        if (empty($m[$k]) || str_contains((string)$m[$k], 'GANTI')) throw new RuntimeException("Pengaturan mail.$k di config.php belum diisi.");
    }
    if (preg_match('/[\r\n]/', $to . $subject . $m['from'] . ($m['from_name'] ?? ''))) throw new RuntimeException('Header email tidak valid.');
    $secure = $m['secure'] ?? 'ssl';                // 'ssl' (465) atau 'tls' (587, STARTTLS)
    $remote = ($secure === 'ssl' ? 'ssl://' : 'tcp://') . $m['host'] . ':' . (int)$m['port'];
    $ctx = stream_context_create(['ssl' => ['verify_peer' => true, 'verify_peer_name' => true]]);
    $fp = @stream_socket_client($remote, $errno, $errstr, 15, STREAM_CLIENT_CONNECT, $ctx);
    if (!$fp) throw new RuntimeException("SMTP tidak bisa tersambung: $errstr");
    stream_set_timeout($fp, 15);

    $read = function () use ($fp): string {
        $out = '';
        while (($line = fgets($fp, 515)) !== false) { $out .= $line; if (isset($line[3]) && $line[3] === ' ') break; }
        return $out;
    };
    $cmd = function (?string $c, array $ok) use ($fp, $read): string {
        if ($c !== null) fwrite($fp, $c . "\r\n");
        $r = $read();
        if (!in_array((int)substr($r, 0, 3), $ok, true)) {
            $shown = ($c !== null && str_starts_with($c, 'AUTH')) ? 'AUTH' : (string)$c;
            throw new RuntimeException("SMTP menolak '" . substr($shown, 0, 20) . "': " . trim($r));
        }
        return $r;
    };
    try {
        $cmd(null, [220]);
        $ehlo = 'EHLO ' . (preg_replace('/[^A-Za-z0-9.-]/', '', (string)($_SERVER['SERVER_NAME'] ?? '')) ?: 'localhost');
        $cmd($ehlo, [250]);
        if ($secure === 'tls') {
            $cmd('STARTTLS', [220]);
            if (!stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) throw new RuntimeException('STARTTLS gagal.');
            $cmd($ehlo, [250]);
        }
        $cmd('AUTH LOGIN', [334]);
        $cmd(base64_encode($m['user']), [334]);
        $cmd(base64_encode($m['pass']), [235]);
        $cmd('MAIL FROM:<' . $m['from'] . '>', [250]);
        $cmd('RCPT TO:<' . $to . '>', [250, 251]);
        $cmd('DATA', [354]);
        $fromName = $m['from_name'] ?? 'Artist Radar';
        $headers = [
            'Date: ' . date('r'),
            'From: =?UTF-8?B?' . base64_encode($fromName) . '?= <' . $m['from'] . '>',
            'To: <' . $to . '>',
            'Subject: =?UTF-8?B?' . base64_encode($subject) . '?=',
            'Message-ID: <' . bin2hex(random_bytes(12)) . '@' . substr(strrchr($m['from'], '@'), 1) . '>',
            'MIME-Version: 1.0',
            'Content-Type: text/plain; charset=UTF-8',
            'Content-Transfer-Encoding: base64',
        ];
        $data = implode("\r\n", $headers) . "\r\n\r\n" . chunk_split(base64_encode($body));
        fwrite($fp, $data . "\r\n.\r\n");
        $cmd(null, [250]);
        $cmd('QUIT', [221]);
    } finally {
        fclose($fp);
    }
}
