<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Background jobs: cancelling unpaid orders that passed their expiry time (P1-ORD-11),
 * raising alerts for unpaid orders that waited too long (P1-ADO-08) and tidying old events.
 * Filled in with the orders milestone.
 */
final class JobRunner
{
    private const THROTTLE_SECONDS = 30;

    /** Runs the jobs at most once every 30 seconds, however many requests arrive. */
    public static function tick(): void
    {
        $lock = BASE_PATH . '/storage/cache/jobs.lock';
        $dir = dirname($lock);
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        if (is_file($lock) && time() - (int) @filemtime($lock) < self::THROTTLE_SECONDS) {
            return;
        }
        $handle = @fopen($lock, 'c');
        if ($handle === false || !flock($handle, LOCK_EX | LOCK_NB)) {
            if ($handle !== false) {
                fclose($handle);
            }
            return;
        }
        try {
            touch($lock);
            self::runAll();
        } catch (\Throwable $e) {
            Logger::exception($e);
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    /** Runs every job once and returns what it did. Used by scripts\jobs.cmd and the tests. */
    public static function runAll(): array
    {
        $result = [
            'expired' => 0, 'alerts' => 0, 'events_pruned' => 0,
            'preorders_released' => 0, 'expiry_alerts' => 0,
            'loyalty_expired' => 0, 'reports_generated' => 0,
            'verifications_resolved' => 0, 'payments_expired' => 0, 'guests_purged' => 0, 'journal_posted' => 0, 'groups_closed' => 0,
            'long_shifts' => 0, 'fraud_flags' => 0,
        ];
        if (Database::tableExists('orders') && class_exists(\App\Services\OrderService::class)) {
            $result['expired'] = \App\Services\OrderService::expireUnpaid();
            $result['preorders_released'] = \App\Services\OrderService::releaseDuePreorders();
            $result['alerts'] = class_exists(\App\Services\NotificationService::class)
                ? \App\Services\NotificationService::alertOverdueUnpaid()
                    + \App\Services\NotificationService::alertStaleBackup()
                : 0;
        }
        $jobs = [
            'expiry_alerts' => fn () => \App\Services\StockService::alertExpiringBatches(),
            'loyalty_expired' => fn () => \App\Services\LoyaltyService::expirePoints(),
            'reports_generated' => fn () => \App\Services\ReportService::runDueSchedules(),
            'verifications_resolved' => fn () => \App\Services\PaymentService::resolvePendingVerifications(),
            'payments_expired' => fn () => \App\Services\PaymentService::expireSubmitted(),
            'journal_posted' => function (): int { try { return \App\Services\AccountingService::post(); } catch (\Throwable) { return 0; /* tables not created yet */ } },
            'guests_purged' => fn () => \App\Services\UserService::purgeIdleGuests(),
            'groups_closed' => fn () => \App\Services\GroupOrderService::autoCloseIdle(),
            'long_shifts' => fn () => \App\Services\ShiftService::alertLongShifts(),
            'fraud_flags' => fn () => \App\Services\InsightService::scanFraud(),
        ];
        foreach ($jobs as $key => $job) {
            try {
                $result[$key] = $job();
            } catch (\Throwable $e) {
                Logger::exception($e);
            }
        }
        $result['events_pruned'] = Database::tableExists('events') ? Events::prune() : 0;
        return $result;
    }
}
