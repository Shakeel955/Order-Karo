<?php
declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Controllers\Controller;
use App\Core\Auth;
use App\Core\Database;
use App\Core\Request;
use App\Core\Response;
use App\Services\JobService;
use App\Services\NotificationService;

/** Errors and scheduler status (Phase 3): replaces log files, which Vercel cannot keep. */
final class ErrorsController extends Controller
{
    public function index(Request $request): Response
    {
        Auth::require(['admin']);
        return $this->view('admin/errors', [
            'activeNav' => 'errors',
            'title' => 'Errors',
            'errors' => Database::fetchAll('SELECT * FROM error_logs ORDER BY id DESC LIMIT 100'),
            'total' => (int) Database::value('SELECT COUNT(*) FROM error_logs'),
            'jobStatus' => JobService::status(),
            'jobHistory' => JobService::history(10),
            'schedulerConfigured' => JobService::token() !== '',
            'unreadNotifications' => NotificationService::unreadCount(),
        ]);
    }

    public function clear(Request $request): Response
    {
        Auth::require(['admin']);
        Database::run('DELETE FROM error_logs');
        return $this->redirect('/admin/errors', 'The error log was cleared.');
    }

    public function runJobs(Request $request): Response
    {
        Auth::require(['admin']);
        $outcome = JobService::run('manual');
        return $this->redirect('/admin/errors', $outcome['ran'] ? 'Jobs ran.' : (string) ($outcome['reason'] ?? 'Jobs did not run.'));
    }
}
