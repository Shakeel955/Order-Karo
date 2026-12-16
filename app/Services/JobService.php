<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Clock;
use App\Core\Database;
use App\Core\Env;
use App\Core\JobRunner;
use App\Core\Logger;

/**
 * Runs the background jobs with a history in the database, so a free external scheduler
 * (GitHub Actions, cron-job.org, Vercel daily cron) can trigger them and /health can report their age.
 */
final class JobService
{
    private const OVERLAP_SECONDS = 120;
    public const STALE_SECONDS = 7200; // GitHub cron is best-effort and often late, so only call it stale after 2 hours
    private const KEEP_ERRORS = 2000;
    private const KEEP_DAYS = 30;

    /** The shared secret the scheduler must send. Vercel's own cron sends CRON_SECRET. */
    public static function token(): string
    {
        return trim((string) Env::get('JOB_TOKEN', '')) ?: trim((string) Env::get('CRON_SECRET', ''));
    }

    public static function tokenOk(string $provided): bool
    {
        $expected = self::token();
        return $expected !== '' && $provided !== '' && hash_equals($expected, $provided);
    }

    /** @return array{ran:bool,result?:array,reason?:string,run_id?:int,ms?:int} */
    public static function run(string $trigger): array
    {
        $recent = Database::fetch(
            "SELECT id FROM job_runs WHERE status = 'running' AND started_at >= ? ORDER BY id DESC LIMIT 1",
            [Clock::addSeconds(-self::OVERLAP_SECONDS)]
        );
        if ($recent !== null) {
            return ['ran' => false, 'reason' => 'Another run is still in progress.'];
        }
        $began = microtime(true);
        $id = Database::insert('job_runs', ['trigger_type' => mb_substr($trigger, 0, 20), 'status' => 'running', 'started_at' => now_utc()]);
        try {
            $result = JobRunner::runAll();
            Database::update('job_runs', ['status' => 'success', 'finished_at' => now_utc(), 'result' => json_encode($result)], ['id' => $id]);
            self::housekeeping();
            return ['ran' => true, 'run_id' => $id, 'result' => $result, 'ms' => (int) round((microtime(true) - $began) * 1000)];
        } catch (\Throwable $e) {
            Logger::exception($e);
            Database::update('job_runs', ['status' => 'failed', 'finished_at' => now_utc(), 'result' => mb_substr($e->getMessage(), 0, 500)], ['id' => $id]);
            return ['ran' => false, 'run_id' => $id, 'reason' => 'The jobs failed. See Admin > Errors.'];
        }
    }

    /** Last finished run (any status) and how old the last success is. */
    public static function status(): array
    {
        $last = Database::fetch('SELECT * FROM job_runs ORDER BY id DESC LIMIT 1');
        $success = Database::fetch("SELECT finished_at FROM job_runs WHERE status = 'success' ORDER BY id DESC LIMIT 1");
        $age = $success === null ? null : max(0, time() - (int) strtotime($success['finished_at'] . ' UTC'));
        $state = $success === null ? 'never' : ($age > self::STALE_SECONDS ? 'stale' : 'ok');
        return ['state' => $state, 'age_seconds' => $age, 'last' => $last];
    }

    public static function history(int $limit = 20): array
    {
        return Database::fetchAll('SELECT * FROM job_runs ORDER BY id DESC LIMIT ' . (int) $limit);
    }

    /** Keeps the free database small: newest errors only, 30 days of history. */
    private static function housekeeping(): void
    {
        $cutoff = Clock::addSeconds(-self::KEEP_DAYS * 86400);
        Database::run('DELETE FROM job_runs WHERE started_at < ?', [$cutoff]);
        Database::run('DELETE FROM error_logs WHERE created_at < ?', [$cutoff]);
        $threshold = Database::value('SELECT id FROM error_logs ORDER BY id DESC LIMIT 1 OFFSET ' . self::KEEP_ERRORS);
        if ($threshold !== null) {
            Database::run('DELETE FROM error_logs WHERE id <= ?', [(int) $threshold]);
        }
    }
}
