<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\AuditLog;
use App\Core\Clock;
use App\Core\Database;
use App\Core\DomainException;
use App\Core\Settings;

/**
 * Insights and fraud flags (P5-INS-01 to 05). Flags never block anything
 * automatically; they wait for Admin review.
 */
final class InsightService
{
    /** Reorder suggestions from average daily use and lead time (P5-INS-01). */
    public static function reorderSuggestions(): array
    {
        $window = max(1, Settings::int('reorder_window_days'));
        $leadDays = max(0, Settings::int('supplier_lead_days'));
        $since = Clock::addSeconds(-$window * 86400);
        $suggestions = [];
        foreach (StockService::items() as $item) {
            $used = (int) Database::value(
                "SELECT COALESCE(-SUM(quantity_milli), 0) FROM stock_movements
                 WHERE stock_item_id = ? AND type IN ('sale', 'wastage') AND quantity_milli < 0 AND created_at >= ?",
                [(int) $item['id'], $since]
            );
            $dailyUse = $used / $window;
            $onHand = $item['on_hand_milli'];
            $daysLeft = $dailyUse > 0 ? $onHand / $dailyUse : null;
            $low = $item['is_low'];
            $aboutToRunOut = $daysLeft !== null && $daysLeft <= $leadDays + 2;
            if (!$low && !$aboutToRunOut) {
                continue;
            }
            // Order enough for the lead time plus a week, at least to threshold x2.
            $target = max(
                (int) $item['low_threshold_milli'] * 2,
                (int) ceil($dailyUse * ($leadDays + 7))
            );
            $suggested = max(0, $target - $onHand);
            $suggestions[] = [
                'stock_item_id' => (int) $item['id'],
                'name' => $item['name'],
                'unit' => $item['unit'],
                'on_hand_milli' => $onHand,
                'daily_use_milli' => (int) round($dailyUse),
                'days_left' => $daysLeft === null ? null : round($daysLeft, 1),
                'suggested_milli' => $suggested,
                'suggested_quantity' => $suggested / 1000,
                'last_unit_cost_paisa' => PurchasingService::lastUnitCost((int) $item['id']),
            ];
        }
        return $suggestions;
    }

    /** One click creates a Draft purchase order from a suggestion. */
    public static function draftPoFromSuggestion(int $supplierId, int $stockItemId, array $actor): array
    {
        foreach (self::reorderSuggestions() as $suggestion) {
            if ($suggestion['stock_item_id'] === $stockItemId) {
                return PurchasingService::createPurchaseOrder($supplierId, [[
                    'stock_item_id' => $stockItemId,
                    'quantity' => max(0.001, $suggestion['suggested_quantity']),
                    'expected_unit_cost_paisa' => $suggestion['last_unit_cost_paisa'],
                ]], 'Created from reorder suggestion', $actor);
            }
        }
        throw new DomainException('That item no longer needs reordering.');
    }

    /**
     * Peak-hour forecast (P5-INS-02): expected orders per hour for the coming
     * days from the same weekdays in past weeks. Appears only after 4 weeks
     * of data; includes forecast against actual for past days.
     */
    public static function peakHourForecast(int $daysAhead = 3): array
    {
        $firstOrder = Database::value('SELECT MIN(placed_at) FROM orders');
        $weeksOfData = $firstOrder === null
            ? 0
            : (time() - strtotime($firstOrder . ' UTC')) / (7 * 86400);
        if ($weeksOfData < 4) {
            return [
                'available' => false,
                'weeks_of_data' => round($weeksOfData, 1),
                'message' => 'The forecast appears after 4 weeks of order data. '
                    . 'So far there are ' . round($weeksOfData, 1) . ' weeks.',
                'forecast' => [],
                'actuals' => [],
            ];
        }
        $forecast = [];
        for ($offset = 1; $offset <= $daysAhead; $offset++) {
            $date = new \DateTime(Clock::today(), Clock::zone());
            $date->modify('+' . $offset . ' days');
            $weekday = (int) $date->format('w');
            $hours = [];
            for ($hour = 0; $hour < 24; $hour++) {
                // Average orders in this hour on the same weekday, past 4 weeks.
                $count = (int) Database::value(
                    "SELECT COUNT(*) FROM orders
                     WHERE DAYOFWEEK(CONVERT_TZ(placed_at, '+00:00', '+05:00')) - 1 = ?
                       AND HOUR(CONVERT_TZ(placed_at, '+00:00', '+05:00')) = ?
                       AND placed_at >= ? AND placed_at < ?",
                    [$weekday, $hour, Clock::addSeconds(-28 * 86400), Clock::addSeconds(0)]
                );
                $hours[$hour] = round($count / 4, 1);
            }
            $forecast[] = [
                'date' => $date->format('Y-m-d'),
                'day' => $date->format('l'),
                'hours' => $hours,
                'expected_orders' => round(array_sum($hours), 1),
                'peak_hour' => array_search(max($hours), $hours, true),
            ];
        }
        // Forecast against actual for the last 3 days (same method, shifted).
        $actuals = [];
        for ($offset = 3; $offset >= 1; $offset--) {
            $date = new \DateTime(Clock::today(), Clock::zone());
            $date->modify('-' . $offset . ' days');
            [$start, $end] = Clock::dayRange($date->format('Y-m-d'));
            $actual = (int) Database::value(
                'SELECT COUNT(*) FROM orders WHERE placed_at >= ? AND placed_at < ?',
                [$start, $end]
            );
            $weekday = (int) $date->format('w');
            $pastSameWeekday = (int) Database::value(
                "SELECT COUNT(*) FROM orders
                 WHERE DAYOFWEEK(CONVERT_TZ(placed_at, '+00:00', '+05:00')) - 1 = ?
                   AND placed_at >= ? AND placed_at < ?",
                [$weekday, Clock::addSeconds(-($offset + 28) * 86400), $start]
            );
            $actuals[] = [
                'date' => $date->format('Y-m-d'),
                'day' => $date->format('l'),
                'actual_orders' => $actual,
                'forecast_orders' => round($pastSameWeekday / 4, 1),
            ];
        }
        return [
            'available' => true,
            'weeks_of_data' => round($weeksOfData, 1),
            'forecast' => $forecast,
            'actuals' => $actuals,
        ];
    }

    /** Slow-moving items below the sales threshold (P5-INS-03). */
    public static function slowMoving(): array
    {
        $days = max(1, Settings::int('slow_moving_days'));
        $threshold = Settings::int('slow_moving_threshold');
        $since = Clock::addSeconds(-$days * 86400);
        $rows = Database::fetchAll(
            "SELECT mi.id, mi.name, mi.price_paisa, c.name AS category_name,
                    COALESCE((SELECT SUM(oi.quantity) FROM order_items oi
                              JOIN orders o ON o.id = oi.order_id
                              JOIN payments p ON p.order_id = o.id AND p.status = 'paid'
                              WHERE oi.menu_item_id = mi.id AND p.confirmed_at >= ?), 0) AS sold
             FROM menu_items mi JOIN menu_categories c ON c.id = mi.category_id
             WHERE mi.is_active = TRUE ORDER BY sold, mi.name",
            [$since]
        );
        $slow = [];
        foreach ($rows as $row) {
            if ((int) $row['sold'] < $threshold) {
                $row['sold'] = (int) $row['sold'];
                $row['suggestion'] = (int) $row['sold'] === 0
                    ? 'No sales in ' . $days . ' days — consider removing it or a happy-hour discount.'
                    : 'Only ' . $row['sold'] . ' sold in ' . $days . ' days — consider a promo or happy-hour discount.';
                $slow[] = $row;
            }
        }
        return $slow;
    }

    /** "Students who ordered X also added Y" (P5-INS-04), up to 3 available. */
    public static function alsoAdded(array $cartMenuItemIds): array
    {
        if (!Settings::bool('also_added_enabled') || $cartMenuItemIds === []) {
            return [];
        }
        $ids = array_values(array_unique(array_map('intval', $cartMenuItemIds)));
        $marks = implode(',', array_fill(0, count($ids), '?'));
        $rows = Database::fetchAll(
            "SELECT oi2.menu_item_id, COUNT(DISTINCT oi2.order_id) AS together
             FROM order_items oi1
             JOIN order_items oi2 ON oi2.order_id = oi1.order_id
                  AND oi2.menu_item_id IS NOT NULL AND oi2.menu_item_id NOT IN ($marks)
             WHERE oi1.menu_item_id IN ($marks)
             GROUP BY oi2.menu_item_id ORDER BY together DESC LIMIT 10",
            [...$ids, ...$ids]
        );
        $suggestions = [];
        foreach ($rows as $row) {
            $item = MenuService::itemForSale((int) $row['menu_item_id']);
            if ($item === null || MenuService::isSoldOut($item)) {
                continue;
            }
            $item['together'] = (int) $row['together'];
            $suggestions[] = $item;
            if (count($suggestions) >= 3) {
                break;
            }
        }
        return $suggestions;
    }

    // ---------- Fraud flags (P5-INS-05) ----------

    public static function flags(string $status = 'new'): array
    {
        $where = '1 = 1';
        $params = [];
        if (in_array($status, ['new', 'reviewed', 'dismissed'], true)) {
            $where = 'status = ?';
            $params[] = $status;
        }
        return Database::fetchAll(
            "SELECT * FROM fraud_flags WHERE $where ORDER BY created_at DESC, id DESC LIMIT 200",
            $params
        );
    }

    public static function reviewFlag(int $id, string $status, ?string $note, array $admin): array
    {
        if (!in_array($status, ['reviewed', 'dismissed'], true)) {
            throw new DomainException('Mark the flag reviewed or dismissed.');
        }
        $flag = Database::fetch('SELECT * FROM fraud_flags WHERE id = ?', [$id])
            ?? throw new DomainException('That fraud flag does not exist.');
        Database::update('fraud_flags', [
            'status' => $status,
            'note' => trim((string) $note) ?: null,
            'reviewed_by_user_id' => (int) $admin['id'],
            'reviewed_by_name' => $admin['full_name'],
            'reviewed_at' => now_utc(),
        ], ['id' => $id]);
        AuditLog::record('fraud_flag_' . $status, 'fraud_flag', $id, null, ['note' => $note]);
        return Database::fetch('SELECT * FROM fraud_flags WHERE id = ?', [$id]);
    }

    private static function raise(
        string $rule,
        string $subjectType,
        ?int $subjectId,
        ?string $subjectName,
        string $detail
    ): bool {
        $dedupe = $rule . ':' . $subjectType . ':' . ($subjectId ?? 0) . ':' . gmdate('Y-m-d');
        if (Database::exists('SELECT 1 FROM fraud_flags WHERE dedupe_key = ?', [$dedupe])) {
            return false;
        }
        try {
            $id = Database::insert('fraud_flags', [
                'rule_key' => $rule,
                'subject_type' => $subjectType,
                'subject_id' => $subjectId,
                'subject_name' => $subjectName,
                'detail' => mb_substr($detail, 0, 500),
                'status' => 'new',
                'dedupe_key' => $dedupe,
                'created_at' => now_utc(),
            ]);
        } catch (\PDOException) {
            return false;
        }
        NotificationService::notifyAdmin(
            'fraud_flag',
            'Fraud flag: ' . str_replace('_', ' ', $rule),
            $detail,
            '/admin/insights',
            'fraud-flag:' . $id
        );
        return true;
    }

    /** Scans the unusual patterns; each rule has a threshold setting. */
    public static function scanFraud(): int
    {
        $since = Clock::addSeconds(-30 * 86400);
        $raised = 0;

        // High refund rate per Order Taker.
        $threshold = Settings::int('fraud_refund_rate_pct');
        foreach (Database::fetchAll(
            "SELECT u.id, u.full_name,
                    (SELECT COUNT(*) FROM payments p WHERE p.confirmed_by_user_id = u.id
                       AND p.status = 'paid' AND p.method = 'cash' AND p.confirmed_at >= ?) AS cash_sales,
                    (SELECT COUNT(*) FROM refunds r WHERE r.authorised_by_user_id = u.id
                       AND r.status = 'completed' AND r.completed_at >= ?) AS refunds
             FROM users u WHERE u.role = 'order_taker'",
            [$since, $since]
        ) as $row) {
            if ((int) $row['cash_sales'] >= 10) {
                $rate = (int) round(100 * (int) $row['refunds'] / max(1, (int) $row['cash_sales']));
                if ($rate > $threshold) {
                    $raised += self::raise('high_refund_rate', 'user', (int) $row['id'], $row['full_name'],
                        $row['full_name'] . ' refunded ' . $row['refunds'] . ' of ' . $row['cash_sales']
                        . ' cash sales in 30 days (' . $rate . '%, threshold ' . $threshold . '%).') ? 1 : 0;
                }
            }
        }

        // Repeated cash shortages at shift close.
        foreach (Database::fetchAll(
            "SELECT u.id, u.full_name, COUNT(*) AS shortages FROM shifts s
             JOIN users u ON u.id = s.user_id
             WHERE s.difference_paisa < 0 AND s.closed_at >= ?
             GROUP BY u.id, u.full_name HAVING COUNT(*) >= ?",
            [$since, Settings::int('fraud_cash_shortages')]
        ) as $row) {
            $raised += self::raise('repeated_cash_shortages', 'user', (int) $row['id'], $row['full_name'],
                $row['full_name'] . ' closed ' . $row['shortages'] . ' shifts short of cash in 30 days.') ? 1 : 0;
        }

        // Many cancellations after payment.
        $paidCancellations = (int) Database::value(
            "SELECT COUNT(*) FROM orders o WHERE o.status IN ('cancelled', 'refunded')
               AND o.cancelled_at >= ?
               AND EXISTS (SELECT 1 FROM payments p WHERE p.order_id = o.id AND p.status = 'paid')",
            [$since]
        );
        if ($paidCancellations >= Settings::int('fraud_cancellations')) {
            $raised += self::raise('many_paid_cancellations', 'cafe', null, 'Cafe',
                $paidCancellations . ' paid orders were cancelled or refunded in 30 days.') ? 1 : 0;
        }

        // Many manual confirmations by one Admin.
        foreach (Database::fetchAll(
            "SELECT confirmed_by_user_id AS id, confirmed_by_name AS name, COUNT(*) AS total
             FROM payments WHERE confirmation_type = 'manual' AND status = 'paid' AND confirmed_at >= ?
             GROUP BY confirmed_by_user_id, confirmed_by_name HAVING COUNT(*) >= ?",
            [$since, Settings::int('fraud_manual_confirmations')]
        ) as $row) {
            $raised += self::raise('many_manual_confirmations', 'user',
                $row['id'] === null ? null : (int) $row['id'], $row['name'],
                ($row['name'] ?? 'An Admin') . ' manually confirmed ' . $row['total'] . ' payments in 30 days.') ? 1 : 0;
        }

        // Many wallet corrections by one Admin.
        foreach (Database::fetchAll(
            "SELECT actor_user_id AS id, actor_name AS name, COUNT(*) AS total
             FROM wallet_transactions WHERE type = 'correction' AND created_at >= ?
             GROUP BY actor_user_id, actor_name HAVING COUNT(*) >= ?",
            [$since, Settings::int('fraud_wallet_corrections')]
        ) as $row) {
            $raised += self::raise('many_wallet_corrections', 'user',
                $row['id'] === null ? null : (int) $row['id'], $row['name'],
                ($row['name'] ?? 'An Admin') . ' made ' . $row['total'] . ' wallet corrections in 30 days.') ? 1 : 0;
        }

        return $raised;
    }
}
