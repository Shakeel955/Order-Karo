<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Database;
use App\Core\DomainException;
use App\Core\Request;
use App\Core\Response;
use App\Core\Session;
use App\Core\Settings;
use App\Services\CartService;
use App\Services\LoyaltyService;
use App\Services\OrderService;
use App\Services\PaymentService;
use App\Services\PricingService;
use App\Services\WalletService;

/**
 * Checkout: promo code, loyalty, pre-order time and every enabled payment
 * method (wallet, JazzCash, Easypaisa, card, cash, bank transfer), with the
 * full pricing breakdown shown before the order is placed.
 */
final class CheckoutController extends Controller
{
    public function show(Request $request): Response
    {
        $user = Auth::require(['customer']);
        $cart = CartService::cart((int) $user['id']);
        if ($cart['lines'] === []) {
            return $this->redirect('/menu', 'Your cart is empty. Add something from the menu first.', 'info');
        }
        $options = self::pricingOptions($request);
        $pricingLines = self::pricingLines($cart);
        $pricing = PricingService::quote($pricingLines, $user);
        $pricingError = null;
        if ($options['promo_code'] !== '' || $options['loyalty_points'] > 0 || $options['loyalty_free_item']) {
            try {
                $pricing = PricingService::quote($pricingLines, $user, $options);
            } catch (DomainException $e) {
                $pricingError = $e->getMessage();
            }
        }
        $freeItemId = Settings::int('loyalty_free_item_id');
        $freeItem = $freeItemId > 0
            ? Database::fetch('SELECT id, name, name_ur FROM menu_items WHERE id = ?', [$freeItemId])
            : null;
        $freeItemInCart = $freeItem !== null && array_filter(
            $cart['lines'],
            fn (array $line) => (int) ($line['menu_item_id'] ?? 0) === $freeItemId
        ) !== [];
        return $this->view('customer/checkout', [
            'activeNav' => 'cart',
            'title' => 'Checkout · Order Karo',
            'heroTitle' => __('Checkout'),
            'heroSub' => __('Table or counter, then pay.'),
            'cart' => $cart,
            'problems' => CartService::checkoutProblems((int) $user['id']),
            'tables' => Database::fetchAll(
                'SELECT t.number, a.name AS area_name FROM cafe_tables t
                 LEFT JOIN table_areas a ON a.id = t.area_id
                 WHERE t.is_active = TRUE ORDER BY a.sort_order, a.name, t.number'
            ),
            'orderingTable' => Session::get('ordering_table'),
            'orderingMode' => Session::get('ordering_mode', Session::get('ordering_table') ? 'table' : 'counter'),
            'methods' => array_values(array_filter(
                PaymentService::methods(),
                fn (array $method) => (int) $method['is_enabled'] === 1 && !(\App\Services\UserService::isGuest($user) && $method['code'] === 'wallet')
            )),
            'pricing' => $pricing,
            'pricingError' => $pricingError,
            'promoCode' => $options['promo_code'],
            'loyaltyPointsInput' => $options['loyalty_points'],
            'loyaltyFreeItemInput' => $options['loyalty_free_item'],
            'walletBalance' => WalletService::balance((int) $user['id']),
            'loyaltyBalance' => LoyaltyService::balance((int) $user['id']),
            'loyaltyBlock' => max(1, Settings::int('loyalty_redeem_points')),
            'loyaltyValuePaisa' => Settings::int('loyalty_redeem_value_paisa'),
            'freeItem' => $freeItem,
            'freeItemInCart' => $freeItemInCart,
            'wait' => PricingService::estimatedWait(),
            'preorderMinMinutes' => Settings::int('preorder_min_minutes'),
            'preorderMaxHours' => Settings::int('preorder_max_hours'),
            'scheduledFor' => (string) $request->query('scheduled_for', ''),
            'selectedMethod' => (string) $request->query('payment_method', ''),
        ]);
    }

    /** Customer accepts changed prices at checkout (P1-CART-05). */
    public function acceptPrice(Request $request): Response
    {
        $user = Auth::require(['customer']);
        CartService::acceptPrices((int) $user['id']);
        if ($request->wantsJson()) {
            return $this->json(['ok' => true, 'problems' => CartService::checkoutProblems((int) $user['id'])]);
        }
        return $this->redirect('/checkout', 'New prices accepted.');
    }

    public function place(Request $request): Response
    {
        $user = Auth::require(['customer']);
        $mode = (string) $request->input('mode', 'counter');
        $tableNumber = $mode === 'table' ? (string) $request->input('table_number', '') : null;
        $method = (string) $request->input('payment_method', 'cash');
        PaymentService::assertMethodEnabled($method);
        if ($method === 'wallet' && \App\Services\UserService::isGuest($user)) {
            throw new DomainException('Guests cannot pay from a wallet. Choose cash or another method, or create an account.');
        }
        $scheduledFor = trim((string) $request->input('scheduled_for', ''));
        $isPreorder = $scheduledFor !== ''
            && filter_var($request->input('is_preorder', true), FILTER_VALIDATE_BOOLEAN);
        if ($isPreorder && $method === 'cash') {
            throw new DomainException('Pre-orders are paid at booking online or by wallet. Cash pre-orders are not allowed.');
        }
        $options = self::pricingOptions($request);
        if ($isPreorder) {
            $options['scheduled_for'] = $scheduledFor;
        }
        [$order, $payment] = OrderService::placeFromCart(
            $user,
            $mode,
            $tableNumber,
            $method,
            $request->input('customer_note'),
            $options
        );
        if ($mode === 'table' && $tableNumber !== null && $tableNumber !== '') {
            Session::put('ordering_table', $tableNumber);
            Session::put('ordering_mode', 'table');
        } else {
            Session::put('ordering_mode', 'counter');
        }
        if (PaymentService::isManual($method)) {
            return $this->redirect('/orders/' . ($order['public_id']) . '/pay-manual', 'Send the exact amount, then enter your transaction ID so the counter can confirm it.', 'info');
        }
        if (in_array($method, PaymentService::GATEWAY_METHODS, true)) {
            return $this->redirect('/gateway/mock/pay/' . $payment['gateway_reference']);
        }
        $message = match ($method) {
            'cash' => 'Order ' . $order['number'] . ' placed. Please pay ' . money($order['total_paisa']) . ' in cash at the counter.',
            'wallet' => $isPreorder
                ? 'Pre-order ' . $order['number'] . ' is paid from your wallet and scheduled.'
                : 'Order ' . $order['number'] . ' is paid from your wallet and confirmed.',
            default => 'Order ' . $order['number'] . ' placed. It will be confirmed once your bank transfer is seen.',
        };
        return $this->redirect('/orders/' . $order['public_id'], $message);
    }

    /** Pay again / choose another method for an unpaid order, wallet included. */
    public function payAgain(Request $request, string $token): Response
    {
        $user = Auth::require(['customer']);
        $order = OrderService::byPublicId($token);
        if ($order === null || (int) ($order['customer_user_id'] ?? 0) !== (int) $user['id']) {
            $this->notFound('That order does not exist.');
        }
        $method = (string) $request->input('payment_method', 'card');
        PaymentService::assertMethodEnabled($method);
        if ($method === 'cash' && ((int) ($order['is_preorder'] ?? 0) === 1 || !empty($order['scheduled_for']))) {
            throw new DomainException('Pre-orders are paid at booking online or by wallet. Cash pre-orders are not allowed.');
        }
        if ($method === 'wallet') {
            WalletService::payOrder($order, $user);
            return $this->redirect('/orders/' . $order['public_id'],
                'Order ' . $order['number'] . ' is paid from your wallet and confirmed.');
        }
        [, $payment] = PaymentService::retry($order, $method);
        if (PaymentService::isManual($method)) {
            return $this->redirect('/orders/' . ($order['public_id']) . '/pay-manual', 'Send the exact amount, then enter your transaction ID so the counter can confirm it.', 'info');
        }
        if (in_array($method, PaymentService::GATEWAY_METHODS, true)) {
            return $this->redirect('/gateway/mock/pay/' . $payment['gateway_reference']);
        }
        $message = $method === 'cash'
            ? 'Please pay ' . money($order['total_paisa']) . ' in cash at the counter for order ' . $order['number'] . '.'
            : 'Payment method updated for order ' . $order['number'] . '. It will be confirmed once your bank transfer is seen.';
        return $this->redirect('/orders/' . $order['public_id'], $message);
    }

    /** Where the gateway sends the customer back to (orders and wallet top-ups). */
    public function paymentReturn(Request $request): Response
    {
        $user = Auth::require(['customer']);
        $reference = (string) $request->query('reference', '');
        $attempt = $reference === '' ? null : Database::fetch(
            'SELECT * FROM payments WHERE gateway_reference = ? ORDER BY id DESC LIMIT 1',
            [$reference]
        );
        if ($attempt === null) {
            return $this->redirect('/orders', 'We could not find that payment. Check your orders.', 'error');
        }
        if (($attempt['purpose'] ?? 'order') === 'wallet_topup') {
            if ((int) ($attempt['wallet_user_id'] ?? 0) !== (int) $user['id']) {
                $this->notFound('That payment does not exist.');
            }
            return match ((string) $attempt['status']) {
                'paid' => $this->redirect('/wallet',
                    'Wallet topped up by ' . money($attempt['amount_paisa'])
                    . '. Your balance is ' . money(WalletService::balance((int) $user['id'])) . '.'),
                'pending_verification' => $this->redirect('/wallet',
                    'Your top-up is pending verification with the gateway. It will appear in your wallet once confirmed.',
                    'info'),
                default => $this->redirect('/wallet',
                    'The top-up was not completed. No money was added to your wallet.', 'error'),
            };
        }
        $order = OrderService::byId((int) $attempt['order_id']);
        if ((int) ($order['customer_user_id'] ?? 0) !== (int) $user['id']) {
            $this->notFound('That order does not exist.');
        }
        if ((string) $attempt['status'] === 'pending_verification') {
            return $this->redirect('/orders/' . $order['public_id'],
                'Payment for order ' . $order['number'] . ' is pending verification with the gateway. '
                . 'Do not pay again — the order will be confirmed once the result is known.', 'info');
        }
        $paid = PaymentService::paidPayment((int) $order['id']) !== null;
        return $this->redirect(
            '/orders/' . $order['public_id'],
            $paid
                ? 'Payment successful. Order ' . $order['number'] . ' is confirmed.'
                : 'Payment was not completed. Order ' . $order['number'] . ' is still awaiting payment — you can try again.',
            $paid ? 'success' : 'error'
        );
    }

    private static function pricingOptions(Request $request): array
    {
        return [
            'promo_code' => trim((string) $request->input('promo_code', '')),
            'loyalty_points' => max(0, (int) $request->input('loyalty_points', 0)),
            'loyalty_free_item' => filter_var($request->input('loyalty_free_item', false), FILTER_VALIDATE_BOOLEAN),
        ];
    }

    private static function pricingLines(array $cart): array
    {
        return array_map(fn (array $line) => [
            'menu_item_id' => empty($line['menu_item_id']) ? null : (int) $line['menu_item_id'],
            'category_id' => empty($line['category_id']) ? null : (int) $line['category_id'],
            'quantity' => (int) $line['quantity'],
            'unit_paisa' => (int) $line['unit_paisa'],
            'line_total_paisa' => (int) $line['line_total_paisa'],
        ], $cart['lines']);
    }
}
