<?php
declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Controllers\Controller;
use App\Core\Auth;
use App\Core\Request;
use App\Core\Response;
use App\Services\NotificationService;
use App\Services\PaymentService;

/** Admin payments screen (ADO-04, P1-PAY-10/11): filters and totals that match the rows. */
final class PaymentsController extends Controller
{
    public function index(Request $request): Response
    {
        Auth::require(['admin']);
        $filters = [
            'status' => (string) $request->query('status', ''),
            'method' => (string) $request->query('method', ''),
            'date' => (string) $request->query('date', ''),
            'q' => (string) $request->query('q', ''),
        ];
        $result = PaymentService::adminList($filters);
        return $this->view('admin/payments/index', [
            'activeNav' => 'payments',
            'title' => 'Payments',
            'verify' => PaymentService::awaitingVerification(),
            'payments' => $result['rows'],
            'totals' => $result['totals'],
            'filters' => $filters,
            'unreadNotifications' => NotificationService::unreadCount(),
        ]);
    }
}
