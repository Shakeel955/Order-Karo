<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Database;
use App\Core\Request;
use App\Core\Response;
use App\Services\CommunicationService;
use App\Services\MenuService;
use App\Services\OrderService;
use App\Services\PurchasingService;
use App\Services\StockService;

/**
 * Kitchen board (P1-KDS-01 to 07). Kitchen Staff work it; the Admin can open the
 * same board and take the same actions, audited as Admin (ADO-06).
 */
final class KitchenController extends Controller
{
    public function board(Request $request): Response
    {
        $user = Auth::require(['kitchen_staff', 'admin']);
        $isAdmin = $user['role'] === 'admin';
        $data = [
            'title' => 'Kitchen board · Order Karo',
            'screenTitle' => 'Kitchen board',
            'board' => OrderService::kitchenBoard(),
            'messages' => CommunicationService::unreadFor('kitchen'),
            'handover' => $isAdmin ? [] : CommunicationService::pendingHandover($user),
            'callAlerts' => Database::fetchAll(
                'SELECT a.*, o.number, o.table_number FROM order_call_alerts a
                 JOIN orders o ON o.id = a.order_id
                 WHERE a.acknowledged_at IS NULL ORDER BY a.created_at, a.id'
            ),
            'menuItems' => Database::fetchAll(
                'SELECT mi.id, mi.name, mi.manual_sold_out, mi.auto_sold_out, c.name AS category_name
                 FROM menu_items mi JOIN menu_categories c ON c.id = mi.category_id
                 WHERE mi.is_active = TRUE AND c.is_active = TRUE ORDER BY c.sort_order, mi.sort_order, mi.name'
            ),
            'isAdmin' => $isAdmin,
        ];
        if ($isAdmin) {
            $data['activeNav'] = 'kitchen_board';
            $data['unreadNotifications'] = \App\Services\NotificationService::unreadCount();
            return $this->view('kitchen/board', $data, 'admin');
        }
        return $this->view('kitchen/board', $data);
    }

    public function ticket(Request $request, string $id): Response
    {
        $user = Auth::require(['kitchen_staff', 'admin']);
        $detail = OrderService::detail(OrderService::byId((int) $id));
        $order = $detail['order'];
        return $this->view('kitchen/ticket', [
            'title' => 'Ticket ' . ($order['number'] ?? ''),
            'order' => $order,
            'items' => $detail['items'],
            'back' => $user['role'] === 'admin' ? '/admin/kitchen' : '/kitchen',
        ], 'plain');
    }

    public function boardData(Request $request): Response
    {
        Auth::require(['kitchen_staff', 'admin']);
        return $this->json([
            'board' => array_map(fn (array $entry) => [
                'order' => OrderService::present($entry['order']),
                'age_minutes' => $entry['age_minutes'],
                'band' => $entry['band'],
                'items' => array_map(fn (array $item) => [
                    'id' => (int) $item['id'],
                    'name' => $item['name'],
                    'quantity' => (int) $item['quantity'],
                    'status' => $item['status'],
                    'source' => $item['fulfilment_source'],
                    'note' => $item['note'],
                    'combo_components' => !empty($item['combo_snapshot'])
                        ? json_decode((string) $item['combo_snapshot'], true) : null,
                    'options' => array_map(
                        fn (array $o) => $o['group_name'] . ': ' . $o['option_name'],
                        $item['options']
                    ),
                ], $entry['items']),
                'call_alert' => $entry['call_alert'] !== null,
            ], OrderService::kitchenBoard()),
            'messages' => CommunicationService::unreadFor('kitchen'),
        ]);
    }

    public function itemStatus(Request $request, string $id): Response
    {
        $user = Auth::require(['kitchen_staff', 'admin']);
        $order = OrderService::setItemStatus((int) $id, (string) $request->input('status', ''), $user);
        if ($request->wantsJson()) {
            return $this->json(['ok' => true, 'order' => OrderService::present($order)]);
        }
        return $this->back($request, $user['role'] === 'admin' ? '/admin/kitchen' : '/kitchen');
    }

    /** Sold-out toggle from the board API (P1-KDS-07). Reaches menus via the live feed. */
    public function setSoldOut(Request $request, string $id): Response
    {
        Auth::require(['kitchen_staff', 'admin']);
        $soldOut = filter_var($request->input('sold_out', true), FILTER_VALIDATE_BOOLEAN);
        MenuService::setItemSoldOut((int) $id, $soldOut);
        return $this->json(['ok' => true, 'item_id' => (int) $id, 'sold_out' => $soldOut]);
    }

    /** Form version of the sold-out toggle for the kitchen screen. */
    public function toggleSoldOut(Request $request): Response
    {
        Auth::require(['kitchen_staff']);
        $itemId = $this->intInput($request, 'menu_item_id');
        $item = Database::fetch('SELECT id, name, manual_sold_out FROM menu_items WHERE id = ?', [$itemId]);
        if ($item === null) {
            return $this->back($request, '/kitchen', 'That item does not exist.', 'error');
        }
        $soldOut = !(int) $item['manual_sold_out'];
        MenuService::setItemSoldOut($itemId, $soldOut);
        return $this->back($request, '/kitchen', $item['name'] . ($soldOut ? ' is now sold out.' : ' is available again.'));
    }

    public function acknowledgeCall(Request $request, string $id): Response
    {
        $user = Auth::require(['kitchen_staff', 'admin']);
        OrderService::acknowledgeCall((int) $id, $user);
        if ($request->wantsJson()) {
            return $this->json(['ok' => true]);
        }
        return $this->back($request, $user['role'] === 'admin' ? '/admin/kitchen' : '/kitchen', 'Call acknowledged.');
    }


    /** Read-only stock with batches and expiry (GET /kitchen/stock). */
    public function stock(Request $request): Response
    {
        $user = Auth::require(['kitchen_staff', 'admin']);
        $isAdmin = $user['role'] === 'admin';
        $data = [
            'title' => 'Kitchen stock · Order Karo',
            'screenTitle' => 'Stock',
            'stockItems' => StockService::items(),
            'batches' => StockService::batches(),
            'isAdmin' => $isAdmin,
            'today' => \App\Core\Clock::today(),
            'expiryAlertDays' => \App\Core\Settings::int('expiry_alert_days'),
        ];
        if ($isAdmin) {
            $data['activeNav'] = 'kitchen_board';
            $data['unreadNotifications'] = \App\Services\NotificationService::unreadCount();
            return $this->view('kitchen/stock', $data, 'admin');
        }
        return $this->view('kitchen/stock', $data);
    }

    public function flagLow(Request $request, string $id): Response
    {
        $user = Auth::require(['kitchen_staff']);
        StockService::flagRunningLow((int) $id, $user);
        return $this->back($request, '/kitchen/stock', 'Flagged as running low. The Admin has been notified.');
    }

    /** Wastage log form and recent entries (GET /kitchen/wastage). */
    public function wastage(Request $request): Response
    {
        $user = Auth::require(['kitchen_staff', 'admin']);
        $isAdmin = $user['role'] === 'admin';
        $data = [
            'title' => 'Kitchen wastage · Order Karo',
            'screenTitle' => 'Wastage',
            'entries' => PurchasingService::wastageList(50),
            'reasons' => PurchasingService::WASTAGE_REASONS,
            'stockItems' => StockService::items(),
            'menuItems' => Database::fetchAll(
                'SELECT mi.id, mi.name, c.name AS category_name FROM menu_items mi
                 JOIN menu_categories c ON c.id = mi.category_id
                 WHERE mi.is_active = TRUE AND c.is_active = TRUE ORDER BY c.sort_order, mi.sort_order, mi.name'
            ),
            'isAdmin' => $isAdmin,
        ];
        if ($isAdmin) {
            $data['activeNav'] = 'kitchen_board';
            $data['unreadNotifications'] = \App\Services\NotificationService::unreadCount();
            return $this->view('kitchen/wastage', $data, 'admin');
        }
        return $this->view('kitchen/wastage', $data);
    }

    public function logWastage(Request $request): Response
    {
        $user = Auth::require(['kitchen_staff']);
        $type = (string) $request->input('item_type', '');
        $input = [
            'reason' => (string) $request->input('reason', ''),
            'note' => $request->input('note'),
            'quantity' => $request->input('quantity'),
            'stock_item_id' => $type === 'menu' ? null : $request->input('stock_item_id'),
            'menu_item_id' => $type === 'stock' ? null : $request->input('menu_item_id'),
        ];
        if ($type === '') {
            // No type chosen: prefer whichever select was filled.
            $input['stock_item_id'] = $request->input('stock_item_id');
            $input['menu_item_id'] = empty($input['stock_item_id']) ? $request->input('menu_item_id') : null;
        }
        $entry = PurchasingService::logWastage($input, $user);
        return $this->redirect('/kitchen/wastage',
            'Wastage logged: ' . $entry['item_name'] . ' (' . $entry['reason'] . ').');
    }

    public function sendMessage(Request $request): Response
    {
        $user = Auth::require(['kitchen_staff']);
        CommunicationService::sendMessage($user, 'counter', (string) $request->input('body', ''));
        return $this->back($request, '/kitchen', 'Message sent to the counter.');
    }

    public function reportItem(Request $request): Response
    {
        $user = Auth::require(['kitchen_staff']);
        $itemId = $this->intInput($request, 'menu_item_id');
        CommunicationService::reportItem(
            $user,
            $itemId > 0 ? $itemId : null,
            (string) $request->input('item_name', ''),
            (string) $request->input('reason', '')
        );
        return $this->back($request, '/kitchen', 'Reported. The counter and Admin have been notified.');
    }

    public function handover(Request $request): Response
    {
        $user = Auth::require(['kitchen_staff']);
        CommunicationService::addHandover($user, (string) $request->input('audience', 'kitchen'), (string) $request->input('body', ''));
        return $this->back($request, '/kitchen', 'Handover note saved for the next shift.');
    }

    public function acknowledge(Request $request): Response
    {
        $user = Auth::require(['kitchen_staff']);
        CommunicationService::acknowledgeMessages('kitchen', $user);
        CommunicationService::acknowledgeHandover($user);
        return $this->back($request, '/kitchen', 'Marked as read.');
    }
}
