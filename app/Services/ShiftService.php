<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\AuditLog;
use App\Core\Clock;
use App\Core\Database;
use App\Core\DomainException;
use App\Core\Events;
use App\Core\Settings;

/**
 * Order Taker shifts (P3-SHF-01 to 06, BR-07). Cash acceptance, cash wallet
 * top-ups and cash refunds need an open shift. Expected cash is float plus
 * cash payments plus cash top-ups minus cash refunds.
 */
final class ShiftService
{
    public static function openShiftFor(int $userId): ?array
    {
        return Database::fetch(
            "SELECT * FROM shifts WHERE user_id = ? AND status = 'open' ORDER BY id DESC LIMIT 1",
            [$userId]
        );
    }

    public static function open(array $taker, int $openingFloatPaisa): array
    {
        if ($openingFloatPaisa < 0) {
            throw new DomainException('The opening float cannot be negative.');
        }
        if (self::openShiftFor((int) $taker['id']) !== null) {
            throw new DomainException('You already have an open shift. Close it before opening another.');
        }
        try {
            $id = Database::insert('shifts', [
                'user_id' => (int) $taker['id'],
                'status' => 'open',
                'opening_float_paisa' => $openingFloatPaisa,
                'opened_at' => now_utc(),
                'open_user_id' => (int) $taker['id'],
            ]);
        } catch (\PDOException) {
            throw new DomainException('You already have an open shift. Close it before opening another.');
        }
        AuditLog::record('shift_opened', 'shift', $id, null, ['opening_float_paisa' => $openingFloatPaisa]);
        Events::push('shift.opened', ['shift_id' => $id], 'admin');
        return Database::fetch('SELECT * FROM shifts WHERE id = ?', [$id]);
    }

    public static function requireOpenShift(array $taker): array
    {
        $shift = self::openShiftFor((int) $taker['id']);
        if ($shift === null) {
            throw new DomainException('Open your shift first: cash can only be handled during an open shift.');
        }
        return $shift;
    }

    /** Expected cash and method totals for a shift (P3-SHF-03/05). */
    public static function totals(array $shift): array
    {
        $shiftId = (int) $shift['id'];
        $cashPayments = (int) Database::value(
            "SELECT COALESCE(SUM(amount_paisa), 0) FROM payments
             WHERE shift_id = ? AND status = 'paid' AND method = 'cash' AND purpose = 'order'",
            [$shiftId]
        );
        $cashTopUps = (int) Database::value(
            "SELECT COALESCE(SUM(amount_paisa), 0) FROM payments
             WHERE shift_id = ? AND status = 'paid' AND method = 'cash' AND purpose = 'wallet_topup'",
            [$shiftId]
        );
        $cashRefunds = (int) Database::value(
            "SELECT COALESCE(SUM(amount_paisa), 0) FROM refunds
             WHERE shift_id = ? AND status = 'completed' AND method IN ('cash', 'original')",
            [$shiftId]
        );
        $byMethod = Database::fetchAll(
            "SELECT method, COUNT(*) AS payments, COALESCE(SUM(amount_paisa), 0) AS total_paisa
             FROM payments WHERE shift_id = ? AND status = 'paid' GROUP BY method ORDER BY method",
            [$shiftId]
        );
        $orders = (int) Database::value(
            'SELECT COUNT(DISTINCT order_id) FROM payments WHERE shift_id = ? AND status = ? AND order_id IS NOT NULL',
            [$shiftId, 'paid']
        );
        $expected = (int) $shift['opening_float_paisa'] + $cashPayments + $cashTopUps - $cashRefunds;
        return [
            'opening_float_paisa' => (int) $shift['opening_float_paisa'],
            'cash_payments_paisa' => $cashPayments,
            'cash_topups_paisa' => $cashTopUps,
            'cash_refunds_paisa' => $cashRefunds,
            'expected_cash_paisa' => $expected,
            'by_method' => $byMethod,
            'order_count' => $orders,
            'refund_count' => (int) Database::value(
                "SELECT COUNT(*) FROM refunds WHERE shift_id = ? AND status = 'completed'",
                [$shiftId]
            ),
        ];
    }

    public static function close(array $taker, int $countedCashPaisa, ?string $note = null): array
    {
        $shift = self::requireOpenShift($taker);
        return self::closeShift($shift, $countedCashPaisa, $note, $taker, false, null);
    }

    /** Admin force-close with a reason (P3-SHF-06). */
    public static function forceClose(int $shiftId, array $admin, string $reason, ?int $countedCashPaisa = null): array
    {
        if (trim($reason) === '') {
            throw new DomainException('Give a reason for force-closing this shift.');
        }
        $shift = Database::fetch('SELECT * FROM shifts WHERE id = ?', [$shiftId])
            ?? throw new DomainException('That shift does not exist.');
        if ($shift['status'] !== 'open') {
            throw new DomainException('That shift is already closed and cannot be reopened.');
        }
        $totals = self::totals($shift);
        return self::closeShift(
            $shift,
            $countedCashPaisa ?? $totals['expected_cash_paisa'],
            trim($reason),
            $admin,
            true,
            trim($reason)
        );
    }

    private static function closeShift(
        array $shift,
        int $countedCashPaisa,
        ?string $note,
        array $actor,
        bool $force,
        ?string $forceReason
    ): array {
        if ($countedCashPaisa < 0) {
            throw new DomainException('Counted cash cannot be negative.');
        }
        $totals = self::totals($shift);
        $expected = $totals['expected_cash_paisa'];
        $difference = $countedCashPaisa - $expected;
        $threshold = Settings::int('shift_difference_threshold_paisa');
        $flagged = abs($difference) > $threshold;
        if ($flagged && !$force && trim((string) $note) === '') {
            throw new DomainException(
                'The difference is ' . money($difference) . ' (expected ' . money($expected)
                . ', counted ' . money($countedCashPaisa) . '). '
                . 'A difference above ' . money($threshold) . ' needs a note explaining it.'
            );
        }
        return Database::transaction(function () use ($shift, $countedCashPaisa, $note, $actor, $force, $forceReason, $expected, $difference, $flagged): array {
            $changed = Database::run(
                "UPDATE shifts SET status = ?, counted_cash_paisa = ?, expected_cash_paisa = ?,
                        difference_paisa = ?, note = ?, flagged = ?, closed_at = ?,
                        closed_by_user_id = ?, force_reason = ?, open_user_id = NULL
                 WHERE id = ? AND status = 'open'",
                [
                    $force ? 'force_closed' : 'closed', $countedCashPaisa, $expected,
                    $difference, trim((string) $note) ?: null, $flagged ? 1 : 0,
                    now_utc(), (int) $actor['id'], $forceReason, (int) $shift['id'],
                ]
            )->rowCount();
            if ($changed === 0) {
                throw new DomainException('That shift is already closed and cannot be reopened.');
            }
            Database::insert('cash_counts', [
                'shift_id' => (int) $shift['id'],
                'counted_cash_paisa' => $countedCashPaisa,
                'expected_cash_paisa' => $expected,
                'difference_paisa' => $difference,
                'counted_by_user_id' => (int) $actor['id'],
                'created_at' => now_utc(),
            ]);
            AuditLog::record($force ? 'shift_force_closed' : 'shift_closed', 'shift', (int) $shift['id'], null, [
                'expected_cash_paisa' => $expected,
                'counted_cash_paisa' => $countedCashPaisa,
                'difference_paisa' => $difference,
                'flagged' => $flagged,
                'note' => $note,
                'force_reason' => $forceReason,
            ]);
            if ($flagged) {
                NotificationService::notifyAdmin(
                    'shift_difference',
                    'Shift cash difference of ' . money($difference),
                    'Shift #' . $shift['id'] . ' closed with expected ' . money($expected)
                        . ' and counted ' . money($countedCashPaisa) . '. Note: ' . trim((string) $note),
                    '/admin/finance',
                    'shift-difference:' . $shift['id']
                );
            }
            Events::push('shift.closed', ['shift_id' => (int) $shift['id'], 'flagged' => $flagged], 'admin');
            return Database::fetch('SELECT * FROM shifts WHERE id = ?', [(int) $shift['id']]);
        });
    }

    public static function listShifts(?string $date = null, int $limit = 100): array
    {
        $where = '1 = 1';
        $params = [];
        if ($date !== null && $date !== '') {
            [$start, $end] = Clock::dayRange($date);
            $where .= ' AND s.opened_at >= ? AND s.opened_at < ?';
            array_push($params, $start, $end);
        }
        return Database::fetchAll(
            "SELECT s.*, u.full_name AS taker_name FROM shifts s JOIN users u ON u.id = s.user_id
             WHERE $where ORDER BY s.opened_at DESC LIMIT " . (int) $limit,
            $params
        );
    }

    public static function byId(int $id): ?array
    {
        return Database::fetch(
            'SELECT s.*, u.full_name AS taker_name FROM shifts s JOIN users u ON u.id = s.user_id WHERE s.id = ?',
            [$id]
        );
    }

    /** A shift open more than 12 hours raises a warning (P3-SHF-06). */
    public static function alertLongShifts(): int
    {
        $rows = Database::fetchAll(
            "SELECT s.*, u.full_name AS taker_name FROM shifts s JOIN users u ON u.id = s.user_id
             WHERE s.status = 'open' AND s.long_shift_alerted_at IS NULL AND s.opened_at < ?",
            [Clock::addSeconds(-12 * 3600)]
        );
        foreach ($rows as $shift) {
            NotificationService::notifyAdmin(
                'shift_long',
                'Shift open for more than 12 hours',
                $shift['taker_name'] . ' opened shift #' . $shift['id'] . ' at '
                    . Clock::format($shift['opened_at']) . ' and it is still open.',
                '/admin/finance',
                'shift-long:' . $shift['id']
            );
            Database::update('shifts', ['long_shift_alerted_at' => now_utc()], ['id' => (int) $shift['id']]);
        }
        return count($rows);
    }
}
