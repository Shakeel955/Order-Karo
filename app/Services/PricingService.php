<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Settings;

/**
 * Order pricing: subtotal, happy-hour, student/staff discount, promo code,
 * loyalty redemption and tax (P3-TAX-01 to 03, P4-PRM-04, P4-LOY-03).
 * Each discount is its own line; tax is rounded once per order.
 * Settings apply to new orders only because the result is snapshotted.
 */
final class PricingService
{
    /**
     * Lines: [['menu_item_id','category_id','line_total_paisa'], ...]
     * Options: promo_code, loyalty_points, loyalty_free_item (bool)
     */
    public static function quote(array $lines, ?array $customer, array $options = []): array
    {
        $subtotal = 0;
        foreach ($lines as $line) {
            $subtotal += (int) $line['line_total_paisa'];
        }

        $happyHour = PromoService::happyHourDiscount($lines);
        $accountPct = 0;
        if ($customer !== null) {
            $accountPct = ($customer['role'] ?? '') === 'customer'
                ? Settings::int('student_discount_pct')
                : Settings::int('staff_discount_pct');
        }
        $accountDiscount = intdiv(max(0, $subtotal - $happyHour) * $accountPct, 100);

        $promo = null;
        $promoDiscount = 0;
        $promoCode = trim((string) ($options['promo_code'] ?? ''));
        if ($promoCode !== '') {
            [$promo, $promoDiscount] = PromoService::validatePromo(
                $promoCode, $lines, $customer === null ? null : (int) $customer['id'], $subtotal
            );
            // The code states what it can combine with (P4-PRM-04).
            if ((int) $promo['combine_with_account_discount'] !== 1) {
                $accountDiscount = 0;
            }
            if ((int) $promo['combine_with_happy_hour'] !== 1) {
                $happyHour = 0;
            }
        }

        $afterDiscounts = max(0, $subtotal - $happyHour - $accountDiscount - $promoDiscount);

        $loyaltyPoints = 0;
        $loyaltyDiscount = 0;
        if ($customer !== null && ($customer['role'] ?? '') === 'customer') {
            if (!empty($options['loyalty_free_item'])) {
                [$loyaltyPoints, $loyaltyDiscount] = self::freeItemRedemption($lines, (int) $customer['id'], $afterDiscounts);
            }
            if ($loyaltyDiscount === 0 && (int) ($options['loyalty_points'] ?? 0) > 0) {
                [$loyaltyPoints, $loyaltyDiscount] = LoyaltyService::quoteRedemption(
                    (int) $customer['id'], (int) $options['loyalty_points'], $afterDiscounts
                );
            }
        }

        $taxable = max(0, $afterDiscounts - $loyaltyDiscount);
        $rateBp = Settings::int('tax_rate_bp');
        $includeTax = Settings::bool('prices_include_tax');
        if ($rateBp <= 0) {
            $tax = 0;
            $total = $taxable;
        } elseif ($includeTax) {
            $tax = (int) round($taxable * $rateBp / (10000 + $rateBp));
            $total = $taxable;
        } else {
            $tax = (int) round($taxable * $rateBp / 10000);
            $total = $taxable + $tax;
        }

        return [
            'subtotal_paisa' => $subtotal,
            'happy_hour_discount_paisa' => $happyHour,
            'account_discount_paisa' => $accountDiscount,
            'account_discount_pct' => $accountPct,
            'promo' => $promo,
            'promo_discount_paisa' => $promoDiscount,
            'loyalty_points_redeemed' => $loyaltyPoints,
            'loyalty_discount_paisa' => $loyaltyDiscount,
            'discount_paisa' => $happyHour + $accountDiscount + $promoDiscount + $loyaltyDiscount,
            'tax_paisa' => $tax,
            'tax_rate_bp' => $rateBp,
            'prices_include_tax' => $includeTax,
            'total_paisa' => $total,
        ];
    }

    /** Redeem one block of points for the Admin-chosen free item in the cart. */
    private static function freeItemRedemption(array $lines, int $userId, int $maxDiscount): array
    {
        $freeItemId = Settings::int('loyalty_free_item_id');
        if ($freeItemId <= 0) {
            return [0, 0];
        }
        $block = max(1, Settings::int('loyalty_redeem_points'));
        if (LoyaltyService::balance($userId) < $block) {
            return [0, 0];
        }
        foreach ($lines as $line) {
            if ((int) ($line['menu_item_id'] ?? 0) === $freeItemId && (int) ($line['quantity'] ?? 1) >= 1) {
                $unit = (int) ($line['unit_paisa'] ?? intdiv((int) $line['line_total_paisa'], max(1, (int) ($line['quantity'] ?? 1))));
                return [$block, min($unit, $maxDiscount)];
            }
        }
        return [0, 0];
    }

    /** Estimated wait range for checkout (P2-ORD-01). */
    public static function estimatedWait(): array
    {
        $base = max(1, Settings::int('base_wait_minutes'));
        $ahead = (int) \App\Core\Database::value(
            "SELECT COUNT(*) FROM orders WHERE status IN ('confirmed', 'preparing')"
        );
        $recent = \App\Core\Database::fetchAll(
            "SELECT confirmed_at, ready_at FROM orders
             WHERE status IN ('ready', 'completed') AND confirmed_at IS NOT NULL AND ready_at IS NOT NULL
             ORDER BY ready_at DESC LIMIT 20"
        );
        $average = $base;
        if ($recent !== []) {
            $sum = 0;
            foreach ($recent as $row) {
                $sum += max(1, (int) round((strtotime($row['ready_at'] . ' UTC') - strtotime($row['confirmed_at'] . ' UTC')) / 60));
            }
            $average = max(1, (int) round($sum / count($recent)));
        }
        if ($ahead === 0) {
            return ['min' => $base, 'max' => $base + 5, 'label' => $base . ' to ' . ($base + 5) . ' minutes', 'orders_ahead' => 0];
        }
        $estimate = $base + (int) ceil($ahead * $average / 2);
        return [
            'min' => $estimate,
            'max' => $estimate + 5,
            'label' => $estimate . ' to ' . ($estimate + 5) . ' minutes',
            'orders_ahead' => $ahead,
        ];
    }
}
