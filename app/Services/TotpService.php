<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Env;

/** RFC 6238 time-based one-time passwords (SHA-1, 6 digits, 30 s) plus small secret helpers. */
final class TotpService
{
    private const ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    public static function newSecret(): string
    {
        return self::base32Encode(random_bytes(20));
    }

    public static function base32Encode(string $bytes): string
    {
        $bits = '';
        foreach (str_split($bytes) as $char) {
            $bits .= str_pad(decbin(ord($char)), 8, '0', STR_PAD_LEFT);
        }
        $out = '';
        foreach (str_split($bits, 5) as $chunk) {
            $out .= self::ALPHABET[bindec(str_pad($chunk, 5, '0'))];
        }
        return $out;
    }

    public static function base32Decode(string $text): string
    {
        $bits = '';
        foreach (str_split(strtoupper(preg_replace('/[^A-Za-z2-7]/', '', $text) ?? '')) as $char) {
            $bits .= str_pad(decbin((int) strpos(self::ALPHABET, $char)), 5, '0', STR_PAD_LEFT);
        }
        $out = '';
        foreach (str_split($bits, 8) as $byte) {
            if (strlen($byte) === 8) {
                $out .= chr(bindec($byte));
            }
        }
        return $out;
    }

    public static function code(string $secret, int $timestamp, int $digits = 6): string
    {
        $counter = pack('J', intdiv($timestamp, 30));
        $hash = hash_hmac('sha1', $counter, self::base32Decode($secret), true);
        $offset = ord($hash[19]) & 0x0F;
        $value = ((ord($hash[$offset]) & 0x7F) << 24) | (ord($hash[$offset + 1]) << 16)
            | (ord($hash[$offset + 2]) << 8) | ord($hash[$offset + 3]);
        return str_pad((string) ($value % (10 ** $digits)), $digits, '0', STR_PAD_LEFT);
    }

    /**
     * Returns the matching 30-second step number, or null. Allows one step either side for clock drift.
     * The caller stores the step and refuses a step it has already accepted (no replay).
     */
    public static function verify(string $secret, string $input, ?int $now = null): ?int
    {
        $input = preg_replace('/\s+/', '', $input) ?? '';
        if (!preg_match('/^\d{6}$/', $input)) {
            return null;
        }
        $now ??= time();
        for ($drift = -1; $drift <= 1; $drift++) {
            $at = $now + $drift * 30;
            if (hash_equals(self::code($secret, $at), $input)) {
                return intdiv($at, 30);
            }
        }
        return null;
    }

    public static function uri(string $label, string $secret): string
    {
        return 'otpauth://totp/' . rawurlencode('Order Karo:' . $label)
            . '?secret=' . $secret . '&issuer=' . rawurlencode('Order Karo') . '&algorithm=SHA1&digits=6&period=30';
    }

    // ---- Secret at rest: AES-256-GCM, key from APP_KEY (falls back to the gateway secret). ----

    public static function seal(string $secret): string
    {
        $iv = random_bytes(12);
        $cipher = openssl_encrypt($secret, 'aes-256-gcm', self::key(), OPENSSL_RAW_DATA, $iv, $tag);
        return base64_encode($iv . $tag . (string) $cipher);
    }

    public static function open(string $sealed): ?string
    {
        $raw = base64_decode($sealed, true);
        if ($raw === false || strlen($raw) < 29) {
            return null;
        }
        $plain = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', self::key(), OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16));
        return $plain === false ? null : $plain;
    }

    private static function key(): string
    {
        $base = trim((string) Env::get('APP_KEY', '')) ?: trim((string) Env::get('PAYMENT_GATEWAY_SECRET', ''));
        if ($base === '') {
            if (Env::get('APP_ENV', 'development') === 'production') {
                throw new \RuntimeException('APP_KEY must be set in production.');
            }
            $base = 'order-karo-dev-only-key';
        }
        return hash('sha256', 'totp|' . $base, true);
    }
}
