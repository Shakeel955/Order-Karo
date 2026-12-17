<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Database;
use App\Core\I18n;
use App\Core\Money;
use App\Core\Request;
use App\Core\Response;
use App\Core\Session;
use App\Services\FeedbackService;
use App\Services\GroupOrderService;
use App\Services\LoyaltyService;
use App\Services\NotificationService;
use App\Services\OrderService;
use App\Services\ReceiptService;
use App\Services\WalletService;

/**
 * Customer account screens for Phases 2-4: wallet, loyalty, notifications,
 * favourites, group orders, receipts, feedback and language.
 */
final class CustomerAccountController extends Controller
{
    public function wallet(Request $request): Response
    {
        $user = Auth::require(['customer']);
        return $this->view('customer/wallet', [
            'activeNav' => 'profile',
            'title' => 'Wallet · Order Karo',
            'heroTitle' => __('Wallet'),
            'heroSub' => __('Balance') . ': ' . money(WalletService::balance((int) $user['id'])),
            'balance' => WalletService::balance((int) $user['id']),
            'statement' => WalletService::statement((int) $user['id']),
            'loyaltyPoints' => LoyaltyService::balance((int) $user['id']),
            'methods' => \App\Services\PaymentService::methods(),
        ]);
    }

    public function topUp(Request $request): Response
    {
        $user = Auth::require(['customer']);
        $amount = Money::toPaisa((string) $request->input('amount', ''));
        $method = (string) $request->input('method', 'card');
        $payment = WalletService::startOnlineTopUp($user, $amount, $method);
        return $this->redirect('/gateway/mock/pay/' . $payment['gateway_reference']);
    }

    public function loyalty(Request $request): Response
    {
        $user = Auth::require(['customer']);
        return $this->view('customer/loyalty', [
            'activeNav' => 'profile',
            'title' => 'Loyalty points · Order Karo',
            'heroTitle' => __('Loyalty points'),
            'heroSub' => LoyaltyService::balance((int) $user['id']) . ' ' . __('points'),
            'balance' => LoyaltyService::balance((int) $user['id']),
            'history' => LoyaltyService::history((int) $user['id']),
        ]);
    }

    public function notifications(Request $request): Response
    {
        $user = Auth::require(['customer']);
        return $this->view('customer/notifications', [
            'activeNav' => 'profile',
            'title' => 'Notifications · Order Karo',
            'heroTitle' => __('Notifications'),
            'heroSub' => NotificationService::unreadCountForUser((int) $user['id']) . ' ' . __('unread'),
            'notifications' => NotificationService::listForUser((int) $user['id']),
            'unreadCount' => NotificationService::unreadCountForUser((int) $user['id']),
        ]);
    }

    public function notificationRead(Request $request, string $id): Response
    {
        $user = Auth::require(['customer']);
        NotificationService::markReadForUser((int) $id, (int) $user['id']);
        return $this->back($request, '/notifications');
    }

    public function notificationsReadAll(Request $request): Response
    {
        $user = Auth::require(['customer']);
        NotificationService::markAllReadForUser((int) $user['id']);
        return $this->redirect('/notifications', 'All notifications marked as read.');
    }

    public function favourites(Request $request): Response
    {
        $user = Auth::require(['customer']);
        return $this->view('customer/favourites', [
            'activeNav' => 'menu',
            'title' => 'Favourites · Order Karo',
            'heroTitle' => __('Favourites'),
            'heroSub' => __('Your saved items.'),
            'items' => OrderService::favourites((int) $user['id']),
        ]);
    }

    public function toggleFavourite(Request $request, string $id): Response
    {
        $user = Auth::require(['customer']);
        $isFavourite = OrderService::toggleFavourite($user, (int) $id);
        if ($request->wantsJson()) {
            return $this->json(['ok' => true, 'is_favourite' => $isFavourite]);
        }
        return $this->back($request, '/menu', $isFavourite ? 'Added to favourites.' : 'Removed from favourites.');
    }

    public function emailReceipt(Request $request, string $token): Response
    {
        $user = Auth::require(['customer']);
        $order = OrderService::byPublicId($token);
        if ($order === null || (int) ($order['customer_user_id'] ?? 0) !== (int) $user['id']) {
            $this->notFound('That order does not exist.');
        }
        $receipt = ReceiptService::forOrder($order);
        if ($receipt === null) {
            return $this->redirect('/orders/' . $order['public_id'], 'The receipt is generated when the order is confirmed.', 'info');
        }
        \App\Services\RateLimitService::hit('receipt-email:' . $user['id'], 5, 3600);
        $sent = ReceiptService::emailToCustomer($order, $receipt);
        return $this->redirect('/orders/' . $order['public_id'] . '/receipt', $sent ? 'Receipt sent to your email.' : 'Add an email address to your profile to receive receipts by email.', $sent ? 'success' : 'info');
    }

    public function receipt(Request $request, string $token): Response
    {
        $user = Auth::require(['customer']);
        $order = OrderService::byPublicId($token);
        if ($order === null || (int) ($order['customer_user_id'] ?? 0) !== (int) $user['id']) {
            $this->notFound('That order does not exist.');
        }
        $receipt = ReceiptService::forOrder($order);
        if ($receipt === null) {
            return $this->redirect('/orders/' . $order['public_id'],
                'The receipt is generated when the order is confirmed.', 'info');
        }
        return $this->view('customer/receipt', [
            'activeNav' => 'orders',
            'title' => 'Receipt ' . $receipt['number'],
            'heroTitle' => __('Receipt'),
            'heroSub' => $receipt['number'],
            'receipt' => $receipt,
            'order' => $order,
        ]);
    }

    public function feedback(Request $request, string $token): Response
    {
        $user = Auth::require(['customer']);
        $order = OrderService::byPublicId($token);
        if ($order === null || (int) ($order['customer_user_id'] ?? 0) !== (int) $user['id']) {
            $this->notFound('That order does not exist.');
        }
        $itemRatings = [];
        foreach ((array) $request->input('item_ratings', []) as $itemId => $rating) {
            if ((int) $rating > 0) {
                $itemRatings[(int) $itemId] = (int) $rating;
            }
        }
        FeedbackService::rate(
            $order, $user, $this->intInput($request, 'rating'),
            $request->input('comment'), $itemRatings
        );
        return $this->redirect('/orders/' . $order['public_id'], 'Thank you for your feedback.');
    }

    /** Language switch saved to the account (P4-I18N-01). */
    public function language(Request $request): Response
    {
        $language = (string) $request->input('language', 'en');
        if (!in_array($language, ['en', 'ur'], true)) {
            $language = 'en';
        }
        Session::put('language', $language);
        $user = Auth::user();
        if ($user !== null) {
            Database::update('users', ['language' => $language, 'updated_at' => now_utc()], ['id' => (int) $user['id']]);
        }
        I18n::setLocale($language);
        return $this->back($request, '/home', $language === 'ur' ? 'زبان اردو میں تبدیل ہو گئی۔' : 'Language set to English.');
    }

    // ---------- Group orders ----------

    public function groups(Request $request): Response
    {
        $user = Auth::require(['customer']);
        return $this->view('customer/groups', [
            'activeNav' => 'orders',
            'title' => 'Group orders · Order Karo',
            'heroTitle' => __('Group orders'),
            'heroSub' => __('Start a group or join with a code.'),
            'groups' => GroupOrderService::myGroups((int) $user['id']),
            'tables' => Database::fetchAll(
                'SELECT t.number, a.name AS area_name FROM cafe_tables t
                 LEFT JOIN table_areas a ON a.id = t.area_id
                 WHERE t.is_active = TRUE ORDER BY a.sort_order, a.name, t.number'
            ),
        ]);
    }

    public function createGroup(Request $request): Response
    {
        $user = Auth::require(['customer']);
        $group = GroupOrderService::create($user, $request->input('table_number'));
        return $this->redirect('/groups/' . $group['public_id'],
            'Group started. Share join code ' . $group['join_code'] . ' with your friends.');
    }

    public function joinGroup(Request $request): Response
    {
        $user = Auth::require(['customer']);
        $group = GroupOrderService::join($user, (string) $request->input('join_code', ''));
        return $this->redirect('/groups/' . $group['public_id'], 'You joined the group order.');
    }

    public function group(Request $request, string $token): Response
    {
        $user = Auth::require(['customer']);
        $group = GroupOrderService::byPublicId($token);
        if ($group === null) {
            $this->notFound('That group order does not exist.');
        }
        $isMember = false;
        foreach ($group['members'] as $member) {
            if ((int) $member['user_id'] === (int) $user['id']) {
                $isMember = true;
            }
        }
        if (!$isMember) {
            return $this->redirect('/groups', 'Join the group first with its code.', 'error');
        }
        return $this->view('customer/group', [
            'activeNav' => 'orders',
            'title' => 'Group order ' . $group['join_code'],
            'heroTitle' => __('Group order'),
            'heroSub' => __('Join code') . ': ' . $group['join_code'],
            'group' => $group,
            'catalog' => \App\Services\MenuService::catalog(),
            'walletBalance' => WalletService::balance((int) $user['id']),
            'isHost' => (int) $group['host_user_id'] === (int) $user['id'],
            'ownQuote' => self::ownGroupQuote($user, (int) $group['id']),
        ]);
    }

    public function groupAddItem(Request $request, string $token): Response
    {
        $user = Auth::require(['customer']);
        $group = GroupOrderService::byPublicId($token) ?? $this->notFound('That group order does not exist.');
        $optionIds = array_values(array_filter(array_map('intval', (array) $request->input('option_ids', []))));
        GroupOrderService::addItem(
            $user, (int) $group['id'], $this->intInput($request, 'menu_item_id'),
            $optionIds, $this->intInput($request, 'quantity', 1), $request->input('note')
        );
        return $this->redirect('/groups/' . $token, 'Added to your part of the group order.');
    }

    public function groupRemoveItem(Request $request, string $token, string $itemId): Response
    {
        $user = Auth::require(['customer']);
        $group = GroupOrderService::byPublicId($token) ?? $this->notFound('That group order does not exist.');
        GroupOrderService::removeItem($user, (int) $group['id'], (int) $itemId);
        return $this->redirect('/groups/' . $token, 'Removed from your part.');
    }

    public function groupPay(Request $request, string $token): Response
    {
        $user = Auth::require(['customer']);
        $group = GroupOrderService::byPublicId($token) ?? $this->notFound('That group order does not exist.');
        $order = GroupOrderService::payShare($user, (int) $group['id']);
        return $this->redirect('/orders/' . $order['public_id'],
            'Your share is paid. Order ' . $order['number'] . ' is confirmed.');
    }

    public function groupClose(Request $request, string $token): Response
    {
        $user = Auth::require(['customer']);
        $group = GroupOrderService::byPublicId($token) ?? $this->notFound('That group order does not exist.');
        GroupOrderService::close($user, (int) $group['id']);
        return $this->redirect('/groups/' . $token, 'Group closed. Unpaid shares were removed.');
    }

    /** What this member will actually pay (discounts and tax included), or null when empty. */
    private static function ownGroupQuote(array $user, int $groupId): ?array
    {
        $rows = Database::fetchAll(
            'SELECT gi.*, mi.category_id FROM group_items gi
             JOIN menu_items mi ON mi.id = gi.menu_item_id
             WHERE gi.group_id = ? AND gi.user_id = ? ORDER BY gi.id',
            [$groupId, (int) $user['id']]
        );
        if ($rows === []) {
            return null;
        }
        $lines = array_map(fn (array $row) => [
            'menu_item_id' => (int) $row['menu_item_id'],
            'category_id' => (int) $row['category_id'],
            'quantity' => (int) $row['quantity'],
            'unit_paisa' => (int) $row['unit_paisa'],
            'line_total_paisa' => (int) $row['unit_paisa'] * (int) $row['quantity'],
        ], $rows);
        return \App\Services\PricingService::quote($lines, $user);
    }
}
