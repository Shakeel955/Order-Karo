<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Reads the defaults in app/config.php with dot notation: Config::get('lockout.minutes').
 * Values the Admin can change at runtime live in Settings instead.
 */
final class Config
{
    private static array $items = [];

    public static function load(): void
    {
        if (self::$items === []) {
            self::$items = require BASE_PATH . '/app/config.php';
        }
    }

    public static function get(string $key, mixed $default = null): mixed
    {
        self::load();
        $value = self::$items;
        foreach (explode('.', $key) as $part) {
            if (!is_array($value) || !array_key_exists($part, $value)) {
                return $default;
            }
            $value = $value[$part];
        }
        return $value;
    }
}
