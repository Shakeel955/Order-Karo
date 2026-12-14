<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\AuditLog;
use App\Core\Database;
use App\Core\DomainException;
use App\Core\Events;

/**
 * Offline counter sync (P5-OFF-01 to 06). Orders taken offline carry a unique
 * ID made on the device; syncing twice never creates duplicates. A synced
 * order keeps the price it was sold at and is never dropped silently.
 */
final class OfflineSyncService
{
    /**
     * Syncs a batch of offline cash orders in the order they were taken.
     * Returns one result per order: client id, provisional and final number.
     */
    public static function sync(array $taker, array $orders, ?string $deviceId = null): array
    {
        if ($orders === []) {
            throw new DomainException('No offline orders were sent.');
        }
        if (count($orders) > 200) {
            throw new DomainException('Too many offline orders in one sync (maximum 200).');
        }
        $results = [];
        foreach ($orders as $payload) {
            $results[] = self::syncOne($taker, (array) $payload, $deviceId);
        }
        return $results;
    }

    private static function syncOne(array $taker, array $payload, ?string $deviceId): array
    {
        $clientId = trim((string) ($payload['client_order_id'] ?? ''));
        $provisional = trim((string) ($payload['provisional_number'] ?? '')) ?: null;
        if ($clientId === '' || mb_strlen($clientId) > 64) {
            return [
                'client_order_id' => $clientId,
                'provisional_number' => $provisional,
                'status' => 'failed',
                'error' => 'Missing unique offline order ID.',
            ];
        }
        // Already synced: return the same final number, create nothing.
        $existing = Database::fetch('SELECT * FROM offline_sync_queue WHERE client_order_id = ?', [$clientId]);
        if ($existing !== null && $existing['status'] === 'processed' && $existing['order_id'] !== null) {
            $order = OrderService::byId((int) $existing['order_id']);
            return [
                'client_order_id' => $clientId,
                'provisional_number' => $provisional,
                'status' => 'duplicate',
                'order_number' => $order['number'],
                'order_public_id' => $order['public_id'],
            ];
        }
        $queueId = $existing['id'] ?? Database::insert('offline_sync_queue', [
            'client_order_id' => $clientId,
            'device_id' => $deviceId,
            'user_id' => (int) $taker['id'],
            'provisional_number' => $provisional,
            'payload' => json_encode($payload, JSON_UNESCAPED_UNICODE),
            'status' => 'received',
            'sold_at' => isset($payload['sold_at']) ? gmdate('Y-m-d H:i:s', strtotime((string) $payload['sold_at'])) : null,
            'received_at' => now_utc(),
        ]);
        try {
            $order = OrderService::placeOfflineOrder($taker, $payload);
            Database::update('offline_sync_queue', [
                'status' => 'processed',
                'order_id' => (int) $order['id'],
                'processed_at' => now_utc(),
                'error' => null,
            ], ['id' => (int) $queueId]);
            AuditLog::record('offline_order_synced', 'order', (int) $order['id'], null, [
                'number' => $order['number'],
                'provisional_number' => $provisional,
                'client_order_id' => $clientId,
                'stock_problem' => (int) $order['stock_problem'] === 1,
            ]);
            Events::orderChanged($order);
            return [
                'client_order_id' => $clientId,
                'provisional_number' => $provisional,
                'status' => 'synced',
                'order_number' => $order['number'],
                'order_public_id' => $order['public_id'],
                'stock_problem' => (int) $order['stock_problem'] === 1,
            ];
        } catch (\Throwable $e) {
            // Never dropped silently: the failure is stored and reported back.
            Database::update('offline_sync_queue', [
                'status' => 'failed',
                'error' => mb_substr($e->getMessage(), 0, 300),
                'processed_at' => now_utc(),
            ], ['id' => (int) $queueId]);
            NotificationService::notifyAdmin(
                'offline_sync_failed',
                'Offline order could not sync (' . ($provisional ?? $clientId) . ')',
                $e->getMessage(),
                '/admin/orders',
                'offline-failed:' . $clientId
            );
            return [
                'client_order_id' => $clientId,
                'provisional_number' => $provisional,
                'status' => 'failed',
                'error' => $e->getMessage(),
            ];
        }
    }

    public static function queue(int $limit = 100): array
    {
        return Database::fetchAll(
            'SELECT q.*, u.full_name AS taker_name, o.number AS order_number
             FROM offline_sync_queue q JOIN users u ON u.id = q.user_id
             LEFT JOIN orders o ON o.id = q.order_id
             ORDER BY q.received_at DESC, q.id DESC LIMIT ' . (int) $limit
        );
    }
}
