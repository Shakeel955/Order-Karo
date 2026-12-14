<?php
declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Controllers\Controller;
use App\Core\Auth;
use App\Core\Env;
use App\Core\Request;
use App\Core\Response;
use App\Services\BackupService;
use App\Services\NotificationService;

/** Backups page (P1-SYS-03/04): run one now, see history and the last success. */
final class BackupsController extends Controller
{
    public function index(Request $request): Response
    {
        Auth::require(['admin']);
        $last = BackupService::lastSuccess();
        return $this->view('admin/backups', [
            'activeNav' => 'backups',
            'title' => 'Backups',
            'history' => BackupService::history(),
            'lastSuccess' => $last,
            'stale' => $last === null || strtotime($last['finished_at'] . ' UTC') < time() - 26 * 3600,
            'backupDir' => BackupService::backupDir(),
            'offsiteDir' => trim((string) Env::get('BACKUP_OFFSITE_DIR', '')),
            'unreadNotifications' => NotificationService::unreadCount(),
        ]);
    }

    public function run(Request $request): Response
    {
        Auth::require(['admin']);
        $backup = BackupService::run('manual');
        return $this->redirect('/admin/backups',
            'Backup completed: ' . $backup['file_name'] . ' (' . number_format((int) $backup['file_size'] / 1024, 1) . ' KB).'
            . ($backup['offsite_location'] ? ' Copied off-site.' : ''));
    }
}
