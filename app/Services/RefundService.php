<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\AuditLog;
use App\Core\Database;
use App\Core\DomainException;
use App\Core\Events;
use App\Core\Settings;

/**
 * Cancellation refunds (P3-CAN-01 to 10, BR-12). A refund record holds order,
 * amount, method, reason, authorised by and time. The total refunded never
 * exceeds the amount paid. Above the threshold a second Admin approves.
 */
final class RefundService
{
    public static function forOrder(int $orderId): array
    {
        return Database::fetchAll('SELECT * FROM refunds WHERE order_id = ? ORDER BY id', [$orderId]);
    }

    public static function totalRefunded(int $orderId): int
    {
        return (int) Database::value(
            "SELECT COALESCE(SUM(amount_paisa), 0) FROM refunds WHERE order_id = ? AND status = 'completed'",
            [$orderId]
        );
    }

    /**
     * Issues a refund. $amountPaisa null with $itemIds refunds those items.
     * Returns the refund row (status pending_approval when held for approval).
     */
    public static function issue(
        array $order,
        ?int $amountPaisa,
        string $method,
        string $reason,
        array $actor,
        ?string $pin = null,
        array $itemIds = []
    ): array {
        if (trim($reason) === '') {
            throw new DomainException('Give a reason for the refund.');
        }
        if (!in_array($method, ['wallet', 'cash', 'original'], true)) {
            throw new DomainException('Choose a refund method: wallet, cash or the original method.');
        }
        $paid = PaymentService::paidPayment((int) $order['id']);
        if ($paid === null) {
            throw new DomainException('Order ' . $order['number'] . ' has no successful payment to refund.');
        }
        if (in_array($order['status'], ['ready', 'completed'], true) && ($actor['role'] ?? '') !== 'admin') {
            throw new DomainException('A refund for a Ready or Completed order is Admin only.');
        }
        if ($amountPaisa === null && $itemIds !== []) {
            $marks = implode(',', array_fill(0, count($itemIds), '?'));
            $amountPaisa = (int) Database::value(
                "SELECT COALESCE(SUM(line_total_paisa), 0) FROM order_items WHERE order_id = ? AND id IN ($marks)",
                [(int) $order['id'], ...array_map('intval', $itemIds)]
            );
        }
        $amountPaisa ??= (int) $paid['amount_paisa'] - self::totalRefunded((int) $order['id']);
        if ($amountPaisa <= 0) {
            throw new DomainException('The refund amount must be more than zero.');
        }
        $already = self::totalRefunded((int) $order['id'])
            + (int) Database::value(
                "SELECT COALESCE(SUM(amount_paisa), 0) FROM refunds WHERE order_id = ? AND status = 'pending_approval'",
                [(int) $order['id']]
            );
        if ($already + $amountPaisa > (int) $paid['amount_paisa']) {
            throw new DomainException(
                'Refunds for order ' . $order['number'] . ' would total ' . money($already + $amountPaisa)
                . ', more than the ' . money($paid['amount_paisa']) . ' paid. '
                . money((int) $paid['amount_paisa'] - $already) . ' can still be refunded.'
            );
        }
        if ($method === 'wallet' && empty($order['customer_user_id'])) {
            throw new DomainException('This order has no student account, so it cannot be refunded to a wallet. Use cash or the original method.');
        }

        $shift = null;
        $effectiveMethod = $method === 'original' ? (string) $paid['method'] : $method;
        if ($effectiveMethod === 'cash') {
            if (($actor['role'] ?? '') !== 'order_taker') {
                throw new DomainException('A cash refund is given at the counter by the Order Taker during an open shift, with the PIN.');
            }
            $shift = ShiftService::requireOpenShift($actor);
            PinService::verify($actor, $pin);
        } elseif (($actor['role'] ?? '') === 'order_taker') {
            // Taker refunds and overrides need the PIN every time (P3-PIN-02).
            PinService::verify($actor, $pin);
        }

        $needsApproval = $amountPaisa > Settings::int('approval_threshold_paisa')
            && ($actor['role'] ?? '') === 'admin';

        $refund = Database::transaction(function () use ($order, $paid, $amountPaisa, $method, $reason, $actor, $shift, $itemIds, $needsApproval): array {
            $id = Database::insert('refunds', [
                'order_id' => (int) $order['id'],
                'payment_id' => (int) $paid['id'],
                'amount_paisa' => $amountPaisa,
                'method' => $method,
                'reason' => mb_substr(trim($reason), 0, 300),
                'status' => $needsApproval ? 'pending_approval' : 'pending',
                'authorised_by_user_id' => (int) $actor['id'],
                'authorised_by_name' => $actor['full_name'],
                'shift_id' => $shift === null ? null : (int) $shift['id'],
                'item_ids' => $itemIds === [] ? null : implode(',', array_map('intval', $itemIds)),
                'created_at' => now_utc(),
            ]);
            AuditLog::record('refund_requested', 'refund', $id, null, [
                'order_number' => $order['number'], 'amount_paisa' => $amountPaisa,
                'method' => $method, 'reason' => trim($reason),
                'needs_approval' => $needsApproval,
            ]);
            if ($needsApproval) {
                $approval = ApprovalService::request(
                    'refund', $actor, trim($reason), $amountPaisa, (int) $order['id'],
                    ['refund_id' => $id]
                );
                Database::update('refunds', ['approval_id' => (int) $approval['id']], ['id' => $id]);
            }
            return Database::fetch('SELECT * FROM refunds WHERE id = ?', [$id]);
        });

        if (!$needsApproval) {
            $refund = self::execute((int) $refund['id'], $actor);
        }
        return $refund;
    }

    /** Completes a refund: money movement, order totals, loyalty reversal. */
    public static function execute(int $refundId, array $actor): array
    {
        return Database::transaction(function () use ($refundId, $actor): array {
            $refund = Database::fetch('SELECT * FROM refunds WHERE id = ? FOR UPDATE', [$refundId])
                ?? throw new DomainException('That refund does not exist.');
            if ($refund['status'] === 'completed') {
                return $refund;
            }
            if (!in_array($refund['status'], ['pending', 'pending_approval'], true)) {
                throw new DomainException('That refund is ' . $refund['status'] . ' and cannot be completed.');
            }
            $order = OrderService::byId((int) $refund['order_id']);
            $paid = PaymentService::paidPayment((int) $order['id']);
            $amount = (int) $refund['amount_paisa'];
            if (self::totalRefunded((int) $order['id']) + $amount > (int) ($paid['amount_paisa'] ?? 0)) {
                throw new DomainException('This refund would exceed the amount paid for order ' . $order['number'] . '.');
            }
            $effectiveMethod = $refund['method'] === 'original'
                ? (string) ($paid['method'] ?? 'wallet')
                : (string) $refund['method'];

            if ($effectiveMethod === 'wallet') {
                if (empty($order['customer_user_id'])) {
                    throw new DomainException('This order has no student account for a wallet refund.');
                }
                WalletService::creditRefund(
                    (int) $order['customer_user_id'], $amount, (int) $order['id'],
                    $refundId, $actor, 'Refund for order ' . $order['number'] . ': ' . $refund['reason']
                );
            } elseif (in_array($effectiveMethod, ['card', 'jazzcash', 'easypaisa', 'bank_transfer'], true)) {
                // Original-method reversal through the gateway adapter. With the
                // mock gateway this is recorded, not real money (see README).
                Database::insert('payment_events', [
                    'payment_id' => (int) $paid['id'],
                    'event_type' => 'refund_reversal',
                    'payload' => json_encode([
                        'refund_id' => $refundId, 'amount_paisa' => $amount,
                        'gateway' => $paid['gateway'] ?? 'mock',
                        'reference' => $paid['gateway_reference'],
                    ], JSON_UNESCAPED_UNICODE),
                    'created_at' => now_utc(),
                ]);
            }
            // Cash refunds lower the shift's expected cash through the refund
            // record itself (ShiftService::totals), no ledger entry needed.

            Database::update('refunds', [
                'status' => 'completed',
                'completed_at' => now_utc(),
            ], ['id' => $refundId]);

            $totalRefunded = self::totalRefunded((int) $order['id']);
            Database::update('orders', ['refunded_paisa' => $totalRefunded], ['id' => (int) $order['id']]);

            // A refund that returns everything paid sets the order Refunded
            // (P3-CAN-06). Cancellation flows then settle stock on the same row;
            // transition() is a no-op when already Refunded.
            if ($paid !== null && $totalRefunded >= (int) $paid['amount_paisa']
                && !in_array($order['status'], ['cancelled', 'refunded'], true)) {
                $order = OrderService::transition(
                    OrderService::byId((int) $order['id']), 'refunded', $actor, $refund['reason']
                );
            }

            LoyaltyService::reverseForRefund($order, $amount, $refundId);

            AuditLog::record('refund_completed', 'refund', $refundId, null, [
                'order_number' => $order['number'], 'amount_paisa' => $amount,
                'method' => $refund['method'], 'effective_method' => $effectiveMethod,
                'reason' => $refund['reason'],
            ]);
            if (!empty($order['customer_user_id'])) {
                NotificationService::notifyUser(
                    (int) $order['customer_user_id'], 'refund',
                    'Refund of ' . money($amount) . ' for order ' . $order['number'],
                    'Reason: ' . $refund['reason'] . '. Method: '
                        . ($effectiveMethod === 'wallet' ? 'wallet' : payment_method_label($effectiveMethod)) . '.',
                    '/orders/' . $order['public_id'],
                    'refund:' . $refundId,
                    (int) $order['id']
                );
            }
            Events::orderChanged(OrderService::byId((int) $order['id']));
            return Database::fetch('SELECT * FROM refunds WHERE id = ?', [$refundId]);
        });
    }
}
