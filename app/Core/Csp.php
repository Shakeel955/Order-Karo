<?php
declare(strict_types=1);

namespace App\Core;

/** One random nonce per request for the Content-Security-Policy (inline scripts need it; inline event handlers are not allowed). */
final class Csp
{
    private static ?string $nonce = null;

    public static function nonce(): string
    {
        return self::$nonce ??= rtrim(strtr(base64_encode(random_bytes(16)), '+/', '-_'), '=');
    }

    public static function reset(): void
    {
        self::$nonce = null;
    }
}
