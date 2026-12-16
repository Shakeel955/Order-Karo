<?php
declare(strict_types=1);

use App\Core\Auth;
use App\Core\Csrf;
use App\Core\Database;
use App\Core\Logger;
use App\Services\JobService;

/** Phase 3: scheduler door, run history, error log, health. */
function run_phase3_scheduler_tests(): void
{
    section('Phase 3 scheduler and errors');

    // Door is closed when no token is configured.
    putenv('JOB_TOKEN'); putenv('CRON_SECRET');
    check('scheduler door is 404 without a token', http('GET', '/internal/jobs/run')->status === 404);

    putenv('JOB_TOKEN=test-job-token-1234567890');
    check('wrong token is refused', http('GET', '/internal/jobs/run', [], ['token' => 'nope'])->status === 401);
    check('no token is refused', http('GET', '/internal/jobs/run')->status === 401);
    $ok = http('GET', '/internal/jobs/run', [], ['token' => 'test-job-token-1234567890']);
    $body = json_decode((string) $ok->content, true) ?: [];
    check('right token runs the jobs', $ok->status === 200 && ($body['ran'] ?? false) === true && isset($body['result']['expired']));
    check('run is recorded', (int) Database::value("SELECT COUNT(*) FROM job_runs WHERE status = 'success'") >= 1);
    check('status reports ok after a run', JobService::status()['state'] === 'ok');

    // Overlap guard.
    Database::insert('job_runs', ['trigger_type' => 'test', 'status' => 'running', 'started_at' => now_utc()]);
    check('overlapping run is skipped', JobService::run('test')['ran'] === false);
    Database::run("DELETE FROM job_runs WHERE status = 'running'");

    // Health goes degraded when the last success is old.
    Database::run("UPDATE job_runs SET finished_at = '2000-01-01 00:00:00'");
    $h = http('GET', '/health');
    check('health is degraded when jobs are stale', $h->status === 503 && str_contains((string) $h->content, '"jobs":"stale"'));
    JobService::run('test');
    check('health is ok again after a run', http('GET', '/health')->status === 200);
    putenv('JOB_TOKEN');

    // Error log.
    Logger::error('Phase 3 test error', ['k' => 'v']);
    check('errors are stored in the database', (int) Database::value("SELECT COUNT(*) FROM error_logs WHERE message = 'Phase 3 test error'") === 1);
    $adm = fp_user('admin', 'Errors Admin');
    signInAs($adm); Auth::resume();
    $page = http('GET', '/admin/errors');
    check('admin errors page shows the error', $page->status === 200 && str_contains($page->content, 'Phase 3 test error'));
    http('POST', '/admin/errors/clear', ['_csrf' => Csrf::token()]);
    check('error log can be cleared', (int) Database::value('SELECT COUNT(*) FROM error_logs') === 0);
    Auth::logout();
    signInAs(fp_customer('Err Customer')); Auth::resume();
    check('customers cannot open the errors page', http('GET', '/admin/errors')->status === 403);
    Auth::logout();
}
