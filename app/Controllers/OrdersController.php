<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Events;
use App\Core\Request;
use App\Core\Response;
use App\Services\CartService;
use App\Core\Session;
use App\Services\OrderChangeService;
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
            'canEdit' => OrderChangeService::canEdit($order),
            'editBlocker' => OrderChangeService::editBlocker($order),
            'canAddMore' => OrderChangeService::canAddMore($order),
            'addOns' => OrderChangeService::addOns($order),
            'parentOrder' => OrderChangeService::parentOf($order),
        ]);
    }

    /** Change one line of an order that is not paid yet (quantity, or 0 to remove). */
    public function updateItem(Request $request, string $token, string $id): Response
    {
        $user = Auth::require(['customer']);
        $order = OrderChangeService::setQuantity($user, $token, (int) $id, (int) $request->input('quantity', 1));
        return $this->redirect('/orders/' . $order['public_id'], 'Order ' . $order['number'] . ' updated. New total ' . money($order['total_paisa']) . '.');
    }

    /** Start adding items to an order that is not confirmed yet: pick from the menu, then add the cart. */
    public function addMore(Request $request, string $token): Response
    {
        $user = Auth::require(['customer']);
        $order = OrderChangeService::ownOrder($user, $token);
        if (!OrderChangeService::canAddMore($order)) {
            throw new \App\Core\DomainException(OrderChangeService::editBlocker($order) ?? 'Items cannot be added to this order.');
        }
        Session::put('add_to_order', $order['public_id']);
        return $this->redirect('/menu', 'Pick what you want to add to order ' . $order['number'] . ', then open your cart.', 'info');
    }

    /** Add the cart to an order that is not confirmed yet. */
    public function addCart(Request $request, string $token): Response
    {
        $user = Auth::require(['customer']);
        $order = OrderChangeService::addCartToOrder($user, $token);
        Session::forget('add_to_order');
        return $this->redirect('/orders/' . $order['public_id'], 'Added to order ' . $order['number'] . '. New total ' . money($order['total_paisa']) . '.');
    }

    public function addStop(Request $request, string $token): Response
    {
        Auth::require(['customer']);
        Session::forget('add_to_order');
        return $this->redirect('/cart', 'Back to a normal order.', 'info');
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
