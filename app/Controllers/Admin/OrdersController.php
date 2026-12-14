<?php
declare(strict_types=1);

namespace App\Controllers\Admin;

use App\Controllers\Controller;
use App\Core\Auth;
use App\Core\Database;
use App\Core\DomainException;
use App\Core\Money;
use App\Core\Request;
use App\Core\Response;
use App\Services\NotificationService;
use App\Services\OrderService;
use App\Services\PaymentService;
use App\Services\ReceiptService;
use App\Services\RefundService;
use App\Services\TableService;

/** Admin order console (ADO-01 to 08): live list, filters, detail, manual confirm. */
final class OrdersController extends Controller
{
    public function index(Request $request): Response
    {
        Auth::require(['admin']);
        $filters = self::filters($request);
        return $this->view('admin/orders/index', [
            'activeNav' => 'live_orders',
            'title' => 'Live orders',
            'orders' => OrderService::adminList($filters),
            'filters' => $filters,
            'tables' => Database::fetchAll('SELECT number FROM cafe_tables ORDER BY number'),
            'staff' => Database::fetchAll(
                "SELECT id, full_name, role FROM users WHERE role <> 'customer' AND is_active = TRUE ORDER BY full_name"
            ),
            'unreadNotifications' => NotificationService::unreadCount(),
        ]);
    }

    public function show(Request $request, string $token): Response
    {
        Auth::require(['admin']);
        $order = OrderService::byPublicId($token);
        if ($order === null) {
            $this->notFound('That order does not exist.');
        }
        $detail = OrderService::detail($order);
        return $this->view('admin/orders/show', [
            'activeNav' => 'live_orders',
            'title' => 'Order ' . $order['number'],
            'order' => $order,
            'items' => $detail['items'],
            'payments' => $detail['payments'],
            'history' => $detail['history'],
            'notes' => $detail['notes'],
            'callAlert' => $detail['call_alert'],
            'refunds' => $detail['refunds'],
            'receipt' => $detail['receipt'],
            'feedback' => $detail['feedback'],
            'tables' => TableService::tables(),
            'paid' => PaymentService::paidPayment((int) $order['id']),
            'unreadNotifications' => NotificationService::unreadCount(),
        ]);
    }

    public function confirmPayment(Request $request, string $token): Response
    {
        $admin = Auth::require(['admin']);
        $payment = PaymentService::confirmManually(
            $token,
            $admin,
            (string) $request->input('reason', ''),
            $request->input('method') ?: null
        );
        $order = OrderService::byId((int) $payment['order_id']);
        return $this->redirect('/admin/orders/' . $order['public_id'],
            'Payment confirmed manually for order ' . $order['number'] . '. It is flagged and audited.');
    }

    public function cancel(Request $request, string $token): Response
    {
        $admin = Auth::require(['admin']);
        $refundMethod = (string) $request->input('refund_method', 'wallet');
        $order = OrderService::cancelByAdmin(
            $token,
            (string) $request->input('reason', ''),
            $admin,
            in_array($refundMethod, ['wallet', 'original'], true) ? $refundMethod : 'wallet'
        );
        return $this->redirect('/admin/orders/' . $order['public_id'], 'Order ' . $order['number'] . ' cancelled.');
    }

    public function complete(Request $request, string $token): Response
    {
        $admin = Auth::require(['admin']);
        $order = OrderService::byPublicId($token);
        if ($order === null) {
            $this->notFound('That order does not exist.');
        }
        $order = OrderService::complete((int) $order['id'], $admin);
        return $this->redirect('/admin/orders/' . $order['public_id'], 'Order ' . $order['number'] . ' completed.');
    }

    /** Full, partial or per-item refund (P3-CAN). Above the threshold a second Admin approves. */
    public function refund(Request $request, string $token): Response
    {
        $admin = Auth::require(['admin']);
        $order = OrderService::byPublicId($token);
        if ($order === null) {
            $this->notFound('That order does not exist.');
        }
        $mode = (string) $request->input('mode', 'full');
        $itemIds = array_values(array_filter(array_map('intval', (array) $request->input('item_ids', []))));
        $amount = null;
        if ($mode === 'partial') {
            $amount = Money::toPaisa((string) $request->input('amount', '0'));
            if ($amount <= 0) {
                throw new DomainException('Enter a refund amount above zero, or choose a full refund.');
            }
        } elseif ($mode === 'item') {
            if ($itemIds === []) {
                throw new DomainException('Tick at least one item to refund, or choose a full or partial refund.');
            }
        } else {
            $itemIds = [];
        }
        $method = (string) $request->input('method', 'wallet');
        $refund = RefundService::issue(
            $order,
            $amount,
            in_array($method, ['wallet', 'original'], true) ? $method : 'wallet',
            (string) $request->input('reason', ''),
            $admin,
            null,
            $mode === 'item' ? $itemIds : []
        );
        $message = $refund['status'] === 'pending_approval'
            ? 'Refund of ' . money($refund['amount_paisa']) . ' for order ' . $order['number']
                . ' is above the approval threshold and waiting for a second Admin in Admin → Approvals.'
            : 'Refund of ' . money($refund['amount_paisa']) . ' completed for order ' . $order['number'] . '.';
        return $this->redirect('/admin/orders/' . $order['public_id'], $message,
            $refund['status'] === 'pending_approval' ? 'info' : 'success');
    }

    /** Rush toggle (P2-ORD-03). */
    public function rush(Request $request, string $token): Response
    {
        $admin = Auth::require(['admin']);
        $order = OrderService::byPublicId($token);
        if ($order === null) {
            $this->notFound('That order does not exist.');
        }
        $raw = $request->input('is_rush', $request->input('rush'));
        $rush = $raw === null ? !(int) ($order['is_rush'] ?? 0) : filter_var($raw, FILTER_VALIDATE_BOOLEAN);
        $order = OrderService::setRush((int) $order['id'], $rush, $admin);
        return $this->redirect('/admin/orders/' . $order['public_id'],
            $rush ? 'Order ' . $order['number'] . ' is marked rush.' : 'Rush removed from order ' . $order['number'] . '.');
    }

    /** Move the order to another table, with a reason (P2-ORD-07). */
    public function moveTable(Request $request, string $token): Response
    {
        $admin = Auth::require(['admin']);
        $order = OrderService::byPublicId($token);
        if ($order === null) {
            $this->notFound('That order does not exist.');
        }
        $order = OrderService::moveTable(
            (int) $order['id'],
            (string) $request->input('table_number', ''),
            (string) $request->input('reason', ''),
            $admin
        );
        return $this->redirect('/admin/orders/' . $order['public_id'],
            'Order ' . $order['number'] . ' moved to table ' . $order['table_number'] . '.');
    }

    /** Printable receipt (P2-RCP). Generated on confirmation; a paid order without one gets it now. */
    public function receipt(Request $request, string $token): Response
    {
        Auth::require(['admin']);
        $order = OrderService::byPublicId($token);
        if ($order === null) {
            $this->notFound('That order does not exist.');
        }
        $receipt = ReceiptService::forOrder($order);
        if ($receipt === null && PaymentService::paidPayment((int) $order['id']) !== null) {
            $receipt = ReceiptService::generate($order);
        }
        return $this->view('admin/orders/receipt', [
            'activeNav' => 'live_orders',
            'title' => 'Receipt — order ' . $order['number'],
            'order' => $order,
            'receipt' => $receipt,
            'refunds' => RefundService::forOrder((int) $order['id']),
            'unreadNotifications' => NotificationService::unreadCount(),
        ]);
    }

    /** Live JSON for the console poll (changes within 2 seconds, ADO-01). */
    public function data(Request $request): Response
    {
        Auth::require(['admin']);
        $orders = OrderService::adminList(self::filters($request));
        return $this->json([
            'orders' => array_map(fn (array $o) => OrderService::present($o) + [
                'latest_payment_status' => $o['latest_payment_status'],
                'manual_confirmation' => (bool) $o['manual_confirmation'],
            ], $orders),
            'unread_notifications' => NotificationService::unreadCount(),
        ]);
    }

    public function detail(Request $request, string $token): Response
    {
        Auth::require(['admin']);
        $order = OrderService::byPublicId($token);
        if ($order === null) {
            return $this->json(['error' => ['code' => 'not_found', 'message' => 'That order does not exist.']], 404);
        }
        $detail = OrderService::detail($order);
        return $this->json([
            'order' => OrderService::present(OrderService::withItemSummary([$order])[0]),
            'items' => array_map(fn (array $item) => [
                'id' => (int) $item['id'], 'name' => $item['name'],
                'quantity' => (int) $item['quantity'], 'status' => $item['status'],
                'source' => $item['fulfilment_source'],
                'line_total_paisa' => (int) $item['line_total_paisa'],
                'options' => array_map(fn (array $o) => $o['group_name'] . ': ' . $o['option_name'], $item['options']),
            ], $detail['items']),
            'payments' => $detail['payments'],
            'history' => $detail['history'],
            'notes' => $detail['notes'],
        ]);
    }

    private static function filters(Request $request): array
    {
        return [
            'status' => (string) $request->query('status', ''),
            'channel' => (string) $request->query('channel', ''),
            'payment_method' => (string) $request->query('payment_method', ''),
            'payment' => (string) $request->query('payment', ''),
            'table' => (string) $request->query('table', ''),
            'date' => (string) $request->query('date', ''),
            'staff' => (string) $request->query('staff', ''),
            'customer' => (string) $request->query('customer', ''),
            'q' => (string) $request->query('q', ''),
        ];
    }
}
