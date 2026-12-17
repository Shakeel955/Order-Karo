<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Request;
use App\Core\Response;
use App\Services\CartService;
use App\Services\InsightService;
use App\Services\OrderService;

/** Customer cart (P1-CART-01 to 04). Works as pages and as JSON for fetch calls. */
final class CartController extends Controller
{
    public function show(Request $request): Response
    {
        $user = Auth::require(['customer']);
        $cart = CartService::cart((int) $user['id']);
        $itemIds = array_values(array_filter(array_map(
            fn (array $line) => (int) ($line['menu_item_id'] ?? 0), $cart['lines']
        )));
        return $this->view('customer/cart', [
            'activeNav' => 'cart',
            'title' => 'Your cart · Order Karo',
            'heroTitle' => __('Your cart'),
            'heroSub' => __('Check your items, then check out.'),
            'cart' => $cart,
            'problems' => CartService::checkoutProblems((int) $user['id']),
            'suggestions' => InsightService::alsoAdded($itemIds),
            'favouriteIds' => OrderService::favouriteIds((int) $user['id']),
            'addingTo' => $this->addingTo($user),
        ]);
    }

    /** The open order the customer is adding items to, if any. */
    private function addingTo(array $user): ?array
    {
        $token = (string) \App\Core\Session::get('add_to_order', '');
        if ($token === '') {
            return null;
        }
        try {
            $order = \App\Services\OrderChangeService::ownOrder($user, $token);
            return \App\Services\OrderChangeService::canAddMore($order) ? $order : null;
        } catch (\App\Core\DomainException) {
            \App\Core\Session::forget('add_to_order');
            return null;
        }
    }

    public function add(Request $request): Response
    {
        $user = Auth::require(['customer']);
        $cart = CartService::add(
            (int) $user['id'],
            $this->intInput($request, 'menu_item_id'),
            self::optionIds($request),
            $this->intInput($request, 'quantity', 1),
            $request->input('note')
        );
        if ($request->wantsJson()) {
            return $this->json(['ok' => true, 'cart' => self::present($cart)]);
        }
        return $this->redirect('/cart', 'Added to your cart.');
    }

    /** Adds a combo bundle (POST /cart/combos). Choices: choices[category_id][] = item ids. */
    public function addCombo(Request $request): Response
    {
        $user = Auth::require(['customer']);
        $choices = [];
        foreach ((array) $request->input('choices', []) as $categoryId => $itemIds) {
            $choices[(int) $categoryId] = array_values(array_filter(array_map('intval', (array) $itemIds)));
        }
        // Flat fallback: choice_<category_id> fields from simple forms.
        foreach ($request->all() as $key => $value) {
            if (preg_match('/^choice_(\d+)$/', (string) $key, $m)) {
                $choices[(int) $m[1]] = array_values(array_filter(array_map('intval', (array) $value)));
            }
        }
        $cart = CartService::addCombo(
            (int) $user['id'],
            $this->intInput($request, 'combo_id', $this->intInput($request, 'id')),
            $choices,
            $this->intInput($request, 'quantity', 1),
            $request->input('note')
        );
        if ($request->wantsJson()) {
            return $this->json(['ok' => true, 'cart' => self::present($cart)]);
        }
        return $this->redirect('/cart', 'Combo added to your cart.');
    }

    public function update(Request $request, string $id): Response
    {
        $user = Auth::require(['customer']);
        $quantity = $request->input('quantity');
        $cart = CartService::updateLine(
            (int) $user['id'],
            (int) $id,
            $quantity === null ? null : (int) $quantity,
            $request->input('option_ids') === null && $request->input('options') === null ? null : self::optionIds($request),
            $request->input('note')
        );
        if ($request->wantsJson()) {
            return $this->json(['ok' => true, 'cart' => self::present($cart)]);
        }
        return $this->redirect('/cart', 'Cart updated.');
    }

    public function remove(Request $request, string $id): Response
    {
        $user = Auth::require(['customer']);
        $cart = CartService::removeLine((int) $user['id'], (int) $id);
        if ($request->wantsJson()) {
            return $this->json(['ok' => true, 'cart' => self::present($cart)]);
        }
        return $this->redirect('/cart', 'Removed from your cart.');
    }

    public function empty(Request $request): Response
    {
        $user = Auth::require(['customer']);
        CartService::empty((int) $user['id']);
        if ($request->wantsJson()) {
            return $this->json(['ok' => true, 'cart' => self::present(CartService::cart((int) $user['id']))]);
        }
        return $this->redirect('/menu', 'Your cart is empty.');
    }

    public function data(Request $request): Response
    {
        $user = Auth::require(['customer']);
        return $this->json(['cart' => self::present(CartService::cart((int) $user['id']))]);
    }

    /** Option ids arrive as option_ids[] (form), options[] or a JSON list. */
    private static function optionIds(Request $request): array
    {
        $ids = $request->input('option_ids', $request->input('options', []));
        if (is_string($ids)) {
            $ids = array_filter(explode(',', $ids));
        }
        return array_values(array_filter(array_map('intval', (array) $ids)));
    }

    private static function present(array $cart): array
    {
        return [
            'item_count' => $cart['item_count'],
            'total_paisa' => $cart['total_paisa'],
            'total' => money($cart['total_paisa']),
            'lines' => array_map(fn (array $line) => [
                'id' => (int) $line['id'],
                'menu_item_id' => empty($line['menu_item_id']) ? null : (int) $line['menu_item_id'],
                'combo_id' => empty($line['combo_id']) ? null : (int) $line['combo_id'],
                'combo_snapshot' => $line['combo_snapshot'] ?? null,
                'name' => $line['name'],
                'quantity' => (int) $line['quantity'],
                'note' => $line['note'],
                'options' => array_map(fn (array $o) => $o['group_name'] . ': ' . $o['option_name'], $line['options']),
                'unit_paisa' => $line['unit_paisa'],
                'line_total_paisa' => $line['line_total_paisa'],
                'sold_out' => $line['sold_out'],
                'unavailable' => $line['unavailable'],
                'price_changed' => $line['price_changed'],
                'stock_short' => !empty($line['stock_short']),
            ], $cart['lines']),
        ];
    }
}
