<?php
declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Controllers\Controller;
use App\Core\Auth;
use App\Core\Clock;
use App\Core\Request;
use App\Core\Response;
use App\Services\AccountingService;
use App\Services\NotificationService;

/** Profit and loss, trial balance and cash book from the journal. */
final class AccountingController extends Controller
{
    public function index(Request $request): Response
    {
        Auth::require(['admin']);
        $today = Clock::today();
        $from = (string) $request->query('from', substr($today, 0, 8) . '01');
        $to = (string) $request->query('to', $today);
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $to) || $from > $to) {
            $from = substr($today, 0, 8) . '01';
            $to = $today;
        }
        AccountingService::post();
        return $this->view('admin/accounting/index', [
            'activeNav' => 'accounting', 'title' => 'Accounting',
            'from' => $from, 'to' => $to,
            'pl' => AccountingService::profitAndLoss($from, $to),
            'trial' => AccountingService::trialBalance($from, $to),
            'cash' => AccountingService::cashBook($from, $to),
            'unreadNotifications' => NotificationService::unreadCount(),
        ]);
    }

    public function post(Request $request): Response
    {
        Auth::require(['admin']);
        $n = AccountingService::post();
        return $this->redirect('/admin/accounting', $n . ' new journal entries posted.');
    }
}
