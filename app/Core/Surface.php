<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Which look the customer sees: "web" (browser, desktop or phone, chosen by screen width in CSS)
 * or "app" (the installed Android app, which opens /?source=app and then keeps a cookie).
 */
final class Surface
{
    public static function isApp(): bool
    {
        $query = (string) ($_GET['source'] ?? ($_GET['surface'] ?? ''));
        if ($query === 'web') {
            return false;
        }
        return $query === 'app' || (string) ($_COOKIE['ok_surface'] ?? '') === 'app';
    }

    public static function name(): string
    {
        return self::isApp() ? 'app' : 'web';
    }
}
