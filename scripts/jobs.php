<?php
declare(strict_types=1);

/**
 * Runs the background jobs once: expire unpaid orders, raise unpaid and
 * stale-backup alerts, prune old live events.
 *
 *   php scripts/jobs.php
 *
 * Schedule it every minute (Windows Task Scheduler with scripts/jobs.cmd,
 * or cron). The web app also ticks these jobs after requests, so the cafe
 * keeps working even if the schedule is missed.
 */

define('BASE_PATH', dirname(__DIR__));
require BASE_PATH . '/app/bootstrap.php';

use App\Core\JobRunner;

try {
    $result = JobRunner::runAll();
    echo 'Jobs done: ' . $result['expired'] . ' unpaid order(s) expired, '
        . $result['alerts'] . ' alert(s) raised, '
        . $result['events_pruned'] . " old event(s) pruned.\n";
} catch (Throwable $e) {
    fwrite(STDERR, 'Jobs failed: ' . $e->getMessage() . "\n");
    exit(1);
}
