<?php
declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Controllers\Controller;
use App\Core\Auth;
use App\Core\Request;
use App\Core\Response;
use App\Services\ApprovalService;
use App\Services\NotificationService;

/** Second-Admin approval queue (ERP-01/02). The requester cannot decide their own request. */
final class ApprovalsController extends Controller
{
    public function index(Request $request): Response
    {
        Auth::require(['admin']);
        $status = (string) $request->query('status', 'waiting');
        if (!in_array($status, ['waiting', 'approved', 'rejected', 'all'], true)) {
            $status = 'waiting';
        }
        return $this->view('admin/approvals/index', [
            'activeNav' => 'approvals',
            'title' => 'Approvals',
            'status' => $status,
            'approvals' => ApprovalService::list($status),
            'waitingCount' => ApprovalService::waitingCount(),
            'unreadNotifications' => NotificationService::unreadCount(),
        ]);
    }

    public function approve(Request $request, string $id): Response
    {
        $admin = Auth::require(['admin']);
        $approval = ApprovalService::approve((int) $id, $admin, trim((string) $request->input('note', '')) ?: null);
        return $this->redirect(
            '/admin/approvals',
            'Approved: ' . ApprovalService::typeLabel((string) $approval['type']) . ' of ' . money($approval['amount_paisa']) . ' has taken effect.'
        );
    }

    public function reject(Request $request, string $id): Response
    {
        $admin = Auth::require(['admin']);
        $approval = ApprovalService::reject((int) $id, $admin, (string) $request->input('note', ''));
        return $this->redirect(
            '/admin/approvals?status=rejected',
            'Rejected: ' . ApprovalService::typeLabel((string) $approval['type']) . ' will not take effect.'
        );
    }
}
