<?php
declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Controllers\Controller;
use App\Core\Auth;
use App\Core\Request;
use App\Core\Response;
use App\Services\CampaignService;
use App\Services\NotificationService;

/** Email campaigns to customers who opted in. */
final class CampaignController extends Controller
{
    public function index(Request $request): Response
    {
        Auth::require(['admin']);
        return $this->view('admin/campaigns/index', [
            'activeNav' => 'campaigns', 'title' => 'Campaigns',
            'counts' => CampaignService::counts(), 'remaining' => CampaignService::remainingToday(),
            'history' => CampaignService::history(), 'unreadNotifications' => NotificationService::unreadCount(),
        ]);
    }

    public function send(Request $request): Response
    {
        $admin = Auth::require(['admin']);
        $r = CampaignService::send((string) $request->input('segment', ''), (string) $request->input('subject', ''), (string) $request->input('body', ''), $admin);
        return $this->redirect('/admin/campaigns', 'Campaign sent to ' . $r['sent'] . ' customers' . ($r['failed'] ? ' (' . $r['failed'] . ' failed)' : '') . '.');
    }
}
