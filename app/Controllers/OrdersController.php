<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Events;
use App\Core\Request;
use App\Core\Response;
use App\Services\CartService;
use App\Services\OrderService;
use App\Services\FeedbackService;
use App\Services\PaymentService;
use App\Services\WalletService;

/** Customer orders: history, tracking, cancel, reorder (P1-ORD-07/08/12). */
final class OrdersController extends Controller
{
    public function index(Request $request): Response
    {
        $user = Auth::require(['customer']);
        return $this->view('customer/orders', [
            'activeNav' => 'orders',
            'title' => 'Your orders · Order Karo',
            'heroTitle' => __('Your orders'),
            'heroSub' => __('Newest first. Tap an order to track it.'),
            'orders' => OrderService::customerOrders((int) $user['id']),
        ]);
    }

    public function show(Request $request, string $token): Response
    {
        $user = Auth::require(['customer']);
        $order = $this->ownOrder($user, $token);
        if ($request->query('reorder')) {
            return $this->doReorder($user, $token);
        }
        $detail = OrderService::detail($order);
        return $this->view('customer/order', [
            'activeNav' => 'orders',
            'title' => 'Order ' . $order['number'] . ' · Order Karo',
            'heroTitle' => 'Order ' . $order['number'],
            'heroSub' => status_label($order['status']),
            'order' => $order,
            'items' => $detail['items'],
            'payments' => $detail['payments'],
            'history' => $detail['history'],
            'paid' => PaymentService::paidPayment((int) $order['id']),
            'cursor' => Events::latestId(),
            'refunds' => $detail['refunds'],
            'receipt' => $detail['receipt'],
            'feedback' => $detail['feedback'],
            'canRate' => FeedbackService::canRate($order, $user),
            'methods' => array_values(array_filter(
                PaymentService::methods(),
                fn (array $method) => (int) $method['is_enabled'] === 1
            )),
            'walletBalance' => WalletService::balance((int) $user['id']),
            'cancelReasons' => (array) \App\Core\Config::get('cancel_reasons', []),
        ]);
    }

    public function cancel(Request $request, string $token): Response
    {
        $user = Auth::require(['customer']);
        $reason = trim((string) $request->input('reason', ''));
        $other = trim((string) $request->input('reason_other', ''));
        if ($other !== '') {
            $reason = $reason === '' || $reason === 'Other' ? $other : $reason . ': ' . $other;
        }
        $refundMethod = (string) $request->input('refund_method', 'wallet');
        if (!in_array($refundMethod, ['wallet', 'original'], true)) {
            $refundMethod = 'wallet';
        }
        $order = OrderService::cancelByCustomer($user, $token, $reason !== '' ? $reason : null, $refundMethod);
        if ($request->wantsJson()) {
            return $this->json(['ok' => true, 'order' => OrderService::present($order)]);
        }
        $message = $order['status'] === 'refunded'
            ? 'Order ' . $order['number'] . ' was cancelled and refunded to '
                . ($refundMethod === 'wallet' ? 'your wallet.' : 'your original payment method.')
            : 'Order ' . $order['number'] . ' was cancelled. No money was taken.';
        return $this->redirect('/orders/' . $order['public_id'], $message);
    }

    /** JSON status for the tracking screen poll (P1-ORD-07). Own orders only. */
    public function statusData(Request $request, string $token): Response
    {
        $user = Auth::require(['customer']);
        $order = $this->ownOrder($user, $token);
        $detail = OrderService::detail($order);
        $presented = OrderService::present(OrderService::withItemSummary([$order])[0]);
        $presented['items'] = array_map(fn (array $item) => [
            'name' => $item['name'],
            'quantity' => (int) $item['quantity'],
            'status' => $item['status'],
            'status_label' => status_label($item['status']),
            'source' => $item['fulfilment_source'],
        ], $detail['items']);
        return $this->json(['order' => $presented]);
    }

    /** Reorder (POST /orders/{token}/reorder); the old GET ?reorder=1 link still works. */
    public function reorder(Request $request, string $token): Response
    {
        $user = Auth::require(['customer']);
        $this->ownOrder($user, $token);
        return $this->doReorder($user, $token);
    }

    private function doReorder(array $user, string $token): Response
    {
        [$added, $skipped] = OrderService::reorder($user, $token);
        if ($added === 0) {
            return $this->redirect('/menu', 'Those items are not available right now.', 'error');
        }
        $message = 'Added to your cart at today\'s prices.';
        if ($skipped !== []) {
            $message .= ' Not available: ' . implode(', ', $skipped) . '.';
        }
        return $this->redirect('/cart', $message);
    }

    private function ownOrder(array $user, string $token): array
    {
        $order = OrderService::byPublicId($token);
        if ($order === null || (int) ($order['customer_user_id'] ?? 0) !== (int) $user['id']) {
            $this->notFound('That order does not exist.');
        }
        return $order;
    }
}
