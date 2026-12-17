<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Env;
use App\Core\Logger;

final class EmailProvider
{
    public static function send(string $email, string $subject, string $text, ?string $html = null): array
    {
        $provider = strtolower((string) (Env::get('EMAIL_PROVIDER', 'log') ?: 'log'));

        try {
            if ($provider === 'brevo') {
                [$status, $messageId, $error] = self::sendBrevo($email, $subject, $text, $html);
            } elseif ($provider === 'http') {
                [$status, $messageId, $error] = self::sendHttp($email, $subject, $text);
            } else {
                if ((string) Env::get('APP_ENV', 'development') === 'production') {
                    throw new \RuntimeException('EMAIL_PROVIDER=log is disabled in production.');
                }
                self::writeLog($email, $subject, $text . ($html !== null ? "\n[HTML version attached: " . strlen($html) . " bytes]" : ''));
                $status = 'sent';
                $messageId = 'log-' . bin2hex(random_bytes(6));
                $error = null;
            }
        } catch (\Throwable $e) {
            $status = 'failed';
            $messageId = null;
            $error = substr($e->getMessage(), 0, 250);
            Logger::error('Email delivery failed: ' . $error);
        }

        return ['status' => $status, 'message_id' => $messageId, 'error' => $error, 'provider' => $provider];
    }

    public static function configured(): bool
    {
        $provider = strtolower((string) (Env::get('EMAIL_PROVIDER', 'log') ?: 'log'));
        if ($provider === 'brevo') {
            return trim((string) Env::get('BREVO_API_KEY', '')) !== ''
                && trim((string) Env::get('BREVO_SENDER_EMAIL', '')) !== ''
                && trim((string) Env::get('BREVO_SENDER_NAME', 'Order Karo')) !== '';
        }
        if ($provider === 'http') {
            return trim((string) Env::get('EMAIL_HTTP_URL', '')) !== '';
        }
        return (string) Env::get('APP_ENV', 'development') !== 'production';
    }

    private static function sendBrevo(string $email, string $subject, string $text, ?string $html = null): array
    {
        $apiKey = trim((string) Env::get('BREVO_API_KEY', ''));
        $senderEmail = trim((string) Env::get('BREVO_SENDER_EMAIL', ''));
        $senderName = trim((string) Env::get('BREVO_SENDER_NAME', 'Order Karo'));
        if ($apiKey === '' || $senderEmail === '') {
            throw new \RuntimeException('Brevo API key or sender email is missing.');
        }

        $body = [
            'sender' => ['name' => $senderName, 'email' => $senderEmail],
            'to' => [['email' => $email]],
            'subject' => $subject,
            'textContent' => $text,
        ];
        if ($html !== null) {
            $body['htmlContent'] = $html;
        }
        $payload = json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        $ch = curl_init('https://api.brevo.com/v3/smtp/email');
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $payload,
            CURLOPT_HTTPHEADER => ['accept: application/json', 'api-key: ' . $apiKey, 'content-type: application/json'],
        ]);
        $body = curl_exec($ch);
        $statusCode = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $curlError = curl_error($ch);
        curl_close($ch);
        if ($body === false || $curlError !== '') {
            throw new \RuntimeException('Brevo connection error: ' . $curlError);
        }

        $result = json_decode((string) $body, true);
        if ($statusCode >= 200 && $statusCode < 300) {
            $messageId = is_array($result) && is_string($result['messageId'] ?? null) ? $result['messageId'] : null;
            return ['sent', $messageId, null];
        }
        $message = is_array($result) ? (string) ($result['message'] ?? '') : '';
        throw new \RuntimeException('Brevo returned HTTP ' . $statusCode . ($message !== '' ? ': ' . $message : ''));
    }

    private static function sendHttp(string $email, string $subject, string $text): array
    {
        $url = trim((string) Env::get('EMAIL_HTTP_URL', ''));
        if ($url === '') {
            throw new \RuntimeException('EMAIL_HTTP_URL is missing.');
        }
        $payload = json_encode([
            'to' => $email,
            'subject' => $subject,
            'text' => $text,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        $headers = ['Content-Type: application/json'];
        foreach (array_filter(explode("\n", (string) Env::get('EMAIL_HTTP_HEADERS', ''))) as $header) {
            $headers[] = trim($header);
        }
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_CUSTOMREQUEST => (string) (Env::get('EMAIL_HTTP_METHOD', 'POST') ?: 'POST'),
            CURLOPT_POSTFIELDS => $payload,
            CURLOPT_HTTPHEADER => $headers,
        ]);
        $body = curl_exec($ch);
        $statusCode = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $curlError = curl_error($ch);
        curl_close($ch);
        if ($body === false || $curlError !== '') {
            throw new \RuntimeException('Email gateway connection error: ' . $curlError);
        }
        if ($statusCode >= 200 && $statusCode < 300) {
            $decoded = json_decode((string) $body, true);
            $messageId = is_array($decoded) ? (is_string($decoded['id'] ?? null) ? $decoded['id'] : null) : null;
            return ['sent', $messageId, null];
        }
        throw new \RuntimeException('Email gateway returned HTTP ' . $statusCode);
    }

    private static function writeLog(string $email, string $subject, string $text): void
    {
        $dir = BASE_PATH . '/storage/logs';
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        @file_put_contents($dir . '/email.log', sprintf("[%s] TO %s | %s\n%s\n", gmdate('Y-m-d H:i:s'), $email, $subject, $text), FILE_APPEND | LOCK_EX);
    }
}
