<?php
declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Controllers\Controller;
use App\Core\Auth;
use App\Core\Request;
use App\Core\Response;
use App\Services\BackupService;
use App\Services\JobService;
use App\Services\LimitsService;
use App\Services\NotificationService;

/** Free-plan limits, job and backup freshness on one page. */
final class LimitsController extends Controller
{
    public function index(Request $request): Response
    {
        Auth::require(['admin']);
        return $this->view('admin/limits/index', [
            'activeNav' => 'limits', 'title' => 'Limits and health',
            'meters' => LimitsService::meters(), 'tables' => LimitsService::biggestTables(),
            'jobs' => JobService::status(), 'backup' => BackupService::lastSuccess(),
            'unreadNotifications' => NotificationService::unreadCount(),
        ]);
    }
}
