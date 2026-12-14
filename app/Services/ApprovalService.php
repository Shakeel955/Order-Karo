<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\AuditLog;
use App\Core\Database;
use App\Core\DomainException;
use App\Core\Events;

/**
 * Approval queue (ERP-01/02, P3-CAN-10): manual payment confirmations and
 * refunds above the threshold, and large price changes, wait for a second
 * Admin. The requester cannot approve their own action. Both steps audited.
 */
final class ApprovalService
{
    public static function request(
        string $type,
        array $requester,
        string $reason,
        int $amountPaisa,
        ?int $orderId,
        array $payload
    ): array {
        $id = Database::insert('approvals', [
            'type' => $type,
            'status' => 'waiting',
            'requested_by_user_id' => (int) $requester['id'],
            'requested_by_name' => $requester['full_name'] ?? null,
            'reason' => mb_substr($reason, 0, 300),
            'amount_paisa' => $amountPaisa,
            'order_id' => $orderId,
            'payload' => json_encode($payload, JSON_UNESCAPED_UNICODE),
            'created_at' => now_utc(),
        ]);
        AuditLog::record('approval_requested', 'approval', $id, null, [
            'type' => $type, 'amount_paisa' => $amountPaisa, 'reason' => $reason,
        ]);
        NotificationService::notifyAdmin(
            'approval_waiting',
            'Approval waiting: ' . self::typeLabel($type),
            ($requester['full_name'] ?? 'Admin') . ' requested ' . self::typeLabel($type)
                . ' of ' . money($amountPaisa) . '. Reason: ' . $reason,
            '/admin/approvals',
            'approval:' . $id,
            $orderId
        );
        Events::push('approval.created', ['id' => $id, 'type' => $type], 'admin');
        return Database::fetch('SELECT * FROM approvals WHERE id = ?', [$id]);
    }

    public static function typeLabel(string $type): string
    {
        return [
            'manual_confirmation' => 'manual payment confirmation',
            'refund' => 'refund',
            'price_change' => 'price change',
        ][$type] ?? str_replace('_', ' ', $type);
    }

    public static function list(string $status = 'waiting'): array
    {
        $where = '1 = 1';
        $params = [];
        if (in_array($status, ['waiting', 'approved', 'rejected'], true)) {
            $where = 'a.status = ?';
            $params[] = $status;
        }
        return Database::fetchAll(
            "SELECT a.*, o.number AS order_number FROM approvals a
             LEFT JOIN orders o ON o.id = a.order_id
             WHERE $where ORDER BY a.created_at DESC, a.id DESC LIMIT 200",
            $params
        );
    }

    public static function waitingCount(): int
    {
        return (int) Database::value("SELECT COUNT(*) FROM approvals WHERE status = 'waiting'");
    }

    public static function approve(int $id, array $admin, ?string $note = null): array
    {
        $approval = self::waitingApproval($id, $admin);
        return Database::transaction(function () use ($approval, $admin, $note): array {
            $payload = json_decode((string) $approval['payload'], true) ?: [];
            // Execute first; if execution fails the approval stays waiting.
            match ($approval['type']) {
                'manual_confirmation' => PaymentService::confirmManually(
                    (string) $payload['order_public_id'], $admin,
                    (string) ($payload['reason'] ?? $approval['reason']),
                    $payload['method'] ?? null, true
                ),
                'refund' => RefundService::execute((int) $payload['refund_id'], $admin),
                'price_change' => MenuService::applyApprovedPriceChange($payload, $admin),
                default => throw new DomainException('Unknown approval type.'),
            };
            Database::update('approvals', [
                'status' => 'approved',
                'decided_by_user_id' => (int) $admin['id'],
                'decided_by_name' => $admin['full_name'],
                'decision_note' => $note,
                'decided_at' => now_utc(),
            ], ['id' => (int) $approval['id']]);
            AuditLog::record('approval_approved', 'approval', (int) $approval['id'], null, [
                'type' => $approval['type'], 'amount_paisa' => (int) $approval['amount_paisa'],
                'requested_by' => $approval['requested_by_name'], 'note' => $note,
            ]);
            Events::push('approval.decided', ['id' => (int) $approval['id'], 'status' => 'approved'], 'admin');
            return Database::fetch('SELECT * FROM approvals WHERE id = ?', [(int) $approval['id']]);
        });
    }

    public static function reject(int $id, array $admin, string $note): array
    {
        if (trim($note) === '') {
            throw new DomainException('Give a note for rejecting this approval.');
        }
        $approval = self::waitingApproval($id, $admin);
        return Database::transaction(function () use ($approval, $admin, $note): array {
            $payload = json_decode((string) $approval['payload'], true) ?: [];
            if ($approval['type'] === 'refund' && !empty($payload['refund_id'])) {
                Database::run(
                    "UPDATE refunds SET status = 'rejected' WHERE id = ? AND status = 'pending_approval'",
                    [(int) $payload['refund_id']]
                );
            }
            Database::update('approvals', [
                'status' => 'rejected',
                'decided_by_user_id' => (int) $admin['id'],
                'decided_by_name' => $admin['full_name'],
                'decision_note' => trim($note),
                'decided_at' => now_utc(),
            ], ['id' => (int) $approval['id']]);
            AuditLog::record('approval_rejected', 'approval', (int) $approval['id'], null, [
                'type' => $approval['type'], 'note' => trim($note),
            ]);
            Events::push('approval.decided', ['id' => (int) $approval['id'], 'status' => 'rejected'], 'admin');
            return Database::fetch('SELECT * FROM approvals WHERE id = ?', [(int) $approval['id']]);
        });
    }

    private static function waitingApproval(int $id, array $admin): array
    {
        $approval = Database::fetch('SELECT * FROM approvals WHERE id = ?', [$id])
            ?? throw new DomainException('That approval does not exist.');
        if ($approval['status'] !== 'waiting') {
            throw new DomainException('That approval was already ' . $approval['status'] . '.');
        }
        if ((int) $approval['requested_by_user_id'] === (int) $admin['id']) {
            throw new DomainException('You cannot approve your own request. A second Admin must decide it.');
        }
        return $approval;
    }
}
