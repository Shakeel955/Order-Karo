<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\AuditLog;
use App\Core\Auth;
use App\Core\Config;
use App\Core\Database;
use App\Core\Env;
use App\Core\Logger;
use App\Core\Phone;

/**
 * Sends one-time codes by SMS. A provider interface (NFR-16, open item O2):
 * today a development provider that writes the code to storage/logs/sms.log;
 * an HTTP gateway is used as soon as credentials exist in .env.
 */
final class SmsProvider
{
    /** Sends a message. Returns the provider message id when the provider accepted it. */
    public static function send(string $mobile, string $message, string $purpose = 'otp', string $channel = 'sms'): array
    {
        $channel = $channel === 'whatsapp' ? 'whatsapp' : 'sms';
        $provider = (string) (Env::get(strtoupper($channel) . '_PROVIDER', 'log') ?: 'log');
        $attempt = 1;
        $status = 'failed';
        $messageId = null;
        $error = null;
        $sentAt = null;

        try {
            if ($provider === 'twilio') {
                [$status, $messageId, $error, $sentAt] = self::sendTwilio($mobile, $message);
            } elseif ($provider === 'http') {
                [$status, $messageId, $error, $sentAt] = self::sendHttp($mobile, $message, $channel);
            } else {
                if ((string) Env::get('APP_ENV', 'development') === 'production') {
                    throw new \RuntimeException('SMS_PROVIDER=log is disabled in production. Configure Twilio or an HTTP SMS gateway.');
                }
                // Development provider: the message goes to storage/logs/sms.log
                // instead of a phone. Never to the general application log.
                self::writeSmsLog($mobile, $message, $channel);
                $status = 'sent';
                $messageId = 'log-' . bin2hex(random_bytes(6));
                $sentAt = now_utc();
            }
        } catch (\Throwable $e) {
            $error = substr($e->getMessage(), 0, 250);
            // Retry once (NFR-16 allows up to three attempts; the second covers a hiccup).
            $attempt++;
            if ($attempt <= 3) {
                try {
                    if ($provider === 'twilio') {
                        [$status, $messageId, $error, $sentAt] = self::sendTwilio($mobile, $message);
                    } elseif ($provider === 'http') {
                        [$status, $messageId, $error, $sentAt] = self::sendHttp($mobile, $message, $channel);
                    } else {
                        if ((string) Env::get('APP_ENV', 'development') === 'production') {
                            throw new \RuntimeException('SMS_PROVIDER=log is disabled in production.');
                        }
                        self::writeSmsLog($mobile, $message, $channel);
                        $status = 'sent';
                        $messageId = 'log-' . bin2hex(random_bytes(6));
                        $sentAt = now_utc();
                    }
                } catch (\Throwable $e2) {
                    $error = substr($e2->getMessage(), 0, 250);
                }
            }
        }

        $logged = ['channel' => $channel, 'recipient' => $mobile, 'purpose' => $purpose, 'provider' => $provider, 'status' => $status, 'attempts' => $attempt, 'provider_message_id' => $messageId, 'error' => $error, 'created_at' => now_utc(), 'sent_at' => $sentAt];
        Database::insert('messages_log', $logged);
        return ['status' => $status, 'message_id' => $messageId, 'error' => $error];
    }

    /** @return array{0:string,1:?string,2:?string,3:?string} status, provider id, error, sent time */
    private static function sendTwilio(string $mobile, string $message): array
    {
        $sid = trim((string) Env::get('TWILIO_ACCOUNT_SID', ''));
        $token = (string) Env::get('TWILIO_AUTH_TOKEN', '');
        $from = trim((string) Env::get('TWILIO_FROM_NUMBER', ''));
        if ($sid === '' || $token === '' || $from === '') {
            throw new \RuntimeException('Twilio credentials are incomplete. Set TWILIO_ACCOUNT_SID, TWILIO_AUTH_TOKEN and TWILIO_FROM_NUMBER.');
        }

        $url = 'https://api.twilio.com/2010-04-01/Accounts/' . rawurlencode($sid) . '/Messages.json';
        $body = http_build_query(['To' => $mobile, 'From' => $from, 'Body' => $message], '', '&');
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => ['Content-Type: application/x-www-form-urlencoded'],
            CURLOPT_USERPWD => $sid . ':' . $token,
        ]);
        $response = curl_exec($ch);
        $httpStatus = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $curlError = curl_error($ch);
        curl_close($ch);
        if ($response === false || $curlError !== '') {
            throw new \RuntimeException('Twilio connection error: ' . $curlError);
        }

        $payload = json_decode((string) $response, true);
        $providerMessageId = is_array($payload) ? ($payload['sid'] ?? null) : null;
        if ($httpStatus >= 200 && $httpStatus < 300 && is_string($providerMessageId) && $providerMessageId !== '') {
            return ['sent', $providerMessageId, null, now_utc()];
        }
        $providerError = is_array($payload) ? (string) ($payload['message'] ?? '') : '';
        throw new \RuntimeException('Twilio returned HTTP ' . $httpStatus . ($providerError !== '' ? ': ' . $providerError : ''));
    }

    /** @return array{0:string,1:?string,2:?string,3:?string} status, provider id, error, sent time */
    private static function sendHttp(string $mobile, string $message, string $channel = 'sms'): array
    {
        $prefix = strtoupper($channel);
        $url = (string) Env::get($prefix . '_HTTP_URL', '');
        if ($url === '') {
            throw new \RuntimeException($prefix . '_HTTP_URL is not configured.');
        }
        $template = (string) Env::get($prefix . '_HTTP_BODY', '');
        if ($template === '') {
            $body = json_encode(['to' => $mobile, 'message' => $message]);
        } else {
            // Escape for JSON string context so a message can never break out of it.
            $escape = fn (string $v): string => substr((string) json_encode($v), 1, -1);
            $body = str_replace(['{to}', '{message}'], [$escape($mobile), $escape($message)], $template);
        }
        $headers = [];
        foreach (array_filter(explode("\n", (string) Env::get($prefix . '_HTTP_HEADERS', ''))) as $header) {
            $headers[] = trim($header);
        }
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 10,
            CURLOPT_CUSTOMREQUEST => (string) (Env::get($prefix . '_HTTP_METHOD', 'POST') ?: 'POST'),
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => array_merge(['Content-Type: application/json'], $headers),
        ]);
        $response = curl_exec($ch);
        $httpStatus = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $curlError = curl_error($ch);
        curl_close($ch);
        if ($response === false || $curlError !== '') {
            throw new \RuntimeException(strtoupper($channel) . " gateway error: $curlError");
        }
        if ($httpStatus >= 200 && $httpStatus < 300) {
            return ['sent', 'http-' . substr(md5((string) $response), 0, 12), null, now_utc()];
        }
        throw new \RuntimeException(strtoupper($channel) . " gateway returned HTTP $httpStatus");
    }

    private static function writeSmsLog(string $mobile, string $message, string $channel = 'sms'): void
    {
        $dir = BASE_PATH . '/storage/logs';
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        @file_put_contents(
            $dir . '/sms.log',
            sprintf("[%s] %s to %s: %s\n", gmdate('Y-m-d H:i:s'), strtoupper($channel), $mobile, $message),
            FILE_APPEND | LOCK_EX
        );
    }

    /** True when a real provider is configured, so OTP sign-in may be offered (LOG-03, open item O2). */
    public static function otpAvailable(string $channel = 'sms'): bool
    {
        $channel = $channel === 'whatsapp' ? 'whatsapp' : 'sms';
        $prefix = strtoupper($channel);
        $provider = (string) (Env::get($prefix . '_PROVIDER', 'log') ?: 'log');
        if ((string) Env::get('APP_ENV', 'development') === 'production' && $provider === 'log') {
            return false;
        }
        if ($provider === 'twilio') {
            return trim((string) Env::get('TWILIO_ACCOUNT_SID', '')) !== ''
                && trim((string) Env::get('TWILIO_AUTH_TOKEN', '')) !== ''
                && trim((string) Env::get('TWILIO_FROM_NUMBER', '')) !== '';
        }
        return $provider !== 'http' || (string) Env::get($prefix . '_HTTP_URL', '') !== '';
    }

    /** WhatsApp is offered only when a real HTTP provider is configured. */
    public static function whatsappAvailable(): bool
    {
        return (string) Env::get('WHATSAPP_PROVIDER', 'log') === 'http'
            && (string) Env::get('WHATSAPP_HTTP_URL', '') !== '';
    }
}
