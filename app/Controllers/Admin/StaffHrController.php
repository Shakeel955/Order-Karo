<?php
declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Controllers\Controller;
use App\Core\Auth;
use App\Core\Clock;
use App\Core\Request;
use App\Core\Response;
use App\Services\NotificationService;
use App\Services\StaffHrService;

/** Staff roster, attendance and payroll sheet; staff clock in/out from their profile. */
final class StaffHrController extends Controller
{
    public function index(Request $request): Response
    {
        Auth::require(['admin']);
        $today = Clock::today();
        $month = (string) $request->query('month', substr($today, 0, 7));
        if (!preg_match('/^\d{4}-\d{2}$/', $month)) {
            $month = substr($today, 0, 7);
        }
        $weekEnd = (new \DateTimeImmutable($today))->modify('+14 days')->format('Y-m-d');
        return $this->view('admin/staff-hr/index', [
            'activeNav' => 'staff_hr', 'title' => 'Staff and payroll',
            'staff' => StaffHrService::staff(), 'roster' => StaffHrService::roster($today, $weekEnd),
            'payroll' => StaffHrService::payroll($month), 'month' => $month, 'today' => $today,
            'unreadNotifications' => NotificationService::unreadCount(),
        ]);
    }

    public function rate(Request $request, string $id): Response
    {
        Auth::require(['admin']);
        StaffHrService::setRate((int) $id, (int) round(((float) $request->input('rate', 0)) * 100));
        return $this->redirect('/admin/staff-hr', 'Hourly rate saved.');
    }

    public function addRoster(Request $request): Response
    {
        Auth::require(['admin']);
        StaffHrService::addRoster((int) $request->input('user_id', 0), (string) $request->input('work_date', ''), (string) $request->input('start_time', ''), (string) $request->input('end_time', ''));
        return $this->redirect('/admin/staff-hr', 'Shift added to the roster.');
    }

    public function deleteRoster(Request $request, string $id): Response
    {
        Auth::require(['admin']);
        StaffHrService::deleteRoster((int) $id);
        return $this->redirect('/admin/staff-hr', 'Shift removed.');
    }

    public function payrollCsv(Request $request): Response
    {
        Auth::require(['admin']);
        $month = (string) $request->query('month', substr(Clock::today(), 0, 7));
        $cell = fn (string $v): string => str_contains($v, ',') || str_contains($v, '"') ? '"' . str_replace('"', '""', $v) . '"' : $v;
        $lines = ['name,role,hours,hourly_rate,pay'];
        foreach (StaffHrService::payroll($month) as $r) {
            $lines[] = implode(',', [$cell($r['name']), $r['role'], $r['hours'], \App\Core\Money::toInput($r['rate_paisa']), \App\Core\Money::toInput($r['pay_paisa'])]);
        }
        return new Response(implode("\n", $lines) . "\n", 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="payroll-' . $month . '.csv"',
        ]);
    }

    /** Clock in or out from the profile page (staff roles only). */
    public function clock(Request $request): Response
    {
        $user = Auth::require(['order_taker', 'kitchen_staff', 'admin']);
        if ((string) $request->input('action', '') === 'out') {
            StaffHrService::clockOut((int) $user['id']);
            return $this->redirect('/profile', 'Clocked out. Thank you.');
        }
        StaffHrService::clockIn((int) $user['id']);
        return $this->redirect('/profile', 'Clocked in. Have a good shift.');
    }
}
