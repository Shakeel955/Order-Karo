<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\AuditLog;
use App\Core\Clock;
use App\Core\Database;
use App\Core\DomainException;

/**
 * Customer segments and email campaigns (Phase 7). Only customers who opted in receive anything, and a daily
 * cap keeps the free email plan (300 a day) free: sign-up codes and receipts must always have room.
 */
final class CampaignService
{
    public const SEGMENTS = [
        'all' => 'All customers who opted in',
        'inactive' => 'Win-back: ordered before, but not in the last 30 days',
        'new' => 'New: signed up but never ordered',
        'loyal' => 'Loyal: 5 or more orders',
    ];
    public const DAILY_CAP = 200;

    private static function where(string $segment): string
    {
        $last = '(SELECT MAX(o.placed_at) FROM orders o WHERE o.customer_user_id = u.id)';
        $count = '(SELECT COUNT(*) FROM orders o WHERE o.customer_user_id = u.id)';
        $base = "u.role = 'customer' AND u.is_active = TRUE AND u.marketing_opt_in = TRUE AND u.email IS NOT NULL AND u.email <> ''";
        return match ($segment) {
            'all' => $base,
            'inactive' => "$base AND $last IS NOT NULL AND $last < ?",
            'new' => "$base AND $count = 0",
            'loyal' => "$base AND $count >= 5",
            default => throw new DomainException('Choose a customer group.'),
        };
    }

    private static function params(string $segment): array
    {
        return $segment === 'inactive' ? [Clock::addSeconds(-30 * 86400)] : [];
    }

    public static function recipients(string $segment, int $limit = 1000): array
    {
        return Database::fetchAll(
            'SELECT u.id, u.full_name, u.email FROM users u WHERE ' . self::where($segment) . ' ORDER BY u.id LIMIT ' . (int) $limit,
            self::params($segment)
        );
    }

    public static function counts(): array
    {
        $out = [];
        foreach (array_keys(self::SEGMENTS) as $s) {
            $out[$s] = (int) Database::value('SELECT COUNT(*) FROM users u WHERE ' . self::where($s), self::params($s));
        }
        return $out;
    }

    public static function sentToday(): int
    {
        [$start] = Clock::dayRange();
        return (int) Database::value('SELECT COALESCE(SUM(sent_count), 0) FROM campaigns WHERE created_at >= ?', [$start]);
    }

    public static function remainingToday(): int
    {
        return max(0, self::DAILY_CAP - self::sentToday());
    }

    public static function history(): array
    {
        return Database::fetchAll('SELECT * FROM campaigns ORDER BY id DESC LIMIT 20');
    }

    public static function send(string $segment, string $subject, string $body, array $actor): array
    {
        $subject = trim($subject);
        $body = trim($body);
        if ($subject === '' || mb_strlen($subject) > 150 || $body === '' || mb_strlen($body) > 3000) {
            throw new DomainException('Write a subject (up to 150 characters) and a message (up to 3000).');
        }
        $room = self::remainingToday();
        if ($room <= 0) {
            throw new DomainException('Today\'s email limit for campaigns (' . self::DAILY_CAP . ') is used up. Try again tomorrow.');
        }
        $all = self::recipients($segment, $room);
        if ($all === []) {
            throw new DomainException('Nobody in that group has opted in to offers yet.');
        }
        $sent = 0;
        $failed = 0;
        foreach ($all as $r) {
            $text = 'Hello ' . $r['full_name'] . ",\n\n" . $body . "\n\n--\nYou get this because you chose to receive offers. Turn them off any time in your Profile.";
            $result = EmailProvider::send((string) $r['email'], $subject, $text);
            $result['status'] === 'sent' ? $sent++ : $failed++;
        }
        $id = Database::insert('campaigns', [
            'segment' => $segment, 'subject' => $subject, 'body' => $body, 'recipients' => count($all),
            'sent_count' => $sent, 'failed_count' => $failed, 'created_by' => $actor['id'] ?? null, 'created_at' => now_utc(),
        ]);
        AuditLog::record('campaign_sent', 'campaign', $id, null, ['segment' => $segment, 'sent' => $sent, 'failed' => $failed]);
        return ['sent' => $sent, 'failed' => $failed];
    }

    public static function setOptIn(int $userId, bool $on): void
    {
        Database::update('users', ['marketing_opt_in' => $on, 'updated_at' => now_utc()], ['id' => $userId]);
    }
}
