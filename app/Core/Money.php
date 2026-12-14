<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Money is kept as whole numbers in paisa, never as decimals (BR-01).
 */
final class Money
{
    /** 41400 gives "Rs 414"; 41450 gives "Rs 414.50". */
    public static function format(int $paisa): string
    {
        $sign = $paisa < 0 ? '−' : '';
        $paisa = abs($paisa);
        $rupees = intdiv($paisa, 100);
        $rest = $paisa % 100;
        return $sign . 'Rs ' . number_format($rupees) . ($rest > 0 ? '.' . str_pad((string) $rest, 2, '0', STR_PAD_LEFT) : '');
    }

    /** Rupees typed in a form ("280", "280.50", "1,150") to paisa. Invalid text gives 0. */
    public static function toPaisa(string|int|float|null $rupees): int
    {
        $clean = str_replace([',', ' '], '', trim((string) $rupees));
        if ($clean === '' || !is_numeric($clean)) {
            return 0;
        }
        return (int) round(((float) $clean) * 100);
    }

    /** Paisa to a plain rupee string for form fields: 28000 gives "280". */
    public static function toInput(int $paisa): string
    {
        return $paisa % 100 === 0 ? (string) intdiv($paisa, 100) : number_format($paisa / 100, 2, '.', '');
    }
}
