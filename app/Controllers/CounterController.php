<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Database;
use App\Core\Money;
use App\Core\Request;
use App\Core\Response;
use App\Core\DomainException;
use App\Core\Settings;
use App\Services\CommunicationService;
use App\Services\MenuService;
use App\Services\OfflineSyncService;
use App\Services\OrderService;
use App\Services\PaymentService;
use App\Services\PinService;
use App\Services\PromoService;
use App\Services\RateLimitService;
use App\Services\ReceiptService;
use App\Services\RefundService;
use App\Services\ShiftService;
use App\Services\WalletService;

/**
 * The counter (Order Taker): queue, walk-in orders with Quick Add and barcode,
 * cash taking, notes, call alerts, messages and handover.
 */
final class CounterController extends Controller
{
    public function queue(Request $request): Response
    {
        $user = Auth::require(['order_taker']);
        return $this->view('counter/queue', [
            'title' => 'Counter queue · Order Karo',
            'screenTitle' => 'Counter queue',
            'queue' => OrderService::counterQueue(),
            'verify' => PaymentService::awaitingVerification(),
            'messages' => CommunicationService::unreadFor('counter'),
            'handover' => CommunicationService::pendingHandover($user),
            'reports' => CommunicationService::recentReports(5),
            'cashToday' => PaymentService::cashTodayFor((int) $user['id']),
            'shift' => ShiftService::openShiftFor((int) $user['id']),
            'hasPin' => PinService::hasPin($user),
            'pinWindowValid' => PinService::windowValid($user),
            'tables' => self::activeTables(),
        ]);
    }

    public function newOrder(Request $request): Response
    {
        $user = Auth::require(['order_taker']);
        return $this->view('counter/new-order', [
            'title' => 'New walk-in order · Order Karo',
            'screenTitle' => 'New walk-in order',
            'catalog' => MenuService::catalog(true),
            'shelf' => MenuService::shelfItems(),
            'tables' => self::activeTables(),
            'combos' => self::counterCombos(),
            'shift' => ShiftService::openShiftFor((int) $user['id']),
            'hasPin' => PinService::hasPin($user),
            'pinWindowValid' => PinService::windowValid($user),
            'studentDiscountPct' => Settings::int('student_discount_pct'),
            'taxRateBp' => Settings::int('tax_rate_bp'),
            'pricesIncludeTax' => Settings::bool('prices_include_tax'),
        ]);
    }

    /** Form fallback for walk-in orders (the screen normally posts JSON to storeOrder). */
    public function createOrder(Request $request): Response
    {
        $user = Auth::require(['order_taker']);
        $lines = self::linesFromRequest($request);
        [$order] = OrderService::placeCounterOrder(
            $user,
            $lines,
            $request->input('customer_name'),
            $request->input('student_id'),
            $request->input('table_number'),
            $request->input('customer_note'),
            ['promo_code' => trim((string) $request->input('promo_code', ''))]
        );
        $received = $request->input('amount_received');
        if ($received !== null && $received !== '') {
            $payment = PaymentService::takeCash(
                (int) $order['id'], $user, Money::toPaisa((string) $received),
                $request->input('pin') !== null ? (string) $request->input('pin') : null
            );
            return $this->redirect('/counter',
                'Order ' . $order['number'] . ' created and paid. Change due: '
                . money($payment['change_due_paisa']) . '.');
        }
        return $this->redirect('/counter/cash?order=' . $order['number'],
            'Order ' . $order['number'] . ' created. Take ' . money($order['total_paisa']) . ' in cash.');
    }

    public function cash(Request $request): Response
    {
        $user = Auth::require(['order_taker']);
        $number = trim((string) $request->query('order', ''));
        $order = null;
        if ($number !== '') {
            $order = Database::fetch(
                "SELECT * FROM orders WHERE number = ? AND status IN ('placed', 'awaiting_payment')
                 ORDER BY placed_at DESC LIMIT 1",
                [$number]
            );
        }
        return $this->view('counter/cash', [
            'title' => 'Take cash · Order Karo',
            'screenTitle' => 'Take cash',
            'orderNumber' => $number,
            'order' => $order === null ? null : OrderService::detail($order),
            'queue' => array_values(array_filter(
                OrderService::counterQueue(),
                fn (array $o) => in_array($o['status'], ['placed', 'awaiting_payment'], true)
            )),
            'cashToday' => PaymentService::cashTodayFor((int) $user['id']),
            'shift' => ShiftService::openShiftFor((int) $user['id']),
            'hasPin' => PinService::hasPin($user),
            'pinWindowValid' => PinService::windowValid($user),
            'pinLocked' => PinService::isLocked($user),
        ]);
    }

    public function menu(Request $request): Response
    {
        Auth::require(['order_taker']);
        $q = trim((string) $request->query('q', ''));
        return $this->view('counter/menu', [
            'title' => 'Counter menu · Order Karo',
            'screenTitle' => 'Counter menu',
            'catalog' => MenuService::catalog(true, $q),
            'q' => $q,
            'combos' => self::counterCombos(),
        ]);
    }

    // ---------- JSON API used by the counter screen ----------

    public function queueData(Request $request): Response
    {
        Auth::require(['order_taker']);
        return $this->json([
            'queue' => array_map(fn (array $o) => OrderService::present($o), OrderService::counterQueue()),
            'messages' => CommunicationService::unreadFor('counter'),
        ]);
    }

    public function menuData(Request $request): Response
    {
        Auth::require(['order_taker']);
        $barcode = trim((string) $request->query('barcode', ''));
        if ($barcode !== '') {
            $item = MenuService::byBarcode($barcode);
            if ($item === null) {
                return $this->json(['error' => ['code' => 'not_found', 'message' => 'Item not found for barcode ' . $barcode . '.']], 404);
            }
            return $this->json(['item' => self::presentItem($item)]);
        }
        return $this->json(['catalog' => self::presentCatalog(MenuService::catalog(true, trim((string) $request->query('q', ''))))]);
    }

    public function shelfData(Request $request): Response
    {
        Auth::require(['order_taker']);
        return $this->json(['shelf' => array_map(fn (array $i) => self::presentItem($i), MenuService::shelfItems())]);
    }

    public function storeOrder(Request $request): Response
    {
        $user = Auth::require(['order_taker']);
        [$order] = OrderService::placeCounterOrder(
            $user,
            self::linesFromRequest($request),
            $request->input('customer_name'),
            $request->input('student_id'),
            $request->input('table_number'),
            $request->input('customer_note'),
            ['promo_code' => trim((string) $request->input('promo_code', ''))]
        );
        $presented = OrderService::present(OrderService::withItemSummary([$order])[0]);
        $presented['pricing'] = self::pricingOf($order);
        // Optional one-step cash: the screen can send the amount received with the order.
        $received = $request->input('amount_received');
        if ($received !== null && $received !== '') {
            $payment = PaymentService::takeCash(
                (int) $order['id'], $user, Money::toPaisa((string) $received),
                $request->input('pin') !== null && $request->input('pin') !== ''
                    ? (string) $request->input('pin') : null
            );
            $presented['payment'] = [
                'status' => 'paid',
                'change_due_paisa' => (int) $payment['change_due_paisa'],
                'change_due' => money($payment['change_due_paisa']),
            ];
            $presented['status'] = OrderService::byId((int) $order['id'])['status'];
            $presented['status_label'] = status_label($presented['status']);
        }
        return $this->json(['ok' => true, 'order' => $presented], 201);
    }

    public function takeCash(Request $request, string $id): Response
    {
        $user = Auth::require(['order_taker']);
        $received = $request->input('amount_received_paisa');
        $paisa = $received !== null && $received !== ''
            ? (int) $received
            : Money::toPaisa((string) $request->input('amount_received', '0'));
        $pin = $request->input('pin');
        $payment = PaymentService::takeCash(
            (int) $id, $user, $paisa,
            $pin !== null && $pin !== '' ? (string) $pin : null
        );
        $order = OrderService::byId((int) $id);
        if ($request->wantsJson()) {
            return $this->json([
                'ok' => true,
                'order' => OrderService::present(OrderService::withItemSummary([$order])[0]),
                'change_due_paisa' => (int) $payment['change_due_paisa'],
                'change_due' => money($payment['change_due_paisa']),
            ]);
        }
        return $this->redirect('/counter', 'Cash taken for order ' . $order['number']
            . '. Change due: ' . money($payment['change_due_paisa']) . '.');
    }

    public function complete(Request $request, string $id): Response
    {
        $user = Auth::require(['order_taker']);
        $order = OrderService::complete((int) $id, $user);
        if ($request->wantsJson()) {
            return $this->json(['ok' => true, 'order' => OrderService::present($order)]);
        }
        return $this->redirect('/counter', 'Order ' . $order['number'] . ' completed.');
    }

    public function addNote(Request $request, string $id): Response
    {
        $user = Auth::require(['order_taker']);
        $note = OrderService::addNote((int) $id, $user, (string) $request->input('note', ''));
        if ($request->wantsJson()) {
            return $this->json(['ok' => true, 'note' => $note], 201);
        }
        return $this->back($request, '/counter', 'Note added. Only staff can see it.');
    }

    public function callKitchen(Request $request, string $id): Response
    {
        $user = Auth::require(['order_taker']);
        $alert = OrderService::callKitchen((int) $id, $user, (string) $request->input('reason', 'Please prioritise this order'));
        if ($request->wantsJson()) {
            return $this->json(['ok' => true, 'alert' => $alert], 201);
        }
        return $this->back($request, '/counter', 'Kitchen called for this order.');
    }

    // ---------- Staff communication ----------

    public function sendMessage(Request $request): Response
    {
        $user = Auth::require(['order_taker']);
        CommunicationService::sendMessage($user, 'kitchen', (string) $request->input('body', ''));
        return $this->back($request, '/counter', 'Message sent to the kitchen.');
    }

    public function handover(Request $request): Response
    {
        $user = Auth::require(['order_taker']);
        CommunicationService::addHandover($user, (string) $request->input('audience', 'counter'), (string) $request->input('body', ''));
        return $this->back($request, '/counter', 'Handover note saved for the next shift.');
    }

    public function acknowledge(Request $request): Response
    {
        $user = Auth::require(['order_taker']);
        CommunicationService::acknowledgeMessages('counter', $user);
        CommunicationService::acknowledgeHandover($user);
        return $this->back($request, '/counter', 'Marked as read.');
    }


    // ---------- Shift, PIN and cash wallet top-up ----------

    public function shift(Request $request): Response
    {
        $user = Auth::require(['order_taker']);
        $shift = ShiftService::openShiftFor((int) $user['id']);
        $recent = array_values(array_filter(
            ShiftService::listShifts(null, 50),
            fn (array $row) => (int) $row['user_id'] === (int) $user['id']
        ));
        return $this->view('counter/shift', [
            'title' => 'Shift · Order Karo',
            'screenTitle' => 'Shift and PIN',
            'shift' => $shift,
            'totals' => $shift === null ? null : ShiftService::totals($shift),
            'recentShifts' => array_slice($recent, 0, 10),
            'hasPin' => PinService::hasPin($user),
            'pinLocked' => PinService::isLocked($user),
            'pinWindowValid' => PinService::windowValid($user),
            'cashToday' => PaymentService::cashTodayFor((int) $user['id']),
        ]);
    }

    public function openShift(Request $request): Response
    {
        $user = Auth::require(['order_taker']);
        $float = $request->input('opening_float_paisa') !== null && $request->input('opening_float_paisa') !== ''
            ? (int) $request->input('opening_float_paisa')
            : Money::toPaisa((string) $request->input('opening_float', '0'));
        $shift = ShiftService::open($user, $float);
        return $this->redirect('/counter/shift',
            'Shift #' . $shift['id'] . ' opened with a float of ' . money($float) . '. Cash can now be taken.');
    }

    public function closeShift(Request $request): Response
    {
        $user = Auth::require(['order_taker']);
        $counted = $request->input('counted_cash_paisa') !== null && $request->input('counted_cash_paisa') !== ''
            ? (int) $request->input('counted_cash_paisa')
            : Money::toPaisa((string) $request->input('counted_cash', ''));
        $shift = ShiftService::close($user, $counted, $request->input('note'));
        return $this->redirect('/counter/shift/report?shift_id=' . $shift['id'],
            'Shift #' . $shift['id'] . ' closed. Difference: ' . money($shift['difference_paisa']) . '.');
    }

    public function shiftReport(Request $request): Response
    {
        $user = Auth::require(['order_taker']);
        $shiftId = (int) $request->query('shift_id', 0);
        $shift = $shiftId > 0 ? ShiftService::byId($shiftId) : ShiftService::openShiftFor((int) $user['id']);
        if ($shift === null) {
            foreach (ShiftService::listShifts(null, 50) as $row) {
                if ((int) $row['user_id'] === (int) $user['id']) {
                    $shift = $row;
                    break;
                }
            }
        }
        if ($shift === null || (int) $shift['user_id'] !== (int) $user['id']) {
            return $this->redirect('/counter/shift', 'No shift to report on yet. Open a shift first.', 'info');
        }
        return $this->view('counter/shift-report', [
            'title' => 'Shift report #' . $shift['id'] . ' · Order Karo',
            'screenTitle' => 'Shift report',
            'shift' => $shift,
            'totals' => ShiftService::totals($shift),
            'takerName' => $user['full_name'],
        ]);
    }

    public function setPin(Request $request): Response
    {
        $user = Auth::require(['order_taker']);
        $pin = (string) $request->input('pin', '');
        $confirm = (string) $request->input('pin_confirmation', '');
        if ($confirm !== '' && $confirm !== $pin) {
            throw new DomainException('The two PIN entries do not match.');
        }
        $current = $request->input('current_pin');
        PinService::setPin($user, $pin, $current !== null && $current !== '' ? (string) $current : null);
        return $this->back($request, '/counter/shift', 'Your PIN was saved.');
    }

    /** Cash wallet top-up by student ID (open shift + PIN every time). */
    public function walletTopUp(Request $request): Response
    {
        $user = Auth::require(['order_taker']);
        $studentId = trim((string) $request->input('student_id', ''));
        $studentUserId = (int) $request->input('student_user_id', 0);
        if ($studentUserId <= 0 && $studentId !== '') {
            $student = Database::fetch(
                "SELECT id, full_name FROM users WHERE student_id = ? AND role = 'customer' AND is_active = TRUE",
                [$studentId]
            );
            if ($student === null) {
                throw new DomainException('No active student account with ID ' . $studentId . '.');
            }
            $studentUserId = (int) $student['id'];
        }
        if ($studentUserId <= 0) {
            throw new DomainException('Enter the student ID for the wallet top-up.');
        }
        $amount = $request->input('amount_paisa') !== null && $request->input('amount_paisa') !== ''
            ? (int) $request->input('amount_paisa')
            : Money::toPaisa((string) $request->input('amount', ''));
        WalletService::cashTopUp($user, $studentUserId, $amount, (string) $request->input('pin', ''));
        $message = 'Wallet topped up by ' . money($amount) . '. New balance: '
            . money(WalletService::balance($studentUserId)) . '.';
        if ($request->wantsJson()) {
            return $this->json(['ok' => true, 'balance_paisa' => WalletService::balance($studentUserId),
                'balance' => money(WalletService::balance($studentUserId))]);
        }
        return $this->back($request, '/counter/shift', $message);
    }

    // ---------- Order actions: refund, override, rush, tables ----------

    public function refund(Request $request, string $id): Response
    {
        $user = Auth::require(['order_taker']);
        $order = OrderService::byId((int) $id);
        $amount = null;
        if ($request->input('amount_paisa') !== null && $request->input('amount_paisa') !== '') {
            $amount = (int) $request->input('amount_paisa');
        } elseif ($request->input('amount') !== null && trim((string) $request->input('amount')) !== '') {
            $amount = Money::toPaisa((string) $request->input('amount'));
        }
        $itemIds = array_values(array_filter(array_map('intval', (array) $request->input('item_ids', []))));
        $refund = RefundService::issue(
            $order, $amount,
            (string) $request->input('method', $request->input('refund_method', 'wallet')),
            (string) $request->input('reason', ''),
            $user,
            $request->input('pin') !== null ? (string) $request->input('pin') : null,
            $itemIds
        );
        $message = $refund['status'] === 'pending_approval'
            ? 'Refund of ' . money($refund['amount_paisa']) . ' for order ' . $order['number']
                . ' is waiting for a second Admin to approve.'
            : 'Refund of ' . money($refund['amount_paisa']) . ' issued for order ' . $order['number'] . '.';
        if ($request->wantsJson()) {
            return $this->json(['ok' => true, 'refund' => $refund, 'message' => $message]);
        }
        return $this->back($request, '/counter', $message);
    }

    public function overrideCancel(Request $request, string $id): Response
    {
        $user = Auth::require(['order_taker']);
        $order = OrderService::byId((int) $id);
        $method = (string) $request->input('refund_method', $request->input('method', 'wallet'));
        if (!in_array($method, ['wallet', 'cash', 'original'], true)) {
            $method = 'wallet';
        }
        $order = OrderService::overrideCancel(
            $user, (string) $order['public_id'],
            (string) $request->input('reason', ''),
            $request->input('pin') !== null ? (string) $request->input('pin') : null,
            $method
        );
        if ($request->wantsJson()) {
            return $this->json(['ok' => true, 'order' => OrderService::present($order)]);
        }
        return $this->back($request, '/counter',
            'Order ' . $order['number'] . ' override-cancelled and refunded.');
    }

    public function rush(Request $request, string $id): Response
    {
        $user = Auth::require(['order_taker']);
        $order = OrderService::byId((int) $id);
        $rush = $request->input('rush') === null
            ? (int) ($order['is_rush'] ?? 0) !== 1
            : filter_var($request->input('rush'), FILTER_VALIDATE_BOOLEAN);
        $order = OrderService::setRush((int) $id, $rush, $user);
        if ($request->wantsJson()) {
            return $this->json(['ok' => true, 'order' => OrderService::present($order)]);
        }
        return $this->back($request, '/counter',
            'Order ' . $order['number'] . ($rush ? ' marked rush.' : ' rush removed.'));
    }

    public function moveTable(Request $request, string $id): Response
    {
        $user = Auth::require(['order_taker']);
        $order = OrderService::moveTable(
            (int) $id,
            (string) $request->input('table_number', ''),
            (string) $request->input('reason', ''),
            $user
        );
        if ($request->wantsJson()) {
            return $this->json(['ok' => true, 'order' => OrderService::present($order)]);
        }
        return $this->back($request, '/counter/tables',
            'Order ' . $order['number'] . ' moved to Table ' . $order['table_number'] . '.');
    }

    public function mergeTables(Request $request): Response
    {
        $user = Auth::require(['order_taker']);
        $from = (string) $request->input('from_table', '');
        $to = (string) $request->input('to_table', '');
        $moved = OrderService::mergeTables($from, $to, (string) $request->input('reason', ''), $user);
        if ($request->wantsJson()) {
            return $this->json(['ok' => true, 'orders_moved' => $moved]);
        }
        return $this->back($request, '/counter/tables',
            $moved . ' order' . ($moved === 1 ? '' : 's') . ' merged from Table ' . $from . ' onto Table ' . $to . '.');
    }

    /** Table board with active orders and totals (GET /counter/tables). */
    public function tables(Request $request): Response
    {
        Auth::require(['order_taker']);
        return $this->view('counter/tables', [
            'title' => 'Counter tables · Order Karo',
            'screenTitle' => 'Tables',
            'board' => OrderService::tableBoard(),
            'tables' => self::activeTables(),
        ]);
    }

    /** Printable receipt, 80mm or A4 (GET /counter/orders/{id}/receipt?format=). */
    public function receipt(Request $request, string $id): Response
    {
        Auth::require(['order_taker']);
        $order = OrderService::byId((int) $id);
        $receipt = ReceiptService::forOrder($order);
        if ($receipt === null && PaymentService::paidPayment((int) $order['id']) !== null) {
            $receipt = ReceiptService::generate($order);
        }
        if ($receipt === null) {
            return $this->redirect('/counter',
                'The receipt for order ' . $order['number'] . ' is generated when the order is confirmed.',
                'info');
        }
        $format = (string) $request->query('format', '80mm');
        if (!in_array($format, ['80mm', 'a4'], true)) {
            $format = '80mm';
        }
        return $this->view('counter/receipt', [
            'title' => 'Receipt ' . $receipt['number'],
            'receipt' => $receipt,
            'order' => $order,
            'format' => $format,
        ], 'plain');
    }

    // ---------- Offline counter ----------

    public function offline(Request $request): Response
    {
        $user = Auth::require(['order_taker']);
        $items = [];
        foreach (MenuService::catalog(true) as $category) {
            foreach ($category['items'] as $item) {
                $items[] = [
                    'id' => (int) $item['id'],
                    'name' => $item['name'],
                    'category_name' => $category['name'],
                    'price_paisa' => (int) $item['price_paisa'],
                    'sold_out' => (bool) $item['sold_out'],
                    'option_groups' => $item['option_groups'] ?? [],
                ];
            }
        }
        $shift = ShiftService::openShiftFor((int) $user['id']);
        return $this->view('counter/offline', [
            'title' => 'Offline counter · Order Karo',
            'screenTitle' => 'Offline counter',
            'menuItems' => $items,
            'tables' => self::activeTables(),
            'shift' => $shift,
            'shiftId' => $shift === null ? null : (int) $shift['id'],
        ]);
    }

    /** JSON sync of queued offline cash orders, in the order they were taken. */
    public function offlineSync(Request $request): Response
    {
        $user = Auth::require(['order_taker']);
        RateLimitService::apiCall((int) $user['id'], $request->ip());
        $orders = $request->input('orders', []);
        if (is_string($orders)) {
            $decoded = json_decode($orders, true);
            $orders = is_array($decoded) ? $decoded : [];
        }
        $results = OfflineSyncService::sync(
            $user, array_values((array) $orders),
            $request->input('device_id') !== null ? (string) $request->input('device_id') : null
        );
        return $this->json(['ok' => true, 'results' => $results]);
    }

    // ---------- Helpers ----------

    private static function activeTables(): array
    {
        return Database::fetchAll(
            'SELECT t.number, a.name AS area_name FROM cafe_tables t
             LEFT JOIN table_areas a ON a.id = t.area_id
             WHERE t.is_active = TRUE ORDER BY a.sort_order, a.name, t.number'
        );
    }

    /** Combos with category choice items resolved for the counter builder. */
    private static function counterCombos(): array
    {
        $byCategory = [];
        foreach (MenuService::catalog(true) as $category) {
            $byCategory[(int) $category['id']] = $category['items'];
        }
        $combos = PromoService::combos();
        foreach ($combos as &$combo) {
            foreach ($combo['components'] as &$component) {
                $component['choice_items'] = empty($component['category_id'])
                    ? []
                    : ($byCategory[(int) $component['category_id']] ?? []);
            }
            unset($component);
        }
        unset($combo);
        return $combos;
    }

    private static function pricingOf(array $order): array
    {
        return [
            'subtotal_paisa' => (int) $order['subtotal_paisa'],
            'happy_hour_discount_paisa' => (int) ($order['happy_hour_discount_paisa'] ?? 0),
            'account_discount_paisa' => (int) ($order['account_discount_paisa'] ?? 0),
            'promo_discount_paisa' => (int) ($order['promo_discount_paisa'] ?? 0),
            'loyalty_discount_paisa' => (int) ($order['loyalty_discount_paisa'] ?? 0),
            'discount_paisa' => (int) $order['discount_paisa'],
            'tax_paisa' => (int) $order['tax_paisa'],
            'total_paisa' => (int) $order['total_paisa'],
            'total' => money($order['total_paisa']),
        ];
    }


    private static function linesFromRequest(Request $request): array
    {
        $lines = $request->input('items', $request->input('lines', []));
        if (is_string($lines)) {
            $decoded = json_decode($lines, true);
            $lines = is_array($decoded) ? $decoded : [];
        }
        $clean = [];
        foreach ((array) $lines as $line) {
            if (!is_array($line)) {
                continue;
            }
            if ((int) ($line['menu_item_id'] ?? 0) <= 0 && (int) ($line['combo_id'] ?? 0) <= 0) {
                continue;
            }
            $choices = [];
            foreach ((array) ($line['choices'] ?? []) as $categoryId => $itemIds) {
                $choices[(int) $categoryId] = array_values(array_filter(array_map('intval', (array) $itemIds)));
            }
            $line['choices'] = $choices;
            $line['option_ids'] = array_values(array_filter(array_map('intval', (array) ($line['option_ids'] ?? []))));
            $clean[] = $line;
        }
        return $clean;
    }

    private static function presentItem(array $item): array
    {
        return [
            'id' => (int) $item['id'],
            'name' => $item['name'],
            'category_name' => $item['category_name'] ?? null,
            'price_paisa' => (int) $item['price_paisa'],
            'price' => money($item['price_paisa']),
            'source' => $item['fulfilment_source'],
            'is_counter_shelf' => (bool) ($item['is_counter_shelf'] ?? false),
            'barcode' => $item['barcode'] ?? null,
            'sold_out' => MenuService::isSoldOut($item),
            'manual_sold_out' => (int) ($item['manual_sold_out'] ?? 0) === 1,
            'auto_sold_out' => (int) ($item['auto_sold_out'] ?? 0) === 1,
            'tags' => array_map(fn (array $t) => $t['name'], $item['tags'] ?? []),
            'option_groups' => $item['option_groups'] ?? [],
        ];
    }

    private static function presentCatalog(array $catalog): array
    {
        return array_map(fn (array $category) => [
            'id' => $category['id'],
            'name' => $category['name'],
            'items' => array_map(fn (array $i) => self::presentItem($i), $category['items']),
        ], $catalog);
    }
}
