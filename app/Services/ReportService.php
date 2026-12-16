<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Clock;
use App\Core\Database;
use App\Core\DomainException;

/**
 * Reports, reconciliation and scheduled exports (P3-RPT-01 to 09, ERP-03/04,
 * P3-REC-01 to 03). Admin only at the route layer; totals tie to payments.
 */
final class ReportService
{
    public const REPORTS = [
        'sales' => 'Sales by day',
        'top_items' => 'Top-selling items',
        'payment_methods' => 'Payment method breakdown',
        'peak_hours' => 'Peak hours',
        'cash_by_taker' => 'Cash collected per Order Taker and shift',
        'refunds_cancellations' => 'Refunds and cancellations',
        'ratings' => 'Ratings per item',
        'audit' => 'Audit log',
        'promo' => 'Promo code report',
        'wastage' => 'Wastage report',
        'profit' => 'Profit summary',
    ];

    private static function range(?string $from, ?string $to): array
    {
        $from = $from ?: Clock::today();
        $to = $to ?: $from;
        if ($to < $from) {
            [$from, $to] = [$to, $from];
        }
        [$start] = Clock::dayRange($from);
        [, $end] = Clock::dayRange($to);
        return [$from, $to, $start, $end];
    }

    /** Returns [headers, rows, totalsRow|null] for a report. */
    public static function data(string $report, ?string $from = null, ?string $to = null): array
    {
        [$fromDate, $toDate, $start, $end] = self::range($from, $to);
        return match ($report) {
            'sales' => self::sales($start, $end),
            'top_items' => self::topItems($start, $end),
            'payment_methods' => self::paymentMethods($start, $end),
            'peak_hours' => self::peakHours($start, $end),
            'cash_by_taker' => self::cashByTaker($start, $end),
            'refunds_cancellations' => self::refundsCancellations($start, $end),
            'ratings' => self::ratings($start, $end),
            'audit' => self::audit($start, $end),
            'promo' => self::promo(),
            'wastage' => self::wastage($fromDate, $toDate),
            'profit' => self::profit($fromDate, $toDate),
            default => throw new DomainException('That report does not exist.'),
        };
    }

    private static function sales(string $start, string $end): array
    {
        $rows = Database::fetchAll(
            "SELECT DATE(CONVERT_TZ(p.confirmed_at, '+00:00', '+05:00')) AS day,
                    COUNT(*) AS payments, SUM(p.amount_paisa) AS sales_paisa
             FROM payments p WHERE p.status = 'paid' AND p.purpose = 'order'
               AND p.confirmed_at >= ? AND p.confirmed_at < ?
             GROUP BY day ORDER BY day",
            [$start, $end]
        );
        $refundByDay = [];
        foreach (Database::fetchAll(
            "SELECT DATE(CONVERT_TZ(completed_at, '+00:00', '+05:00')) AS day, SUM(amount_paisa) AS total
             FROM refunds WHERE status = 'completed' AND completed_at >= ? AND completed_at < ?
             GROUP BY day",
            [$start, $end]
        ) as $row) {
            $refundByDay[$row['day']] = (int) $row['total'];
        }
        $out = [];
        $totalSales = 0;
        $totalRefunds = 0;
        foreach ($rows as $row) {
            $refunds = $refundByDay[$row['day']] ?? 0;
            $totalSales += (int) $row['sales_paisa'];
            $totalRefunds += $refunds;
            $out[] = [$row['day'], (int) $row['payments'], money($row['sales_paisa']), money($refunds), money((int) $row['sales_paisa'] - $refunds)];
        }
        return [
            ['Day', 'Paid orders', 'Sales', 'Refunds', 'Net sales'],
            $out,
            ['Total', '', money($totalSales), money($totalRefunds), money($totalSales - $totalRefunds)],
        ];
    }

    private static function topItems(string $start, string $end): array
    {
        $rows = Database::fetchAll(
            "SELECT oi.name, SUM(oi.quantity) AS quantity, SUM(oi.line_total_paisa) AS revenue_paisa
             FROM order_items oi JOIN orders o ON o.id = oi.order_id
             JOIN payments p ON p.order_id = o.id AND p.status = 'paid' AND p.purpose = 'order'
             WHERE p.confirmed_at >= ? AND p.confirmed_at < ?
             GROUP BY oi.name ORDER BY quantity DESC, revenue_paisa DESC LIMIT 50",
            [$start, $end]
        );
        return [
            ['Item', 'Quantity sold', 'Revenue'],
            array_map(fn ($r) => [$r['name'], (int) $r['quantity'], money($r['revenue_paisa'])], $rows),
            null,
        ];
    }

    private static function paymentMethods(string $start, string $end): array
    {
        $rows = Database::fetchAll(
            "SELECT method, COALESCE(gateway, '') AS gateway, COUNT(*) AS payments,
                    SUM(amount_paisa) AS total_paisa
             FROM payments WHERE status = 'paid' AND purpose = 'order'
               AND confirmed_at >= ? AND confirmed_at < ?
             GROUP BY method, gateway ORDER BY total_paisa DESC",
            [$start, $end]
        );
        $total = array_sum(array_map(fn ($r) => (int) $r['total_paisa'], $rows));
        return [
            ['Method', 'Gateway', 'Payments', 'Total'],
            array_map(fn ($r) => [payment_method_label($r['method']), $r['gateway'], (int) $r['payments'], money($r['total_paisa'])], $rows),
            ['Total', '', '', money($total)],
        ];
    }

    private static function peakHours(string $start, string $end): array
    {
        $rows = Database::fetchAll(
            "SELECT HOUR(CONVERT_TZ(placed_at, '+00:00', '+05:00')) AS hour, COUNT(*) AS orders
             FROM orders WHERE placed_at >= ? AND placed_at < ?
             GROUP BY hour ORDER BY hour",
            [$start, $end]
        );
        $byHour = array_fill(0, 24, 0);
        foreach ($rows as $row) {
            $byHour[(int) $row['hour']] = (int) $row['orders'];
        }
        $out = [];
        foreach ($byHour as $hour => $count) {
            $out[] = [sprintf('%02d:00', $hour), $count];
        }
        return [['Hour (cafe time)', 'Orders'], $out, ['Total', array_sum($byHour)]];
    }

    private static function cashByTaker(string $start, string $end): array
    {
        $rows = Database::fetchAll(
            "SELECT COALESCE(p.confirmed_by_name, 'Unknown') AS taker, p.shift_id,
                    COUNT(*) AS payments, SUM(p.amount_paisa) AS total_paisa
             FROM payments p WHERE p.status = 'paid' AND p.method = 'cash'
               AND p.confirmed_at >= ? AND p.confirmed_at < ?
             GROUP BY taker, p.shift_id ORDER BY taker, p.shift_id",
            [$start, $end]
        );
        $total = array_sum(array_map(fn ($r) => (int) $r['total_paisa'], $rows));
        return [
            ['Order Taker', 'Shift', 'Cash payments', 'Cash collected'],
            array_map(fn ($r) => [$r['taker'], $r['shift_id'] ?? '—', (int) $r['payments'], money($r['total_paisa'])], $rows),
            ['Total', '', '', money($total)],
        ];
    }

    private static function refundsCancellations(string $start, string $end): array
    {
        $out = [];
        foreach (Database::fetchAll(
            "SELECT r.completed_at, o.number, r.amount_paisa, r.method, r.reason, r.authorised_by_name
             FROM refunds r JOIN orders o ON o.id = r.order_id
             WHERE r.status = 'completed' AND r.completed_at >= ? AND r.completed_at < ?
             ORDER BY r.completed_at",
            [$start, $end]
        ) as $row) {
            $out[] = ['Refund', Clock::format($row['completed_at']), $row['number'], money($row['amount_paisa']), $row['method'], $row['reason'], $row['authorised_by_name']];
        }
        foreach (Database::fetchAll(
            "SELECT cancelled_at, number, total_paisa, cancel_reason FROM orders
             WHERE status IN ('cancelled', 'refunded') AND cancelled_at >= ? AND cancelled_at < ?
             ORDER BY cancelled_at",
            [$start, $end]
        ) as $row) {
            $out[] = ['Cancellation', Clock::format($row['cancelled_at']), $row['number'], money($row['total_paisa']), '', $row['cancel_reason'] ?? '', ''];
        }
        return [['Type', 'When', 'Order', 'Amount', 'Method', 'Reason', 'Authorised by'], $out, null];
    }

    private static function ratings(string $start, string $end): array
    {
        $rows = Database::fetchAll(
            'SELECT fi.item_name, COUNT(*) AS ratings, AVG(fi.rating) AS average_rating
             FROM feedback_items fi JOIN feedback f ON f.id = fi.feedback_id
             WHERE f.created_at >= ? AND f.created_at < ?
             GROUP BY fi.item_name ORDER BY average_rating DESC, ratings DESC',
            [$start, $end]
        );
        return [
            ['Item', 'Ratings', 'Average'],
            array_map(fn ($r) => [$r['item_name'], (int) $r['ratings'], number_format((float) $r['average_rating'], 2)], $rows),
            null,
        ];
    }

    private static function audit(string $start, string $end): array
    {
        $rows = Database::fetchAll(
            'SELECT created_at, actor_name, actor_role, action, record_type, record_id, ip_address
             FROM audit_log WHERE created_at >= ? AND created_at < ? ORDER BY id LIMIT 5000',
            [$start, $end]
        );
        return [
            ['When', 'Actor', 'Role', 'Action', 'Record type', 'Record ID', 'IP'],
            array_map(fn ($r) => [
                Clock::format($r['created_at']), $r['actor_name'], $r['actor_role'],
                $r['action'], $r['record_type'], $r['record_id'], $r['ip_address'],
            ], $rows),
            null,
        ];
    }

    private static function promo(): array
    {
        $rows = PromoService::report();
        return [
            ['Code', 'Kind', 'Value', 'Uses', 'Total discount', 'Active'],
            array_map(fn ($r) => [
                $r['code'], $r['kind'],
                $r['kind'] === 'percent' ? $r['value'] . '%' : money($r['value']),
                (int) $r['use_count'], money($r['discount_total']),
                (int) $r['is_active'] === 1 ? 'Yes' : 'No',
            ], $rows),
            null,
        ];
    }

    private static function wastage(?string $from, ?string $to): array
    {
        $report = PurchasingService::wastageReport($from, $to);
        $out = [];
        foreach ($report['by_reason'] as $row) {
            $out[] = ['Reason: ' . $row['reason'], (int) $row['entries'], StockService::formatQty((int) $row['quantity_milli']), (int) $row['quantity_units']];
        }
        foreach ($report['by_item'] as $row) {
            $out[] = ['Item: ' . $row['item_name'], (int) $row['entries'], StockService::formatQty((int) $row['quantity_milli']), (int) $row['quantity_units']];
        }
        foreach ($report['by_staff'] as $row) {
            $out[] = ['Staff: ' . ($row['reported_by_name'] ?? 'Unknown'), (int) $row['entries'], '', ''];
        }
        return [
            ['Group', 'Entries', 'Stock quantity', 'Menu units'],
            $out,
            ['Estimated stock cost', '', money($report['cost_paisa']), ''],
        ];
    }

    private static function profit(string $from, string $to): array
    {
        $out = [];
        $cursor = new \DateTime($from);
        $last = new \DateTime($to);
        $totals = ['sales' => 0, 'refunds' => 0, 'tax' => 0, 'net' => 0, 'expenses' => 0, 'profit' => 0];
        while ($cursor <= $last) {
            $day = ExpenseService::profitSummary('day', $cursor->format('Y-m-d'));
            $out[] = [
                $day['from'], money($day['sales_paisa']), money($day['refunds_paisa']),
                money($day['tax_paisa']), money($day['net_sales_paisa']),
                money($day['expenses_paisa']), money($day['profit_paisa']),
            ];
            $totals['sales'] += $day['sales_paisa'];
            $totals['refunds'] += $day['refunds_paisa'];
            $totals['tax'] += $day['tax_paisa'];
            $totals['net'] += $day['net_sales_paisa'];
            $totals['expenses'] += $day['expenses_paisa'];
            $totals['profit'] += $day['profit_paisa'];
            $cursor->modify('+1 day');
        }
        return [
            ['Day', 'Sales', 'Refunds', 'Tax', 'Net sales', 'Expenses', 'Profit'],
            $out,
            ['Total', money($totals['sales']), money($totals['refunds']), money($totals['tax']),
             money($totals['net']), money($totals['expenses']), money($totals['profit'])],
        ];
    }

    // ---------- Dashboard (ERP-03) ----------

    public static function dashboard(): array
    {
        [$start, $end] = Clock::dayRange();
        $sales = (int) Database::value(
            "SELECT COALESCE(SUM(amount_paisa), 0) FROM payments
             WHERE status = 'paid' AND purpose = 'order' AND confirmed_at >= ? AND confirmed_at < ?",
            [$start, $end]
        );
        $ordersByStatus = [];
        foreach (Database::fetchAll(
            'SELECT status, COUNT(*) AS total FROM orders WHERE placed_at >= ? AND placed_at < ? GROUP BY status',
            [$start, $end]
        ) as $row) {
            $ordersByStatus[$row['status']] = (int) $row['total'];
        }
        $cash = (int) Database::value(
            "SELECT COALESCE(SUM(amount_paisa), 0) FROM payments
             WHERE status = 'paid' AND method = 'cash' AND confirmed_at >= ? AND confirmed_at < ?",
            [$start, $end]
        );
        $online = (int) Database::value(
            "SELECT COALESCE(SUM(amount_paisa), 0) FROM payments
             WHERE status = 'paid' AND method IN ('card', 'jazzcash', 'easypaisa', 'bank_transfer')
               AND purpose = 'order' AND confirmed_at >= ? AND confirmed_at < ?",
            [$start, $end]
        );
        $walletTopUps = (int) Database::value(
            "SELECT COALESCE(SUM(amount_paisa), 0) FROM wallet_transactions
             WHERE type = 'topup' AND created_at >= ? AND created_at < ?",
            [$start, $end]
        );
        return [
            'sales_paisa' => $sales,
            'orders_by_status' => $ordersByStatus,
            'orders_today' => array_sum($ordersByStatus),
            'cash_paisa' => $cash,
            'online_paisa' => $online,
            'wallet_topups_paisa' => $walletTopUps,
            'open_shifts' => (int) Database::value("SELECT COUNT(*) FROM shifts WHERE status = 'open'"),
            'flagged_shifts' => (int) Database::value('SELECT COUNT(*) FROM shifts WHERE flagged = TRUE AND closed_at >= ?', [$start]),
            'low_stock' => count(array_filter(StockService::items(), fn ($i) => $i['is_low'])),
            'pending_purchase_orders' => (int) Database::value(
                "SELECT COUNT(*) FROM purchase_orders WHERE status IN ('draft', 'sent', 'partly_received')"
            ),
            'pending_verifications' => (int) Database::value(
                "SELECT COUNT(*) FROM payments WHERE status = 'pending_verification'"
            ),
            'fraud_flags' => (int) Database::value("SELECT COUNT(*) FROM fraud_flags WHERE status = 'new'"),
            'unread_notifications' => NotificationService::unreadCount(),
            'approvals_waiting' => ApprovalService::waitingCount(),
            'flagged_feedback' => FeedbackService::flaggedCount(),
            'stock_problems' => (int) Database::value(
                "SELECT COUNT(*) FROM orders WHERE stock_problem = TRUE AND status IN ('confirmed', 'preparing', 'ready')"
            ),
        ];
    }

    // ---------- Reconciliation (P3-REC) ----------

    public static function reconciliation(string $date): array
    {
        [$start, $end] = Clock::dayRange($date);
        $methods = Database::fetchAll(
            "SELECT method, COALESCE(gateway, '') AS gateway, COUNT(*) AS payments,
                    SUM(amount_paisa) AS expected_paisa
             FROM payments WHERE status = 'paid' AND confirmed_at >= ? AND confirmed_at < ?
             GROUP BY method, gateway ORDER BY method",
            [$start, $end]
        );
        $shifts = [];
        foreach (ShiftService::listShifts($date) as $shift) {
            $totals = ShiftService::totals($shift);
            $shifts[] = $shift + [
                'expected_cash_paisa' => $shift['expected_cash_paisa'] ?? $totals['expected_cash_paisa'],
                'variance_paisa' => $shift['difference_paisa'],
            ];
        }
        $online = Database::fetchAll(
            "SELECT p.gateway_reference, p.method, p.amount_paisa, p.confirmed_at, o.number AS order_number
             FROM payments p LEFT JOIN orders o ON o.id = p.order_id
             WHERE p.status = 'paid' AND p.method IN ('card', 'jazzcash', 'easypaisa')
               AND p.confirmed_at >= ? AND p.confirmed_at < ? ORDER BY p.confirmed_at",
            [$start, $end]
        );
        $wallet = Database::fetchAll(
            "SELECT w.id, w.type, w.amount_paisa, w.created_at, u.full_name, o.number AS order_number
             FROM wallet_transactions w JOIN users u ON u.id = w.user_id
             LEFT JOIN orders o ON o.id = w.order_id
             WHERE w.created_at >= ? AND w.created_at < ? ORDER BY w.id",
            [$start, $end]
        );
        $closing = Database::fetch('SELECT * FROM daily_closings WHERE closing_date = ?', [$date]);
        return [
            'date' => $date,
            'methods' => $methods,
            'shifts' => $shifts,
            'online' => $online,
            'wallet' => $wallet,
            'closing' => $closing,
            'locked' => $closing !== null,
        ];
    }

    /** Online totals with gateway references, CSV-exportable (P3-REC-03). */
    public static function onlineCsv(string $date): string
    {
        $data = self::reconciliation($date);
        $rows = [['gateway_reference', 'method', 'order_number', 'amount_paisa', 'confirmed_at']];
        $total = 0;
        foreach ($data['online'] as $row) {
            $rows[] = [
                $row['gateway_reference'], $row['method'], $row['order_number'] ?? '',
                (int) $row['amount_paisa'], Clock::format($row['confirmed_at']),
            ];
            $total += (int) $row['amount_paisa'];
        }
        $rows[] = ['TOTAL', '', '', $total, ''];
        return StockService::csv($rows);
    }

    public static function lockDay(string $date, array $admin, ?string $note = null): array
    {
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            throw new DomainException('Choose a date to lock.');
        }
        if ($date >= Clock::today()) {
            throw new DomainException('Only a past day can be locked. Today is still trading.');
        }
        if (Database::exists('SELECT 1 FROM daily_closings WHERE closing_date = ?', [$date])) {
            throw new DomainException($date . ' is already locked.');
        }
        $data = self::reconciliation($date);
        $totals = [
            'methods' => $data['methods'],
            'shifts' => array_map(fn ($s) => [
                'id' => (int) $s['id'], 'taker' => $s['taker_name'],
                'expected_cash_paisa' => $s['expected_cash_paisa'],
                'counted_cash_paisa' => $s['counted_cash_paisa'],
                'variance_paisa' => $s['variance_paisa'],
            ], $data['shifts']),
        ];
        $id = Database::insert('daily_closings', [
            'closing_date' => $date,
            'totals' => json_encode($totals, JSON_UNESCAPED_UNICODE),
            'note' => trim((string) $note) ?: null,
            'locked_by_user_id' => (int) $admin['id'],
            'locked_at' => now_utc(),
        ]);
        \App\Core\AuditLog::record('day_locked', 'daily_closing', $id, null, ['date' => $date, 'note' => $note]);
        return Database::fetch('SELECT * FROM daily_closings WHERE id = ?', [$id]);
    }

    // ---------- Scheduled reports (ERP-04) ----------

    public static function schedules(): array
    {
        return Database::fetchAll('SELECT * FROM scheduled_reports ORDER BY name');
    }

    public static function saveSchedule(array $input, ?int $id, array $actor): int
    {
        $name = trim((string) ($input['name'] ?? ''));
        $report = (string) ($input['report_key'] ?? '');
        $format = (string) ($input['format'] ?? 'pdf');
        if ($name === '' || !isset(self::REPORTS[$report])) {
            throw new DomainException('Give the schedule a name and choose a report.');
        }
        if (!in_array($format, ['pdf', 'xlsx', 'csv'], true)) {
            throw new DomainException('Choose PDF, Excel or CSV for the scheduled report.');
        }
        $fields = [
            'name' => $name,
            'report_key' => $report,
            'format' => $format,
            'day_of_week' => max(0, min(6, (int) ($input['day_of_week'] ?? 1))),
            'time_local' => preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', (string) ($input['time_local'] ?? ''))
                ? (string) $input['time_local'] : '08:00',
            'is_active' => !isset($input['is_active']) || !empty($input['is_active']),
            'updated_at' => now_utc(),
        ];
        if ($id === null) {
            $id = Database::insert('scheduled_reports', $fields + [
                'created_by' => (int) $actor['id'], 'created_at' => now_utc(),
            ]);
        } else {
            Database::update('scheduled_reports', $fields, ['id' => $id]);
        }
        \App\Core\AuditLog::record('report_schedule_saved', 'scheduled_report', $id, null, ['name' => $name]);
        return $id;
    }

    public static function deleteSchedule(int $id, array $actor): void
    {
        Database::delete('scheduled_reports', ['id' => $id]);
        \App\Core\AuditLog::record('report_schedule_deleted', 'scheduled_report', $id);
    }

    /** Generates due scheduled reports into storage/reports. Returns count. */
    public static function runDueSchedules(?\DateTime $localNow = null): int
    {
        $localNow ??= new \DateTime('now', Clock::zone());
        $count = 0;
        foreach (self::schedules() as $schedule) {
            if ((int) $schedule['is_active'] !== 1) {
                continue;
            }
            if ((int) $localNow->format('w') !== (int) $schedule['day_of_week']) {
                continue;
            }
            if ($localNow->format('H:i') < $schedule['time_local']) {
                continue;
            }
            $lastRun = $schedule['last_run_at']
                ? (new \DateTime($schedule['last_run_at'], new \DateTimeZone('UTC')))->setTimezone(Clock::zone())
                : null;
            if ($lastRun !== null && $lastRun->format('Y-m-d') === $localNow->format('Y-m-d')) {
                continue;
            }
            self::generateFile($schedule);
            $count++;
        }
        return $count;
    }

    public static function generateFile(array $schedule): string
    {
        $to = Clock::today();
        $from = gmdate('Y-m-d', strtotime($to . ' -6 days'));
        [$headers, $rows, $totals] = self::data($schedule['report_key'], $from, $to);
        if ($totals !== null) {
            $rows[] = $totals;
        }
        $title = self::REPORTS[$schedule['report_key']] ?? $schedule['report_key'];
        $bytes = match ($schedule['format']) {
            'xlsx' => ExportService::xlsx($title, $headers, $rows),
            'csv' => ExportService::csv($headers, $rows),
            default => ExportService::pdf($title, $headers, $rows, $from . ' to ' . $to),
        };
        $fileName = $schedule['report_key'] . '-' . $from . '-to-' . $to . '.' . $schedule['format'];
        // Private storage (local disk or Supabase), so reports survive on Vercel too.
        $tmp = tempnam(sys_get_temp_dir(), 'rpt');
        file_put_contents($tmp, $bytes);
        try {
            \App\Services\Storage\Storage::driver()->put(\App\Services\Storage\StorageDriver::PRIVATE, 'reports/' . $fileName, $tmp, 'application/octet-stream');
        } finally {
            @unlink($tmp);
        }
        Database::insert('report_runs', [
            'schedule_id' => (int) $schedule['id'],
            'report_key' => $schedule['report_key'],
            'format' => $schedule['format'],
            'file_name' => $fileName,
            'created_at' => now_utc(),
        ]);
        Database::update('scheduled_reports', ['last_run_at' => now_utc()], ['id' => (int) $schedule['id']]);
        return $fileName;
    }

    public static function reportRuns(int $limit = 50): array
    {
        return Database::fetchAll('SELECT * FROM report_runs ORDER BY id DESC LIMIT ' . (int) $limit);
    }
}
