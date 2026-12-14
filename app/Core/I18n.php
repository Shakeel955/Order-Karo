<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Text on customer screens goes through __() so it can be shown in Urdu in Phase 4.
 * The English text is the key. A missing translation falls back to English (P4-I18N-02).
 * Staff screens stay in English (P4-I18N-04).
 */
final class I18n
{
    private static string $locale = 'en';
    private static array $strings = [];

    public static function setLocale(string $locale): void
    {
        self::$locale = in_array($locale, ['en', 'ur'], true) ? $locale : 'en';
        $file = BASE_PATH . '/app/Lang/' . self::$locale . '.php';
        self::$strings = is_file($file) ? (array) require $file : [];
    }

    public static function locale(): string
    {
        return self::$locale;
    }

    public static function isRtl(): bool
    {
        return self::$locale === 'ur';
    }

    public static function get(string $text, array $replace = []): string
    {
        $translated = (string) (self::$strings[$text] ?? $text);
        foreach ($replace as $key => $value) {
            $translated = str_replace(':' . $key, (string) $value, $translated);
        }
        return $translated;
    }
}
