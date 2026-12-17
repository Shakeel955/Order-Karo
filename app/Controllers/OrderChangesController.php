<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\DomainException;
use App\Core\Request;
use App\Core\Response;
use App\Services\MenuService;
use App\Services\OrderChangeService;
use App\Services\OrderService;

/** Order Taker and Admin: add items to a confirmed order (the customer cannot change it any more). */
final class OrderChangesController extends Controller
{
    public function form(Request $request, string $id): Response
    {
        $user = Auth::require(['order_taker', 'admin']);
        $order = $this->order($id);
        $this->assertOpen($order);
        return $this->view('counter/add-items', [
            'title' => 'Add items to ' . $order['number'] . ' · Order Karo',
            'screenTitle' => 'Add items to order ' . $order['number'],
            'order' => $order,
            'items' => OrderService::detail($order)['items'],
            'paid' => \App\Services\PaymentService::paidPayment((int) $order['id']),
            'catalog' => MenuService::catalog(true),
            'isAdmin' => $user['role'] === 'admin',
            'basePath' => $user['role'] === 'admin' ? '/admin/orders/' . $order['public_id'] : '/counter/orders/' . $order['id'],
            'backPath' => $user['role'] === 'admin' ? '/admin/orders/' . $order['public_id'] : '/counter',
        ]);
    }

    public function store(Request $request, string $id): Response
    {
        $user = Auth::require(['order_taker', 'admin']);
        $order = $this->order($id);
        $this->assertOpen($order);
        $lines = [];
        foreach ((array) $request->input('qty', []) as $itemId => $qty) {
            $qty = max(0, min(20, (int) $qty));
            if ($qty > 0 && (int) $itemId > 0) {
                $lines[] = ['menu_item_id' => (int) $itemId, 'option_ids' => [], 'quantity' => $qty];
            }
        }
        if ($lines === []) {
            throw new DomainException('Choose at least one item to add.');
        }
        $addOn = OrderChangeService::staffAddOn($user, $order, $lines, trim((string) $request->input('note', '')) ?: null);
        $where = $user['role'] === 'admin' ? '/admin/orders/' . $order['public_id'] : '/counter';
        return $this->redirect($where, 'Added ' . $addOn['number'] . ' to order ' . $order['number'] . '. Total ' . money($addOn['total_paisa'])
            . ($user['role'] === 'admin' ? '. Confirm its payment when received.' : '. Take its cash or confirm the payment.'));
    }

    private function order(string $id): array
    {
        $order = ctype_digit($id) ? OrderService::byId((int) $id) : OrderService::byPublicId($id);
        if ($order === null) {
            $this->notFound('That order does not exist.');
        }
        return $order;
    }

    private function assertOpen(array $order): void
    {
        if (!OrderChangeService::staffCanAdd($order)) {
            throw new DomainException('Order ' . $order['number'] . ' is ' . status_label($order['status'])
                . ', so items cannot be added to it. Place a new order instead.');
        }
    }
}
