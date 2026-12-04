<?php
/**
 * TINTECH Gmail SMTP mail transport.
 * Uses Gmail SMTP over STARTTLS on port 587 (InfinityFree-compatible).
 * SMTP credentials are encrypted before storage; never logged or printed.
 */

function tintech_smtp_install(PDO $pdo): void {
    $pdo->exec("CREATE TABLE IF NOT EXISTS tintech_smtp_settings (
        id TINYINT UNSIGNED NOT NULL PRIMARY KEY DEFAULT 1,
        provider VARCHAR(20) NOT NULL DEFAULT 'gmail',
        smtp_host VARCHAR(190) NOT NULL DEFAULT 'smtp.gmail.com',
        smtp_port SMALLINT UNSIGNED NOT NULL DEFAULT 587,
        smtp_security VARCHAR(20) NOT NULL DEFAULT 'tls',
        smtp_username VARCHAR(190) NULL,
        smtp_password_enc TEXT NULL,
        from_name VARCHAR(180) NULL,
        enabled TINYINT(1) NOT NULL DEFAULT 0,
        last_test_at DATETIME NULL,
        last_test_status VARCHAR(30) NULL,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("INSERT IGNORE INTO tintech_smtp_settings (id,provider,smtp_host,smtp_port,smtp_security,enabled) VALUES (1,'gmail','smtp.gmail.com',587,'tls',0)");
}

function tintech_smtp_crypto_key(): string {
    $secret = defined('DB_PASS') ? (string)DB_PASS : '';
    $database = defined('DB_NAME') ? (string)DB_NAME : '';
    if ($secret === '') throw new RuntimeException('Application encryption key is unavailable.');
    return hash('sha256', 'TINTECH-GMAIL-SMTP-v1|' . $database . '|' . $secret, true);
}

function tintech_smtp_encrypt_password(string $password): string {
    if (!function_exists('openssl_encrypt')) throw new RuntimeException('PHP OpenSSL is required to secure the Gmail App Password.');
    $iv = random_bytes(12);
    $tag = '';
    $cipher = openssl_encrypt($password, 'aes-256-gcm', tintech_smtp_crypto_key(), OPENSSL_RAW_DATA, $iv, $tag, 'TINTECH-SMTP-v1', 16);
    if ($cipher === false || strlen($tag) !== 16) throw new RuntimeException('Could not securely store the Gmail App Password.');
    return base64_encode($iv . $tag . $cipher);
}

function tintech_smtp_decrypt_password(?string $encoded): string {
    if (!$encoded || !function_exists('openssl_decrypt')) return '';
    $raw = base64_decode($encoded, true);
    if ($raw === false || strlen($raw) < 29) return '';
    $iv = substr($raw, 0, 12);
    $tag = substr($raw, 12, 16);
    $cipher = substr($raw, 28);
    $plain = openssl_decrypt($cipher, 'aes-256-gcm', tintech_smtp_crypto_key(), OPENSSL_RAW_DATA, $iv, $tag, 'TINTECH-SMTP-v1');
    return $plain === false ? '' : $plain;
}

function tintech_smtp_settings(PDO $pdo): array {
    tintech_smtp_install($pdo);
    $row = $pdo->query('SELECT * FROM tintech_smtp_settings WHERE id=1')->fetch(PDO::FETCH_ASSOC);
    return is_array($row) ? $row : [];
}

function tintech_smtp_read($socket, array $allowedCodes): string {
    $response = '';
    while (($line = fgets($socket, 515)) !== false) {
        $response .= $line;
        if (strlen($line) >= 4 && $line[3] === ' ') break;
    }
    if ($response === '') throw new RuntimeException('Gmail SMTP closed the connection unexpectedly.');
    $code = (int)substr($response, 0, 3);
    if (!in_array($code, $allowedCodes, true)) {
        if ($code === 535 || $code === 534) throw new RuntimeException('Gmail rejected the sign-in. Check the Gmail address and 16-character Google App Password.');
        if ($code === 550 || $code === 553) throw new RuntimeException('Gmail rejected the sender or recipient address. Check the email addresses.');
        throw new RuntimeException('Gmail SMTP returned error code ' . $code . '. Check the SMTP settings and try again.');
    }
    return $response;
}

function tintech_smtp_command($socket, string $command, array $allowedCodes): string {
    $written = fwrite($socket, $command . "\r\n");
    if ($written === false || $written < 1) throw new RuntimeException('Could not send an SMTP command to Gmail.');
    return tintech_smtp_read($socket, $allowedCodes);
}

function tintech_smtp_send(PDO $pdo, string $to, string $subject, string $body): void {
    $to = trim($to);
    if (!filter_var($to, FILTER_VALIDATE_EMAIL)) throw new RuntimeException('The recipient email address is invalid.');
    if (!function_exists('stream_socket_client') || !function_exists('stream_socket_enable_crypto')) throw new RuntimeException('PHP sockets and OpenSSL are required for Gmail SMTP.');

    $cfg = tintech_smtp_settings($pdo);
    $username = trim((string)($cfg['smtp_username'] ?? ''));
    $password = tintech_smtp_decrypt_password($cfg['smtp_password_enc'] ?? null);
    if (empty($cfg['enabled'])) throw new RuntimeException('Gmail SMTP is not enabled. An administrator must configure it in Business Settings.');
    if (!filter_var($username, FILTER_VALIDATE_EMAIL) || $password === '') throw new RuntimeException('Gmail SMTP is not fully configured. Save the Gmail address and App Password in Business Settings.');

    // Gmail submission on port 587 is the supported outbound SMTP port on InfinityFree.
    $host = 'smtp.gmail.com';
    $port = 587;
    $context = stream_context_create(['ssl' => [
        'verify_peer' => true,
        'verify_peer_name' => true,
        'peer_name' => $host,
        'SNI_enabled' => true,
    ]]);
    $errno = 0;
    $errstr = '';
    $socket = @stream_socket_client('tcp://' . $host . ':' . $port, $errno, $errstr, 18, STREAM_CLIENT_CONNECT, $context);
    if (!$socket) throw new RuntimeException('Could not connect to Gmail SMTP on port 587. Check hosting connectivity and try again.');

    try {
        stream_set_timeout($socket, 18);
        tintech_smtp_read($socket, [220]);
        $serverHost = preg_replace('/[^A-Za-z0-9.\-]/', '', (string)($_SERVER['HTTP_HOST'] ?? 'localhost')) ?: 'localhost';
        tintech_smtp_command($socket, 'EHLO ' . $serverHost, [250]);
        tintech_smtp_command($socket, 'STARTTLS', [220]);
        $crypto = @stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLS_CLIENT);
        if ($crypto !== true) throw new RuntimeException('Could not establish encrypted TLS with Gmail SMTP.');
        tintech_smtp_command($socket, 'EHLO ' . $serverHost, [250]);
        tintech_smtp_command($socket, 'AUTH LOGIN', [334]);
        tintech_smtp_command($socket, base64_encode($username), [334]);
        tintech_smtp_command($socket, base64_encode($password), [235]);
        tintech_smtp_command($socket, 'MAIL FROM:<' . $username . '>', [250]);
        tintech_smtp_command($socket, 'RCPT TO:<' . $to . '>', [250, 251]);
        tintech_smtp_command($socket, 'DATA', [354]);

        $fromName = trim((string)($cfg['from_name'] ?? 'TINTECH PRINTING SERVICES'));
        $fromName = preg_replace('/[\r\n]+/', ' ', $fromName);
        $encodedFromName = '=?UTF-8?B?' . base64_encode($fromName) . '?=';
        $encodedSubject = '=?UTF-8?B?' . base64_encode($subject) . '?=';
        $body = str_replace(["\r\n", "\r"], "\n", $body);
        $body = quoted_printable_encode($body);
        $body = str_replace(["\r\n", "\r"], "\n", $body);
        $body = preg_replace('/^\./m', '..', $body);
        $body = str_replace("\n", "\r\n", $body);
        $headers = [
            'Date: ' . date(DATE_RFC2822),
            'From: ' . $encodedFromName . ' <' . $username . '>',
            'To: <' . $to . '>',
            'Subject: ' . $encodedSubject,
            'MIME-Version: 1.0',
            'Content-Type: text/plain; charset=UTF-8',
            'Content-Transfer-Encoding: quoted-printable',
            'X-Mailer: TINTECH Printing Business System',
        ];
        $message = implode("\r\n", $headers) . "\r\n\r\n" . $body . "\r\n.\r\n";
        $written = fwrite($socket, $message);
        if ($written === false || $written < strlen($message)) throw new RuntimeException('The recovery email could not be fully transferred to Gmail.');
        tintech_smtp_read($socket, [250]);
        @fwrite($socket, "QUIT\r\n");
    } finally {
        if (is_resource($socket)) fclose($socket);
    }
}
