<?php
declare(strict_types=1);

namespace App\Core;

/**
 * The live event feed. Every change a screen must show is written here; screens poll
 * GET /api/live?since=<last id> and redraw when something new arrives.
 * Customers only ever receive events for their own orders (P1-ORD-07, P2-RT-01).
 */
final class Events
{
    public static function push(string $type, array $payload = [], ?string $audience = null, ?int $userId = null): void
    {
        Database::insert('events', [
            'type' => $type,
            'audience' => $audience ?? 'staff',
            'user_id' => $userId,
            'payload' => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            'created_at' => now_utc(),
        ]);
    }

    /** An order changed: tell the staff screens and the customer who owns the order. */
    public static function orderChanged(array $order): void
    {
        $payload = [
            'id' => (int) $order['id'],
            'public_id' => $order['public_id'],
            'number' => $order['number'],
            'status' => $order['status'],
        ];
        self::push('order.changed', $payload, 'staff');
        if (!empty($order['customer_user_id'])) {
            self::push('order.changed', $payload, 'user', (int) $order['customer_user_id']);
        }
    }

    public static function latestId(): int
    {
        return (int) Database::value('SELECT COALESCE(MAX(id), 0) FROM events');
    }

    /**
     * Events after $cursor that $user may see, oldest first, plus the newest id.
     * A cursor of 0 starts from "now": the first poll only learns the current position.
     */
    public static function since(int $cursor, ?array $user, int $limit = 100): array
    {
        $latest = self::latestId();
        if ($cursor <= 0 || $cursor >= $latest) {
            return ['cursor' => $latest, 'events' => []];
        }
        // Audiences: 'all' (everyone), 'staff' (order taker, kitchen, admin),
        // a role name (only that role), or 'user' with a user id (that person only).
        // Customers never receive staff events, so they only see their own orders.
        $role = $user === null ? '' : (string) $user['role'];
        $isStaff = in_array($role, ['order_taker', 'kitchen_staff', 'admin'], true);
        $rows = Database::fetchAll(
            'SELECT id, type, payload FROM events
             WHERE id > ? AND (audience = ? OR audience = ? OR (? = 1 AND audience = ?) OR (audience = ? AND user_id = ?))
             ORDER BY id LIMIT ' . (int) $limit,
            [$cursor, 'all', $role, $isStaff ? 1 : 0, 'staff', 'user', $user === null ? 0 : (int) $user['id']]
        );
        return [
            'cursor' => $latest,
            'events' => array_map(fn (array $row) => [
                'id' => (int) $row['id'],
                'type' => $row['type'],
                'payload' => json_decode((string) $row['payload'], true),
            ], $rows),
        ];
    }

    public static function prune(int $days = 2): int
    {
        return Database::run('DELETE FROM events WHERE created_at < ?', [Clock::addSeconds(-$days * 86400)])->rowCount();
    }
}
