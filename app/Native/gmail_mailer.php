<?php
$localConfig = __DIR__ . '/gmail_config.php';
if (is_file($localConfig)) {
    require_once $localConfig;
}

function gmail_log(string $message): void
{
    if (!defined('GMAIL_SMTP_LOG_ENABLED') || !GMAIL_SMTP_LOG_ENABLED) {
        return;
    }
    $path = defined('GMAIL_SMTP_LOG') ? (string)GMAIL_SMTP_LOG : (__DIR__ . '/smtp_debug.log');
    if ($path === '') {
        return;
    }
    $line = date('Y-m-d H:i:s') . ' ' . $message . "\n";
    @file_put_contents($path, $line, FILE_APPEND);
}
if (!defined('GMAIL_SMTP_HOST')) {
    $envHost = getenv('GMAIL_SMTP_HOST');
    define('GMAIL_SMTP_HOST', ($envHost !== false && $envHost !== '') ? $envHost : 'smtp.gmail.com');
}
if (!defined('GMAIL_SMTP_PORT')) {
    $envPort = getenv('GMAIL_SMTP_PORT');
    define('GMAIL_SMTP_PORT', ($envPort !== false && $envPort !== '') ? (int)$envPort : 587);
}
if (!defined('GMAIL_SMTP_USER')) {
    $envUser = getenv('GMAIL_SMTP_USER');
    define('GMAIL_SMTP_USER', ($envUser !== false && $envUser !== '') ? $envUser : '');
}
if (!defined('GMAIL_SMTP_PASS')) {
    $envPass = getenv('GMAIL_SMTP_PASS');
    define('GMAIL_SMTP_PASS', ($envPass !== false && $envPass !== '') ? $envPass : '');
}
if (!defined('GMAIL_FROM_EMAIL')) {
    $envFrom = getenv('GMAIL_FROM_EMAIL');
    define('GMAIL_FROM_EMAIL', ($envFrom !== false && $envFrom !== '') ? $envFrom : '');
}
if (!defined('GMAIL_FROM_NAME')) {
    $envName = getenv('GMAIL_FROM_NAME');
    define('GMAIL_FROM_NAME', ($envName !== false && $envName !== '') ? $envName : 'RSUD NGUDI WALUYO WLINGI');
}
if (!defined('GMAIL_REPLY_TO')) {
    $envReply = getenv('GMAIL_REPLY_TO');
    define('GMAIL_REPLY_TO', ($envReply !== false && $envReply !== '') ? $envReply : '');
}

function send_surat_verification_email(array $patient, string $jenis, array $attachment = null): array
{
    $toEmail = trim((string)($patient['email'] ?? ''));
    if ($toEmail === '' || !filter_var($toEmail, FILTER_VALIDATE_EMAIL)) {
        return ['success' => false, 'message' => 'Email pasien tidak valid.'];
    }

    [$ready, $readyMessage] = gmail_mailer_ready();
    if (!$ready) {
        return ['success' => false, 'message' => $readyMessage];
    }

    $jenis = strtolower(trim($jenis));
    $requestRaw = strtolower(trim((string)($patient['request_raw'] ?? '')));
    $requestNote = trim((string)($patient['request_note'] ?? ($patient['requestNote'] ?? '')));
    $jenisLabel = 'Resume Medis';
    if ($requestRaw === 'lain lain') {
        $jenisLabel = 'Lain-Lain';
    } elseif ($jenis === 'death') {
        $jenisLabel = 'Surat Keterangan Kematian';
    } elseif ($jenis === 'asuransi') {
        $jenisLabel = 'Asuransi';
    } elseif ($jenis === 'jasa_rahaja') {
        $jenisLabel = 'Jasa Rahaja';
    }

    $patientName = trim((string)($patient['name'] ?? 'Pasien'));
    $mrn = trim((string)($patient['mrn'] ?? ''));
    $subject = 'Surat ' . $jenisLabel . ' telah diverifikasi';
    $mrnLine = $mrn !== '' ? 'No. RM: ' . $mrn . "\n" : '';
    $noteLine = '';
    $noteHtml = '';
    if ($requestRaw === 'lain lain' && $requestNote !== '') {
        $noteLine = "Catatan permintaan: {$requestNote}\n";
        $noteHtml = '<p><strong>Catatan permintaan:</strong> ' . htmlspecialchars($requestNote, ENT_QUOTES, 'UTF-8') . '</p>';
    }
    $textBody = "Halo {$patientName},\n\n"
        . "Surat {$jenisLabel} Anda sudah diverifikasi oleh petugas RSUD NGUDI WALUYO WLINGI.\n"
        . $mrnLine
        . $noteLine
        . "Surat PDF terlampir pada email ini.\n\n"
        . "Terima kasih.\nRSUD NGUDI WALUYO WLINGI";

    $mrnHtml = $mrn !== '' ? '<p>No. RM: <strong>' . htmlspecialchars($mrn, ENT_QUOTES, 'UTF-8') . '</strong></p>' : '';
    $htmlBody = '<p>Halo <strong>' . htmlspecialchars($patientName, ENT_QUOTES, 'UTF-8') . '</strong>,</p>'
        . '<p>Surat ' . htmlspecialchars($jenisLabel, ENT_QUOTES, 'UTF-8') . ' Anda sudah diverifikasi oleh petugas RSUD NGUDI WALUYO WLINGI.</p>'
        . $mrnHtml
        . $noteHtml
        . '<p>Surat PDF terlampir pada email ini.</p>'
        . '<p>Terima kasih.<br>RSUD NGUDI WALUYO WLINGI</p>';

    $attachments = [];
    if (is_array($attachment)) {
        $content = (string)($attachment['content'] ?? '');
        if ($content !== '') {
            $attachments[] = [
                'filename' => (string)($attachment['filename'] ?? 'surat.pdf'),
                'mime' => (string)($attachment['mime'] ?? 'application/pdf'),
                'content' => $content
            ];
        }
    }

    return gmail_smtp_send($toEmail, $patientName, $subject, $htmlBody, $textBody, $attachments);
}

function send_incomplete_berkas_email(array $patient, array $missingLabels): array
{
    $toEmail = trim((string)($patient['email'] ?? ''));
    if ($toEmail === '' || !filter_var($toEmail, FILTER_VALIDATE_EMAIL)) {
        return ['success' => false, 'message' => 'Email pasien tidak valid.'];
    }

    $missing = array_values(array_filter(array_map('trim', $missingLabels)));
    if ($missing === []) {
        return ['success' => false, 'message' => 'Daftar berkas yang kurang kosong.'];
    }

    [$ready, $readyMessage] = gmail_mailer_ready();
    if (!$ready) {
        return ['success' => false, 'message' => $readyMessage];
    }

    $patientName = trim((string)($patient['name'] ?? 'Pasien'));
    $mrn = trim((string)($patient['mrn'] ?? ''));
    $subject = 'Berkas persyaratan belum lengkap';

    $missingText = "- " . implode("\n- ", $missing);
    $missingHtmlItems = array_map(static function (string $item): string {
        return htmlspecialchars($item, ENT_QUOTES, 'UTF-8');
    }, $missing);
    $missingHtml = '<ul><li>' . implode('</li><li>', $missingHtmlItems) . '</li></ul>';

    $uploadUrl = app_absolute_url('pernyataan.php');
    $uploadLine = $uploadUrl !== '' ? "Silakan login dan unggah berkas melalui: {$uploadUrl}\n\n" : '';
    $uploadHtml = $uploadUrl !== ''
        ? '<p>Silakan login dan unggah berkas melalui <a href="' . htmlspecialchars($uploadUrl, ENT_QUOTES, 'UTF-8') . '">' . htmlspecialchars($uploadUrl, ENT_QUOTES, 'UTF-8') . '</a>.</p>'
        : '';

    $mrnLine = $mrn !== '' ? "No. RM: {$mrn}\n" : '';
    $mrnHtml = $mrn !== '' ? '<p>No. RM: <strong>' . htmlspecialchars($mrn, ENT_QUOTES, 'UTF-8') . '</strong></p>' : '';

    $textBody = "Halo {$patientName},\n\n"
        . $mrnLine
        . "Berkas persyaratan Anda belum lengkap. Mohon lengkapi berkas berikut:\n"
        . $missingText . "\n\n"
        . $uploadLine
        . "Terima kasih.\nRSUD NGUDI WALUYO WLINGI";

    $htmlBody = '<p>Halo <strong>' . htmlspecialchars($patientName, ENT_QUOTES, 'UTF-8') . '</strong>,</p>'
        . $mrnHtml
        . '<p>Berkas persyaratan Anda belum lengkap. Mohon lengkapi berkas berikut:</p>'
        . $missingHtml
        . $uploadHtml
        . '<p>Terima kasih.<br>RSUD NGUDI WALUYO WLINGI</p>';

    return gmail_smtp_send($toEmail, $patientName, $subject, $htmlBody, $textBody);
}

function send_password_reset_email(array $patient, string $token, int $expiryMinutes = 60): array
{
    $toEmail = trim((string)($patient['email'] ?? ''));
    if ($toEmail === '' || !filter_var($toEmail, FILTER_VALIDATE_EMAIL)) {
        return ['success' => false, 'message' => 'Email pasien tidak valid.'];
    }

    [$ready, $readyMessage] = gmail_mailer_ready();
    if (!$ready) {
        return ['success' => false, 'message' => $readyMessage];
    }

    $patientName = trim((string)($patient['name'] ?? 'Pasien'));
    $resetLink = app_absolute_url('lupa_sandi.php?token=' . rawurlencode($token));
    $expiryLabel = $expiryMinutes > 0 ? $expiryMinutes : 60;

    $subject = 'Reset Kata Sandi Akun Pasien';
    $textBody = "Halo {$patientName},\n\n"
        . "Kami menerima permintaan reset kata sandi untuk akun Anda.\n"
        . "Silakan klik tautan berikut untuk membuat kata sandi baru:\n"
        . $resetLink . "\n\n"
        . "Tautan ini berlaku selama {$expiryLabel} menit.\n"
        . "Jika Anda tidak meminta reset kata sandi, abaikan email ini.\n\n"
        . "Terima kasih.\nRSUD NGUDI WALUYO WLINGI";

    $htmlBody = '<p>Halo <strong>' . htmlspecialchars($patientName, ENT_QUOTES, 'UTF-8') . '</strong>,</p>'
        . '<p>Kami menerima permintaan reset kata sandi untuk akun Anda.</p>'
        . '<p>Silakan klik tautan berikut untuk membuat kata sandi baru:</p>'
        . '<p><a href="' . htmlspecialchars($resetLink, ENT_QUOTES, 'UTF-8') . '">' . htmlspecialchars($resetLink, ENT_QUOTES, 'UTF-8') . '</a></p>'
        . '<p>Tautan ini berlaku selama ' . (int)$expiryLabel . ' menit.</p>'
        . '<p>Jika Anda tidak meminta reset kata sandi, abaikan email ini.</p>'
        . '<p>Terima kasih.<br>RSUD NGUDI WALUYO WLINGI</p>';

    return gmail_smtp_send($toEmail, $patientName, $subject, $htmlBody, $textBody);
}

function gmail_mailer_ready(): array
{
    $user = (string)GMAIL_SMTP_USER;
    $pass = (string)GMAIL_SMTP_PASS;

    if ($user === '' || $pass === '') {
        gmail_log('SMTP config missing.');
        return [false, 'Konfigurasi Gmail belum diisi.'];
    }
    if (!filter_var($user, FILTER_VALIDATE_EMAIL)) {
        gmail_log('SMTP user invalid.');
        return [false, 'Email pengirim Gmail tidak valid.'];
    }
    return [true, ''];
}

function app_absolute_url(string $path): string
{
    $path = trim($path);
    if ($path === '') {
        return '';
    }
    if (preg_match('~^https?://~i', $path)) {
        return $path;
    }

    $host = (string)($_SERVER['HTTP_HOST'] ?? '');
    $host = preg_replace('/[^A-Za-z0-9\\-\\.:\\[\\]]/', '', $host);
    if ($host === '') {
        $host = 'localhost';
    }

    $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || ((string)($_SERVER['SERVER_PORT'] ?? '') === '443');
    $scheme = $isHttps ? 'https' : 'http';

    $basePath = (string)dirname((string)($_SERVER['SCRIPT_NAME'] ?? ''));
    $basePath = rtrim($basePath, '/\\');
    if ($basePath === '.' || $basePath === DIRECTORY_SEPARATOR) {
        $basePath = '';
    }
    if ($basePath !== '' && !preg_match('/%[0-9A-Fa-f]{2}/', $basePath)) {
        $parts = explode('/', $basePath);
        $basePath = implode('/', array_map('rawurlencode', $parts));
    }

    if ($path[0] !== '/') {
        $path = '/' . $path;
    }

    return $scheme . '://' . $host . ($basePath !== '' ? $basePath : '') . $path;
}

function gmail_smtp_send(string $toEmail, string $toName, string $subject, string $htmlBody, string $textBody, array $attachments = []): array
{
    $host = (string)GMAIL_SMTP_HOST;
    $port = (int)GMAIL_SMTP_PORT;
    $user = (string)GMAIL_SMTP_USER;
    $pass = (string)GMAIL_SMTP_PASS;
    $fromEmail = (string)GMAIL_FROM_EMAIL;
    $fromName = (string)GMAIL_FROM_NAME;
    $replyTo = (string)GMAIL_REPLY_TO;

    if ($fromEmail === '') {
        $fromEmail = $user;
    }

    $transport = $port === 465 ? 'ssl://' : 'tcp://';
    gmail_log('SMTP connect ' . $host . ':' . $port);
    $socket = @stream_socket_client($transport . $host . ':' . $port, $errno, $errstr, 15);
    if (!$socket) {
        gmail_log('SMTP connect failed: ' . $errstr);
        return ['success' => false, 'message' => 'Tidak bisa terhubung ke SMTP: ' . $errstr];
    }
    stream_set_timeout($socket, 15);

    $response = smtp_read($socket);
    gmail_log('SMTP banner: ' . trim($response));
    if (smtp_code($response) !== 220) {
        fclose($socket);
        return ['success' => false, 'message' => 'SMTP error: ' . trim($response)];
    }

    $helo = gethostname();
    if (!is_string($helo) || $helo === '') {
        $helo = 'localhost';
    }

    $result = smtp_send($socket, 'EHLO ' . $helo, [250], 'EHLO');
    if (!$result['success']) {
        fclose($socket);
        return $result;
    }

    if ($port !== 465) {
        $result = smtp_send($socket, 'STARTTLS', [220], 'STARTTLS');
        if (!$result['success']) {
            fclose($socket);
            return $result;
        }
        $cryptoMethod = null;
        if (defined('STREAM_CRYPTO_METHOD_TLS_CLIENT')) {
            $cryptoMethod = STREAM_CRYPTO_METHOD_TLS_CLIENT;
        } elseif (defined('STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT')) {
            $cryptoMethod = STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT;
        } elseif (defined('STREAM_CRYPTO_METHOD_TLSv1_1_CLIENT')) {
            $cryptoMethod = STREAM_CRYPTO_METHOD_TLSv1_1_CLIENT;
        } elseif (defined('STREAM_CRYPTO_METHOD_TLSv1_0_CLIENT')) {
            $cryptoMethod = STREAM_CRYPTO_METHOD_TLSv1_0_CLIENT;
        }
        if ($cryptoMethod === null || !stream_socket_enable_crypto($socket, true, $cryptoMethod)) {
            fclose($socket);
            return ['success' => false, 'message' => 'Gagal memulai TLS pada SMTP.'];
        }
        $result = smtp_send($socket, 'EHLO ' . $helo, [250], 'EHLO');
        if (!$result['success']) {
            fclose($socket);
            return $result;
        }
    }

    $result = smtp_send($socket, 'AUTH LOGIN', [334], 'AUTH LOGIN');
    if (!$result['success']) {
        fclose($socket);
        return $result;
    }
    $result = smtp_send($socket, base64_encode($user), [334], 'AUTH USER');
    if (!$result['success']) {
        fclose($socket);
        return $result;
    }
    $result = smtp_send($socket, base64_encode($pass), [235], 'AUTH PASS');
    if (!$result['success']) {
        fclose($socket);
        return $result;
    }

    $result = smtp_send($socket, 'MAIL FROM:<' . $fromEmail . '>', [250], 'MAIL FROM');
    if (!$result['success']) {
        fclose($socket);
        return $result;
    }
    $result = smtp_send($socket, 'RCPT TO:<' . $toEmail . '>', [250, 251], 'RCPT TO');
    if (!$result['success']) {
        fclose($socket);
        return $result;
    }
    $result = smtp_send($socket, 'DATA', [354], 'DATA');
    if (!$result['success']) {
        fclose($socket);
        return $result;
    }

    $message = gmail_build_message($toEmail, $toName, $subject, $htmlBody, $textBody, $fromEmail, $fromName, $replyTo, $attachments);
    $message = preg_replace('/^\\./m', '..', $message);
    fwrite($socket, $message . "\r\n.\r\n");
    $response = smtp_read($socket);
    gmail_log('SMTP DATA END: ' . trim($response));
    if (smtp_code($response) !== 250) {
        fclose($socket);
        return ['success' => false, 'message' => 'SMTP error: ' . trim($response)];
    }

    smtp_send($socket, 'QUIT', [221, 250], 'QUIT');
    fclose($socket);
    return ['success' => true, 'message' => ''];
}

function gmail_build_message(string $toEmail, string $toName, string $subject, string $htmlBody, string $textBody, string $fromEmail, string $fromName, string $replyTo, array $attachments = []): string
{
    $hasAttachments = !empty($attachments);
    $boundary = '=_Part_' . bin2hex(random_bytes(12));
    $mixedBoundary = '=_Mixed_' . bin2hex(random_bytes(12));
    $headers = [
        'Date: ' . date('r'),
        'From: ' . gmail_format_address($fromEmail, $fromName),
        'To: ' . gmail_format_address($toEmail, $toName),
        'Subject: ' . gmail_encode_header($subject),
        'MIME-Version: 1.0'
    ];
    if ($hasAttachments) {
        $headers[] = 'Content-Type: multipart/mixed; boundary="' . $mixedBoundary . '"';
    } else {
        $headers[] = 'Content-Type: multipart/alternative; boundary="' . $boundary . '"';
    }
    if ($replyTo !== '') {
        $headers[] = 'Reply-To: ' . $replyTo;
    }

    $body = '';
    if ($hasAttachments) {
        $body .= '--' . $mixedBoundary . "\r\n";
        $body .= 'Content-Type: multipart/alternative; boundary="' . $boundary . "\"\r\n\r\n";
    }

    $body .= '--' . $boundary . "\r\n";
    $body .= "Content-Type: text/plain; charset=UTF-8\r\n";
    $body .= "Content-Transfer-Encoding: base64\r\n\r\n";
    $body .= chunk_split(base64_encode($textBody), 76, "\r\n");
    $body .= '--' . $boundary . "\r\n";
    $body .= "Content-Type: text/html; charset=UTF-8\r\n";
    $body .= "Content-Transfer-Encoding: base64\r\n\r\n";
    $body .= chunk_split(base64_encode($htmlBody), 76, "\r\n");
    $body .= '--' . $boundary . "--\r\n";

    if ($hasAttachments) {
        $body .= "\r\n";
        foreach ($attachments as $attachment) {
            if (!is_array($attachment)) {
                continue;
            }
            $content = (string)($attachment['content'] ?? '');
            if ($content === '') {
                continue;
            }
            $mime = trim((string)($attachment['mime'] ?? 'application/octet-stream'));
            $filename = (string)($attachment['filename'] ?? 'attachment.bin');
            $filename = basename($filename);
            $filename = preg_replace('/[\\r\\n"]+/', '_', $filename);

            $body .= '--' . $mixedBoundary . "\r\n";
            $body .= 'Content-Type: ' . $mime . '; name="' . $filename . "\"\r\n";
            $body .= "Content-Transfer-Encoding: base64\r\n";
            $body .= 'Content-Disposition: attachment; filename="' . $filename . "\"\r\n\r\n";
            $body .= chunk_split(base64_encode($content), 76, "\r\n");
        }
        $body .= '--' . $mixedBoundary . "--\r\n";
    }

    return implode("\r\n", $headers) . "\r\n\r\n" . $body;
}

function gmail_encode_header(string $value): string
{
    $value = trim($value);
    if ($value === '') {
        return '';
    }
    if (preg_match('/^[\\x20-\\x7E]+$/', $value)) {
        return $value;
    }
    if (function_exists('mb_encode_mimeheader')) {
        return (string)mb_encode_mimeheader($value, 'UTF-8', 'B', "\r\n");
    }
    return '=?UTF-8?B?' . base64_encode($value) . '?=';
}

function gmail_format_address(string $email, string $name = ''): string
{
    $email = trim($email);
    $name = trim($name);
    if ($name === '') {
        return $email;
    }
    return gmail_encode_header($name) . ' <' . $email . '>';
}

function smtp_read($socket): string
{
    $data = '';
    while (!feof($socket)) {
        $line = fgets($socket, 515);
        if ($line === false) {
            break;
        }
        $data .= $line;
        if (isset($line[3]) && $line[3] === ' ') {
            break;
        }
    }
    return $data;
}

function smtp_code(string $response): int
{
    return (int)substr($response, 0, 3);
}

function smtp_send($socket, string $command, array $expectedCodes, string $label = ''): array
{
    fwrite($socket, $command . "\r\n");
    $response = smtp_read($socket);
    if ($label !== '') {
        gmail_log('SMTP ' . $label . ': ' . trim($response));
    }
    $code = smtp_code($response);
    if (!in_array($code, $expectedCodes, true)) {
        return ['success' => false, 'message' => 'SMTP error: ' . trim($response)];
    }
    return ['success' => true, 'message' => '', 'response' => $response];
}
