<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\AuditLog;
use App\Core\Database;
use App\Core\DomainException;
use App\Core\Events;
use App\Core\Settings;

/**
 * Student wallet (P3-WAL-01 to 09, BR-06). Balance is the sum of the add-only
 * ledger; it can never go below zero. Top-ups are payments with purpose
 * 'wallet_topup' so a repeated gateway notification adds exactly one entry.
 */
final class WalletService
{
    public static function walletFor(int $userId): array
    {
        $wallet = Database::fetch('SELECT * FROM wallets WHERE user_id = ?', [$userId]);
        if ($wallet === null) {
            $id = Database::insert('wallets', [
                'user_id' => $userId, 'created_at' => now_utc(), 'updated_at' => now_utc(),
            ]);
            $wallet = Database::fetch('SELECT * FROM wallets WHERE id = ?', [$id]);
        }
        return $wallet;
    }

    public static function balance(int $userId): int
    {
        return (int) Database::value(
            'SELECT COALESCE(SUM(amount_paisa), 0) FROM wallet_transactions WHERE user_id = ?',
            [$userId]
        );
    }

    /** Statement newest first with a running balance (P3-WAL-07). */
    public static function statement(int $userId, int $limit = 100): array
    {
        return Database::fetchAll(
            'SELECT w.*, o.number AS order_number FROM wallet_transactions w
             LEFT JOIN orders o ON o.id = w.order_id
             WHERE w.user_id = ? ORDER BY w.id DESC LIMIT ' . (int) $limit,
            [$userId]
        );
    }

    private static function entry(
        int $userId,
        string $type,
        int $amountPaisa,
        ?array $actor,
        ?string $reason,
        ?string $dedupeKey,
        ?int $orderId = null,
        ?int $paymentId = null,
        ?int $refundId = null,
        ?int $shiftId = null
    ): array {
        if ($dedupeKey !== null) {
            $existing = Database::fetch('SELECT * FROM wallet_transactions WHERE dedupe_key = ?', [$dedupeKey]);
            if ($existing !== null) {
                return $existing;
            }
        }
        $wallet = self::walletFor($userId);
        // Lock the wallet row: two simultaneous payments cannot overspend (P3-WAL-06).
        Database::fetch('SELECT id FROM wallets WHERE id = ? FOR UPDATE', [(int) $wallet['id']]);
        $balance = self::balance($userId);
        if ($balance + $amountPaisa < 0) {
            throw new DomainException(
                'Wallet balance is ' . money($balance) . ', which is less than '
                . money(-$amountPaisa) . '. Top up or choose another payment method.'
            );
        }
        $id = Database::insert('wallet_transactions', [
            'wallet_id' => (int) $wallet['id'],
            'user_id' => $userId,
            'type' => $type,
            'amount_paisa' => $amountPaisa,
            'balance_after_paisa' => $balance + $amountPaisa,
            'order_id' => $orderId,
            'payment_id' => $paymentId,
            'refund_id' => $refundId,
            'shift_id' => $shiftId,
            'actor_user_id' => $actor['id'] ?? null,
            'actor_name' => $actor['full_name'] ?? ($actor['name'] ?? null),
            'reason' => $reason === null ? null : mb_substr($reason, 0, 200),
            'dedupe_key' => $dedupeKey,
            'created_at' => now_utc(),
        ]);
        Events::push('wallet.changed', ['user_id' => $userId], 'user', $userId);
        return Database::fetch('SELECT * FROM wallet_transactions WHERE id = ?', [$id]);
    }

    public static function assertTopUpAmount(int $amountPaisa): void
    {
        $min = Settings::int('wallet_topup_min_paisa');
        $max = Settings::int('wallet_topup_max_paisa');
        if ($amountPaisa < $min || ($max > 0 && $amountPaisa > $max)) {
            throw new DomainException(
                'Top-up must be between ' . money($min) . ' and ' . money($max) . '.'
            );
        }
    }

    /** Starts an online top-up payment; the ledger entry lands on gateway success. */
    public static function startOnlineTopUp(array $customer, int $amountPaisa, string $method = 'card'): array
    {
        self::assertTopUpAmount($amountPaisa);
        if (!in_array($method, ['card', 'jazzcash', 'easypaisa'], true)) {
            throw new DomainException('Choose card, JazzCash or Easypaisa for the top-up.');
        }
        PaymentService::assertMethodEnabled($method);
        $now = now_utc();
        $id = Database::insert('payments', [
            'public_id' => random_token(16),
            'order_id' => null,
            'purpose' => 'wallet_topup',
            'wallet_user_id' => (int) $customer['id'],
            'method' => $method,
            'status' => 'pending',
            'amount_paisa' => $amountPaisa,
            'gateway' => (string) \App\Core\Env::get('PAYMENT_GATEWAY', 'mock'),
            'gateway_reference' => 'OK-TOP-' . strtoupper(random_token(6)),
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        AuditLog::record('wallet_topup_started', 'payment', $id, null, [
            'amount_paisa' => $amountPaisa, 'method' => $method,
        ]);
        return PaymentService::byId($id);
    }

    /** Gateway success for a top-up: exactly one ledger entry (P3-WAL-02). */
    public static function completeOnlineTopUp(array $payment): array
    {
        return Database::transaction(function () use ($payment): array {
            $fresh = PaymentService::byId((int) $payment['id']);
            if ($fresh['status'] === 'paid') {
                return $fresh;
            }
            $changed = Database::run(
                "UPDATE payments SET status = 'paid', confirmation_type = 'gateway',
                        confirmed_at = ?, updated_at = ? WHERE id = ? AND status IN ('pending', 'pending_verification')",
                [now_utc(), now_utc(), (int) $fresh['id']]
            )->rowCount();
            if ($changed === 0) {
                return PaymentService::byId((int) $fresh['id']);
            }
            self::entry(
                (int) $fresh['wallet_user_id'], 'topup', (int) $fresh['amount_paisa'],
                null, 'Online top-up (' . payment_method_label($fresh['method']) . ')',
                'topup:payment:' . $fresh['id'], null, (int) $fresh['id']
            );
            AuditLog::record('wallet_topup_completed', 'payment', (int) $fresh['id'], null, [
                'amount_paisa' => (int) $fresh['amount_paisa'], 'method' => $fresh['method'],
            ]);
            NotificationService::notifyUser(
                (int) $fresh['wallet_user_id'], 'wallet_topup',
                'Wallet topped up by ' . money($fresh['amount_paisa']),
                'Your new wallet balance is ' . money(self::balance((int) $fresh['wallet_user_id'])) . '.',
                '/wallet', 'wallet-topup:' . $fresh['id']
            );
            return PaymentService::byId((int) $fresh['id']);
        });
    }

    /**
     * Cash top-up at the counter (P3-WAL-03): open shift + PIN every time.
     * The cash counts in the shift's expected cash.
     */
    public static function cashTopUp(array $taker, int $studentUserId, int $amountPaisa, string $pin): array
    {
        self::assertTopUpAmount($amountPaisa);
        $student = Database::fetch("SELECT * FROM users WHERE id = ? AND role = 'customer' AND is_active = TRUE", [$studentUserId])
            ?? throw new DomainException('That student account does not exist.');
        $shift = ShiftService::requireOpenShift($taker);
        PinService::verify($taker, $pin);
        return Database::transaction(function () use ($taker, $student, $amountPaisa, $shift): array {
            $now = now_utc();
            $paymentId = Database::insert('payments', [
                'public_id' => random_token(16),
                'order_id' => null,
                'purpose' => 'wallet_topup',
                'wallet_user_id' => (int) $student['id'],
                'shift_id' => (int) $shift['id'],
                'method' => 'cash',
                'status' => 'paid',
                'amount_paisa' => $amountPaisa,
                'amount_received_paisa' => $amountPaisa,
                'confirmation_type' => 'cash',
                'confirmed_by_user_id' => (int) $taker['id'],
                'confirmed_by_name' => $taker['full_name'],
                'confirmed_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $entry = self::entry(
                (int) $student['id'], 'topup', $amountPaisa, $taker,
                'Cash top-up at counter', 'topup:payment:' . $paymentId,
                null, $paymentId, null, (int) $shift['id']
            );
            AuditLog::record('wallet_cash_topup', 'user', (int) $student['id'], null, [
                'amount_paisa' => $amountPaisa, 'shift_id' => (int) $shift['id'],
            ]);
            NotificationService::notifyUser(
                (int) $student['id'], 'wallet_topup',
                'Wallet topped up by ' . money($amountPaisa),
                'Cash top-up at the counter. Your new balance is '
                    . money(self::balance((int) $student['id'])) . '.',
                '/wallet', 'wallet-topup:' . $paymentId
            );
            return $entry;
        });
    }

    /**
     * Pays an order from the wallet (P3-WAL-04/05): debit and confirmation in
     * one transaction; blocked with balance and shortfall when short.
     */
    public static function payOrder(array $order, array $customer): array
    {
        if ((int) ($order['customer_user_id'] ?? 0) !== (int) $customer['id']) {
            throw new DomainException('That order does not exist.');
        }
        if (PaymentService::paidPayment((int) $order['id']) !== null) {
            throw new DomainException('Order ' . $order['number'] . ' is already paid.');
        }
        if (!in_array($order['status'], ['placed', 'awaiting_payment'], true)) {
            throw new DomainException('Order ' . $order['number'] . ' is ' . status_label($order['status']) . ' and does not need payment.');
        }
        $balance = self::balance((int) $customer['id']);
        $total = (int) $order['total_paisa'];
        if ($balance < $total) {
            throw new DomainException(
                'Your wallet balance is ' . money($balance) . ' and order ' . $order['number']
                . ' is ' . money($total) . ' — you are short by ' . money($total - $balance)
                . '. Top up your wallet or choose another payment method.'
            );
        }
        return Database::transaction(function () use ($order, $customer, $total): array {
            PaymentService::failPendingAttempts((int) $order['id'], 'Paid from wallet instead');
            $attempt = PaymentService::createAttempt($order, 'wallet');
            // Debit first inside the same transaction; entry() re-checks the
            // balance under the wallet row lock.
            self::entry(
                (int) $customer['id'], 'payment', -$total, $customer,
                'Order ' . $order['number'], 'wallet-pay:order:' . $order['id'],
                (int) $order['id'], (int) $attempt['id']
            );
            return PaymentService::confirmPaid($attempt, 'wallet', $customer);
        });
    }

    /** Credit a refund to the wallet (default refund method, P3-CAN-04). */
    public static function creditRefund(int $userId, int $amountPaisa, int $orderId, int $refundId, ?array $actor, string $reason): array
    {
        return Database::transaction(fn () => self::entry(
            $userId, 'refund', $amountPaisa, $actor, $reason,
            'refund:' . $refundId, $orderId, null, $refundId
        ));
    }

    /** Admin correction entry with a reason (P3-WAL-08). Past entries never change. */
    public static function correct(int $userId, int $amountPaisa, string $reason, array $admin): array
    {
        if (trim($reason) === '' || $amountPaisa === 0) {
            throw new DomainException('Give an amount and a reason for the wallet correction.');
        }
        $entry = Database::transaction(fn () => self::entry(
            $userId, 'correction', $amountPaisa, $admin, trim($reason), null
        ));
        AuditLog::record('wallet_corrected', 'user', $userId, null, [
            'amount_paisa' => $amountPaisa, 'reason' => trim($reason),
        ]);
        return $entry;
    }

    /** Admin list of wallets with balances. */
    public static function adminList(string $q = ''): array
    {
        $where = "u.role = 'customer'";
        $params = [];
        if ($q !== '') {
            $where .= ' AND (u.full_name LIKE ? OR u.student_id LIKE ? OR u.mobile_number LIKE ?)';
            $like = '%' . $q . '%';
            array_push($params, $like, $like, $like);
        }
        return Database::fetchAll(
            "SELECT u.id, u.full_name, u.student_id, u.class_name, u.mobile_number,
                    COALESCE((SELECT SUM(w.amount_paisa) FROM wallet_transactions w WHERE w.user_id = u.id), 0) AS balance_paisa,
                    COALESCE((SELECT SUM(l.points) FROM loyalty_ledger l WHERE l.user_id = u.id), 0) AS loyalty_points
             FROM users u WHERE $where ORDER BY u.full_name LIMIT 200",
            $params
        );
    }
}
