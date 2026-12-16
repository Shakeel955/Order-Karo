<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\AuditLog;
use App\Core\Clock;
use App\Core\Database;
use App\Core\DomainException;
use App\Core\Env;
use App\Core\Events;

/**
 * Payments (P1-PAY-01 to 12, ADO-04/05). One payment record per attempt; exactly one
 * successful payment per order, enforced by the unique paid_order_id column and a
 * guarded update, so a gateway callback processed twice still confirms once (BR-14).
 * Card details are never stored (P1-PAY-08) — the mock gateway keeps none either.
 */
final class PaymentService
{
    public const METHODS = ['card', 'cash', 'bank_transfer', 'wallet', 'jazzcash', 'easypaisa'];
    public const GATEWAY_METHODS = ['card', 'jazzcash', 'easypaisa'];

    /** Payment methods with on/off switches (P3-GW-02). */
    public static function methods(): array
    {
        $defaults = [
            'card' => 'Card (online)', 'cash' => 'Cash at counter',
            'bank_transfer' => 'Bank transfer', 'wallet' => 'Wallet',
            'jazzcash' => 'JazzCash', 'easypaisa' => 'Easypaisa',
        ];
        $rows = [];
        try {
            foreach (Database::fetchAll('SELECT * FROM payment_methods ORDER BY sort_order, code') as $row) {
                $rows[$row['code']] = $row;
            }
        } catch (\Throwable) {
            $rows = [];
        }
        $methods = [];
        $order = 0;
        foreach ($defaults as $code => $name) {
            $methods[] = [
                'code' => $code,
                'name' => $rows[$code]['name'] ?? $name,
                'is_enabled' => isset($rows[$code]) ? (int) $rows[$code]['is_enabled'] : 1,
                'sort_order' => $rows[$code]['sort_order'] ?? $order,
            ];
            $order++;
        }
        return $methods;
    }

    public static function methodEnabled(string $method): bool
    {
        foreach (self::methods() as $row) {
            if ($row['code'] === $method) {
                return (int) $row['is_enabled'] === 1;
            }
        }
        return false;
    }

    public static function assertMethodEnabled(string $method): void
    {
        if (!self::methodEnabled($method)) {
            throw new DomainException(payment_method_label($method) . ' is switched off right now. Choose another payment method.');
        }
    }

    public static function setMethodEnabled(string $code, bool $enabled, array $admin): void
    {
        if (!in_array($code, self::METHODS, true)) {
            throw new DomainException('That payment method does not exist.');
        }
        $name = payment_method_label($code);
        Database::upsert(
            'payment_methods',
            ['code' => $code, 'name' => $name, 'is_enabled' => $enabled, 'sort_order' => array_search($code, self::METHODS, true)],
            ['code'],
            ['is_enabled']
        );
        AuditLog::record('payment_method_' . ($enabled ? 'enabled' : 'disabled'), 'payment_method', $code);
    }

    /** A new pending attempt for an order. The order keeps the chosen method visible. */
    public static function createAttempt(array $order, string $method): array
    {
        if (!in_array($method, self::METHODS, true)) {
            throw new DomainException('Choose how you will pay.');
        }
        $manual = self::isManual($method);
        if (!$manual && (string) Env::get('APP_ENV', 'development') === 'production'
            && in_array($method, self::GATEWAY_METHODS, true)
            && !self::gatewayIsLive($method)) {
            throw new DomainException('Online payments are not configured yet. Please use an available payment method.');
        }
        $now = now_utc();
        $id = Database::insert('payments', [
            'public_id' => random_token(16),
            'order_id' => (int) $order['id'],
            'method' => $method,
            'status' => 'pending',
            'amount_paisa' => (int) $order['total_paisa'],
            'gateway' => !$manual && in_array($method, self::GATEWAY_METHODS, true) ? self::gatewayName($method) : null,
            'gateway_reference' => !$manual && in_array($method, self::GATEWAY_METHODS, true)
                ? 'OK-' . strtoupper($method) . '-' . strtoupper(random_token(6)) : null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        Database::update('orders', ['payment_method' => $method, 'updated_at' => $now], ['id' => (int) $order['id']]);
        $payment = self::byId($id);
        self::recordEvent($payment, 'attempt_created', ['method' => $method, 'amount_paisa' => (int) $order['total_paisa']]);
        return $payment;
    }

    /**
     * Retry after a failed or abandoned online payment (P1-PAY-04): the order stays
     * Awaiting payment and a fresh attempt is created. Returns [order, payment].
     */
    public static function retry(array $order, string $method): array
    {
        if (!in_array($order['status'], ['placed', 'awaiting_payment'], true)) {
            throw new DomainException('Order ' . $order['number'] . ' is ' . status_label($order['status']) . ' and does not need payment.');
        }
        if (self::paidPayment((int) $order['id']) !== null) {
            throw new DomainException('Order ' . $order['number'] . ' is already paid.');
        }
        return Database::transaction(function () use ($order, $method): array {
            self::failPendingAttempts((int) $order['id'], 'Replaced by a new payment attempt');
            $payment = self::createAttempt($order, $method);
            return [OrderService::byId((int) $order['id']), $payment];
        });
    }

    /**
     * Marks an attempt paid exactly once and confirms the order in the same
     * transaction. Calling it again for an already-paid order changes nothing.
     */
    public static function confirmPaid(array $payment, string $confirmationType, ?array $actor = null, ?string $reason = null, ?int $amountReceivedPaisa = null): array
    {
        return Database::transaction(function () use ($payment, $confirmationType, $actor, $reason, $amountReceivedPaisa): array {
            $fresh = self::byId((int) $payment['id']);
            if ($fresh['status'] === 'paid') {
                return $fresh;
            }
            $order = OrderService::byId((int) $fresh['order_id']);
            if (self::paidPayment((int) $order['id']) !== null) {
                return self::paidPayment((int) $order['id']);
            }
            if (!in_array($order['status'], ['placed', 'awaiting_payment'], true)) {
                throw new DomainException('Order ' . $order['number'] . ' is ' . status_label($order['status']) . ', so payment cannot be confirmed.');
            }
            $now = now_utc();
            $change = $amountReceivedPaisa === null ? null : max(0, $amountReceivedPaisa - (int) $fresh['amount_paisa']);
            try {
                $changed = Database::run(
                    "UPDATE payments SET status = 'paid', paid_order_id = ?, confirmation_type = ?,
                            confirmed_by_user_id = ?, confirmed_by_name = ?, confirmed_at = ?,
                            reason = ?, amount_received_paisa = ?, change_due_paisa = ?, updated_at = ?
                     WHERE id = ? AND status IN ('pending', 'pending_verification', 'submitted')",
                    [
                        (int) $order['id'], $confirmationType,
                        $actor['id'] ?? null, $actor['full_name'] ?? ($actor['name'] ?? null), $now,
                        $reason, $amountReceivedPaisa, $change, $now, (int) $fresh['id'],
                    ]
                )->rowCount();
            } catch (\PDOException $e) {
                // Unique paid_order_id: another attempt won the race. That is the
                // exactly-once guard doing its job, not an error for the caller.
                $paid = self::paidPayment((int) $order['id']);
                if ($paid !== null) {
                    return $paid;
                }
                throw $e;
            }
            if ($changed === 0) {
                $paid = self::paidPayment((int) $order['id']);
                if ($paid !== null) {
                    return $paid;
                }
                throw new DomainException('This payment attempt is no longer pending. Please start payment again.');
            }
            if ($confirmationType === 'manual') {
                Database::update('orders', ['manual_confirmation' => true], ['id' => (int) $order['id']]);
            }
            $payment = self::byId((int) $fresh['id']);
            self::recordEvent($payment, 'paid', [
                'confirmation_type' => $confirmationType,
                'amount_paisa' => (int) $payment['amount_paisa'],
                'change_due_paisa' => $change,
            ]);
            AuditLog::record('payment_confirmed', 'payment', (int) $payment['id'], null, [
                'order_number' => $order['number'],
                'method' => $payment['method'],
                'amount_paisa' => (int) $payment['amount_paisa'],
                'confirmation_type' => $confirmationType,
                'reason' => $reason,
                'gateway_reference' => $payment['gateway_reference'],
            ], $actor === null ? null : ['id' => $actor['id'] ?? null, 'name' => $actor['full_name'] ?? ($actor['name'] ?? null), 'role' => $actor['role'] ?? null]);
            OrderService::markConfirmed((int) $order['id'], $actor);
            Events::orderChanged(OrderService::byId((int) $order['id']));
            return $payment;
        });
    }

    /** A failed or abandoned attempt. The order stays Awaiting payment (P1-PAY-04). */
    public static function failAttempt(array $payment, string $reason): array
    {
        Database::run(
            "UPDATE payments SET status = 'failed', failure_reason = ?, updated_at = ? WHERE id = ? AND status IN ('pending', 'pending_verification', 'submitted')",
            [mb_substr($reason, 0, 200), now_utc(), (int) $payment['id']]
        );
        $payment = self::byId((int) $payment['id']);
        self::recordEvent($payment, 'failed', ['reason' => $reason]);
        AuditLog::record('payment_failed', 'payment', (int) $payment['id'], null, [
            'method' => $payment['method'], 'reason' => $reason,
            'gateway_reference' => $payment['gateway_reference'],
        ]);
        $order = Database::fetch('SELECT * FROM orders WHERE id = ?', [(int) $payment['order_id']]);
        if ($order !== null) {
            Events::orderChanged($order);
        }
        return $payment;
    }

    public static function failPendingAttempts(int $orderId, string $reason): int
    {
        return Database::run(
            "UPDATE payments SET status = 'failed', failure_reason = ?, updated_at = ?
             WHERE order_id = ? AND status = 'pending'",
            [mb_substr($reason, 0, 200), now_utc(), $orderId]
        )->rowCount();
    }

    /**
     * Cash at the counter (P1-PAY-06/07): taken by order, recorded with the taker's
     * ID, change due shown, less than the total refused.
     */
    public static function takeCash(int $orderId, array $taker, int $amountReceivedPaisa, ?string $pin = null): array
    {
        // From Phase 3 cash needs an open shift and the PIN (BR-07, P3-PIN-02).
        $shift = ShiftService::requireOpenShift($taker);
        PinService::verifyForCash($taker, $pin);
        $order = OrderService::byId($orderId);
        if (self::paidPayment($orderId) !== null) {
            throw new DomainException('Order ' . $order['number'] . ' is already paid.');
        }
        if (!in_array($order['status'], ['placed', 'awaiting_payment'], true)) {
            throw new DomainException('Order ' . $order['number'] . ' is ' . status_label($order['status']) . ', so cash cannot be taken for it.');
        }
        if ($amountReceivedPaisa < (int) $order['total_paisa']) {
            throw new DomainException(
                'The amount received (' . money($amountReceivedPaisa) . ') is less than the order total ('
                . money($order['total_paisa']) . ').'
            );
        }
        return Database::transaction(function () use ($order, $taker, $amountReceivedPaisa, $shift): array {
            $attempt = Database::fetch(
                "SELECT * FROM payments WHERE order_id = ? AND status = 'pending' AND method = 'cash' ORDER BY id DESC LIMIT 1",
                [(int) $order['id']]
            );
            if ($attempt === null) {
                self::failPendingAttempts((int) $order['id'], 'Paid in cash at the counter instead');
                $attempt = self::createAttempt($order, 'cash');
            }
            Database::update('payments', ['shift_id' => (int) $shift['id']], ['id' => (int) $attempt['id']]);
            $attempt = self::byId((int) $attempt['id']);
            return self::confirmPaid($attempt, 'cash', $taker, null, $amountReceivedPaisa);
        });
    }

    /**
     * Admin confirms a payment manually with a reason, for example a bank transfer
     * seen in the cafe account (ADO-05). The order is flagged as manually confirmed.
     */
    public static function confirmManually(string $orderPublicId, array $admin, string $reason, ?string $method = null, bool $approved = false): array
    {
        if (trim($reason) === '') {
            throw new DomainException('Give a reason for confirming this payment manually.');
        }
        $order = OrderService::byPublicId($orderPublicId);
        if ($order === null) {
            throw new DomainException('That order does not exist.');
        }
        if (self::paidPayment((int) $order['id']) !== null) {
            throw new DomainException('Order ' . $order['number'] . ' is already paid.');
        }
        if (!in_array($order['status'], ['placed', 'awaiting_payment'], true)) {
            throw new DomainException('Order ' . $order['number'] . ' is ' . status_label($order['status']) . ', so payment cannot be confirmed.');
        }
        // Above the threshold a second Admin approves first (ERP-01).
        if (!$approved && (int) $order['total_paisa'] > \App\Core\Settings::int('approval_threshold_paisa')) {
            $existing = Database::fetch(
                "SELECT * FROM approvals WHERE type = 'manual_confirmation' AND order_id = ? AND status = 'waiting' ORDER BY id DESC LIMIT 1",
                [(int) $order['id']]
            );
            if ($existing === null) {
                ApprovalService::request('manual_confirmation', $admin, trim($reason),
                    (int) $order['total_paisa'], (int) $order['id'], [
                        'order_public_id' => $orderPublicId, 'method' => $method, 'reason' => trim($reason),
                    ]);
            }
            throw new DomainException(
                'Order ' . $order['number'] . ' is ' . money($order['total_paisa'])
                . ', above the approval threshold. A second Admin must approve this manual confirmation '
                . 'in Admin → Approvals before it takes effect.'
            );
        }
        return Database::transaction(function () use ($order, $admin, $reason, $method): array {
            $attempt = Database::fetch(
                "SELECT * FROM payments WHERE order_id = ? AND status = 'pending' ORDER BY id DESC LIMIT 1",
                [(int) $order['id']]
            );
            if ($attempt === null || ($method !== null && $attempt['method'] !== $method)) {
                self::failPendingAttempts((int) $order['id'], 'Confirmed manually by Admin');
                $attempt = self::createAttempt($order, $method ?? (string) ($order['payment_method'] ?: 'bank_transfer'));
            }
            return self::confirmPaid($attempt, 'manual', $admin, trim($reason));
        });
    }

    // ---------- Mock gateway (SRS open item O1) ----------

    /**
     * Gateway adapter name for a method (P3-GW-01). Card, JazzCash and
     * Easypaisa share this payment interface; without merchant credentials
     * in .env they run through the built-in mock gateway (see README).
     */
    // ---------- Manual JazzCash / Easypaisa (Phase 4) ----------

    public const MANUAL_METHODS = ['jazzcash', 'easypaisa'];

    /** Details for one method, with the manual-mode columns. */
    public static function manualDetails(string $method): array
    {
        $row = null;
        try {
            $row = Database::fetch('SELECT * FROM payment_methods WHERE code = ?', [$method]);
        } catch (\Throwable) {
        }
        return [
            'is_manual' => $row !== null && (int) ($row['is_manual'] ?? 0) === 1 && in_array($method, self::MANUAL_METHODS, true),
            'account_name' => (string) ($row['account_name'] ?? ''),
            'account_number' => (string) ($row['account_number'] ?? ''),
            'qr_key' => (string) ($row['qr_key'] ?? ''),
            'instructions_en' => (string) ($row['instructions_en'] ?? ''),
            'instructions_ur' => (string) ($row['instructions_ur'] ?? ''),
        ];
    }

    public static function isManual(string $method): bool
    {
        return in_array($method, self::MANUAL_METHODS, true) && self::manualDetails($method)['is_manual'];
    }

    /** Admin: manual mode, the cafe's account details and instructions for JazzCash or Easypaisa. */
    public static function saveManualSettings(string $method, array $data, array $admin, ?string $qrKey = null): void
    {
        if (!in_array($method, self::MANUAL_METHODS, true)) {
            throw new DomainException('Manual payment details apply to JazzCash and Easypaisa only.');
        }
        $manual = !empty($data['is_manual']);
        $name = trim((string) ($data['account_name'] ?? ''));
        $number = trim((string) ($data['account_number'] ?? ''));
        if ($manual && ($name === '' || $number === '')) {
            throw new DomainException('Enter the account name and number before switching on manual payments for ' . payment_method_label($method) . '.');
        }
        $fields = [
            'code' => $method, 'name' => payment_method_label($method),
            'is_manual' => $manual,
            'account_name' => mb_substr($name, 0, 100), 'account_number' => mb_substr($number, 0, 40),
            'instructions_en' => mb_substr(trim((string) ($data['instructions_en'] ?? '')), 0, 1000),
            'instructions_ur' => mb_substr(trim((string) ($data['instructions_ur'] ?? '')), 0, 1000),
            'sort_order' => array_search($method, self::METHODS, true),
        ];
        $update = ['is_manual', 'account_name', 'account_number', 'instructions_en', 'instructions_ur'];
        if ($qrKey !== null) {
            $fields['qr_key'] = $qrKey;
            $update[] = 'qr_key';
        }
        Database::upsert('payment_methods', $fields, ['code'], $update);
        AuditLog::record('manual_payment_settings', 'payment_method', $method, null, ['manual' => $manual, 'account_number' => $number], ['id' => $admin['id'] ?? null, 'name' => $admin['full_name'] ?? null, 'role' => 'admin']);
    }

    /**
     * The customer reports a payment they made to the cafe account. Checks the
     * transaction ID is unique for the method, then waits for the counter (BR-14).
     */
    public static function submitProof(array $payment, array $customer, string $txnId, string $sender, ?array $file = null): array
    {
        $order = OrderService::byId((int) $payment['order_id']);
        if ((int) ($order['customer_user_id'] ?? 0) !== (int) $customer['id']) {
            throw new DomainException('That order does not belong to you.');
        }
        if (!self::isManual((string) $payment['method'])) {
            throw new DomainException('This payment method is not paid by transfer.');
        }
        if ($payment['status'] !== 'pending') {
            throw new DomainException($payment['status'] === 'submitted'
                ? 'You already sent the transaction details. The counter is checking them.'
                : 'This payment attempt is closed. Choose how to pay again.');
        }
        $txnId = strtoupper(preg_replace('/\s+/', '', $txnId) ?? '');
        if (!preg_match('/^[A-Z0-9\-]{6,40}$/', $txnId)) {
            throw new \App\Core\ValidationException(['txn_id' => 'Enter the transaction ID from your payment message (6 to 40 letters and numbers).'], []);
        }
        $digits = preg_replace('/[\s\-+]/', '', $sender) ?? '';
        if (!preg_match('/^\d{10,13}$/', $digits)) {
            throw new \App\Core\ValidationException(['sender_number' => 'Enter the mobile number you paid from, for example 0300 1234567.'], []);
        }
        if (Database::exists('SELECT 1 FROM payments WHERE method = ? AND txn_id = ?', [$payment['method'], $txnId])) {
            throw new \App\Core\ValidationException(['txn_id' => 'That transaction ID was already used. Check it, or ask the counter for help.'], []);
        }
        $proofKey = $file === null ? null : self::storeProof($file);
        $now = now_utc();
        try {
            $changed = Database::run(
                "UPDATE payments SET status = 'submitted', txn_id = ?, sender_number = ?, proof_key = ?, submitted_at = ?, updated_at = ?
                 WHERE id = ? AND status = 'pending'",
                [$txnId, $digits, $proofKey, $now, $now, (int) $payment['id']]
            )->rowCount();
        } catch (\PDOException) {
            throw new \App\Core\ValidationException(['txn_id' => 'That transaction ID was already used. Check it, or ask the counter for help.'], []);
        }
        if ($changed === 0) {
            throw new DomainException('This payment attempt is no longer open.');
        }
        $fresh = self::byId((int) $payment['id']);
        self::recordEvent($fresh, 'proof_submitted', ['txn_id' => $txnId, 'sender' => $digits, 'has_screenshot' => $proofKey !== null]);
        AuditLog::record('payment_proof_submitted', 'payment', (int) $fresh['id'], null, ['order_number' => $order['number'], 'method' => $fresh['method'], 'txn_id' => $txnId, 'amount_paisa' => (int) $fresh['amount_paisa']]);
        Events::orderChanged($order);
        $alert = ['payment_id' => (int) $fresh['id'], 'number' => $order['number'], 'amount_paisa' => (int) $fresh['amount_paisa'], 'method' => $fresh['method']];
        Events::push('payment.submitted', $alert, 'order_taker');
        Events::push('payment.submitted', $alert, 'admin');
        return $fresh;
    }

    public static function storeProof(array $file, string $prefix = 'proofs'): string
    {
        $ext = strtolower(pathinfo((string) $file['name'], PATHINFO_EXTENSION));
        $ext = $ext === 'jpeg' ? 'jpg' : $ext;
        $mimes = ['jpg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp'];
        if (!isset($mimes[$ext])) {
            throw new \App\Core\ValidationException(['screenshot' => 'The screenshot must be a JPG, PNG or WebP image.'], []);
        }
        if ((int) $file['size'] > 3 * 1024 * 1024) {
            throw new \App\Core\ValidationException(['screenshot' => 'The screenshot must be 3 MB or smaller.'], []);
        }
        $info = @getimagesize((string) $file['tmp_name']);
        if ($info === false || ($info['mime'] ?? '') !== $mimes[$ext]) {
            throw new \App\Core\ValidationException(['screenshot' => 'That file is not a real JPG, PNG or WebP image.'], []);
        }
        $key = $prefix . '/' . bin2hex(random_bytes(12)) . '.' . $ext;
        try {
            \App\Services\Storage\Storage::driver()->put(\App\Services\Storage\StorageDriver::PRIVATE, $key, (string) $file['tmp_name'], $mimes[$ext]);
        } catch (\Throwable $e) {
            \App\Core\Logger::error('Proof storage failed: ' . $e->getMessage());
            throw new DomainException('The screenshot could not be saved. Try again, or send the transaction ID without it.');
        }
        return $key;
    }

    /** Counter / admin queue: proofs waiting to be checked, oldest first. */
    public static function awaitingVerification(): array
    {
        return Database::fetchAll(
            "SELECT p.*, o.number AS order_number, o.public_id AS order_public_id, u.full_name AS customer_name
             FROM payments p
             JOIN orders o ON o.id = p.order_id
             LEFT JOIN users u ON u.id = o.customer_user_id
             WHERE p.status = 'submitted'
             ORDER BY p.submitted_at ASC, p.id ASC LIMIT 100"
        );
    }

    public static function awaitingVerificationCount(): int
    {
        return (int) (Database::fetch("SELECT COUNT(*) AS c FROM payments WHERE status = 'submitted'")['c'] ?? 0);
    }

    private static function assertStaff(array $actor): void
    {
        if (!in_array($actor['role'] ?? '', ['order_taker', 'admin'], true)) {
            throw new DomainException('Only the counter or an admin can check payments.');
        }
    }

    /** Approve after the staff member confirms the money arrived. The amount must match exactly. */
    public static function approveSubmitted(int $paymentId, array $actor, int $amountSeenPaisa): array
    {
        self::assertStaff($actor);
        $payment = self::byId($paymentId);
        if ($payment['status'] !== 'submitted') {
            throw new DomainException('This payment is not waiting to be checked.');
        }
        if ($amountSeenPaisa !== (int) $payment['amount_paisa']) {
            throw new DomainException('The amount you entered (' . money($amountSeenPaisa) . ') does not match the order (' . money((int) $payment['amount_paisa']) . '). Reject it, or ask the customer to pay the exact amount.');
        }
        $paid = self::confirmPaid($payment, 'verified', $actor, 'Verified: txn ' . $payment['txn_id'], null);
        $order = OrderService::byId((int) $payment['order_id']);
        if (!empty($order['customer_user_id'])) {
            NotificationService::notifyUser((int) $order['customer_user_id'], 'payment_approved', 'Payment approved',
                'Your payment for order ' . $order['number'] . ' was verified. The kitchen is on it.', '/orders/' . $order['public_id'], 'payok-' . $payment['id'], (int) $order['id']);
        }
        return $paid;
    }

    /** Reject with a reason. The order stays unpaid so the customer can try again or choose another method. */
    public static function rejectSubmitted(int $paymentId, array $actor, string $reason): array
    {
        self::assertStaff($actor);
        $reason = trim($reason);
        if ($reason === '') {
            throw new \App\Core\ValidationException(['reason' => 'Give the customer a reason, for example "No payment of this amount found".'], []);
        }
        $payment = self::byId($paymentId);
        if ($payment['status'] !== 'submitted') {
            throw new DomainException('This payment is not waiting to be checked.');
        }
        $now = now_utc();
        Database::run(
            "UPDATE payments SET status = 'rejected', failure_reason = ?, confirmed_by_user_id = ?, confirmed_by_name = ?, confirmed_at = ?, updated_at = ?
             WHERE id = ? AND status = 'submitted'",
            [mb_substr($reason, 0, 200), $actor['id'] ?? null, $actor['full_name'] ?? ($actor['name'] ?? null), $now, $now, $paymentId]
        );
        $payment = self::byId($paymentId);
        self::recordEvent($payment, 'rejected', ['reason' => $reason]);
        $order = OrderService::byId((int) $payment['order_id']);
        AuditLog::record('payment_rejected', 'payment', $paymentId, null, ['order_number' => $order['number'], 'method' => $payment['method'], 'txn_id' => $payment['txn_id'], 'reason' => $reason], ['id' => $actor['id'] ?? null, 'name' => $actor['full_name'] ?? ($actor['name'] ?? null), 'role' => $actor['role'] ?? null]);
        if (!empty($order['customer_user_id'])) {
            NotificationService::notifyUser((int) $order['customer_user_id'], 'payment_rejected', 'Payment not accepted',
                'Order ' . $order['number'] . ': ' . $reason . ' You can try again or pick another way to pay.', '/orders/' . $order['public_id'], 'payno-' . $paymentId, (int) $order['id']);
        }
        Events::orderChanged($order);
        return $payment;
    }

    /** Job: proofs nobody checked in time are closed so the customer is not left waiting. */
    public static function expireSubmitted(): int
    {
        $cutoff = Clock::addMinutes(-\App\Core\Settings::int('payment_verify_minutes'));
        $rows = Database::fetchAll("SELECT id FROM payments WHERE status = 'submitted' AND submitted_at < ? LIMIT 100", [$cutoff]);
        $system = ['id' => null, 'name' => 'System', 'role' => 'admin'];
        $count = 0;
        foreach ($rows as $row) {
            try {
                self::rejectSubmitted((int) $row['id'], $system, 'The cafe could not confirm this payment in time.');
                $count++;
            } catch (\Throwable) {
            }
        }
        return $count;
    }

    public static function gatewayName(string $method): string
    {
        $configured = (string) Env::get('PAYMENT_GATEWAY', 'mock');
        if ($method === 'jazzcash' && (string) Env::get('JAZZCASH_MERCHANT_ID', '') !== '') {
            return 'jazzcash';
        }
        if ($method === 'easypaisa' && (string) Env::get('EASYPAISA_STORE_ID', '') !== '') {
            return 'easypaisa';
        }
        return $configured !== '' ? $configured : 'mock';
    }

    public static function gatewayIsLive(string $method): bool
    {
        if (Env::get('APP_ENV', 'development') !== 'production') {
            return true;
        }
        if ($method === 'jazzcash') {
            return trim((string) Env::get('JAZZCASH_MERCHANT_ID', '')) !== ''
                && trim((string) Env::get('JAZZCASH_PASSWORD', '')) !== ''
                && trim((string) Env::get('JAZZCASH_INTEGRITY_SALT', '')) !== ''
                && trim((string) Env::get('PAYMENT_GATEWAY_SECRET', '')) !== '';
        }
        if ($method === 'easypaisa') {
            return trim((string) Env::get('EASYPAISA_STORE_ID', '')) !== ''
                && trim((string) Env::get('EASYPAISA_HASH_KEY', '')) !== ''
                && trim((string) Env::get('PAYMENT_GATEWAY_SECRET', '')) !== '';
        }
        return false;
    }

    /** Secret used to sign gateway callbacks. Set PAYMENT_GATEWAY_SECRET in .env. */
    public static function gatewaySecret(): string
    {
        $secret = (string) Env::get('PAYMENT_GATEWAY_SECRET', '');
        if ($secret !== '') {
            return $secret;
        }
        if (Env::get('APP_ENV', 'development') === 'production') {
            throw new \RuntimeException('PAYMENT_GATEWAY_SECRET must be set in production.');
        }
        return 'order-karo-mock-gateway-dev-secret'; // development and tests only
    }

    public static function signCallback(array $payload): string
    {
        return hash_hmac('sha256', self::canonicalPayload($payload), self::gatewaySecret());
    }

    private static function canonicalPayload(array $payload): string
    {
        ksort($payload);
        return (string) json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * Server-to-server gateway notification (P1-PAY-05): signature verified
     * first, then processed once — a repeated notification returns the same
     * result. Payload: {reference, status: paid|failed|pending_verification,
     * amount_paisa}. Handles order payments, wallet top-ups, unknown results
     * held as Pending verification (P3-GW-03) and late payments after expiry
     * refunded to the wallet (P3-GW-04).
     */
    public static function handleGatewayCallback(array $payload, string $signature): array
    {
        if (!hash_equals(self::signCallback($payload), $signature)) {
            throw new DomainException('Invalid payment signature.');
        }
        $reference = (string) ($payload['reference'] ?? '');
        $payment = Database::fetch('SELECT * FROM payments WHERE gateway_reference = ? ORDER BY id DESC LIMIT 1', [$reference]);
        if ($payment === null) {
            throw new DomainException('Unknown payment reference.');
        }
        if ((int) ($payload['amount_paisa'] ?? -1) !== (int) $payment['amount_paisa']) {
            throw new DomainException('Payment amount does not match the order total.');
        }
        self::recordEvent($payment, 'gateway_callback', [
            'status' => (string) ($payload['status'] ?? ''),
            'reference' => $reference,
        ]);
        $status = (string) ($payload['status'] ?? '');

        if ($status === 'pending_verification' || $status === 'timeout') {
            return self::markPendingVerification($payment, (string) ($payload['simulate_result'] ?? 'paid'));
        }

        if ($status === 'paid') {
            if (($payment['purpose'] ?? 'order') === 'wallet_topup') {
                WalletService::completeOnlineTopUp($payment);
                return ['ok' => true, 'status' => 'paid', 'purpose' => 'wallet_topup'];
            }
            $order = OrderService::byId((int) $payment['order_id']);
            // Late payment after the order expired or was cancelled (P3-GW-04):
            // refund to the student's wallet automatically, with records.
            if (in_array($order['status'], ['cancelled', 'refunded'], true)
                && self::paidPayment((int) $order['id']) === null) {
                return self::latePaymentRefund($payment, $order);
            }
            if ($payment['status'] === 'failed') {
                // A late success after a failure: create a fresh attempt so the
                // paid record is clean, then confirm it.
                if (self::paidPayment((int) $order['id']) === null
                    && in_array($order['status'], ['placed', 'awaiting_payment'], true)) {
                    $payment = self::createAttempt($order, (string) $payment['method']);
                    Database::update('payments', ['gateway_reference' => $reference], ['id' => (int) $payment['id']]);
                    $payment = self::byId((int) $payment['id']);
                }
            }
            $paid = self::confirmPaid($payment, 'gateway');
            return ['ok' => true, 'status' => 'paid', 'order_number' => OrderService::byId((int) $paid['order_id'])['number']];
        }
        if ($payment['status'] === 'pending') {
            self::failAttempt($payment, 'Payment failed at the gateway');
        }
        return ['ok' => true, 'status' => 'failed'];
    }

    private static function latePaymentRefund(array $payment, array $order): array
    {
        return Database::transaction(function () use ($payment, $order): array {
            $now = now_utc();
            Database::run(
                "UPDATE payments SET status = 'paid', paid_order_id = ?, confirmation_type = 'gateway',
                        confirmed_at = ?, updated_at = ? WHERE id = ? AND status IN ('pending', 'failed', 'pending_verification')",
                [(int) $order['id'], $now, $now, (int) $payment['id']]
            );
            $paid = self::byId((int) $payment['id']);
            $refundId = Database::insert('refunds', [
                'order_id' => (int) $order['id'],
                'payment_id' => (int) $paid['id'],
                'amount_paisa' => (int) $paid['amount_paisa'],
                'method' => 'wallet',
                'reason' => 'Payment arrived after order ' . $order['number'] . ' expired; refunded to wallet automatically',
                'status' => 'completed',
                'authorised_by_name' => 'System',
                'dedupe_key' => 'late-payment:' . $paid['id'],
                'created_at' => $now,
                'completed_at' => $now,
            ]);
            if (!empty($order['customer_user_id'])) {
                WalletService::creditRefund(
                    (int) $order['customer_user_id'], (int) $paid['amount_paisa'],
                    (int) $order['id'], $refundId, null,
                    'Late payment refund for expired order ' . $order['number']
                );
                NotificationService::notifyUser(
                    (int) $order['customer_user_id'], 'refund',
                    'Payment refunded to your wallet',
                    'Your payment for order ' . $order['number'] . ' arrived after the order expired, '
                        . 'so ' . money($paid['amount_paisa']) . ' was refunded to your wallet.',
                    '/wallet', 'late-payment-refund:' . $paid['id'], (int) $order['id']
                );
            } else {
                NotificationService::notifyAdmin(
                    'late_payment',
                    'Late payment for expired order ' . $order['number'],
                    money($paid['amount_paisa']) . ' arrived after expiry and the order has no student '
                        . 'account. Refund it manually.',
                    '/admin/orders/' . $order['public_id'],
                    'late-payment:' . $paid['id'],
                    (int) $order['id']
                );
            }
            Database::update('orders', [
                'refunded_paisa' => RefundService::totalRefunded((int) $order['id']),
            ], ['id' => (int) $order['id']]);
            AuditLog::record('late_payment_refunded', 'payment', (int) $paid['id'], null, [
                'order_number' => $order['number'], 'amount_paisa' => (int) $paid['amount_paisa'],
            ]);
            return ['ok' => true, 'status' => 'refunded_to_wallet', 'order_number' => $order['number']];
        });
    }

    /** Unknown gateway result: hold as Pending verification (P3-GW-03). */
    public static function markPendingVerification(array $payment, string $simulateResult = 'paid'): array
    {
        Database::run(
            "UPDATE payments SET status = 'pending_verification', verification_checked_at = ?, updated_at = ?
             WHERE id = ? AND status = 'pending'",
            [now_utc(), now_utc(), (int) $payment['id']]
        );
        self::recordEvent($payment, 'pending_verification', ['simulate_result' => $simulateResult]);
        NotificationService::notifyAdmin(
            'pending_verification',
            'Payment pending verification',
            money($payment['amount_paisa']) . ' via ' . payment_method_label($payment['method'])
                . ' (reference ' . ($payment['gateway_reference'] ?? '—') . ') is being checked with the gateway.',
            '/admin/payments?status=pending_verification',
            'pending-verification:' . $payment['id'],
            $payment['order_id'] === null ? null : (int) $payment['order_id']
        );
        return ['ok' => true, 'status' => 'pending_verification'];
    }

    /**
     * Checks pending-verification payments with the gateway (job, every
     * minute). The mock gateway answers with the simulated result recorded
     * when the timeout happened; a live adapter queries its provider here.
     */
    public static function resolvePendingVerifications(): int
    {
        $rows = Database::fetchAll(
            "SELECT * FROM payments WHERE status = 'pending_verification' ORDER BY id LIMIT 50"
        );
        $resolved = 0;
        foreach ($rows as $payment) {
            $event = Database::fetch(
                "SELECT payload FROM payment_events WHERE payment_id = ? AND event_type = 'pending_verification'
                 ORDER BY id DESC LIMIT 1",
                [(int) $payment['id']]
            );
            $simulate = 'paid';
            if ($event !== null) {
                $data = json_decode((string) $event['payload'], true) ?: [];
                $simulate = (string) ($data['simulate_result'] ?? 'paid');
            }
            Database::update('payments', ['verification_checked_at' => now_utc()], ['id' => (int) $payment['id']]);
            try {
                if ($simulate === 'paid') {
                    if (($payment['purpose'] ?? 'order') === 'wallet_topup') {
                        WalletService::completeOnlineTopUp($payment);
                    } else {
                        $order = OrderService::byId((int) $payment['order_id']);
                        if (in_array($order['status'], ['cancelled', 'refunded'], true)) {
                            self::latePaymentRefund($payment, $order);
                        } else {
                            self::confirmPaid($payment, 'gateway');
                        }
                    }
                } else {
                    Database::run(
                        "UPDATE payments SET status = 'failed', failure_reason = ?, updated_at = ? WHERE id = ?",
                        ['Gateway confirmed the payment did not go through', now_utc(), (int) $payment['id']]
                    );
                    self::recordEvent($payment, 'verification_failed', []);
                }
                $resolved++;
            } catch (\Throwable) {
                // Still unknown: the next job run checks again. Nothing is
                // lost or charged twice because confirmation is exactly-once.
            }
        }
        return $resolved;
    }

    /** The mock gateway page data for a reference, or null when it is not payable. */
    public static function gatewayAttempt(string $reference): ?array
    {
        $payment = Database::fetch(
            'SELECT p.*, o.number, o.public_id AS order_public_id, o.customer_name, o.status AS order_status
             FROM payments p LEFT JOIN orders o ON o.id = p.order_id
             WHERE p.gateway_reference = ? ORDER BY p.id DESC LIMIT 1',
            [$reference]
        );
        return $payment;
    }

    // ---------- Queries ----------

    public static function byId(int $id): array
    {
        $payment = Database::fetch('SELECT * FROM payments WHERE id = ?', [$id]);
        if ($payment === null) {
            throw new DomainException('That payment does not exist.');
        }
        return $payment;
    }

    public static function forOrder(int $orderId): array
    {
        return Database::fetchAll('SELECT * FROM payments WHERE order_id = ? ORDER BY id', [$orderId]);
    }

    public static function paidPayment(int $orderId): ?array
    {
        return Database::fetch("SELECT * FROM payments WHERE order_id = ? AND status = 'paid' LIMIT 1", [$orderId]);
    }

    /** The Order Taker's own cash payments for today (P1-PAY-09). */
    public static function cashTodayFor(int $takerId): array
    {
        [$start, $end] = Clock::dayRange();
        $rows = Database::fetchAll(
            "SELECT p.*, o.number, o.table_number, o.customer_name FROM payments p
             JOIN orders o ON o.id = p.order_id
             WHERE p.status = 'paid' AND p.method = 'cash' AND p.confirmed_by_user_id = ?
               AND p.confirmed_at >= ? AND p.confirmed_at < ?
             ORDER BY p.confirmed_at DESC",
            [$takerId, $start, $end]
        );
        return [
            'rows' => $rows,
            'total_paisa' => array_sum(array_map(fn (array $r) => (int) $r['amount_paisa'], $rows)),
            'count' => count($rows),
        ];
    }

    /**
     * Admin payments list with filters; totals equal the sum of the rows shown
     * for the same filters (ADO-04).
     */
    public static function adminList(array $filters = [], int $limit = 200): array
    {
        $where = ['1 = 1'];
        $params = [];
        if (!empty($filters['status'])) {
            $where[] = 'p.status = ?';
            $params[] = $filters['status'];
        }
        if (!empty($filters['method'])) {
            $where[] = 'p.method = ?';
            $params[] = $filters['method'];
        }
        if (!empty($filters['date'])) {
            [$start, $end] = Clock::dayRange((string) $filters['date']);
            $where[] = 'p.created_at >= ? AND p.created_at < ?';
            array_push($params, $start, $end);
        }
        if (!empty($filters['q'])) {
            $where[] = '(o.number LIKE ? OR o.customer_name LIKE ? OR p.gateway_reference LIKE ? OR p.confirmed_by_name LIKE ?)';
            $like = '%' . $filters['q'] . '%';
            array_push($params, $like, $like, $like, $like);
        }
        $whereSql = implode(' AND ', $where);
        $rows = Database::fetchAll(
            "SELECT p.*, o.number, o.public_id AS order_public_id, o.customer_name, o.table_number, o.channel, o.status AS order_status
             FROM payments p LEFT JOIN orders o ON o.id = p.order_id
             WHERE $whereSql ORDER BY p.created_at DESC, p.id DESC LIMIT " . (int) $limit,
            $params
        );
        $totals = Database::fetch(
            "SELECT COALESCE(SUM(CASE WHEN p.status = 'paid' THEN p.amount_paisa ELSE 0 END), 0) AS paid_total,
                    COALESCE(SUM(CASE WHEN p.status = 'pending' THEN p.amount_paisa ELSE 0 END), 0) AS pending_total,
                    COUNT(*) AS row_count
             FROM payments p LEFT JOIN orders o ON o.id = p.order_id WHERE $whereSql",
            $params
        );
        return ['rows' => $rows, 'totals' => $totals];
    }

    private static function recordEvent(array $payment, string $type, array $payload): void
    {
        Database::insert('payment_events', [
            'payment_id' => (int) $payment['id'],
            'event_type' => $type,
            'payload' => json_encode($payload, JSON_UNESCAPED_UNICODE),
            'created_at' => now_utc(),
        ]);
    }
}
