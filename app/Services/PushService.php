<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use App\Core\Env;
use App\Core\Logger;

/**
 * Web Push (Phase 5): "your order is ready" on the customer's phone even when the app is closed.
 * Standard VAPID + aes128gcm (RFC 8030, 8291, 8292), written against PHP's built-in OpenSSL so no library
 * and no paid service is needed. Off until VAPID_PUBLIC_KEY and VAPID_PRIVATE_KEY are set (scripts/vapid.php makes them).
 */
final class PushService
{
    public static function enabled(): bool
    {
        return (string) Env::get('VAPID_PUBLIC_KEY', '') !== '' && (string) Env::get('VAPID_PRIVATE_KEY', '') !== '';
    }

    public static function publicKey(): string
    {
        return (string) Env::get('VAPID_PUBLIC_KEY', '');
    }

    public static function subscribe(int $userId, string $endpoint, string $p256dh, string $auth): void
    {
        if (!str_starts_with($endpoint, 'https://') || strlen($endpoint) > 1000 || $p256dh === '' || $auth === ''
            || strlen(self::b64d($p256dh)) !== 65 || strlen(self::b64d($auth)) < 16) {
            throw new \App\Core\DomainException('That notification subscription is not valid.');
        }
        $hash = hash('sha256', $endpoint);
        Database::run('DELETE FROM push_subscriptions WHERE endpoint_hash = ?', [$hash]);
        Database::insert('push_subscriptions', [
            'user_id' => $userId, 'endpoint_hash' => $hash, 'endpoint' => $endpoint,
            'p256dh' => $p256dh, 'auth' => $auth, 'created_at' => now_utc(),
        ]);
    }

    public static function unsubscribe(int $userId, string $endpoint): void
    {
        Database::run('DELETE FROM push_subscriptions WHERE user_id = ? AND endpoint_hash = ?', [$userId, hash('sha256', $endpoint)]);
    }

    public static function hasSubscription(int $userId): bool
    {
        return Database::exists('SELECT 1 FROM push_subscriptions WHERE user_id = ?', [$userId]);
    }

    /** Best effort: a failed push never blocks an order. Dead subscriptions (404/410) are removed. */
    public static function sendToUser(int $userId, string $title, string $body, string $link = '/'): int
    {
        if (!self::enabled()) {
            return 0;
        }
        $sent = 0;
        foreach (Database::fetchAll('SELECT * FROM push_subscriptions WHERE user_id = ? LIMIT 5', [$userId]) as $sub) {
            try {
                $payload = json_encode(['title' => $title, 'body' => $body, 'url' => $link], JSON_UNESCAPED_UNICODE);
                $status = self::deliver($sub, (string) $payload);
                if ($status === 404 || $status === 410) {
                    Database::run('DELETE FROM push_subscriptions WHERE id = ?', [(int) $sub['id']]);
                } elseif ($status >= 200 && $status < 300) {
                    $sent++;
                } else {
                    Logger::error('Push refused', ['status' => $status, 'host' => parse_url((string) $sub['endpoint'], PHP_URL_HOST)]);
                }
            } catch (\Throwable $e) {
                Logger::error('Push failed', ['error' => $e->getMessage(), 'at' => basename($e->getFile()) . ':' . $e->getLine()]);
            }
        }
        return $sent;
    }

    /** Builds and sends one encrypted message; returns the HTTP status. Public for tests. */
    public static function deliver(array $sub, string $payload): int
    {
        $request = self::buildRequest((string) $sub['endpoint'], (string) $sub['p256dh'], (string) $sub['auth'], $payload);
        $ch = curl_init((string) $sub['endpoint']);
        curl_setopt_array($ch, [
            CURLOPT_POST => true, CURLOPT_POSTFIELDS => $request['body'], CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 4, CURLOPT_CONNECTTIMEOUT => 3, CURLOPT_HTTPHEADER => $request['headers'],
        ]);
        curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        return $status;
    }

    /** @return array{body:string, headers:string[]} */
    public static function buildRequest(string $endpoint, string $p256dhB64, string $authB64, string $payload): array
    {
        $uaPublic = self::b64d($p256dhB64);
        $authSecret = self::b64d($authB64);

        $ephemeral = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC, 'private_key_bits' => 2048]);
        $d = openssl_pkey_get_details($ephemeral)['ec'];
        $asPublic = "\x04" . str_pad($d['x'], 32, "\0", STR_PAD_LEFT) . str_pad($d['y'], 32, "\0", STR_PAD_LEFT);

        $peer = openssl_pkey_get_public(self::pem('PUBLIC KEY', hex2bin('3059301306072a8648ce3d020106082a8648ce3d030107034200') . $uaPublic));
        $shared = openssl_pkey_derive($peer, $ephemeral, 32);
        if ($shared === false) {
            throw new \RuntimeException('Key agreement failed.');
        }
        $ikm = hash_hkdf('sha256', $shared, 32, "WebPush: info\0" . $uaPublic . $asPublic, $authSecret);
        $salt = random_bytes(16);
        $cek = hash_hkdf('sha256', $ikm, 16, "Content-Encoding: aes128gcm\0", $salt);
        $nonce = hash_hkdf('sha256', $ikm, 12, "Content-Encoding: nonce\0", $salt);
        $tag = '';
        $cipher = openssl_encrypt($payload . "\x02", 'aes-128-gcm', $cek, OPENSSL_RAW_DATA, $nonce, $tag, '', 16);
        $body = $salt . pack('N', 4096) . chr(65) . $asPublic . $cipher . $tag;

        $parts = parse_url($endpoint);
        $audience = $parts['scheme'] . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
        $jwt = self::vapidJwt($audience);
        return ['body' => $body, 'headers' => [
            'Content-Type: application/octet-stream', 'Content-Encoding: aes128gcm', 'TTL: 3600', 'Urgency: high',
            'Authorization: vapid t=' . $jwt . ', k=' . self::publicKey(),
        ]];
    }

    private static function vapidJwt(string $audience): string
    {
        $subject = (string) Env::get('APP_URL', 'https://order-karo-woad.vercel.app');
        $header = self::b64e((string) json_encode(['typ' => 'JWT', 'alg' => 'ES256']));
        $claims = self::b64e((string) json_encode(['aud' => $audience, 'exp' => time() + 12 * 3600, 'sub' => str_starts_with($subject, 'https://') ? $subject : 'https://order-karo-woad.vercel.app']));
        $input = $header . '.' . $claims;

        $private = openssl_pkey_get_private(self::pem('EC PRIVATE KEY',
            hex2bin('30770201010420') . self::b64d((string) Env::get('VAPID_PRIVATE_KEY', ''))
            . hex2bin('a00a06082a8648ce3d030107a14403420004') . substr(self::b64d(self::publicKey()), 1)));
        if ($private === false || !openssl_sign($input, $der, $private, OPENSSL_ALGO_SHA256)) {
            throw new \RuntimeException('Could not sign the push request.');
        }
        return $input . '.' . self::b64e(self::derToRaw($der));
    }

    /** ECDSA DER signature to the fixed 64-byte R||S that JWT expects. */
    private static function derToRaw(string $der): string
    {
        $offset = 3;
        $rLen = ord($der[$offset]);
        $r = substr($der, $offset + 1, $rLen);
        $offset += $rLen + 2;
        $sLen = ord($der[$offset]);
        $s = substr($der, $offset + 1, $sLen);
        return str_pad(ltrim($r, "\0"), 32, "\0", STR_PAD_LEFT) . str_pad(ltrim($s, "\0"), 32, "\0", STR_PAD_LEFT);
    }

    private static function pem(string $label, string $der): string
    {
        return "-----BEGIN $label-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END $label-----\n";
    }

    private static function b64e(string $raw): string
    {
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }

    private static function b64d(string $text): string
    {
        return (string) base64_decode(strtr($text, '-_', '+/') . str_repeat('=', (4 - strlen($text) % 4) % 4), true);
    }
}
