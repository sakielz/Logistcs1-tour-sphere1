<?php
declare(strict_types=1);

/**
 * includes/mailer.php
 * Transactional Email Dispatcher for Tour-Sphere / GlobalSCM.
 *
 * Supported MAIL_MAILER drivers (configured via env or .env):
 *  - resend : Resend REST API (RESEND_API_KEY)
 *  - brevo  : Brevo / Sendinblue REST API (BREVO_API_KEY)
 *  - smtp   : Native PHP socket SMTP client with STARTTLS / SSL & AUTH LOGIN
 *  - log    : Structured fallback log in storage/logs/mail.log
 */

if (!function_exists('tsMailEnv')) {
    function tsMailEnv(string $key, string $default = ''): string {
        if (function_exists('env')) {
            $v = env($key, null);
            if ($v !== null && $v !== '') {
                return trim((string)$v, " \t\n\r\0\x0B\"'");
            }
        }
        $g = getenv($key);
        if ($g !== false && $g !== '') {
            return trim((string)$g, " \t\n\r\0\x0B\"'");
        }
        return $default;
    }
}

if (!function_exists('tsLogMailAttempt')) {
    function tsLogMailAttempt(string $driver, string $to, string $subject, string $body, string $status, string $detail = ''): void {
        $logDir = dirname(__DIR__) . '/storage/logs';
        if (!is_dir($logDir)) {
            @mkdir($logDir, 0775, true);
        }
        $entry = sprintf(
            "[%s] driver=%s status=%s to=%s subject=%s detail=%s\n%s\n%s\n",
            date('Y-m-d H:i:s'),
            $driver,
            $status,
            $to,
            str_replace(["\r", "\n"], ' ', $subject),
            str_replace(["\r", "\n"], ' ', $detail),
            strip_tags($body),
            str_repeat('-', 72)
        );
        @file_put_contents($logDir . '/mail.log', $entry, FILE_APPEND | LOCK_EX);
    }
}

if (!function_exists('tsSendViaResend')) {
    function tsSendViaResend(string $to, string $subject, string $htmlBody, string $fromEmail, string $fromName): array {
        $apiKey = tsMailEnv('RESEND_API_KEY');
        if ($apiKey === '') {
            return ['sent' => false, 'driver' => 'resend', 'error' => 'RESEND_API_KEY not configured'];
        }
        $payload = json_encode([
            'from' => "{$fromName} <{$fromEmail}>",
            'to' => [$to],
            'subject' => $subject,
            'html' => $htmlBody,
        ]);
        $ch = curl_init('https://api.resend.com/emails');
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $payload,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 10,
            CURLOPT_HTTPHEADER => [
                'Authorization: Bearer ' . $apiKey,
                'Content-Type: application/json',
            ],
        ]);
        $resp = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);

        if ($code >= 200 && $code < 300) {
            return ['sent' => true, 'driver' => 'resend', 'detail' => (string)$resp];
        }
        return ['sent' => false, 'driver' => 'resend', 'error' => $err ?: "HTTP {$code}: {$resp}"];
    }
}

if (!function_exists('tsSendViaBrevo')) {
    function tsSendViaBrevo(string $to, string $subject, string $htmlBody, string $fromEmail, string $fromName): array {
        $apiKey = tsMailEnv('BREVO_API_KEY');
        if ($apiKey === '') {
            return ['sent' => false, 'driver' => 'brevo', 'error' => 'BREVO_API_KEY not configured'];
        }
        $payload = json_encode([
            'sender' => ['name' => $fromName, 'email' => $fromEmail],
            'to' => [['email' => $to]],
            'subject' => $subject,
            'htmlContent' => $htmlBody,
        ]);
        $ch = curl_init('https://api.brevo.com/v3/smtp/email');
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $payload,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 10,
            CURLOPT_HTTPHEADER => [
                'api-key: ' . $apiKey,
                'Content-Type: application/json',
                'Accept: application/json',
            ],
        ]);
        $resp = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);

        if ($code >= 200 && $code < 300) {
            return ['sent' => true, 'driver' => 'brevo', 'detail' => (string)$resp];
        }
        return ['sent' => false, 'driver' => 'brevo', 'error' => $err ?: "HTTP {$code}: {$resp}"];
    }
}

if (!function_exists('tsSendViaSmtp')) {
    function tsSendViaSmtp(string $to, string $subject, string $htmlBody, string $fromEmail, string $fromName): array {
        $host = tsMailEnv('MAIL_HOST');
        $port = (int)tsMailEnv('MAIL_PORT', '587');
        $user = tsMailEnv('MAIL_USERNAME');
        $pass = tsMailEnv('MAIL_PASSWORD');
        $enc = strtolower(tsMailEnv('MAIL_ENCRYPTION', $port === 465 ? 'ssl' : 'tls'));

        if ($host === '' || $host === '127.0.0.1' && $port === 2525 && ($user === '' || $user === 'null')) {
            return ['sent' => false, 'driver' => 'smtp', 'error' => 'SMTP host/credentials not configured'];
        }

        $target = ($enc === 'ssl' ? 'ssl://' : '') . $host . ':' . $port;
        $fp = @stream_socket_client($target, $errno, $errstr, 10);
        if (!$fp) {
            return ['sent' => false, 'driver' => 'smtp', 'error' => "Connect failed: {$errstr} ({$errno})"];
        }
        stream_set_timeout($fp, 10);

        $read = static function () use ($fp): string {
            $out = '';
            while ($line = fgets($fp, 515)) {
                $out .= $line;
                if (isset($line[3]) && $line[3] === ' ') break;
            }
            return $out;
        };
        $cmd = static function (string $c) use ($fp, $read): string {
            fwrite($fp, $c . "\r\n");
            return $read();
        };

        $read(); // banner
        $ehlo = $cmd('EHLO toursphere.local');
        if ($enc === 'tls' && stripos($ehlo, 'STARTTLS') !== false) {
            $cmd('STARTTLS');
            @stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLS_CLIENT);
            $cmd('EHLO toursphere.local');
        }
        if ($user !== '' && $user !== 'null') {
            $cmd('AUTH LOGIN');
            $cmd(base64_encode($user));
            $authResp = $cmd(base64_encode($pass));
            if (!str_starts_with(trim($authResp), '235')) {
                fclose($fp);
                return ['sent' => false, 'driver' => 'smtp', 'error' => 'SMTP AUTH failed: ' . trim($authResp)];
            }
        }

        $cmd("MAIL FROM:<{$fromEmail}>");
        $cmd("RCPT TO:<{$to}>");
        $cmd('DATA');
        $headers = [
            "From: {$fromName} <{$fromEmail}>",
            "To: <{$to}>",
            "Subject: =?UTF-8?B?" . base64_encode($subject) . "?=",
            'MIME-Version: 1.0',
            'Content-Type: text/html; charset=UTF-8',
            'Date: ' . date('r'),
        ];
        $data = implode("\r\n", $headers) . "\r\n\r\n" . str_replace("\n.", "\n..", $htmlBody) . "\r\n.";
        $sendResp = $cmd($data);
        $cmd('QUIT');
        fclose($fp);

        if (str_starts_with(trim($sendResp), '250')) {
            return ['sent' => true, 'driver' => 'smtp', 'detail' => trim($sendResp)];
        }
        return ['sent' => false, 'driver' => 'smtp', 'error' => trim($sendResp)];
    }
}

/**
 * Send a transactional email using the configured provider with automatic log fallback.
 */
if (!function_exists('sendTransactionalEmail')) {
    function sendTransactionalEmail(string $to, string $subject, string $htmlBody): array {
        $to = trim($to);
        if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
            return ['sent' => false, 'driver' => 'none', 'error' => 'Invalid recipient email'];
        }

        $mailer = strtolower(tsMailEnv('MAIL_MAILER', 'log'));
        if ($mailer === 'log') {
            if (tsMailEnv('RESEND_API_KEY') !== '') $mailer = 'resend';
            elseif (tsMailEnv('BREVO_API_KEY') !== '') $mailer = 'brevo';
        }

        $fromEmail = tsMailEnv('MAIL_FROM_ADDRESS', 'noreply@toursphere.com');
        $fromName = tsMailEnv('MAIL_FROM_NAME', 'Tour-Sphere Logistics');
        if ($fromName === '${APP_NAME}' || $fromName === '') {
            $fromName = 'Tour-Sphere Logistics';
        }

        $result = match ($mailer) {
            'resend' => tsSendViaResend($to, $subject, $htmlBody, $fromEmail, $fromName),
            'brevo' => tsSendViaBrevo($to, $subject, $htmlBody, $fromEmail, $fromName),
            'smtp' => tsSendViaSmtp($to, $subject, $htmlBody, $fromEmail, $fromName),
            default => ['sent' => true, 'driver' => 'log', 'detail' => 'Logged to storage/logs/mail.log'],
        };

        tsLogMailAttempt(
            $result['driver'] ?? $mailer,
            $to,
            $subject,
            $htmlBody,
            !empty($result['sent']) ? 'SENT' : 'FALLBACK_LOGGED',
            (string)($result['detail'] ?? ($result['error'] ?? ''))
        );

        return $result;
    }
}
