<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Clock;
use App\Core\Database;
use App\Core\Events;
use App\Core\Settings;

/**
 * Admin notifications and the unpaid-order alert job (P1-ADO-08, P1-SYS-04).
 * A dedupe key makes each alert fire once, however often the job runs.
 */
final class NotificationService
{
    public static function notifyAdmin(string $type, string $title, string $body, ?string $link = null, ?string $dedupeKey = null, ?int $orderId = null): ?int
    {
        if ($dedupeKey !== null && Database::exists('SELECT 1 FROM notifications WHERE dedupe_key = ?', [$dedupeKey])) {
            return null;
        }
        try {
            $id = Database::insert('notifications', [
                'type' => $type,
                'audience' => 'admin',
                'order_id' => $orderId,
                'dedupe_key' => $dedupeKey,
                'title' => mb_substr($title, 0, 160),
                'body' => mb_substr($body, 0, 500),
                'link' => $link,
                'created_at' => now_utc(),
            ]);
        } catch (\PDOException) {
            return null; // dedupe race: the other run already raised it
        }
        Events::push('notification.created', ['id' => $id, 'type' => $type], 'admin');
        return $id;
    }

    /**
     * One alert per unpaid order that passes the wait setting (P1-ADO-08).
     * Returns how many new alerts were raised.
     */
    public static function alertOverdueUnpaid(): int
    {
        $alertAfter = Settings::int('unpaid_alert_minutes');
        $orders = Database::fetchAll(
            "SELECT * FROM orders WHERE status IN ('placed', 'awaiting_payment')
             AND unpaid_alerted_at IS NULL AND placed_at < ? ORDER BY placed_at LIMIT 100",
            [Clock::addMinutes(-$alertAfter)]
        );
        $count = 0;
        foreach ($orders as $order) {
            $minutes = Clock::minutesSince((string) $order['placed_at']);
            $id = self::notifyAdmin(
                'unpaid_order',
                'Order ' . $order['number'] . ' unpaid for ' . $minutes . ' min',
                ($order['table_number'] ? 'Table ' . $order['table_number'] : 'Counter')
                . ' · ' . money($order['total_paisa']) . ' · ' . payment_method_label($order['payment_method'])
                . '. It expires after ' . Settings::int('unpaid_expiry_minutes') . ' min unpaid.',
                '/admin/orders/' . $order['public_id'],
                'unpaid-order-' . $order['id'],
                (int) $order['id']
            );
            Database::update('orders', ['unpaid_alerted_at' => now_utc()], ['id' => (int) $order['id']]);
            if ($id !== null) {
                $count++;
            }
        }
        return $count;
    }

    /** No successful backup for 26 hours raises an admin alert (P1-SYS-04), once a day. */
    public static function alertStaleBackup(): int
    {
        $last = Database::value("SELECT MAX(finished_at) FROM backup_log WHERE status = 'success'");
        $stale = $last === null || strtotime($last . ' UTC') < time() - 26 * 3600;
        if (!$stale) {
            return 0;
        }
        $id = self::notifyAdmin(
            'backup_stale',
            'No successful backup in the last 26 hours',
            $last === null
                ? 'No backup has ever succeeded. Run a backup from Admin → Backups.'
                : 'The last successful backup finished ' . Clock::format($last) . '. Run a backup from Admin → Backups.',
            '/admin/backups',
            'backup-stale-' . Clock::today()
        );
        return $id === null ? 0 : 1;
    }

    public static function listForAdmin(bool $unreadOnly = false, int $limit = 100): array
    {
        return Database::fetchAll(
            "SELECT n.*, u.full_name AS read_by_name FROM notifications n
             LEFT JOIN users u ON u.id = n.read_by_user_id
             WHERE n.audience = 'admin'" . ($unreadOnly ? ' AND n.is_read = FALSE' : '')
            . ' ORDER BY n.is_read, n.created_at DESC, n.id DESC LIMIT ' . (int) $limit
        );
    }

    public static function unreadCount(): int
    {
        return (int) Database::value("SELECT COUNT(*) FROM notifications WHERE audience = 'admin' AND is_read = FALSE");
    }

    public static function markRead(int $id, array $admin): void
    {
        Database::run(
            'UPDATE notifications SET is_read = TRUE, read_by_user_id = ?, read_at = ? WHERE id = ? AND is_read = FALSE',
            [(int) $admin['id'], now_utc(), $id]
        );
    }

    public static function markAllRead(array $admin): int
    {
        return Database::run(
            "UPDATE notifications SET is_read = TRUE, read_by_user_id = ?, read_at = ? WHERE audience = 'admin' AND is_read = FALSE",
            [(int) $admin['id'], now_utc()]
        )->rowCount();
    }

    // ---------- Per-user notifications (P2-NOT-01/03) ----------

    public static function notifyUser(
        int $userId,
        string $type,
        string $title,
        string $body,
        ?string $link = null,
        ?string $dedupeKey = null,
        ?int $orderId = null
    ): ?int {
        if ($dedupeKey !== null && Database::exists('SELECT 1 FROM notifications WHERE dedupe_key = ?', [$dedupeKey])) {
            return null;
        }
        try {
            $id = Database::insert('notifications', [
                'type' => $type,
                'audience' => 'user',
                'user_id' => $userId,
                'order_id' => $orderId,
                'dedupe_key' => $dedupeKey,
                'title' => mb_substr($title, 0, 160),
                'body' => mb_substr($body, 0, 500),
                'link' => $link,
                'created_at' => now_utc(),
            ]);
        } catch (\PDOException) {
            return null;
        }
        Events::push('notification.created', ['id' => $id, 'type' => $type], 'user', $userId);
        if (in_array($type, ['order_ready', 'order_cancelled', 'payment_rejected'], true)) {
            PushService::sendToUser($userId, $title, $body, $link ?? '/');
        }
        return $id;
    }

    /** "Order ready" to the customer, once per order (P2-NOT-01). */
    public static function orderReady(array $order): void
    {
        if (!empty($order['customer_user_id'])) {
            self::notifyUser(
                (int) $order['customer_user_id'],
                'order_ready',
                'Order ' . $order['number'] . ' is ready',
                $order['table_number']
                    ? 'Your order is ready and will be brought to table ' . $order['table_number'] . '.'
                    : 'Your order is ready to collect at the counter.',
                '/orders/' . $order['public_id'],
                'order-ready:' . $order['id'],
                (int) $order['id']
            );
        }
        // Counter alert event, once per order; the counter screen sounds it (P2-NOT-02).
        Events::push('order.ready', [
            'order_id' => (int) $order['id'], 'number' => $order['number'],
        ], 'order_taker');
    }

    public static function listForUser(int $userId, bool $unreadOnly = false, int $limit = 100): array
    {
        return Database::fetchAll(
            "SELECT * FROM notifications WHERE audience = 'user' AND user_id = ?"
            . ($unreadOnly ? ' AND is_read = FALSE' : '')
            . ' ORDER BY is_read, created_at DESC, id DESC LIMIT ' . (int) $limit,
            [$userId]
        );
    }

    public static function unreadCountForUser(int $userId): int
    {
        return (int) Database::value(
            "SELECT COUNT(*) FROM notifications WHERE audience = 'user' AND user_id = ? AND is_read = FALSE",
            [$userId]
        );
    }

    public static function markReadForUser(int $id, int $userId): void
    {
        Database::run(
            "UPDATE notifications SET is_read = TRUE, read_by_user_id = ?, read_at = ?
             WHERE id = ? AND audience = 'user' AND user_id = ? AND is_read = FALSE",
            [$userId, now_utc(), $id, $userId]
        );
    }

    public static function markAllReadForUser(int $userId): int
    {
        return Database::run(
            "UPDATE notifications SET is_read = TRUE, read_by_user_id = ?, read_at = ?
             WHERE audience = 'user' AND user_id = ? AND is_read = FALSE",
            [$userId, now_utc(), $userId]
        )->rowCount();
    }
}
