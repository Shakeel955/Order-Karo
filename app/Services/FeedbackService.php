<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\AuditLog;
use App\Core\Clock;
use App\Core\Database;
use App\Core\DomainException;

/**
 * Customer feedback (P3-FBK-01 to 03): one 1-5 rating per Completed order
 * within 7 days, optional per-item ratings, low ratings flagged for Admin.
 */
final class FeedbackService
{
    public static function forOrder(int $orderId): ?array
    {
        $row = Database::fetch('SELECT * FROM feedback WHERE order_id = ?', [$orderId]);
        if ($row !== null) {
            $row['items'] = Database::fetchAll('SELECT * FROM feedback_items WHERE feedback_id = ?', [(int) $row['id']]);
        }
        return $row;
    }

    public static function canRate(array $order, array $customer): bool
    {
        if ((int) ($order['customer_user_id'] ?? 0) !== (int) $customer['id']) {
            return false;
        }
        if ($order['status'] !== 'completed' || empty($order['completed_at'])) {
            return false;
        }
        if (strtotime($order['completed_at'] . ' UTC') < time() - 7 * 86400) {
            return false;
        }
        return !Database::exists('SELECT 1 FROM feedback WHERE order_id = ?', [(int) $order['id']]);
    }

    /** $itemRatings: [order_item_id => rating] */
    public static function rate(array $order, array $customer, int $rating, ?string $comment, array $itemRatings = []): array
    {
        if ((int) ($order['customer_user_id'] ?? 0) !== (int) $customer['id']) {
            throw new DomainException('That order does not exist.');
        }
        if ($order['status'] !== 'completed') {
            throw new DomainException('Only a Completed order can be rated.');
        }
        if (!empty($order['completed_at']) && strtotime($order['completed_at'] . ' UTC') < time() - 7 * 86400) {
            throw new DomainException('Feedback closes 7 days after the order is completed.');
        }
        if ($rating < 1 || $rating > 5) {
            throw new DomainException('Give a rating from 1 to 5.');
        }
        if (Database::exists('SELECT 1 FROM feedback WHERE order_id = ?', [(int) $order['id']])) {
            throw new DomainException('You already rated order ' . $order['number'] . '.');
        }
        return Database::transaction(function () use ($order, $customer, $rating, $comment, $itemRatings): array {
            $id = Database::insert('feedback', [
                'order_id' => (int) $order['id'],
                'user_id' => (int) $customer['id'],
                'rating' => $rating,
                'comment' => trim((string) $comment) ?: null,
                'is_flagged' => $rating <= 2 ? 1 : 0,
                'created_at' => now_utc(),
            ]);
            foreach ($itemRatings as $orderItemId => $itemRating) {
                $itemRating = (int) $itemRating;
                if ($itemRating < 1 || $itemRating > 5) {
                    continue;
                }
                $item = Database::fetch(
                    'SELECT * FROM order_items WHERE id = ? AND order_id = ?',
                    [(int) $orderItemId, (int) $order['id']]
                );
                if ($item === null) {
                    continue;
                }
                Database::insert('feedback_items', [
                    'feedback_id' => $id,
                    'order_item_id' => (int) $item['id'],
                    'menu_item_id' => $item['menu_item_id'],
                    'item_name' => $item['name'],
                    'rating' => $itemRating,
                ]);
            }
            AuditLog::record('feedback_given', 'order', (int) $order['id'], null, [
                'number' => $order['number'], 'rating' => $rating,
            ]);
            if ($rating <= 2) {
                NotificationService::notifyAdmin(
                    'feedback_low',
                    'Low rating (' . $rating . '/5) on order ' . $order['number'],
                    trim((string) $comment) ?: 'No comment was given.',
                    '/admin/feedback',
                    'feedback-low:' . $id,
                    (int) $order['id']
                );
            }
            return self::forOrder((int) $order['id']);
        });
    }

    public static function listForAdmin(bool $flaggedOnly = false, int $limit = 200): array
    {
        return Database::fetchAll(
            'SELECT f.*, o.number AS order_number, o.public_id AS order_public_id, u.full_name AS customer_name
             FROM feedback f JOIN orders o ON o.id = f.order_id JOIN users u ON u.id = f.user_id '
            . ($flaggedOnly ? 'WHERE f.is_flagged = 1 ' : '')
            . 'ORDER BY f.created_at DESC, f.id DESC LIMIT ' . (int) $limit
        );
    }

    public static function itemAverages(): array
    {
        return Database::fetchAll(
            'SELECT item_name, COUNT(*) AS ratings, AVG(rating) AS average_rating
             FROM feedback_items GROUP BY item_name ORDER BY average_rating DESC, ratings DESC'
        );
    }

    public static function flaggedCount(): int
    {
        return (int) Database::value('SELECT COUNT(*) FROM feedback WHERE is_flagged = 1');
    }
}
