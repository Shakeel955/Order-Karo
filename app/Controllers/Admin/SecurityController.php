<?php
declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Controllers\Controller;
use App\Core\Auth;
use App\Core\Request;
use App\Core\Response;
use App\Services\FirstRunService;
use App\Services\NotificationService;

/** Security check: finds accounts that still use the published demo password and switches them off. */
final class SecurityController extends Controller
{
    public function show(Request $request): Response
    {
        Auth::require(['admin']);
        return $this->view('admin/security', [
            'activeNav' => 'security',
            'title' => 'Security',
            'demoAccounts' => FirstRunService::demoAccounts(),
            'unreadNotifications' => NotificationService::unreadCount(),
        ]);
    }

    public function disableDemo(Request $request): Response
    {
        Auth::require(['admin']);
        $count = FirstRunService::disableDemoAccounts(Auth::id());
        return $this->redirect('/admin/security', $count . ' demo account(s) switched off.');
    }
}
