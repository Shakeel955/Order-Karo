<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\AuditLog;
use App\Core\Database;
use App\Core\DomainException;
use App\Core\Settings;

/**
 * Loyalty points (P4-LOY-01 to 07, BR-06). Points live in an add-only ledger;
 * the balance is the sum of entries.
 */
final class LoyaltyService
{
    public static function balance(int $userId): int
    {
        return (int) Database::value(
            'SELECT COALESCE(SUM(points), 0) FROM loyalty_ledger WHERE user_id = ?',
            [$userId]
        );
    }

    public static function history(int $userId, int $limit = 100): array
    {
        return Database::fetchAll(
            'SELECT l.*, o.number AS order_number FROM loyalty_ledger l
             LEFT JOIN orders o ON o.id = l.order_id
             WHERE l.user_id = ? ORDER BY l.id DESC LIMIT ' . (int) $limit,
            [$userId]
        );
    }

    private static function entry(
        int $userId,
        string $type,
        int $points,
        ?int $orderId,
        ?array $actor,
        ?string $reason,
        ?string $dedupeKey,
        ?string $expiresAt = null
    ): ?array {
        if ($dedupeKey !== null) {
            $existing = Database::fetch('SELECT * FROM loyalty_ledger WHERE dedupe_key = ?', [$dedupeKey]);
            if ($existing !== null) {
                return $existing;
            }
        }
        Database::fetch('SELECT id FROM users WHERE id = ? FOR UPDATE', [$userId]);
        $balance = self::balance($userId) + $points;
        $id = Database::insert('loyalty_ledger', [
            'user_id' => $userId,
            'type' => $type,
            'points' => $points,
            'balance_after' => $balance,
            'order_id' => $orderId,
            'actor_user_id' => $actor['id'] ?? null,
            'reason' => $reason,
            'expires_at' => $expiresAt,
            'dedupe_key' => $dedupeKey,
            'created_at' => now_utc(),
        ]);
        return Database::fetch('SELECT * FROM loyalty_ledger WHERE id = ?', [$id]);
    }

    /**
     * Earn on a Completed order (P4-LOY-01): 1 point per Rs X of the amount
     * actually paid, excluding the part paid with points (P4-LOY-04).
     * Wallet top-ups never earn.
     */
    public static function earnForOrder(array $order): ?array
    {
        if (empty($order['customer_user_id'])) {
            return null;
        }
        $paidPaisa = max(0, (int) $order['total_paisa']);
        $rupeesPerPoint = max(1, Settings::int('loyalty_rupees_per_point'));
        $points = intdiv($paidPaisa, $rupeesPerPoint * 100);
        if ($points <= 0) {
            return null;
        }
        $expiryMonths = Settings::int('loyalty_expiry_months');
        $expiresAt = $expiryMonths > 0
            ? gmdate('Y-m-d H:i:s', strtotime('+' . $expiryMonths . ' months'))
            : null;
        return Database::transaction(fn () => self::entry(
            (int) $order['customer_user_id'], 'earn', $points, (int) $order['id'],
            null, 'Order ' . $order['number'] . ' completed',
            'earn:order:' . $order['id'], $expiresAt
        ));
    }

    /**
     * Redeem points for an order discount (P4-LOY-03). Points are spent in
     * blocks (default 100 points = Rs 10). Returns [points_spent, discount_paisa].
     */
    public static function quoteRedemption(int $userId, int $requestedPoints, int $maxDiscountPaisa): array
    {
        if ($requestedPoints <= 0 || $maxDiscountPaisa <= 0) {
            return [0, 0];
        }
        $block = max(1, Settings::int('loyalty_redeem_points'));
        $value = Settings::int('loyalty_redeem_value_paisa');
        if ($value <= 0) {
            return [0, 0];
        }
        $balance = self::balance($userId);
        $blocks = min(
            intdiv($requestedPoints, $block),
            intdiv(max(0, $balance), $block),
            intdiv($maxDiscountPaisa, $value)
        );
        if ($blocks <= 0) {
            if ($requestedPoints >= $block && $balance < $block) {
                throw new DomainException(
                    'You have ' . $balance . ' points. You need ' . $block . ' points for a '
                    . money($value) . ' discount.'
                );
            }
            return [0, 0];
        }
        return [$blocks * $block, $blocks * $value];
    }

    public static function redeem(int $userId, int $points, int $orderId, ?array $actor = null): array
    {
        if ($points <= 0) {
            throw new DomainException('No points to redeem.');
        }
        return Database::transaction(function () use ($userId, $points, $orderId, $actor): array {
            if (self::balance($userId) < $points) {
                throw new DomainException('Not enough loyalty points for this redemption.');
            }
            return self::entry($userId, 'redeem', -$points, $orderId, $actor,
                'Redeemed on order', 'redeem:order:' . $orderId);
        });
    }

    /**
     * Refund reversal (P4-LOY-05): earned points reverse in proportion to the
     * refunded share; redeemed points return in the same proportion. The
     * balance may go below zero and is cleared by future earnings.
     */
    public static function reverseForRefund(array $order, int $refundPaisa, int $refundId): void
    {
        if (empty($order['customer_user_id']) || (int) $order['total_paisa'] <= 0) {
            return;
        }
        $userId = (int) $order['customer_user_id'];
        $share = min(1.0, $refundPaisa / max(1, (int) $order['total_paisa']));
        Database::transaction(function () use ($order, $userId, $share, $refundId): void {
            $earned = (int) Database::value(
                "SELECT COALESCE(SUM(points), 0) FROM loyalty_ledger WHERE order_id = ? AND type = 'earn'",
                [(int) $order['id']]
            );
            $alreadyReversed = (int) Database::value(
                "SELECT COALESCE(-SUM(points), 0) FROM loyalty_ledger WHERE order_id = ? AND type = 'refund_reversal'",
                [(int) $order['id']]
            );
            $reverse = min($earned - $alreadyReversed, (int) floor($earned * $share));
            if ($reverse > 0) {
                self::entry($userId, 'refund_reversal', -$reverse, (int) $order['id'], null,
                    'Refund on order ' . $order['number'], 'refund-reversal:' . $refundId);
            }
            $redeemed = (int) ($order['loyalty_points_redeemed'] ?? 0);
            $alreadyReturned = (int) Database::value(
                "SELECT COALESCE(SUM(points), 0) FROM loyalty_ledger WHERE order_id = ? AND type = 'refund_return'",
                [(int) $order['id']]
            );
            $giveBack = min($redeemed - $alreadyReturned, (int) floor($redeemed * $share));
            if ($giveBack > 0) {
                self::entry($userId, 'refund_return', $giveBack, (int) $order['id'], null,
                    'Points returned for refund on order ' . $order['number'], 'refund-return:' . $refundId);
            }
        });
    }

    /** Expired points appear as an expiry entry (P4-LOY-06), when switched on. */
    public static function expirePoints(): int
    {
        if (Settings::int('loyalty_expiry_months') <= 0) {
            return 0;
        }
        $rows = Database::fetchAll(
            "SELECT * FROM loyalty_ledger WHERE type = 'earn' AND expires_at IS NOT NULL AND expires_at < ?
             ORDER BY id LIMIT 200",
            [now_utc()]
        );
        $count = 0;
        foreach ($rows as $earn) {
            $already = Database::exists(
                'SELECT 1 FROM loyalty_ledger WHERE dedupe_key = ?',
                ['expiry:earn:' . $earn['id']]
            );
            if ($already) {
                continue;
            }
            // Only expire points still unspent: cap at the current balance.
            $balance = self::balance((int) $earn['user_id']);
            $expire = min((int) $earn['points'], max(0, $balance));
            Database::transaction(function () use ($earn, $expire): void {
                self::entry((int) $earn['user_id'], 'expiry', -$expire, null, null,
                    'Points expired', 'expiry:earn:' . $earn['id']);
            });
            $count++;
        }
        return $count;
    }

    public static function adjust(int $userId, int $points, string $reason, array $actor): array
    {
        if (trim($reason) === '' || $points === 0) {
            throw new DomainException('Give points and a reason for the loyalty correction.');
        }
        $entry = Database::transaction(fn () => self::entry(
            $userId, 'correction', $points, null, $actor, trim($reason), null
        ));
        AuditLog::record('loyalty_corrected', 'user', $userId, null,
            ['points' => $points, 'reason' => trim($reason)]);
        return $entry;
    }
}
