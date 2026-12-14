<?php
declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Controllers\Controller;
use App\Core\Auth;
use App\Core\Clock;
use App\Core\Database;
use App\Core\Request;
use App\Core\Response;
use App\Services\BackupService;
use App\Services\ReportService;

/**
 * Admin dashboard (ERP-03): today's key numbers from ReportService::dashboard(),
 * orders per hour, and a "needs your attention" list linking to each source screen.
 */
final class DashboardController extends Controller
{
    public function index(Request $request): Response
    {
        Auth::require(['admin']);
        $dashboard = ReportService::dashboard();
        [$start, $end] = Clock::dayRange();

        $perHour = array_fill(0, 24, 0);
        foreach (Database::column('SELECT placed_at FROM orders WHERE placed_at >= ? AND placed_at < ?', [$start, $end]) as $placedAt) {
            $hour = (int) (new \DateTimeImmutable($placedAt, new \DateTimeZone('UTC')))
                ->setTimezone(Clock::zone())->format('G');
            $perHour[$hour]++;
        }

        $attention = [];
        $add = static function (bool $when, string $icon, string $text, string $action, string $link) use (&$attention): void {
            if ($when) {
                $attention[] = ['icon' => $icon, 'text' => $text, 'action' => $action, 'link' => $link];
            }
        };
        $plural = static fn (int $n, string $one, string $many): string => $n . ' ' . ($n === 1 ? $one : $many);
        $add($dashboard['approvals_waiting'] > 0, 'shield',
            $plural($dashboard['approvals_waiting'], 'approval', 'approvals') . ' waiting for a second Admin',
            'Open approvals', '/admin/approvals');
        $add($dashboard['pending_verifications'] > 0, 'card',
            $plural($dashboard['pending_verifications'], 'payment', 'payments') . ' pending verification with the gateway',
            'Open payments', '/admin/payments?status=pending_verification');
        $add($dashboard['stock_problems'] > 0, 'box',
            $plural($dashboard['stock_problems'], 'active order', 'active orders') . ' with a stock problem',
            'Open live orders', '/admin/orders');
        $add($dashboard['low_stock'] > 0, 'box',
            $plural($dashboard['low_stock'], 'stock item', 'stock items') . ' at or below the low threshold',
            'Open stock', '/admin/stock');
        $add($dashboard['pending_purchase_orders'] > 0, 'archive',
            $plural($dashboard['pending_purchase_orders'], 'purchase order', 'purchase orders') . ' still open',
            'Open purchasing', '/admin/purchasing');
        $add($dashboard['flagged_feedback'] > 0, 'chat',
            $plural($dashboard['flagged_feedback'], 'flagged low rating', 'flagged low ratings'),
            'Open feedback', '/admin/feedback?flagged=1');
        $add($dashboard['fraud_flags'] > 0, 'shield',
            $plural($dashboard['fraud_flags'], 'new fraud flag', 'new fraud flags') . ' to review',
            'Open insights', '/admin/insights');
        $add($dashboard['flagged_shifts'] > 0, 'wallet',
            $plural($dashboard['flagged_shifts'], 'shift', 'shifts') . ' closed today with a flagged cash difference',
            'Open shifts', '/admin/finance/shifts');

        $alertAfter = \App\Core\Settings::int('unpaid_alert_minutes');
        foreach (Database::fetchAll(
            "SELECT public_id, number, placed_at FROM orders
             WHERE status IN ('placed','awaiting_payment') AND placed_at < ? ORDER BY placed_at LIMIT 6",
            [Clock::addMinutes(-$alertAfter)]
        ) as $order) {
            $attention[] = [
                'icon' => 'clock',
                'text' => $order['number'] . ' unpaid for ' . Clock::minutesSince((string) $order['placed_at']) . ' min',
                'action' => 'Confirm payment',
                'link' => '/admin/orders/' . $order['public_id'],
            ];
        }

        $lastBackup = BackupService::lastSuccess();
        $backupStale = $lastBackup === null || strtotime($lastBackup['finished_at'] . ' UTC') < time() - 26 * 3600;
        $add($backupStale, 'archive',
            $lastBackup === null ? 'No successful backup yet' : 'No successful backup in the last 26 hours',
            'Open backups', '/admin/backups');
        $add($dashboard['unread_notifications'] > 0, 'bell',
            $plural($dashboard['unread_notifications'], 'unread notification', 'unread notifications'),
            'Open notifications', '/admin/notifications');

        return $this->view('admin/dashboard', [
            'activeNav' => 'dashboard',
            'title' => 'Dashboard',
            'greeting' => Clock::greeting() . ', ' . explode(' ', (string) Auth::user()['full_name'])[0],
            'today' => Clock::format(now_utc(), 'l d F Y'),
            'dashboard' => $dashboard,
            'statusCounts' => $dashboard['orders_by_status'],
            'perHour' => $perHour,
            'attention' => $attention,
            'unreadNotifications' => $dashboard['unread_notifications'],
            'lastBackup' => $lastBackup,
            'backupStale' => $backupStale,
        ]);
    }
}
