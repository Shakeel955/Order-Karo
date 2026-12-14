<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Clock;
use App\Core\Database;
use App\Core\DomainException;
use App\Core\HttpException;
use App\Core\Logger;
use App\Core\Settings;

/**
 * Abuse protection (P2-SYS-01/02): per-account and per-IP rate limits for
 * sign-in and API calls, and per-customer order placing limits.
 */
final class RateLimitService
{
    /** Records one hit and refuses with 429 when the window is full. */
    public static function hit(string $bucket, int $limit, int $windowSeconds): void
    {
        $since = Clock::addSeconds(-$windowSeconds);
        $count = (int) Database::value(
            'SELECT COUNT(*) FROM rate_limit_hits WHERE bucket_key = ? AND created_at >= ?',
            [$bucket, $since]
        );
        if ($count >= $limit) {
            Logger::info('Rate limit hit', ['bucket' => $bucket, 'limit' => $limit]);
            throw new HttpException(429, 'Too many requests. Please wait a moment and try again.', 'too_many_requests');
        }
        Database::insert('rate_limit_hits', ['bucket_key' => $bucket, 'created_at' => now_utc()]);
        // Occasional tidy-up so the table stays small.
        if (random_int(1, 50) === 1) {
            Database::run('DELETE FROM rate_limit_hits WHERE created_at < ?', [Clock::addSeconds(-86400)]);
        }
    }

    /** Sign-in attempts: per IP and per identifier (P2-SYS-02). */
    public static function signInAttempt(string $ip, string $identifier): void
    {
        self::hit('signin:ip:' . $ip, 30, 600);
        if ($identifier !== '') {
            self::hit('signin:id:' . mb_strtolower($identifier), 20, 600);
        }
    }

    /** API calls per account and per IP (P2-SYS-02). */
    public static function apiCall(?int $userId, string $ip): void
    {
        $limit = max(10, Settings::int('api_rate_limit_per_minute'));
        if ($userId !== null) {
            self::hit('api:user:' . $userId, $limit, 60);
        }
        self::hit('api:ip:' . $ip, $limit * 3, 60);
    }

    /**
     * Order placing limits per customer (P2-SYS-01): at most N orders in the
     * window and at most M awaiting payment at once. Refusals are logged.
     */
    public static function assertCanPlaceOrder(array $customer): void
    {
        if ((int) ($customer['order_blocked'] ?? 0) === 1) {
            throw new DomainException(
                'Ordering is blocked for your account'
                . (!empty($customer['order_block_reason']) ? ': ' . $customer['order_block_reason'] : '')
                . '. Please ask at the counter.'
            );
        }
        $window = Settings::int('order_rate_window_minutes');
        $recent = (int) Database::value(
            'SELECT COUNT(*) FROM orders WHERE customer_user_id = ? AND placed_at >= ?',
            [(int) $customer['id'], Clock::addMinutes(-$window)]
        );
        if ($recent >= Settings::int('order_rate_limit_count')) {
            Logger::info('Order rate limit refused', ['user_id' => (int) $customer['id'], 'recent' => $recent]);
            throw new DomainException(
                'You have placed ' . $recent . ' orders in the last ' . $window
                . ' minutes. Please wait a little before ordering again.'
            );
        }
        $awaiting = (int) Database::value(
            "SELECT COUNT(*) FROM orders WHERE customer_user_id = ? AND status IN ('placed', 'awaiting_payment')",
            [(int) $customer['id']]
        );
        if ($awaiting >= Settings::int('max_awaiting_orders')) {
            Logger::info('Awaiting-payment limit refused', ['user_id' => (int) $customer['id'], 'awaiting' => $awaiting]);
            throw new DomainException(
                'You already have ' . $awaiting . ' orders awaiting payment. '
                . 'Please pay for or cancel one before placing another order.'
            );
        }
    }
}
