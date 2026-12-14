<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Mobile numbers are stored in one standard form, +923001234567 (SRS 11.2).
 * Pakistani numbers are accepted in every common spelling: 0300 1234567, 3001234567,
 * 92 300 1234567, +92 300 1234567, 0092 300 1234567.
 */
final class Phone
{
    public static function normalize(?string $input): ?string
    {
        $input = trim((string) $input);
        $international = str_starts_with($input, '+') || str_starts_with($input, '00');
        $digits = preg_replace('/\D+/', '', $input);
        if (str_starts_with($digits, '00')) {
            $digits = substr($digits, 2);
        }

        return match (true) {
            preg_match('/^03\d{9}$/', $digits) === 1 => '+92' . substr($digits, 1),
            preg_match('/^3\d{9}$/', $digits) === 1 => '+92' . $digits,
            preg_match('/^923\d{9}$/', $digits) === 1 => '+' . $digits,
            $international && preg_match('/^[1-9]\d{7,14}$/', $digits) === 1 => '+' . $digits,
            default => null,
        };
    }

    /** Local spelling for forms: +923001234567 gives 03001234567. */
    public static function local(?string $e164): string
    {
        return $e164 !== null && str_starts_with($e164, '+92') ? '0' . substr($e164, 3) : (string) $e164;
    }

    /** For screens and messages where the whole number is not needed: 0300 ••• 4821. */
    public static function mask(?string $e164): string
    {
        $local = self::local($e164);
        if (strlen($local) < 7) {
            return $local;
        }
        return substr($local, 0, 4) . ' ••• ' . substr($local, -4);
    }
}
