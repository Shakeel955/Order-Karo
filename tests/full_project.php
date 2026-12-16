<?php
declare(strict_types=1);

/**
 * Order Karo full-project (Phase 2-5) automated tests.
 *
 * This file is NOT a standalone suite. tests/run.php owns the test-database
 * rebuild, seeding, the check()/expectDomain()/section()/http()/signInAs()
 * helpers and the final summary. The coordinator includes this file once
 * (require_once) after the Phase 1 checks and then calls:
 *
 *     run_full_project_tests();
 *
 * immediately before the summary in tests/run.php (after the backup/restore
 * section is fine and keeps every Phase 1 check untouched). All money is
 * paisa. Fixtures use a per-run unique suffix, fresh users/items/orders per
 * group, and settings/payment-method/locale changes are restored after each
 * phase. HTTP permission checks only run for routes that actually exist in
 * app/routes.php, so they switch themselves on when the Phase 2-5 routes
 * land and never fail for a missing route.
 */

use App\Core\Auth;
use App\Core\Clock;
use App\Core\Database;
use App\Core\DomainException;
use App\Core\HttpException;
use App\Core\I18n;
use App\Core\Settings;
use App\Services\ApprovalService;
use App\Services\CartService;
use App\Services\ExpenseService;
use App\Services\ExportService;
use App\Services\FeedbackService;
use App\Services\GroupOrderService;
use App\Services\InsightService;
use App\Services\LoyaltyService;
use App\Services\MenuService;
use App\Services\NotificationService;
use App\Services\OfflineSyncService;
use App\Services\OrderService;
use App\Services\PaymentService;
use App\Services\PinService;
use App\Services\PricingService;
use App\Services\PromoService;
use App\Services\PurchasingService;
use App\Services\QrCode;
use App\Services\RateLimitService;
use App\Services\ReceiptService;
use App\Services\RefundService;
use App\Services\ReportService;
use App\Services\ShiftService;
use App\Services\StockService;
use App\Services\TableService;
use App\Services\WalletService;

if (realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) {
    fwrite(STDERR, "tests/full_project.php must be included from tests/run.php; "
        . "run `php tests/run.php` instead.\n");
    exit(1);
}

// ---------- Fixture helpers (fp_ prefix: no clash with tests/run.php) ----------

function fp_suffix(): string
{
    return (string) ($GLOBALS['fp_suffix'] ?? 'x');
}

function fp_unique(string $label): string
{
    $GLOBALS['fp_counter'] = (int) ($GLOBALS['fp_counter'] ?? 0) + 1;
    return 'FP ' . $label . ' ' . fp_suffix() . '-' . $GLOBALS['fp_counter'];
}

function fp_admin(): array
{
    return $GLOBALS['fp_admin'];
}

function fp_kitchen(): array
{
    return $GLOBALS['fp_kitchen'];
}

function fp_sign_in(array $user): void
{
    if (function_exists('signInAs')) {
        signInAs($user);
    } else {
        Auth::login($user);
    }
}

function fp_user(string $role, string $label, array $extra = []): array
{
    $GLOBALS['fp_counter'] = (int) ($GLOBALS['fp_counter'] ?? 0) + 1;
    $n = $GLOBALS['fp_counter'];
    $GLOBALS['fp_password_hash'] ??= password_hash('FullProject2026', PASSWORD_DEFAULT);
    $fields = [
        'role' => $role,
        'full_name' => 'FP ' . $label . ' ' . fp_suffix() . '-' . $n,
        'password_hash' => $GLOBALS['fp_password_hash'],
        'created_at' => now_utc(),
        'updated_at' => now_utc(),
    ];
    if ($role === 'customer') {
        $fields['student_id'] = 'FP' . fp_suffix() . '-' . $n;
        $fields['class_name'] = 'FP Class';
    } else {
        $fields['username'] = 'fp' . fp_suffix() . $n;
    }
    $id = Database::insert('users', $fields + $extra);
    return Database::fetch('SELECT * FROM users WHERE id = ?', [$id]);
}

function fp_customer(string $label = 'Customer'): array
{
    return fp_user('customer', $label);
}

function fp_taker(string $pin = '2468', string $label = 'Taker'): array
{
    $taker = fp_user('order_taker', $label);
    if ($pin !== '') {
        PinService::setPin($taker, $pin);
        $taker = Database::fetch('SELECT * FROM users WHERE id = ?', [(int) $taker['id']]);
    }
    return $taker;
}

function fp_category(?string $label = null): int
{
    return MenuService::saveCategory(['name' => fp_unique($label ?? 'Category')]);
}

/** Creates a fresh menu item. $priceRupees is whole rupees; returns item id. */
function fp_item(string $label, int $priceRupees, array $opts = []): int
{
    return MenuService::saveItem([
        'category_id' => $opts['category_id'] ?? $GLOBALS['fp_category_id'],
        'name' => fp_unique($label),
        'description' => $opts['description'] ?? 'Full-project test item.',
        'price' => (string) $priceRupees,
        'fulfilment_source' => $opts['source'] ?? 'kitchen',
        'stock_item_id' => $opts['stock_item_id'] ?? null,
        'name_ur' => $opts['name_ur'] ?? null,
        'description_ur' => $opts['description_ur'] ?? null,
        'option_group_ids' => $opts['option_group_ids'] ?? [],
        'is_counter_shelf' => !empty($opts['shelf']) ? 1 : 0,
    ]);
}

function fp_item_row(int $id): array
{
    return Database::fetch('SELECT * FROM menu_items WHERE id = ?', [$id]);
}

function fp_stock(string $label, float $opening, float $threshold = 1, bool $perishable = false, string $unit = 'piece'): int
{
    return StockService::saveItem([
        'name' => fp_unique($label),
        'unit' => $unit,
        'low_threshold' => $threshold,
        'is_perishable' => $perishable,
        'opening_quantity' => $opening,
    ], null, fp_admin());
}

/** Fresh option group + one option; returns [group_id, option_id]. */
function fp_option(string $label, int $addOnRupees = 0): array
{
    $groupId = MenuService::saveGroup([
        'name' => fp_unique($label . ' group'),
        'selection' => 'multiple',
        'is_required' => 0,
    ]);
    $optionId = MenuService::saveOption([
        'name' => fp_unique($label),
        'price_add_on' => (string) $addOnRupees,
    ], $groupId);
    return [$groupId, $optionId];
}

function fp_order(int $id): array
{
    return OrderService::byId($id);
}

function fp_callback(array $payment, string $status = 'paid', array $extra = []): array
{
    $payload = [
        'reference' => $payment['gateway_reference'],
        'status' => $status,
        'amount_paisa' => (int) $payment['amount_paisa'],
    ] + $extra;
    return PaymentService::handleGatewayCallback($payload, PaymentService::signCallback($payload));
}

/**
 * Customer cart order. Gateway methods are paid through the signed mock
 * callback unless $pay is false; wallet pays inside placeFromCart; cash is
 * left awaiting payment. Returns [order, payment].
 */
function fp_customer_order(
    array $customer,
    int $itemId,
    int $quantity = 1,
    string $method = 'card',
    array $placeOptions = [],
    array $optionIds = [],
    bool $pay = true
): array {
    CartService::empty((int) $customer['id']);
    CartService::add((int) $customer['id'], $itemId, $optionIds, $quantity);
    [$order, $payment] = OrderService::placeFromCart(
        $customer, 'counter', null, $method, null, $placeOptions
    );
    if ($pay && in_array($method, PaymentService::GATEWAY_METHODS, true)) {
        fp_callback($payment);
        $order = fp_order((int) $order['id']);
        $payment = PaymentService::paidPayment((int) $order['id']) ?? $payment;
    }
    return [$order, $payment];
}

/** Paid counter order (gateway), so no shift/PIN is needed to set it up. */
function fp_counter_paid(array $lines, ?string $studentId = null, ?string $tableNumber = null): array
{
    [$order] = OrderService::placeCounterOrder(
        $GLOBALS['fp_counter_taker'], $lines, 'FP walk-in', $studentId, $tableNumber, null
    );
    [, $payment] = PaymentService::retry($order, 'card');
    fp_callback($payment);
    return fp_order((int) $order['id']);
}

function fp_line(int $itemId, int $quantity = 1, array $optionIds = []): array
{
    return ['menu_item_id' => $itemId, 'option_ids' => $optionIds, 'quantity' => $quantity];
}

/** Moves every kitchen item to Ready; returns the fresh order. */
function fp_ready(int $orderId): array
{
    foreach (OrderService::detail(fp_order($orderId))['items'] as $item) {
        if ($item['status'] === 'pending') {
            OrderService::setItemStatus((int) $item['id'], 'preparing', fp_kitchen());
            OrderService::setItemStatus((int) $item['id'], 'ready', fp_kitchen());
        } elseif ($item['status'] === 'preparing') {
            OrderService::setItemStatus((int) $item['id'], 'ready', fp_kitchen());
        }
    }
    return fp_order($orderId);
}

function fp_complete(int $orderId): array
{
    $order = fp_ready($orderId);
    if ($order['status'] === 'ready') {
        $order = OrderService::complete($orderId, $GLOBALS['fp_counter_taker']);
    }
    return $order;
}

function fp_find(array $rows, string|int $key, mixed $value): ?array
{
    foreach ($rows as $row) {
        if ((string) ($row[$key] ?? '') === (string) $value) {
            return $row;
        }
    }
    return null;
}

function fp_settings(array $values): void
{
    Settings::setMany($values);
}

function fp_restore_environment(): void
{
    Settings::setMany($GLOBALS['fp_settings_snapshot'] ?? []);
    foreach (($GLOBALS['fp_methods_snapshot'] ?? []) as $code => $enabled) {
        if (PaymentService::methodEnabled($code) !== $enabled) {
            PaymentService::setMethodEnabled($code, $enabled, fp_admin());
        }
    }
    I18n::setLocale('en');
}

function fp_expect_429(string $name, callable $fn): void
{
    try {
        $fn();
        check($name, false, 'no exception was thrown');
    } catch (HttpException $e) {
        check($name, $e->status === 429, (string) $e->status . ' ' . $e->getMessage());
    } catch (Throwable $e) {
        check($name, false, get_class($e) . ': ' . $e->getMessage());
    }
}

/** True when app/routes.php registers this method + concrete path. */
function fp_route_exists(string $method, string $path): bool
{
    $GLOBALS['fp_routes'] ??= require BASE_PATH . '/app/routes.php';
    foreach ($GLOBALS['fp_routes'] as $route) {
        if (($route[0] ?? '') !== $method) {
            continue;
        }
        $pattern = preg_replace('/\{[^}]+\}/', '[^/]+', (string) $route[1]);
        if (preg_match('#^' . $pattern . '$#', $path) === 1) {
            return true;
        }
    }
    return false;
}

// ---------- Phase 2: stock, receipts, orders, pre-orders, QR, limits ----------

function fp_phase2(): void
{
    $admin = fp_admin();
    fp_sign_in($admin);
    fp_settings(['tax_rate_bp' => 0, 'student_discount_pct' => 0, 'staff_discount_pct' => 0]);

    section('Phase 2 — stock, recipes and sold-out');
    $stockId = fp_stock('Flour', 10, 2, false, 'kg');
    check('P2 stock opening balance is the ledger sum', StockService::balance($stockId) === 10000);
    [$groupId, $optionId] = fp_option('Extra flour', 10);
    $itemId = fp_item('Flour dish', 100, ['option_group_ids' => [$groupId]]);
    StockService::saveRecipe($itemId, [$stockId => 0.25], $admin);
    StockService::saveOptionIngredients($optionId, [$stockId => 0.05], $admin);
    check('P2 recipe is stored in milli-units',
        (int) StockService::recipeFor($itemId)[0]['quantity_milli'] === 250);
    check('P2 option ingredients are stored in milli-units',
        (int) StockService::optionIngredients($optionId)[0]['quantity_milli'] === 50);
    $need = StockService::requirementsForLines([
        ['menu_item_id' => $itemId, 'quantity' => 2, 'option_ids' => [$optionId]],
    ]);
    check('P2 requirements combine recipe + option ingredients', ($need[$stockId] ?? 0) === 600,
        json_encode($need));
    expectDomain('P2 recipe quantity of zero is refused',
        fn () => StockService::saveRecipe($itemId, [$stockId => 0], $admin), 'more than zero');
    expectDomain('P2 option ingredient quantity of zero is refused',
        fn () => StockService::saveOptionIngredients($optionId, [$stockId => 0], $admin), 'more than zero');
    $short = StockService::shortfalls([
        ['menu_item_id' => $itemId, 'quantity' => 100, 'option_ids' => []],
    ]);
    check('P2 shortfall reports needed vs on hand',
        count($short) === 1 && $short[0]['needed_milli'] === 25000 && $short[0]['on_hand_milli'] === 10000,
        json_encode($short));
    expectDomain('P2 assertCovered refuses an uncoverable order',
        fn () => StockService::assertCovered([
            ['menu_item_id' => $itemId, 'quantity' => 100, 'option_ids' => []],
        ]), 'Not enough');

    // Deduction exactly once, recipe + option together.
    $order = fp_counter_paid([fp_line($itemId, 2, [$optionId])]);
    check('P2 stock deducted on confirmation (recipe + option)',
        StockService::balance($stockId) === 9400, (string) StockService::balance($stockId));
    check('P2 second deduction for the same order is a no-op',
        StockService::deductForOrder($order, $admin) === false
        && StockService::balance($stockId) === 9400);
    check('P2 exactly one sale movement for the order',
        (int) Database::value(
            "SELECT COUNT(*) FROM stock_movements WHERE order_id = ? AND type = 'sale'",
            [(int) $order['id']]
        ) === 1);

    // Inventory-source items deduct their linked stock item, one unit each.
    $packStock = fp_stock('Pack stock', 3);
    $packItem = fp_item('Pack item', 40, ['source' => 'inventory', 'stock_item_id' => $packStock]);
    $packOrder = fp_counter_paid([fp_line($packItem, 2)]);
    check('P2 inventory item deducts one stock unit each', StockService::balance($packStock) === 1000);
    check('P2 inventory item is Ready on payment',
        OrderService::detail($packOrder)['items'][0]['status'] === 'ready');

    // Refusal at placement, customer and counter.
    $ordersBefore = (int) Database::value('SELECT COUNT(*) FROM orders');
    expectDomain('P2 counter order beyond stock is refused',
        fn () => OrderService::placeCounterOrder(
            $GLOBALS['fp_counter_taker'], [fp_line($itemId, 99)], 'FP walk-in', null, null, null
        ), 'Not enough');
    check('P2 refused counter order created nothing',
        (int) Database::value('SELECT COUNT(*) FROM orders') === $ordersBefore);
    $cartCustomer = fp_customer('Stock cart');
    CartService::add((int) $cartCustomer['id'], $itemId, [], 50);
    $problems = CartService::checkoutProblems((int) $cartCustomer['id']);
    check('P2 checkout flags a stock-short cart line',
        array_filter($problems, fn ($p) => $p['type'] === 'stock') !== [], json_encode($problems));
    expectDomain('P2 customer order beyond stock is refused at checkout',
        fn () => OrderService::placeFromCart($cartCustomer, 'counter', null, 'card', null),
        'Not enough stock');

    // Paid order with a shortfall: confirmed, flagged, never cancelled.
    $shortStock = fp_stock('Short stock', 1);
    $shortItem = fp_item('Short dish', 60);
    StockService::saveRecipe($shortItem, [$shortStock => 1], $admin);
    [$shortOrder] = OrderService::placeCounterOrder(
        $GLOBALS['fp_counter_taker'], [fp_line($shortItem)], 'FP walk-in', null, null, null
    );
    StockService::adjust($shortStock, -0.5, 'FP spillage before payment', $admin);
    [, $shortPayment] = PaymentService::retry($shortOrder, 'card');
    fp_callback($shortPayment);
    $shortOrder = fp_order((int) $shortOrder['id']);
    check('P2 paid shortfall order still confirms', $shortOrder['status'] === 'confirmed');
    check('P2 paid shortfall order is flagged stock problem', (int) $shortOrder['stock_problem'] === 1);
    check('P2 shortfall deduction is recorded in full', StockService::balance($shortStock) === -500);
    check('P2 stock problem notifies Admin',
        Database::exists(
            "SELECT 1 FROM notifications WHERE type = 'stock_problem' AND order_id = ?",
            [(int) $shortOrder['id']]
        ));

    // Automatic vs manual sold-out.
    $autoStock = fp_stock('Auto stock', 1);
    $autoItem = fp_item('Auto dish', 70);
    StockService::saveRecipe($autoItem, [$autoStock => 1], $admin);
    StockService::refreshAutoSoldOut();
    check('P2 item with enough stock is not auto sold out',
        (int) fp_item_row($autoItem)['auto_sold_out'] === 0);
    StockService::adjust($autoStock, -1, 'FP used up', $admin);
    check('P2 item auto-sells-out when an ingredient runs out',
        (int) fp_item_row($autoItem)['auto_sold_out'] === 1
        && MenuService::isSoldOut(MenuService::itemForSale($autoItem)));
    check('P2 auto sold-out is separate from the manual flag',
        (int) fp_item_row($autoItem)['manual_sold_out'] === 0);
    StockService::adjust($autoStock, 2, 'FP restocked', $admin);
    check('P2 auto sold-out clears itself when stock returns',
        (int) fp_item_row($autoItem)['auto_sold_out'] === 0);
    MenuService::setItemSoldOut($autoItem, true, 'FP kitchen');
    StockService::refreshAutoSoldOut();
    check('P2 manual sold-out survives a stock refresh',
        MenuService::isSoldOut(MenuService::itemForSale($autoItem)));
    MenuService::setItemSoldOut($autoItem, false, 'FP kitchen');
    check('P2 manual sold-out can be switched back on',
        !MenuService::isSoldOut(MenuService::itemForSale($autoItem)));

    // Adjustments need a reason; kitchen can flag running low.
    expectDomain('P2 stock adjustment without a reason is refused',
        fn () => StockService::adjust($stockId, 1, '  ', $admin), 'reason');
    expectDomain('P2 zero stock adjustment is refused',
        fn () => StockService::adjust($stockId, 0, 'FP nothing', $admin), 'cannot be zero');
    $movement = StockService::adjust($stockId, 1.5, 'FP stocktake correction', $admin);
    check('P2 adjustment records type, reason and balance after',
        $movement['type'] === 'adjustment'
        && $movement['reason'] === 'FP stocktake correction'
        && (int) $movement['balance_after_milli'] === 10900
        && StockService::balance($stockId) === 10900);
    $flagStock = fp_stock('Flag stock', 5);
    StockService::flagRunningLow($flagStock, fp_kitchen());
    StockService::flagRunningLow($flagStock, fp_kitchen());
    check('P2 kitchen running-low flag notifies Admin once per hour',
        (int) Database::value(
            "SELECT COUNT(*) FROM notifications WHERE type = 'running_low' AND title LIKE ?",
            ['%' . StockService::item($flagStock)['name'] . '%']
        ) === 1);

    section('Phase 2 — receipt, wait estimate, rush');
    $receiptCustomer = fp_customer('Receipt');
    $receiptItem = fp_item('Receipt dish', 120);
    [$receiptOrder] = fp_customer_order($receiptCustomer, $receiptItem, 2);
    $receipt = ReceiptService::forOrder($receiptOrder);
    check('P2 receipt is generated on confirmation', $receipt !== null);
    $again = ReceiptService::generate($receiptOrder);
    check('P2 receipt is generated exactly once',
        (int) Database::value('SELECT COUNT(*) FROM receipts WHERE order_id = ?', [(int) $receiptOrder['id']]) === 1
        && (int) $again['id'] === (int) $receipt['id']);
    check('P2 reopened receipt is identical', $again['snapshot'] === $receipt['snapshot']
        && $again['number'] === $receipt['number']);
    check('P2 receipt total equals the order total',
        (int) $receipt['data']['total_paisa'] === (int) $receiptOrder['total_paisa']
        && (int) $receipt['data']['total_paisa'] === 24000);
    check('P2 receipt lines sum to the subtotal',
        array_sum(array_column($receipt['data']['items'], 'line_total_paisa'))
            === (int) $receipt['data']['subtotal_paisa']);
    check('P2 receipt number carries the order number',
        str_starts_with((string) $receipt['number'], 'RCP-' . $receiptOrder['number'] . '-'));

    fp_settings(['base_wait_minutes' => 5, 'amber_after_minutes' => 5, 'red_after_minutes' => 10]);
    $wait = PricingService::estimatedWait();
    $ahead = (int) Database::value(
        "SELECT COUNT(*) FROM orders WHERE status IN ('confirmed', 'preparing')"
    );
    check('P2 wait estimate reports the orders ahead', $wait['orders_ahead'] === $ahead,
        json_encode($wait));
    check('P2 wait estimate is a five-minute range',
        $wait['max'] === $wait['min'] + 5 && $wait['min'] >= 5
        && str_contains($wait['label'], 'minutes'));
    check('P2 wait band is green under amber', OrderService::waitBand(0)['band'] === 'green');
    check('P2 wait band turns amber at the setting', OrderService::waitBand(5)['band'] === 'amber');
    check('P2 wait band turns red at the setting',
        OrderService::waitBand(10)['band'] === 'red'
        && str_contains(OrderService::waitBand(10)['label'], 'urgent'));

    $rushItem = fp_item('Rush dish', 50);
    $older = fp_counter_paid([fp_line($rushItem)]);
    $newer = fp_counter_paid([fp_line($rushItem)]);
    OrderService::setRush((int) $newer['id'], true, $GLOBALS['fp_counter_taker']);
    check('P2 rush flag is saved', (int) fp_order((int) $newer['id'])['is_rush'] === 1);
    $boardIds = array_map(fn ($d) => (int) $d['order']['id'], OrderService::kitchenBoard());
    check('P2 rush order sorts ahead of an older normal order',
        array_search((int) $newer['id'], $boardIds, true)
            < array_search((int) $older['id'], $boardIds, true));
    OrderService::setRush((int) $newer['id'], false, $GLOBALS['fp_counter_taker']);
    check('P2 rush flag can be removed', (int) fp_order((int) $newer['id'])['is_rush'] === 0);
    fp_complete((int) $older['id']);
    expectDomain('P2 a completed order cannot be marked rush',
        fn () => OrderService::setRush((int) $older['id'], true, $admin), 'cannot be marked rush');

    section('Phase 2 — favourites and reorder');
    $favCustomer = fp_customer('Favourite');
    $favItem = fp_item('Favourite dish', 90);
    check('P2 favourite toggles on',
        OrderService::toggleFavourite($favCustomer, $favItem) === true
        && in_array($favItem, OrderService::favouriteIds((int) $favCustomer['id']), true));
    check('P2 favourites list shows the item',
        fp_find(OrderService::favourites((int) $favCustomer['id']), 'id', $favItem) !== null);
    check('P2 favourite toggles off',
        OrderService::toggleFavourite($favCustomer, $favItem) === false
        && OrderService::favouriteIds((int) $favCustomer['id']) === []);
    $goneItem = fp_item('Gone dish', 30);
    MenuService::setItemActive($goneItem, false);
    expectDomain('P2 an unavailable item cannot be favourited',
        fn () => OrderService::toggleFavourite($favCustomer, $goneItem), 'not on the menu');

    $reorderCustomer = fp_customer('Reorder');
    $keepItem = fp_item('Reorder keep', 80);
    $skipItem = fp_item('Reorder skip', 60);
    CartService::add((int) $reorderCustomer['id'], $keepItem, [], 1);
    CartService::add((int) $reorderCustomer['id'], $skipItem, [], 1);
    [$reorderSource] = OrderService::placeFromCart($reorderCustomer, 'counter', null, 'cash', null);
    MenuService::setItemSoldOut($skipItem, true, 'FP kitchen');
    CartService::empty((int) $reorderCustomer['id']);
    [$added, $skipped] = OrderService::reorder($reorderCustomer, $reorderSource['public_id']);
    check('P2 reorder adds the available item', $added === 1);
    check('P2 reorder skips and names the unavailable item',
        $skipped === [fp_item_row($skipItem)['name']], json_encode($skipped));
    $cartNames = array_column(CartService::cart((int) $reorderCustomer['id'])['lines'], 'name');
    check('P2 reorder cart holds only the available item',
        $cartNames === [fp_item_row($keepItem)['name']], json_encode($cartNames));
    MenuService::setItemSoldOut($skipItem, false, 'FP kitchen');
    expectDomain('P2 reorder of another customer order is refused',
        fn () => OrderService::reorder($favCustomer, $reorderSource['public_id']), 'does not exist');

    section('Phase 2 — table move, merge and board totals');
    $suffix = fp_suffix();
    $tableA = 'FP' . $suffix . '-A';
    $tableB = 'FP' . $suffix . '-B';
    $tableC = 'FP' . $suffix . '-C';
    foreach ([$tableA, $tableB, $tableC] as $number) {
        TableService::saveTable(['number' => $number]);
    }
    $tableItem = fp_item('Table dish', 100);
    [$tableOrder1] = OrderService::placeCounterOrder(
        $GLOBALS['fp_counter_taker'], [fp_line($tableItem)], 'FP walk-in', null, $tableA, null
    );
    [$tableOrder2] = OrderService::placeCounterOrder(
        $GLOBALS['fp_counter_taker'], [fp_line($tableItem, 2)], 'FP walk-in', null, $tableB, null
    );
    expectDomain('P2 moving a table order needs a reason',
        fn () => OrderService::moveTable((int) $tableOrder1['id'], $tableB, ' ', $admin), 'reason');
    $moved = OrderService::moveTable((int) $tableOrder1['id'], $tableB, 'FP guests joined friends', $admin);
    check('P2 order moves to the new table', $moved['table_number'] === $tableB);
    expectDomain('P2 merging tables needs a reason',
        fn () => OrderService::mergeTables($tableB, $tableC, '', $admin), 'reason');
    $merged = OrderService::mergeTables($tableB, $tableC, 'FP one party', $admin);
    check('P2 merge moves every active order', $merged === 2, (string) $merged);
    check('P2 merged orders sit on the target table',
        fp_order((int) $tableOrder1['id'])['table_number'] === $tableC
        && fp_order((int) $tableOrder2['id'])['table_number'] === $tableC);
    $boardRow = fp_find(OrderService::tableBoard(), 'number', $tableC);
    check('P2 table board total is the sum of active orders',
        $boardRow !== null && (int) $boardRow['active_total_paisa'] === 30000
        && $boardRow['occupied'] === true && count($boardRow['orders']) === 2);
    $staffRow = fp_find(TableService::board(true), 'number', $tableC);
    check('P2 staff board shows the table total',
        $staffRow !== null && (int) $staffRow['total_paisa'] === 30000
        && (int) $staffRow['order_count'] === 2);
    $studentRow = fp_find(TableService::board(false), 'number', $tableC);
    check('P2 student board hides totals and payment state',
        $studentRow !== null && (int) $studentRow['total_paisa'] === 0
        && $studentRow['state'] === 'occupied' && $studentRow['status'] === null);
    $freeRow = fp_find(TableService::board(false), 'number', $tableA);
    check('P2 emptied table reads free for students',
        $freeRow !== null && $freeRow['state'] === 'free');

    section('Phase 2 — pre-orders');
    $opening = array_fill(0, 7, ['00:00', '23:59']);
    fp_settings([
        'opening_hours' => $opening,
        'preorder_min_minutes' => 20,
        'preorder_max_hours' => 24,
        'preorder_queue_minutes' => 15,
    ]);
    $local = static fn (string $when): string =>
        (new DateTime($when, new DateTimeZone('Asia/Karachi')))->format('Y-m-d\TH:i');
    expectDomain('P2 pre-order inside the lead time is refused',
        fn () => OrderService::validatePreorderTime($local('+5 minutes')), 'at least 20 minutes');
    expectDomain('P2 pre-order beyond the horizon is refused',
        fn () => OrderService::validatePreorderTime($local('+25 hours')), 'at most 24 hours');
    expectDomain('P2 pre-order with no valid time is refused',
        fn () => OrderService::validatePreorderTime('not-a-time'), 'valid pickup time');
    [$scheduledFor, $queueEntryAt] = OrderService::validatePreorderTime($local('+2 hours'));
    check('P2 queue entry is pickup minus the setting',
        strtotime($scheduledFor . ' UTC') - strtotime($queueEntryAt . ' UTC') === 15 * 60);

    $preStock = fp_stock('Preorder stock', 10);
    $preItem = fp_item('Preorder dish', 110);
    StockService::saveRecipe($preItem, [$preStock => 1], $admin);
    $preCustomer = fp_customer('Preorder');
    CartService::add((int) $preCustomer['id'], $preItem, [], 2);
    expectDomain('P2 cash pre-order is refused',
        fn () => OrderService::placeFromCart($preCustomer, 'counter', null, 'cash', null,
            ['scheduled_for' => $local('+2 hours')]),
        'Cash pre-orders are not allowed');
    [$preOrder, $prePayment] = OrderService::placeFromCart(
        $preCustomer, 'counter', null, 'card', null, ['scheduled_for' => $local('+2 hours')]
    );
    fp_callback($prePayment);
    $preOrder = fp_order((int) $preOrder['id']);
    check('P2 paid pre-order waits as Scheduled', $preOrder['status'] === 'scheduled'
        && (int) $preOrder['is_preorder'] === 1);
    check('P2 scheduled pre-order stays off the kitchen board',
        fp_find(array_map(fn ($d) => $d['order'], OrderService::kitchenBoard()),
            'id', $preOrder['id']) === null);
    check('P2 scheduled pre-order shows in the counter queue',
        fp_find(OrderService::counterQueue(), 'id', $preOrder['id']) !== null);
    check('P2 stock is not deducted before queue entry',
        StockService::balance($preStock) === 10000 && $preOrder['stock_deducted_at'] === null);
    check('P2 no receipt before queue entry', ReceiptService::forOrder($preOrder) === null);
    Database::update('orders', ['queue_entry_at' => Clock::addMinutes(-1)], ['id' => (int) $preOrder['id']]);
    $released = OrderService::releaseDuePreorders();
    $preOrder = fp_order((int) $preOrder['id']);
    check('P2 due pre-order is released to the kitchen',
        $released >= 1 && $preOrder['status'] === 'confirmed');
    check('P2 stock is deducted at queue entry', StockService::balance($preStock) === 8000);
    check('P2 receipt is generated at queue entry', ReceiptService::forOrder($preOrder) !== null);
    check('P2 releasing again releases nothing', OrderService::releaseDuePreorders() === 0);

    // Cancel a scheduled pre-order: full wallet refund, stock untouched.
    $cancelCustomer = fp_customer('Preorder cancel');
    CartService::add((int) $cancelCustomer['id'], $preItem, [], 1);
    [$cancelOrder, $cancelPayment] = OrderService::placeFromCart(
        $cancelCustomer, 'counter', null, 'card', null, ['scheduled_for' => $local('+3 hours')]
    );
    fp_callback($cancelPayment);
    $walletBefore = WalletService::balance((int) $cancelCustomer['id']);
    $cancelled = OrderService::cancelByCustomer($cancelCustomer, $cancelOrder['public_id']);
    check('P2 scheduled pre-order cancels to Refunded', $cancelled['status'] === 'refunded');
    check('P2 pre-order cancellation refunds in full to the wallet',
        WalletService::balance((int) $cancelCustomer['id']) === $walletBefore + 11000
        && RefundService::totalRefunded((int) $cancelOrder['id']) === 11000);
    check('P2 cancelled pre-order never touched stock', StockService::balance($preStock) === 8000);

    // Once queue entry time has passed it can no longer cancel online.
    $lateCustomer = fp_customer('Preorder late cancel');
    CartService::add((int) $lateCustomer['id'], $preItem, [], 1);
    [$lateOrder, $latePayment] = OrderService::placeFromCart(
        $lateCustomer, 'counter', null, 'card', null, ['scheduled_for' => $local('+3 hours')]
    );
    fp_callback($latePayment);
    Database::update('orders', ['queue_entry_at' => Clock::addMinutes(-1)], ['id' => (int) $lateOrder['id']]);
    expectDomain('P2 pre-order in the kitchen queue cannot cancel online',
        fn () => OrderService::cancelByCustomer($lateCustomer, $lateOrder['public_id']),
        'entered the kitchen queue');
    OrderService::releaseDuePreorders();
    check('P2 late pre-order still releases normally',
        fp_order((int) $lateOrder['id'])['status'] === 'confirmed');

    section('Phase 2 — QR table link');
    $payload = 'http://localhost/t/' . $tableA;
    $svg = QrCode::svg($payload);
    check('P2 QR output is an SVG document',
        str_contains($svg, '<svg') && str_contains($svg, '</svg>'));
    check('P2 QR SVG carries the table link payload',
        str_contains($svg, 'aria-label="' . $payload . '"'));
    $matrix = QrCode::matrix($payload);
    check('P2 QR matrix is square and at least version 1',
        count($matrix) >= 21 && count($matrix[0]) === count($matrix));
    check('P2 QR matrix is deterministic for the same payload',
        QrCode::matrix($payload) === $matrix);
    check('P2 QR matrix differs for another table',
        QrCode::matrix('http://localhost/t/' . $tableB) !== $matrix);

    section('Phase 2 — rate limits, blocked customers, notifications');
    fp_settings([
        'order_rate_limit_count' => 2,
        'order_rate_window_minutes' => 10,
        'max_awaiting_orders' => 10,
    ]);
    $rateCustomer = fp_customer('Rate limited');
    $rateItem = fp_item('Rate dish', 40);
    fp_customer_order($rateCustomer, $rateItem, 1, 'cash', [], [], false);
    fp_customer_order($rateCustomer, $rateItem, 1, 'cash', [], [], false);
    expectDomain('P2 order rate limit refuses the next order in the window',
        fn () => RateLimitService::assertCanPlaceOrder($rateCustomer), 'placed 2 orders');
    fp_settings(['order_rate_limit_count' => 100, 'max_awaiting_orders' => 1]);
    expectDomain('P2 awaiting-payment limit refuses another unpaid order',
        fn () => RateLimitService::assertCanPlaceOrder($rateCustomer), 'awaiting payment');
    $bucket = 'fp-test:' . fp_suffix();
    RateLimitService::hit($bucket, 2, 600);
    RateLimitService::hit($bucket, 2, 600);
    fp_expect_429('P2 generic rate limit answers 429 when the window is full',
        fn () => RateLimitService::hit($bucket, 2, 600));

    $blocked = fp_customer('Blocked');
    Database::update('users', [
        'order_blocked' => 1, 'order_block_reason' => 'FP repeated no-shows',
    ], ['id' => (int) $blocked['id']]);
    $blocked = Database::fetch('SELECT * FROM users WHERE id = ?', [(int) $blocked['id']]);
    expectDomain('P2 blocked customer cannot place orders, with the reason',
        fn () => RateLimitService::assertCanPlaceOrder($blocked), 'FP repeated no-shows');
    CartService::add((int) $blocked['id'], $rateItem, [], 1);
    expectDomain('P2 blocked customer is refused at checkout',
        fn () => OrderService::placeFromCart($blocked, 'counter', null, 'cash', null),
        'Ordering is blocked');

    $notifyCustomer = fp_customer('Notified');
    $notifyItem = fp_item('Notify dish', 65);
    [$notifyOrder] = fp_customer_order($notifyCustomer, $notifyItem);
    $unreadBefore = NotificationService::unreadCountForUser((int) $notifyCustomer['id']);
    fp_ready((int) $notifyOrder['id']);
    $readyNotes = array_filter(
        NotificationService::listForUser((int) $notifyCustomer['id']),
        fn ($n) => $n['type'] === 'order_ready' && (int) $n['order_id'] === (int) $notifyOrder['id']
    );
    check('P2 ready order notifies the customer exactly once', count($readyNotes) === 1);
    check('P2 ready notification is unread',
        NotificationService::unreadCountForUser((int) $notifyCustomer['id']) === $unreadBefore + 1);
    $noteId = (int) array_values($readyNotes)[0]['id'];
    NotificationService::markReadForUser($noteId, (int) $favCustomer['id']);
    check('P2 another customer cannot mark the notification read',
        NotificationService::unreadCountForUser((int) $notifyCustomer['id']) === $unreadBefore + 1);
    NotificationService::markReadForUser($noteId, (int) $notifyCustomer['id']);
    check('P2 marking read clears the unread count',
        NotificationService::unreadCountForUser((int) $notifyCustomer['id']) === $unreadBefore);
    $dedupeKey = 'fp-note:' . fp_suffix();
    $firstNote = NotificationService::notifyUser(
        (int) $notifyCustomer['id'], 'fp_test', 'FP hello', 'FP body', null, $dedupeKey
    );
    $secondNote = NotificationService::notifyUser(
        (int) $notifyCustomer['id'], 'fp_test', 'FP hello', 'FP body', null, $dedupeKey
    );
    check('P2 deduped notification is stored once', $firstNote !== null && $secondNote === null);
    $marked = NotificationService::markAllReadForUser((int) $notifyCustomer['id']);
    check('P2 mark-all-read clears every unread notification',
        $marked >= 1 && NotificationService::unreadCountForUser((int) $notifyCustomer['id']) === 0
        && NotificationService::listForUser((int) $notifyCustomer['id'], true) === []);
}

// ---------- Phase 3: wallet, refunds, approvals, shifts, PIN, finance ----------

function fp_phase3(): void
{
    $admin = fp_admin();
    fp_sign_in($admin);
    fp_settings([
        'wallet_topup_min_paisa' => 10000,
        'wallet_topup_max_paisa' => 500000,
        'approval_threshold_paisa' => 200000,
        'tax_rate_bp' => 0,
        'student_discount_pct' => 0,
        'staff_discount_pct' => 0,
    ]);

    section('Phase 3 — wallet top-ups, payment, statement, limits');
    $walletCustomer = fp_customer('Wallet');
    expectDomain('P3 top-up below the minimum is refused',
        fn () => WalletService::startOnlineTopUp($walletCustomer, 9999), 'between');
    expectDomain('P3 top-up above the maximum is refused',
        fn () => WalletService::startOnlineTopUp($walletCustomer, 500001), 'between');
    $topUp = WalletService::startOnlineTopUp($walletCustomer, 50000, 'card');
    check('P3 online top-up starts pending with no balance yet',
        $topUp['status'] === 'pending' && WalletService::balance((int) $walletCustomer['id']) === 0);
    fp_callback($topUp);
    check('P3 online top-up credits the wallet on callback',
        WalletService::balance((int) $walletCustomer['id']) === 50000);
    fp_callback($topUp);
    check('P3 repeated top-up callback adds exactly one entry',
        WalletService::balance((int) $walletCustomer['id']) === 50000
        && (int) Database::value(
            "SELECT COUNT(*) FROM wallet_transactions WHERE user_id = ? AND type = 'topup'",
            [(int) $walletCustomer['id']]
        ) === 1);

    $cashTaker = fp_taker('2468', 'Cash top-up taker');
    expectDomain('P3 cash top-up without an open shift is refused',
        fn () => WalletService::cashTopUp($cashTaker, (int) $walletCustomer['id'], 30000, '2468'),
        'Open your shift');
    $cashShift = ShiftService::open($cashTaker, 100000);
    expectDomain('P3 cash top-up with the wrong PIN is refused',
        fn () => WalletService::cashTopUp($cashTaker, (int) $walletCustomer['id'], 30000, '0000'),
        'PIN is not correct');
    $cashEntry = WalletService::cashTopUp($cashTaker, (int) $walletCustomer['id'], 30000, '2468');
    check('P3 cash top-up credits the wallet and records the shift',
        WalletService::balance((int) $walletCustomer['id']) === 80000
        && (int) $cashEntry['shift_id'] === (int) $cashShift['id']);
    $cashTotals = ShiftService::totals($cashShift);
    check('P3 cash top-up counts in expected cash',
        $cashTotals['cash_topups_paisa'] === 30000
        && $cashTotals['expected_cash_paisa'] === 130000);

    $walletItem = fp_item('Wallet dish', 100);
    [$walletOrder, $walletPayment] = fp_customer_order($walletCustomer, $walletItem, 1, 'wallet');
    check('P3 wallet payment confirms the order',
        $walletOrder['status'] === 'confirmed' && $walletPayment['method'] === 'wallet'
        && $walletPayment['status'] === 'paid');
    check('P3 wallet payment debits exactly the order total',
        WalletService::balance((int) $walletCustomer['id']) === 70000);

    $poorCustomer = fp_customer('Wallet short');
    WalletService::correct((int) $poorCustomer['id'], 10000, 'FP seed balance', $admin);
    $priceyItem = fp_item('Pricey dish', 150);
    CartService::add((int) $poorCustomer['id'], $priceyItem, [], 1);
    expectDomain('P3 wallet order beyond the balance is refused with the shortfall',
        fn () => OrderService::placeFromCart($poorCustomer, 'counter', null, 'wallet', null),
        'short by');
    check('P3 refused wallet order leaves the balance untouched',
        WalletService::balance((int) $poorCustomer['id']) === 10000);
    expectDomain('P3 wallet correction cannot take the balance below zero',
        fn () => WalletService::correct((int) $poorCustomer['id'], -10001, 'FP overdraw', $admin),
        'less than');
    check('P3 wallet balance never goes negative',
        WalletService::balance((int) $poorCustomer['id']) === 10000);
    expectDomain('P3 wallet correction needs a reason',
        fn () => WalletService::correct((int) $poorCustomer['id'], 100, ' ', $admin), 'reason');
    expectDomain('P3 wallet correction of zero is refused',
        fn () => WalletService::correct((int) $poorCustomer['id'], 0, 'FP zero', $admin), 'reason');

    $statementCustomer = fp_customer('Statement');
    WalletService::correct((int) $statementCustomer['id'], 50000, 'FP opening', $admin);
    WalletService::correct((int) $statementCustomer['id'], -10000, 'FP deduction', $admin);
    WalletService::correct((int) $statementCustomer['id'], 5000, 'FP goodwill', $admin);
    $statement = WalletService::statement((int) $statementCustomer['id']);
    check('P3 statement is newest first with running balances',
        array_map(fn ($r) => (int) $r['amount_paisa'], $statement) === [5000, -10000, 50000]
        && array_map(fn ($r) => (int) $r['balance_after_paisa'], $statement) === [45000, 40000, 50000]);
    check('P3 statement balance equals the ledger sum',
        WalletService::balance((int) $statementCustomer['id']) === 45000
        && (int) $statement[0]['balance_after_paisa'] === 45000);
    check('P3 correction entries record type and actor',
        $statement[0]['type'] === 'correction'
        && (int) $statement[0]['actor_user_id'] === (int) $admin['id']);

    section('Phase 3 — refunds');
    $refundItem = fp_item('Refund dish', 100);
    $refundCustomer = fp_customer('Refund');
    [$refundOrder] = fp_customer_order($refundCustomer, $refundItem);
    $partial = RefundService::issue($refundOrder, 3000, 'wallet', 'FP item missing', $admin);
    check('P3 partial wallet refund completes',
        $partial['status'] === 'completed'
        && WalletService::balance((int) $refundCustomer['id']) === 3000);
    check('P3 partial refund updates refunded totals without closing the order',
        RefundService::totalRefunded((int) $refundOrder['id']) === 3000
        && (int) fp_order((int) $refundOrder['id'])['refunded_paisa'] === 3000
        && fp_order((int) $refundOrder['id'])['status'] === 'confirmed');
    expectDomain('P3 refund beyond the amount paid is refused',
        fn () => RefundService::issue(fp_order((int) $refundOrder['id']), 7001, 'wallet', 'FP too much', $admin),
        'more than');
    RefundService::issue(fp_order((int) $refundOrder['id']), 7000, 'wallet', 'FP rest', $admin);
    check('P3 refunding the remainder refunds the order in full',
        RefundService::totalRefunded((int) $refundOrder['id']) === 10000
        && fp_order((int) $refundOrder['id'])['status'] === 'refunded'
        && WalletService::balance((int) $refundCustomer['id']) === 10000);
    expectDomain('P3 a further refund after a full refund is refused',
        fn () => RefundService::issue(fp_order((int) $refundOrder['id']), 1, 'wallet', 'FP extra', $admin),
        'more than');
    expectDomain('P3 refund without a reason is refused',
        fn () => RefundService::issue($refundOrder, 100, 'wallet', ' ', $admin), 'reason');

    // Item-level refund amount comes from the snapshot lines.
    $sideItem = fp_item('Refund side', 50);
    $itemCustomer = fp_customer('Item refund');
    CartService::add((int) $itemCustomer['id'], $refundItem, [], 1);
    CartService::add((int) $itemCustomer['id'], $sideItem, [], 1);
    [$itemOrder, $itemPayment] = OrderService::placeFromCart($itemCustomer, 'counter', null, 'card', null);
    fp_callback($itemPayment);
    $sideLine = fp_find(OrderService::detail(fp_order((int) $itemOrder['id']))['items'],
        'menu_item_id', $sideItem);
    $itemRefund = RefundService::issue(
        fp_order((int) $itemOrder['id']), null, 'wallet', 'FP side missing', $admin,
        null, [(int) $sideLine['id']]
    );
    check('P3 item refund refunds that line total',
        (int) $itemRefund['amount_paisa'] === 5000
        && WalletService::balance((int) $itemCustomer['id']) === 5000);

    // Ready orders: Admin only.
    $readyCustomer = fp_customer('Ready refund');
    [$readyOrder] = fp_customer_order($readyCustomer, $refundItem);
    fp_ready((int) $readyOrder['id']);
    $readyTaker = fp_taker('2468', 'Ready refund taker');
    expectDomain('P3 taker cannot refund a Ready order',
        fn () => RefundService::issue(fp_order((int) $readyOrder['id']), 1000, 'wallet',
            'FP taker try', $readyTaker, '2468'),
        'Admin only');
    $readyRefund = RefundService::issue(
        fp_order((int) $readyOrder['id']), 1000, 'wallet', 'FP admin goodwill', $admin
    );
    check('P3 admin can refund a Ready order', $readyRefund['status'] === 'completed');

    // Cash refunds: counter taker, open shift, PIN every time.
    $cashRefundCustomer = fp_customer('Cash refund');
    [$cashRefundOrder] = fp_customer_order($cashRefundCustomer, $refundItem);
    expectDomain('P3 admin cannot give a cash refund',
        fn () => RefundService::issue(fp_order((int) $cashRefundOrder['id']), 2000, 'cash',
            'FP admin cash', $admin),
        'Order Taker');
    $refundTaker = fp_taker('2468', 'Cash refund taker');
    expectDomain('P3 cash refund without an open shift is refused',
        fn () => RefundService::issue(fp_order((int) $cashRefundOrder['id']), 2000, 'cash',
            'FP no shift', $refundTaker, '2468'),
        'Open your shift');
    $refundShift = ShiftService::open($refundTaker, 50000);
    expectDomain('P3 cash refund with the wrong PIN is refused',
        fn () => RefundService::issue(fp_order((int) $cashRefundOrder['id']), 2000, 'cash',
            'FP wrong pin', $refundTaker, '0000'),
        'PIN is not correct');
    $cashRefund = RefundService::issue(
        fp_order((int) $cashRefundOrder['id']), 2000, 'cash', 'FP cash back', $refundTaker, '2468'
    );
    check('P3 cash refund completes against the open shift',
        $cashRefund['status'] === 'completed'
        && (int) $cashRefund['shift_id'] === (int) $refundShift['id']);
    $refundTotals = ShiftService::totals($refundShift);
    check('P3 cash refund lowers expected cash',
        $refundTotals['cash_refunds_paisa'] === 2000
        && $refundTotals['expected_cash_paisa'] === 48000);

    // Original-method refund reverses through the gateway, not the wallet.
    $originalCustomer = fp_customer('Original refund');
    [$originalOrder] = fp_customer_order($originalCustomer, $refundItem);
    $originalRefund = RefundService::issue(
        fp_order((int) $originalOrder['id']), 4000, 'original', 'FP back to card', $admin
    );
    check('P3 original-method refund completes without touching the wallet',
        $originalRefund['status'] === 'completed'
        && WalletService::balance((int) $originalCustomer['id']) === 0);
    check('P3 original-method refund records a gateway reversal',
        Database::exists(
            "SELECT 1 FROM payment_events WHERE event_type = 'refund_reversal'
             AND payment_id = (SELECT id FROM payments WHERE order_id = ? AND status = 'paid')",
            [(int) $originalOrder['id']]
        ));

    // Cancellation flows: stock return before Preparing, wastage after.
    $cancelStock = fp_stock('Cancel stock', 10);
    $cancelItem = fp_item('Cancel dish', 90);
    StockService::saveRecipe($cancelItem, [$cancelStock => 1], $admin);
    $cancelCustomer = fp_customer('Cancel confirmed');
    [$cancelOrder] = fp_customer_order($cancelCustomer, $cancelItem, 2);
    check('P3 confirmed order deducted stock before cancel', StockService::balance($cancelStock) === 8000);
    $cancelledOrder = OrderService::cancelByCustomer($cancelCustomer, $cancelOrder['public_id']);
    check('P3 cancelling a confirmed order refunds to the wallet',
        $cancelledOrder['status'] === 'refunded'
        && WalletService::balance((int) $cancelCustomer['id']) === 18000);
    check('P3 cancelling before Preparing returns the stock',
        StockService::balance($cancelStock) === 10000);

    $overrideCustomer = fp_customer('Override cancel');
    [$overrideOrder] = fp_customer_order($overrideCustomer, $cancelItem, 1);
    $overrideItem = OrderService::detail(fp_order((int) $overrideOrder['id']))['items'][0];
    OrderService::setItemStatus((int) $overrideItem['id'], 'preparing', fp_kitchen());
    expectDomain('P3 customer cannot cancel a Preparing order',
        fn () => OrderService::cancelByCustomer($overrideCustomer, $overrideOrder['public_id']),
        'can no longer be cancelled');
    $overrideTaker = fp_taker('2468', 'Override taker');
    expectDomain('P3 override cancel with the wrong PIN is refused',
        fn () => OrderService::overrideCancel($overrideTaker, $overrideOrder['public_id'],
            'FP customer left', '0000'),
        'PIN is not correct');
    $overridden = OrderService::overrideCancel(
        $overrideTaker, $overrideOrder['public_id'], 'FP customer left', '2468'
    );
    check('P3 override cancel refunds the Preparing order',
        $overridden['status'] === 'refunded'
        && WalletService::balance((int) $overrideCustomer['id']) === 9000);
    check('P3 prepared stock stays deducted as wastage',
        StockService::balance($cancelStock) === 9000
        && Database::exists(
            "SELECT 1 FROM stock_movements WHERE order_id = ? AND type = 'wastage'",
            [(int) $overrideOrder['id']]
        ));

    section('Phase 3 — approvals: refund, manual confirmation, price change');
    fp_settings(['approval_threshold_paisa' => 5000]);
    $admin2 = fp_user('admin', 'Second admin');
    $bigItem = fp_item('Big dish', 200);
    $approvalCustomer = fp_customer('Approval refund');
    [$approvalOrder] = fp_customer_order($approvalCustomer, $bigItem);
    $heldRefund = RefundService::issue(
        fp_order((int) $approvalOrder['id']), 10000, 'wallet', 'FP big refund', $admin
    );
    check('P3 refund above the threshold waits for approval',
        $heldRefund['status'] === 'pending_approval'
        && WalletService::balance((int) $approvalCustomer['id']) === 0);
    $refundApproval = Database::fetch(
        "SELECT * FROM approvals WHERE type = 'refund' AND order_id = ? AND status = 'waiting'",
        [(int) $approvalOrder['id']]
    );
    check('P3 held refund is in the approval queue', $refundApproval !== null
        && (int) $refundApproval['amount_paisa'] === 10000);
    expectDomain('P3 requester cannot approve their own refund',
        fn () => ApprovalService::approve((int) $refundApproval['id'], $admin), 'your own request');
    $approved = ApprovalService::approve((int) $refundApproval['id'], $admin2, 'FP checked');
    check('P3 second admin approval executes the refund',
        $approved['status'] === 'approved'
        && (int) $approved['decided_by_user_id'] === (int) $admin2['id']
        && WalletService::balance((int) $approvalCustomer['id']) === 10000
        && RefundService::totalRefunded((int) $approvalOrder['id']) === 10000);

    $rejectCustomer = fp_customer('Rejected refund');
    [$rejectOrder] = fp_customer_order($rejectCustomer, $bigItem);
    $rejectedRefund = RefundService::issue(
        fp_order((int) $rejectOrder['id']), 10000, 'wallet', 'FP doubtful refund', $admin
    );
    $rejectApproval = Database::fetch(
        "SELECT * FROM approvals WHERE type = 'refund' AND order_id = ? AND status = 'waiting'",
        [(int) $rejectOrder['id']]
    );
    expectDomain('P3 rejecting an approval needs a note',
        fn () => ApprovalService::reject((int) $rejectApproval['id'], $admin2, ' '), 'note');
    $rejected = ApprovalService::reject((int) $rejectApproval['id'], $admin2, 'FP not justified');
    check('P3 rejected refund never reaches the wallet',
        $rejected['status'] === 'rejected'
        && Database::value('SELECT status FROM refunds WHERE id = ?', [(int) $rejectedRefund['id']]) === 'rejected'
        && WalletService::balance((int) $rejectCustomer['id']) === 0);

    // Manual confirmation above the threshold.
    $manualCustomer = fp_customer('Manual approval');
    CartService::add((int) $manualCustomer['id'], $bigItem, [], 1);
    [$manualOrder] = OrderService::placeFromCart($manualCustomer, 'counter', null, 'bank_transfer', null);
    expectDomain('P3 manual confirmation above the threshold is held',
        fn () => PaymentService::confirmManually($manualOrder['public_id'], $admin, 'FP transfer seen'),
        'second Admin');
    check('P3 held manual confirmation leaves the order awaiting payment',
        fp_order((int) $manualOrder['id'])['status'] === 'awaiting_payment');
    $manualApproval = Database::fetch(
        "SELECT * FROM approvals WHERE type = 'manual_confirmation' AND order_id = ? AND status = 'waiting'",
        [(int) $manualOrder['id']]
    );
    check('P3 held manual confirmation is in the approval queue', $manualApproval !== null);
    expectDomain('P3 requester cannot approve their own manual confirmation',
        fn () => ApprovalService::approve((int) $manualApproval['id'], $admin), 'your own request');
    ApprovalService::approve((int) $manualApproval['id'], $admin2);
    $manualOrder = fp_order((int) $manualOrder['id']);
    $manualPayment = PaymentService::paidPayment((int) $manualOrder['id']);
    check('P3 approved manual confirmation confirms and flags the order',
        $manualOrder['status'] === 'confirmed'
        && (int) $manualOrder['manual_confirmation'] === 1
        && $manualPayment['confirmation_type'] === 'manual'
        && (int) $manualPayment['confirmed_by_user_id'] === (int) $admin2['id']);

    // Price change: the trigger holds the change; approval applies it.
    fp_settings(['price_change_approval_pct' => 20]);
    $priceItem = fp_item('Price dish', 100);
    fp_sign_in($admin);
    expectDomain('P3 price change above the percentage is held',
        fn () => MenuService::saveItem([
            'category_id' => $GLOBALS['fp_category_id'],
            'name' => fp_item_row($priceItem)['name'],
            'price' => '150', 'fulfilment_source' => 'kitchen',
        ], $priceItem),
        'waiting for a second Admin');
    check('P3 held price change changes nothing yet',
        (int) fp_item_row($priceItem)['price_paisa'] === 10000);
    $priceApproval = Database::fetch(
        "SELECT * FROM approvals WHERE type = 'price_change' AND status = 'waiting'
          AND payload LIKE ? ORDER BY id DESC LIMIT 1",
        ['%"menu_item_id":' . $priceItem . '%']
    );
    check('P3 held price change is in the approval queue', $priceApproval !== null
        && (int) $priceApproval['amount_paisa'] === 5000);
    expectDomain('P3 requester cannot approve their own price change',
        fn () => ApprovalService::approve((int) $priceApproval['id'], $admin), 'your own request');
    ApprovalService::approve((int) $priceApproval['id'], $admin2);
    check('P3 approved price change applies', (int) fp_item_row($priceItem)['price_paisa'] === 15000);
    fp_sign_in($admin);
    MenuService::saveItem([
        'category_id' => $GLOBALS['fp_category_id'],
        'name' => fp_item_row($priceItem)['name'],
        'price' => '160', 'fulfilment_source' => 'kitchen',
    ], $priceItem);
    check('P3 small price change applies without approval',
        (int) fp_item_row($priceItem)['price_paisa'] === 16000);
    fp_settings(['approval_threshold_paisa' => 200000]);

    section('Phase 3 — shifts and PIN');
    $shiftTaker = fp_taker('2468', 'Shift taker');
    expectDomain('P3 cash without an open shift is refused',
        fn () => ShiftService::requireOpenShift($shiftTaker), 'Open your shift');
    $shift = ShiftService::open($shiftTaker, 50000);
    check('P3 shift opens with its float',
        $shift['status'] === 'open' && (int) $shift['opening_float_paisa'] === 50000
        && ShiftService::totals($shift)['expected_cash_paisa'] === 50000);
    expectDomain('P3 a second open shift for the same taker is refused',
        fn () => ShiftService::open($shiftTaker, 10000), 'already have an open shift');
    $shiftItem = fp_item('Shift dish', 100);
    [$shiftOrder] = OrderService::placeCounterOrder(
        $shiftTaker, [fp_line($shiftItem)], 'FP walk-in', null, null, null
    );
    $cashPayment = PaymentService::takeCash((int) $shiftOrder['id'], $shiftTaker, 15000, '2468');
    check('P3 cash is taken during the shift with change due',
        (int) $cashPayment['change_due_paisa'] === 5000
        && (int) $cashPayment['shift_id'] === (int) $shift['id']);
    $shiftTotals = ShiftService::totals($shift);
    check('P3 expected cash is float plus cash payments',
        $shiftTotals['cash_payments_paisa'] === 10000
        && $shiftTotals['expected_cash_paisa'] === 60000
        && $shiftTotals['order_count'] === 1);
    fp_settings(['shift_difference_threshold_paisa' => 20000]);
    expectDomain('P3 closing far short without a note is refused',
        fn () => ShiftService::close($shiftTaker, 30000), 'needs a note');
    check('P3 refused close leaves the shift open',
        ShiftService::openShiftFor((int) $shiftTaker['id']) !== null);
    $closed = ShiftService::close($shiftTaker, 30000, 'FP counted twice, short');
    check('P3 close records expected, counted, difference and flag',
        $closed['status'] === 'closed'
        && (int) $closed['expected_cash_paisa'] === 60000
        && (int) $closed['counted_cash_paisa'] === 30000
        && (int) $closed['difference_paisa'] === -30000
        && (int) $closed['flagged'] === 1);
    expectDomain('P3 a closed shift cannot be force-closed again',
        fn () => ShiftService::forceClose((int) $shift['id'], $admin, 'FP again'), 'already closed');

    $forceTaker = fp_taker('2468', 'Force close taker');
    $forceShift = ShiftService::open($forceTaker, 20000);
    expectDomain('P3 force-close needs a reason',
        fn () => ShiftService::forceClose((int) $forceShift['id'], $admin, ' '), 'reason');
    $forced = ShiftService::forceClose((int) $forceShift['id'], $admin, 'FP taker went home');
    check('P3 admin force-close records status and reason',
        $forced['status'] === 'force_closed' && $forced['force_reason'] === 'FP taker went home'
        && (int) $forced['expected_cash_paisa'] === 20000);

    $longTaker = fp_taker('2468', 'Long shift taker');
    $longShift = ShiftService::open($longTaker, 10000);
    Database::update('shifts', ['opened_at' => Clock::addSeconds(-13 * 3600)],
        ['id' => (int) $longShift['id']]);
    check('P3 shift open over 12 hours raises an alert', ShiftService::alertLongShifts() >= 1);
    check('P3 long-shift alert notifies Admin once',
        (int) Database::value(
            "SELECT COUNT(*) FROM notifications WHERE type = 'shift_long' AND dedupe_key = ?",
            ['shift-long:' . $longShift['id']]
        ) === 1 && ShiftService::alertLongShifts() === 0);
    ShiftService::forceClose((int) $longShift['id'], $admin, 'FP long shift cleanup');

    $pinTaker = fp_user('order_taker', 'PIN taker');
    check('P3 new taker has no PIN', PinService::hasPin($pinTaker) === false);
    expectDomain('P3 PIN must be 4 to 6 digits',
        fn () => PinService::setPin($pinTaker, '12a4'), '4 to 6 digits');
    PinService::setPin($pinTaker, '1357');
    check('P3 PIN can be set', PinService::hasPin($pinTaker) === true);
    for ($i = 0; $i < 4; $i++) {
        try {
            PinService::verify($pinTaker, '9999');
        } catch (DomainException) {
        }
    }
    expectDomain('P3 fifth wrong PIN locks PIN entry',
        fn () => PinService::verify($pinTaker, '9999'), 'PIN is not correct');
    check('P3 PIN is locked after five failures', PinService::isLocked($pinTaker) === true);
    expectDomain('P3 even the correct PIN is refused while locked',
        fn () => PinService::verify($pinTaker, '1357'), 'locked');
    check('P3 PIN lock alerts Admin',
        Database::exists(
            "SELECT 1 FROM notifications WHERE type = 'pin_locked' AND title LIKE ?",
            ['%' . $pinTaker['full_name'] . '%']
        ));
    PinService::resetPin((int) $pinTaker['id'], $admin);
    check('P3 admin PIN reset clears the PIN and the lock',
        PinService::hasPin($pinTaker) === false && PinService::isLocked($pinTaker) === false);
    PinService::setPin($pinTaker, '2468');
    fp_settings(['pin_window_minutes' => 5]);
    PinService::verify($pinTaker, '2468');
    check('P3 verified PIN opens the cash window', PinService::windowValid($pinTaker) === true);
    PinService::verifyForCash($pinTaker, null);
    check('P3 cash acceptance inside the window needs no PIN again',
        PinService::windowValid($pinTaker) === true);
    Database::update('users', ['pin_verified_until' => Clock::addMinutes(-1)],
        ['id' => (int) $pinTaker['id']]);
    check('P3 expired PIN window is invalid', PinService::windowValid($pinTaker) === false);
    expectDomain('P3 cash acceptance after the window needs the PIN',
        fn () => PinService::verifyForCash($pinTaker, null), 'Enter your PIN');
    expectDomain('P3 changing a PIN needs the current PIN',
        fn () => PinService::setPin($pinTaker, '9753'), 'current PIN');
    PinService::setPin($pinTaker, '9753', '2468');
    PinService::verify($pinTaker, '9753');
    check('P3 PIN changed with the current PIN verifies', PinService::windowValid($pinTaker) === true);
}

function fp_phase3_finance(): void
{
    $admin = fp_admin();
    fp_sign_in($admin);
    $today = Clock::today();
    [$dayStart, $dayEnd] = Clock::dayRange($today);

    section('Phase 3 — reconciliation, day lock, online CSV');
    $recon = ReportService::reconciliation($today);
    $methodsTotal = array_sum(array_map(fn ($m) => (int) $m['expected_paisa'], $recon['methods']));
    $paidToday = (int) Database::value(
        "SELECT COALESCE(SUM(amount_paisa), 0) FROM payments
         WHERE status = 'paid' AND confirmed_at >= ? AND confirmed_at < ?",
        [$dayStart, $dayEnd]
    );
    check('P3 reconciliation method totals tie to paid payments',
        $methodsTotal === $paidToday, $methodsTotal . ' vs ' . $paidToday);
    check('P3 reconciliation online rows are gateway methods only',
        array_filter($recon['online'],
            fn ($r) => !in_array($r['method'], ['card', 'jazzcash', 'easypaisa'], true)) === []);
    $onlineTotal = array_sum(array_map(fn ($r) => (int) $r['amount_paisa'], $recon['online']));
    $csvLines = array_values(array_filter(array_map('trim',
        explode("\n", str_replace("\xEF\xBB\xBF", '', ReportService::onlineCsv($today))))));
    $csvTotal = str_getcsv((string) end($csvLines));
    check('P3 online CSV has a header and a TOTAL row',
        str_starts_with($csvLines[0], 'gateway_reference,method,order_number,amount_paisa')
        && $csvTotal[0] === 'TOTAL');
    check('P3 online CSV total equals the online rows', (int) $csvTotal[3] === $onlineTotal,
        $csvTotal[3] . ' vs ' . $onlineTotal);
    check('P3 today is not locked', $recon['locked'] === false);
    expectDomain('P3 today cannot be locked while still trading',
        fn () => ReportService::lockDay($today, $admin), 'Only a past day');
    $lockDate = gmdate('Y-m-d', strtotime('2000-01-01 +' . (hexdec(fp_suffix()) % 3000) . ' days'));
    $locked = ReportService::lockDay($lockDate, $admin, 'FP historic lock');
    check('P3 a past day can be locked with its totals snapshot',
        $locked['closing_date'] === $lockDate
        && ReportService::reconciliation($lockDate)['locked'] === true);
    expectDomain('P3 a locked day cannot be locked again',
        fn () => ReportService::lockDay($lockDate, $admin), 'already locked');
    expectDomain('P3 expenses cannot be added to a locked day',
        fn () => ExpenseService::save([
            'expense_date' => $lockDate, 'amount_paisa' => 1000,
            'category_id' => (int) ExpenseService::categories()[0]['id'],
        ], null, $admin),
        'locked');

    section('Phase 3 — expenses and profit');
    $categoryNames = array_column(ExpenseService::categories(), 'name');
    check('P3 default expense categories exist',
        array_diff(ExpenseService::DEFAULT_CATEGORIES, $categoryNames) === []);
    $expenseCategory = ExpenseService::saveCategory(fp_unique('Expense category'), null, $admin);
    ExpenseService::setCategoryActive($expenseCategory, false, $admin);
    check('P3 deactivated expense category leaves the active list',
        fp_find(ExpenseService::categories(), 'id', $expenseCategory) === null);
    ExpenseService::setCategoryActive($expenseCategory, true, $admin);
    check('P3 reactivated expense category returns',
        fp_find(ExpenseService::categories(), 'id', $expenseCategory) !== null);
    expectDomain('P3 expense without an amount is refused',
        fn () => ExpenseService::save([
            'expense_date' => $today, 'amount_paisa' => 0, 'category_id' => $expenseCategory,
        ], null, $admin),
        'amount above zero');
    $profitBefore = ExpenseService::profitSummary('day', $today);
    $expenseId = ExpenseService::save([
        'expense_date' => $today, 'amount_paisa' => 12345,
        'category_id' => $expenseCategory, 'payee' => 'FP supplier',
        'description' => 'FP test expense',
    ], null, $admin);
    check('P3 expense appears in the list with its category',
        ($row = fp_find(ExpenseService::list($today, $today), 'id', $expenseId)) !== null
        && (int) $row['amount_paisa'] === 12345);
    $profitAfter = ExpenseService::profitSummary('day', $today);
    check('P3 profit summary moves by exactly the expense',
        $profitAfter['expenses_paisa'] === $profitBefore['expenses_paisa'] + 12345
        && $profitAfter['profit_paisa'] === $profitBefore['profit_paisa'] - 12345);
    check('P3 profit is net sales minus expenses',
        $profitAfter['net_sales_paisa']
            === $profitAfter['sales_paisa'] - $profitAfter['refunds_paisa'] - $profitAfter['tax_paisa']
        && $profitAfter['profit_paisa']
            === $profitAfter['net_sales_paisa'] - $profitAfter['expenses_paisa']);
    expectDomain('P3 expense category in use cannot be deleted',
        fn () => ExpenseService::deleteCategory($expenseCategory, $admin), 'in use');
    ExpenseService::delete($expenseId, $admin);
    check('P3 deleting the expense restores profit',
        ExpenseService::profitSummary('day', $today)['profit_paisa'] === $profitBefore['profit_paisa']);
    ExpenseService::deleteCategory($expenseCategory, $admin);
    check('P3 unused expense category can be deleted',
        fp_find(ExpenseService::categories(true), 'id', $expenseCategory) === null);
    $week = ExpenseService::profitSummary('week', $today);
    $month = ExpenseService::profitSummary('month', $today);
    check('P3 profit summary covers week and month periods',
        $week['from'] <= $today && $week['to'] >= $today
        && $month['from'] === substr($today, 0, 8) . '01');

    section('Phase 3 — tax and account discounts');
    fp_settings([
        'student_discount_pct' => 10,
        'staff_discount_pct' => 20,
        'tax_rate_bp' => 1000,
        'prices_include_tax' => false,
    ]);
    $taxCustomer = fp_customer('Tax student');
    $lines = [[
        'menu_item_id' => null, 'category_id' => null, 'quantity' => 1,
        'unit_paisa' => 100000, 'line_total_paisa' => 100000,
    ]];
    $studentQuote = PricingService::quote($lines, $taxCustomer);
    check('P3 student discount applies before tax',
        $studentQuote['account_discount_paisa'] === 10000
        && $studentQuote['tax_paisa'] === 9000
        && $studentQuote['total_paisa'] === 99000, json_encode($studentQuote));
    $staffQuote = PricingService::quote($lines, $GLOBALS['fp_counter_taker']);
    check('P3 staff discount uses the staff percentage',
        $staffQuote['account_discount_paisa'] === 20000
        && $staffQuote['tax_paisa'] === 8000
        && $staffQuote['total_paisa'] === 88000);
    fp_settings(['prices_include_tax' => true]);
    $inclusiveQuote = PricingService::quote($lines, $taxCustomer);
    check('P3 tax-inclusive prices extract the tax without changing the total',
        $inclusiveQuote['tax_paisa'] === 8182 && $inclusiveQuote['total_paisa'] === 90000,
        json_encode($inclusiveQuote));
    fp_settings(['prices_include_tax' => false]);
    $taxItem = fp_item('Tax dish', 1000);
    [$taxOrder] = fp_customer_order($taxCustomer, $taxItem);
    check('P3 order snapshots discount, tax and total',
        (int) $taxOrder['subtotal_paisa'] === 100000
        && (int) $taxOrder['account_discount_paisa'] === 10000
        && (int) $taxOrder['tax_paisa'] === 9000
        && (int) $taxOrder['tax_rate_bp'] === 1000
        && (int) $taxOrder['total_paisa'] === 99000);
    fp_settings(['student_discount_pct' => 0, 'staff_discount_pct' => 0, 'tax_rate_bp' => 0]);
    $taxOrderAfter = fp_order((int) $taxOrder['id']);
    $taxReceipt = ReceiptService::forOrder($taxOrderAfter);
    check('P3 later setting changes do not rewrite the order or receipt',
        (int) $taxOrderAfter['total_paisa'] === 99000
        && (int) $taxReceipt['data']['tax_paisa'] === 9000
        && (int) $taxReceipt['data']['total_paisa'] === 99000);

    section('Phase 3 — reports, exports, scheduled reports');
    $reportItem = fp_item('Report dish', 75);
    fp_counter_paid([fp_line($reportItem, 3)]);
    [$salesHeaders, $salesRows, $salesTotals] = ReportService::data('sales', $today, $today);
    $salesPaisa = (int) Database::value(
        "SELECT COALESCE(SUM(amount_paisa), 0) FROM payments
         WHERE status = 'paid' AND purpose = 'order' AND confirmed_at >= ? AND confirmed_at < ?",
        [$dayStart, $dayEnd]
    );
    $refundsPaisa = (int) Database::value(
        "SELECT COALESCE(SUM(amount_paisa), 0) FROM refunds
         WHERE status = 'completed' AND completed_at >= ? AND completed_at < ?",
        [$dayStart, $dayEnd]
    );
    check('P3 sales report totals tie to payments and refunds',
        $salesTotals[2] === money($salesPaisa)
        && $salesTotals[3] === money($refundsPaisa)
        && $salesTotals[4] === money($salesPaisa - $refundsPaisa),
        json_encode($salesTotals));
    [, , $methodTotals] = ReportService::data('payment_methods', $today, $today);
    check('P3 payment-method report total equals sales',
        $methodTotals[3] === money($salesPaisa));
    [, $topRows] = ReportService::data('top_items', $today, $today);
    $topRow = fp_find($topRows, 0, fp_item_row($reportItem)['name']);
    check('P3 top-items report shows quantity and revenue',
        $topRow !== null && (int) $topRow[1] === 3 && $topRow[2] === money(22500),
        json_encode($topRow));
    [, , $peakTotals] = ReportService::data('peak_hours', $today, $today);
    check('P3 peak-hours report counts every order placed today',
        (int) $peakTotals[1] === (int) Database::value(
            'SELECT COUNT(*) FROM orders WHERE placed_at >= ? AND placed_at < ?',
            [$dayStart, $dayEnd]
        ));
    [, , $cashTotalsRow] = ReportService::data('cash_by_taker', $today, $today);
    check('P3 cash-by-taker report ties to cash payments',
        $cashTotalsRow[3] === money((int) Database::value(
            "SELECT COALESCE(SUM(amount_paisa), 0) FROM payments
             WHERE status = 'paid' AND method = 'cash' AND confirmed_at >= ? AND confirmed_at < ?",
            [$dayStart, $dayEnd]
        )));
    [, $refundRows] = ReportService::data('refunds_cancellations', $today, $today);
    check('P3 refunds report lists completed refunds',
        count(array_filter($refundRows, fn ($r) => $r[0] === 'Refund'))
            === (int) Database::value(
                "SELECT COUNT(*) FROM refunds WHERE status = 'completed'
                 AND completed_at >= ? AND completed_at < ?",
                [$dayStart, $dayEnd]
            ));
    [, $auditRows] = ReportService::data('audit', $today, $today);
    check('P3 audit report has entries', $auditRows !== []);
    [, $promoRows] = ReportService::data('promo', $today, $today);
    check('P3 promo report lists the seeded code', fp_find($promoRows, 0, 'WELCOME10') !== null);
    [, , $profitTotals] = ReportService::data('profit', $today, $today);
    $profit = ExpenseService::profitSummary('day', $today);
    check('P3 profit report totals tie to the profit summary',
        $profitTotals[1] === money($profit['sales_paisa'])
        && $profitTotals[6] === money($profit['profit_paisa']));
    $dashboard = ReportService::dashboard();
    check('P3 dashboard sales tie to paid order payments',
        $dashboard['sales_paisa'] === $salesPaisa
        && $dashboard['orders_today'] === (int) $peakTotals[1]);
    expectDomain('P3 unknown report is refused',
        fn () => ReportService::data('fp_no_such_report', $today, $today), 'does not exist');

    $csv = ExportService::csv($salesHeaders, $salesRows);
    check('P3 CSV export has a BOM, header and rows',
        str_starts_with($csv, "\xEF\xBB\xBF") && str_contains($csv, 'Day,Paid orders,Sales'));
    $pdf = ExportService::pdf('FP sales', $salesHeaders, $salesRows, $today);
    check('P3 PDF export has a PDF signature and trailer',
        str_starts_with($pdf, '%PDF-') && str_contains($pdf, '%%EOF'));
    $xlsx = ExportService::xlsx('FP sales', $salesHeaders, $salesRows);
    check('P3 XLSX export is a ZIP package with a workbook',
        str_starts_with($xlsx, "PK\x03\x04") && str_contains($xlsx, 'xl/workbook.xml'));

    $scheduleId = ReportService::saveSchedule([
        'name' => fp_unique('Scheduled sales'),
        'report_key' => 'sales',
        'format' => 'csv',
        'day_of_week' => (int) (new DateTime('now', new DateTimeZone('Asia/Karachi')))->format('w'),
        'time_local' => '00:00',
        'is_active' => 1,
    ], null, $admin);
    $ran = ReportService::runDueSchedules(new DateTime('now', new DateTimeZone('Asia/Karachi')));
    $run = Database::fetch(
        'SELECT * FROM report_runs WHERE schedule_id = ? ORDER BY id DESC LIMIT 1', [$scheduleId]
    );
    check('P3 due scheduled report generates a file and a run record',
        $ran >= 1 && $run !== null
        && is_file(BASE_PATH . '/storage/private/reports/' . $run['file_name']));
    check('P3 scheduled CSV file carries the report',
        $run !== null
        && str_starts_with(
            (string) file_get_contents(BASE_PATH . '/storage/private/reports/' . $run['file_name']),
            "\xEF\xBB\xBF"
        ));
    check('P3 scheduled report does not run twice in one day',
        ReportService::runDueSchedules(new DateTime('now', new DateTimeZone('Asia/Karachi'))) === 0);
    if ($run !== null) {
        @unlink(BASE_PATH . '/storage/private/reports/' . $run['file_name']);
    }
    ReportService::deleteSchedule($scheduleId, $admin);
    check('P3 scheduled report can be deleted',
        fp_find(ReportService::schedules(), 'id', $scheduleId) === null);

    section('Phase 3 — feedback');
    $feedbackItem = fp_item('Feedback dish', 85);
    $feedbackCustomer = fp_customer('Feedback');
    [$feedbackOrder] = fp_customer_order($feedbackCustomer, $feedbackItem);
    expectDomain('P3 an order that is not completed cannot be rated',
        fn () => FeedbackService::rate(fp_order((int) $feedbackOrder['id']), $feedbackCustomer, 5, null),
        'Completed');
    fp_complete((int) $feedbackOrder['id']);
    $feedbackOrder = fp_order((int) $feedbackOrder['id']);
    check('P3 completed order can be rated',
        FeedbackService::canRate($feedbackOrder, $feedbackCustomer) === true);
    expectDomain('P3 rating outside 1 to 5 is refused',
        fn () => FeedbackService::rate($feedbackOrder, $feedbackCustomer, 6, null), '1 to 5');
    expectDomain('P3 another customer cannot rate the order',
        fn () => FeedbackService::rate($feedbackOrder, fp_customer('Feedback stranger'), 5, null),
        'does not exist');
    $flaggedBefore = FeedbackService::flaggedCount();
    $orderItemId = (int) OrderService::detail($feedbackOrder)['items'][0]['id'];
    $feedback = FeedbackService::rate(
        $feedbackOrder, $feedbackCustomer, 2, 'FP cold food', [$orderItemId => 2]
    );
    check('P3 low rating is stored and flagged for Admin',
        (int) $feedback['rating'] === 2 && (int) $feedback['is_flagged'] === 1
        && FeedbackService::flaggedCount() === $flaggedBefore + 1);
    check('P3 per-item rating is stored',
        count($feedback['items']) === 1 && (int) $feedback['items'][0]['rating'] === 2);
    check('P3 flagged feedback appears in the admin list',
        fp_find(FeedbackService::listForAdmin(true), 'id', $feedback['id']) !== null);
    $average = fp_find(FeedbackService::itemAverages(), 'item_name', fp_item_row($feedbackItem)['name']);
    check('P3 item average reflects the rating',
        $average !== null && (int) $average['ratings'] === 1
        && abs((float) $average['average_rating'] - 2.0) < 0.001);
    expectDomain('P3 an order can be rated only once',
        fn () => FeedbackService::rate($feedbackOrder, $feedbackCustomer, 5, null), 'already rated');
    check('P3 rated order no longer offers rating',
        FeedbackService::canRate($feedbackOrder, $feedbackCustomer) === false);

    $oldCustomer = fp_customer('Old feedback');
    [$oldOrder] = fp_customer_order($oldCustomer, $feedbackItem);
    fp_complete((int) $oldOrder['id']);
    Database::update('orders', ['completed_at' => Clock::addSeconds(-8 * 86400)],
        ['id' => (int) $oldOrder['id']]);
    $oldOrder = fp_order((int) $oldOrder['id']);
    check('P3 feedback closes after seven days',
        FeedbackService::canRate($oldOrder, $oldCustomer) === false);
    expectDomain('P3 rating after seven days is refused',
        fn () => FeedbackService::rate($oldOrder, $oldCustomer, 5, null), '7 days');

    section('Phase 3 — JazzCash, Easypaisa, method switches, verification, late payment');
    $gatewayItem = fp_item('Gateway dish', 95);
    foreach (['jazzcash' => 'OK-JAZZCASH-', 'easypaisa' => 'OK-EASYPAISA-'] as $method => $prefix) {
        $gatewayCustomer = fp_customer('Gateway ' . $method);
        [$gatewayOrder, $gatewayPayment] = fp_customer_order($gatewayCustomer, $gatewayItem, 1, $method);
        check('P3 ' . $method . ' mock callback confirms the order',
            $gatewayOrder['status'] === 'confirmed'
            && $gatewayPayment['method'] === $method
            && str_starts_with((string) $gatewayPayment['gateway_reference'], $prefix));
    }
    PaymentService::setMethodEnabled('jazzcash', false, $admin);
    check('P3 switched-off method reports disabled',
        PaymentService::methodEnabled('jazzcash') === false);
    expectDomain('P3 switched-off method is refused',
        fn () => PaymentService::assertMethodEnabled('jazzcash'), 'switched off');
    $offCustomer = fp_customer('Method off');
    CartService::add((int) $offCustomer['id'], $gatewayItem, [], 1);
    expectDomain('P3 checkout with a switched-off method is refused',
        fn () => OrderService::placeFromCart($offCustomer, 'counter', null, 'jazzcash', null),
        'switched off');
    expectDomain('P3 top-up with a switched-off method is refused',
        fn () => WalletService::startOnlineTopUp($offCustomer, 20000, 'jazzcash'), 'switched off');
    PaymentService::setMethodEnabled('jazzcash', true, $admin);
    check('P3 method can be switched back on', PaymentService::methodEnabled('jazzcash') === true);

    $verifyCustomer = fp_customer('Pending verification');
    [$verifyOrder, $verifyPayment] = fp_customer_order(
        $verifyCustomer, $gatewayItem, 1, 'card', [], [], false
    );
    $held = fp_callback($verifyPayment, 'pending_verification', ['simulate_result' => 'paid']);
    check('P3 unknown gateway result is held for verification',
        $held['status'] === 'pending_verification'
        && PaymentService::byId((int) $verifyPayment['id'])['status'] === 'pending_verification'
        && fp_order((int) $verifyOrder['id'])['status'] === 'awaiting_payment');
    check('P3 verification resolves a paid result',
        PaymentService::resolvePendingVerifications() >= 1
        && fp_order((int) $verifyOrder['id'])['status'] === 'confirmed'
        && PaymentService::paidPayment((int) $verifyOrder['id']) !== null);
    $failCustomer = fp_customer('Pending verification fail');
    [$failOrder, $failPayment] = fp_customer_order($failCustomer, $gatewayItem, 1, 'card', [], [], false);
    fp_callback($failPayment, 'pending_verification', ['simulate_result' => 'failed']);
    PaymentService::resolvePendingVerifications();
    check('P3 verification resolves a failed result without confirming',
        PaymentService::byId((int) $failPayment['id'])['status'] === 'failed'
        && fp_order((int) $failOrder['id'])['status'] === 'awaiting_payment');

    $lateCustomer = fp_customer('Late payment');
    [$lateOrder, $latePayment] = fp_customer_order($lateCustomer, $gatewayItem, 1, 'card', [], [], false);
    OrderService::cancelByCustomer($lateCustomer, $lateOrder['public_id']);
    $lateResult = fp_callback($latePayment);
    check('P3 late payment after cancellation refunds to the wallet',
        $lateResult['status'] === 'refunded_to_wallet'
        && WalletService::balance((int) $lateCustomer['id']) === 9500
        && fp_order((int) $lateOrder['id'])['status'] === 'cancelled');
    check('P3 late payment refund is recorded once',
        RefundService::totalRefunded((int) $lateOrder['id']) === 9500);
    fp_callback($latePayment);
    check('P3 repeated late callback does not refund twice',
        WalletService::balance((int) $lateCustomer['id']) === 9500
        && (int) Database::value('SELECT COUNT(*) FROM refunds WHERE order_id = ?', [(int) $lateOrder['id']]) === 1);
}

// ---------- Phase 4: combos, promos, happy hour, loyalty, purchasing ----------

function fp_phase4(): void
{
    $admin = fp_admin();
    fp_sign_in($admin);
    fp_settings([
        'tax_rate_bp' => 0, 'student_discount_pct' => 0, 'staff_discount_pct' => 0,
        'loyalty_rupees_per_point' => 10,
        'loyalty_redeem_points' => 100,
        'loyalty_redeem_value_paisa' => 1000,
        'loyalty_expiry_months' => 0,
        'loyalty_free_item_id' => 0,
    ]);

    section('Phase 4 — combos');
    $comboStock = fp_stock('Combo stock', 10);
    $comboA = fp_item('Combo A', 100);
    $comboB = fp_item('Combo B', 50);
    StockService::saveRecipe($comboA, [$comboStock => 0.5], $admin);
    StockService::saveRecipe($comboB, [$comboStock => 0.25], $admin);
    $comboId = PromoService::saveCombo([
        'name' => fp_unique('Bundle'), 'price_paisa' => 12000,
        'description' => 'FP bundle',
    ], [
        ['menu_item_id' => $comboA, 'quantity' => 1],
        ['menu_item_id' => $comboB, 'quantity' => 2],
    ], null, $admin);
    $snapshot = PromoService::resolveCombo($comboId);
    check('P4 combo resolves to its components with quantities',
        count($snapshot) === 2
        && (int) $snapshot[0]['quantity'] === 1 && (int) $snapshot[1]['quantity'] === 2);
    $comboCustomer = fp_customer('Combo');
    $cart = CartService::addCombo((int) $comboCustomer['id'], $comboId, [], 1);
    check('P4 combo cart line uses the bundle price, not the parts',
        $cart['total_paisa'] === 12000 && count($cart['lines']) === 1);
    [$comboOrder, $comboPayment] = OrderService::placeFromCart(
        $comboCustomer, 'counter', null, 'card', null
    );
    fp_callback($comboPayment);
    $comboOrder = fp_order((int) $comboOrder['id']);
    $comboLine = OrderService::detail($comboOrder)['items'][0];
    check('P4 combo order keeps bundle price and component snapshot',
        (int) $comboOrder['total_paisa'] === 12000
        && (int) $comboLine['combo_id'] === $comboId
        && count(json_decode((string) $comboLine['combo_snapshot'], true)) === 2);
    check('P4 combo stock deducts every component recipe',
        StockService::balance($comboStock) === 9000, (string) StockService::balance($comboStock));

    $choiceCategory = fp_category('Choice category');
    $choiceA = fp_item('Choice A', 60, ['category_id' => $choiceCategory]);
    $choiceB = fp_item('Choice B', 70, ['category_id' => $choiceCategory]);
    $choiceCombo = PromoService::saveCombo([
        'name' => fp_unique('Choice bundle'), 'price_paisa' => 15000,
    ], [
        ['menu_item_id' => $comboA, 'quantity' => 1],
        ['category_id' => $choiceCategory, 'choice_count' => 1],
    ], null, $admin);
    expectDomain('P4 category-choice combo needs a choice',
        fn () => PromoService::resolveCombo($choiceCombo, []), 'Choose 1 item');
    expectDomain('P4 category-choice combo refuses an item from another category',
        fn () => PromoService::resolveCombo($choiceCombo, [$choiceCategory => [$comboB]]),
        'not available from that category');
    $choiceSnapshot = PromoService::resolveCombo($choiceCombo, [$choiceCategory => [$choiceB]]);
    check('P4 category choice lands in the snapshot',
        fp_find($choiceSnapshot, 'menu_item_id', $choiceB) !== null
        && fp_find($choiceSnapshot, 'menu_item_id', $comboA) !== null);
    MenuService::setItemSoldOut($choiceB, true, 'FP kitchen');
    expectDomain('P4 sold-out chosen combo item is refused',
        fn () => PromoService::resolveCombo($choiceCombo, [$choiceCategory => [$choiceB]]),
        'not available');
    MenuService::setItemSoldOut($choiceB, false, 'FP kitchen');
    PromoService::setComboActive($choiceCombo, false, $admin);
    expectDomain('P4 inactive combo cannot be bought',
        fn () => PromoService::resolveCombo($choiceCombo, [$choiceCategory => [$choiceA]]),
        'not available');
    PromoService::setComboActive($choiceCombo, true, $admin);

    section('Phase 4 — promo codes');
    $suffix = strtoupper(fp_suffix());
    $promoCustomer = fp_customer('Promo');
    $promoLines = [[
        'menu_item_id' => $comboA, 'category_id' => $GLOBALS['fp_category_id'],
        'quantity' => 1, 'unit_paisa' => 100000, 'line_total_paisa' => 100000,
    ]];
    $percentId = PromoService::savePromo([
        'code' => 'FP' . $suffix . 'P10', 'kind' => 'percent', 'value' => 10,
    ], null, $admin);
    [, $percentDiscount] = PromoService::validatePromo(
        'FP' . $suffix . 'P10', $promoLines, (int) $promoCustomer['id'], 100000
    );
    check('P4 percentage promo discounts the subtotal', $percentDiscount === 10000);
    PromoService::savePromo([
        'code' => 'FP' . $suffix . 'F50', 'kind' => 'fixed', 'value' => 5000,
    ], null, $admin);
    [, $fixedDiscount] = PromoService::validatePromo(
        'FP' . $suffix . 'F50', $promoLines, (int) $promoCustomer['id'], 100000
    );
    check('P4 fixed promo discounts its face value', $fixedDiscount === 5000);
    expectDomain('P4 unknown promo code is refused with a reason',
        fn () => PromoService::validatePromo('FP' . $suffix . 'NOPE', $promoLines, null, 100000),
        'not valid');
    $localInput = static fn (string $when): string =>
        (new DateTime($when, new DateTimeZone('Asia/Karachi')))->format('Y-m-d\TH:i');
    PromoService::savePromo([
        'code' => 'FP' . $suffix . 'OLD', 'kind' => 'percent', 'value' => 10,
        'ends_at' => $localInput('-1 day'),
    ], null, $admin);
    expectDomain('P4 expired promo is refused',
        fn () => PromoService::validatePromo('FP' . $suffix . 'OLD', $promoLines, null, 100000),
        'expired');
    PromoService::savePromo([
        'code' => 'FP' . $suffix . 'NEW', 'kind' => 'percent', 'value' => 10,
        'starts_at' => $localInput('+1 day'),
    ], null, $admin);
    expectDomain('P4 not-yet-started promo is refused',
        fn () => PromoService::validatePromo('FP' . $suffix . 'NEW', $promoLines, null, 100000),
        'not started');
    PromoService::savePromo([
        'code' => 'FP' . $suffix . 'MIN', 'kind' => 'percent', 'value' => 10,
        'minimum_order_paisa' => 200000,
    ], null, $admin);
    expectDomain('P4 promo below its minimum order is refused',
        fn () => PromoService::validatePromo('FP' . $suffix . 'MIN', $promoLines, null, 100000),
        'minimum order');

    // Use limits, recorded against real orders.
    $limitId = PromoService::savePromo([
        'code' => 'FP' . $suffix . 'LIM', 'kind' => 'percent', 'value' => 10,
        'total_use_limit' => 1, 'per_customer_limit' => 1,
    ], null, $admin);
    $limitPromo = Database::fetch('SELECT * FROM promo_codes WHERE id = ?', [$limitId]);
    $dummyOrder = fp_counter_paid([fp_line($comboB)]);
    PromoService::recordUse($limitPromo, (int) $dummyOrder['id'], (int) $promoCustomer['id'], 1000);
    expectDomain('P4 promo past its total use limit is refused',
        fn () => PromoService::validatePromo(
            'FP' . $suffix . 'LIM', $promoLines, (int) fp_customer('Promo other')['id'], 100000
        ),
        'fully used');
    $perCustomerId = PromoService::savePromo([
        'code' => 'FP' . $suffix . 'ONE', 'kind' => 'percent', 'value' => 10,
        'per_customer_limit' => 1,
    ], null, $admin);
    $perCustomerPromo = Database::fetch('SELECT * FROM promo_codes WHERE id = ?', [$perCustomerId]);
    $dummyOrder2 = fp_counter_paid([fp_line($comboB)]);
    PromoService::recordUse($perCustomerPromo, (int) $dummyOrder2['id'], (int) $promoCustomer['id'], 1000);
    expectDomain('P4 promo past the per-customer limit is refused',
        fn () => PromoService::validatePromo(
            'FP' . $suffix . 'ONE', $promoLines, (int) $promoCustomer['id'], 100000
        ),
        'maximum number of times');

    // Item- and category-scoped promos only discount matching lines.
    PromoService::savePromo([
        'code' => 'FP' . $suffix . 'ITEM', 'kind' => 'percent', 'value' => 10,
        'menu_item_id' => $comboA,
    ], null, $admin);
    $mixedLines = [
        ['menu_item_id' => $comboA, 'category_id' => $GLOBALS['fp_category_id'],
            'quantity' => 1, 'unit_paisa' => 40000, 'line_total_paisa' => 40000],
        ['menu_item_id' => $comboB, 'category_id' => $GLOBALS['fp_category_id'],
            'quantity' => 1, 'unit_paisa' => 60000, 'line_total_paisa' => 60000],
    ];
    [, $itemDiscount] = PromoService::validatePromo('FP' . $suffix . 'ITEM', $mixedLines, null, 100000);
    check('P4 item promo discounts only that item', $itemDiscount === 4000);
    expectDomain('P4 item promo with no matching line is refused',
        fn () => PromoService::validatePromo('FP' . $suffix . 'ITEM', [$mixedLines[1]], null, 60000),
        'does not apply');
    PromoService::savePromo([
        'code' => 'FP' . $suffix . 'CAT', 'kind' => 'percent', 'value' => 10,
        'category_id' => $choiceCategory,
    ], null, $admin);
    $categoryLines = [
        ['menu_item_id' => $choiceA, 'category_id' => $choiceCategory,
            'quantity' => 1, 'unit_paisa' => 30000, 'line_total_paisa' => 30000],
        ['menu_item_id' => $comboB, 'category_id' => $GLOBALS['fp_category_id'],
            'quantity' => 1, 'unit_paisa' => 70000, 'line_total_paisa' => 70000],
    ];
    [, $categoryDiscount] = PromoService::validatePromo('FP' . $suffix . 'CAT', $categoryLines, null, 100000);
    check('P4 category promo discounts only that category', $categoryDiscount === 3000);

    // Combining rules against account discount and happy hour.
    $happyId = PromoService::saveHappyHour([
        'name' => fp_unique('All-day happy hour'),
        'menu_item_id' => $comboA,
        'discount_pct' => 10,
        'days' => [0, 1, 2, 3, 4, 5, 6],
        'start_time' => '00:00', 'end_time' => '23:59',
    ], null, $admin);
    fp_settings(['student_discount_pct' => 10]);
    PromoService::savePromo([
        'code' => 'FP' . $suffix . 'SOLO', 'kind' => 'percent', 'value' => 10,
        'combine_with_account_discount' => 0, 'combine_with_happy_hour' => 0,
    ], null, $admin);
    $soloQuote = PricingService::quote($promoLines, $promoCustomer,
        ['promo_code' => 'FP' . $suffix . 'SOLO']);
    check('P4 non-combining promo replaces account and happy-hour discounts',
        $soloQuote['promo_discount_paisa'] === 10000
        && $soloQuote['account_discount_paisa'] === 0
        && $soloQuote['happy_hour_discount_paisa'] === 0
        && $soloQuote['total_paisa'] === 90000, json_encode($soloQuote));
    PromoService::savePromo([
        'code' => 'FP' . $suffix . 'ALL', 'kind' => 'percent', 'value' => 10,
        'combine_with_account_discount' => 1, 'combine_with_happy_hour' => 1,
    ], null, $admin);
    $allQuote = PricingService::quote($promoLines, $promoCustomer,
        ['promo_code' => 'FP' . $suffix . 'ALL']);
    check('P4 combining promo stacks with account and happy-hour discounts',
        $allQuote['happy_hour_discount_paisa'] === 10000
        && $allQuote['account_discount_paisa'] === 9000
        && $allQuote['promo_discount_paisa'] === 10000
        && $allQuote['total_paisa'] === 71000, json_encode($allQuote));
    fp_settings(['student_discount_pct' => 0]);
    PromoService::setHappyHourActive($happyId, false, $admin);

    // Promo through a real order, then the report.
    $orderPromoCustomer = fp_customer('Promo order');
    $promoItem = fp_item('Promo dish', 200);
    CartService::add((int) $orderPromoCustomer['id'], $promoItem, [], 1);
    [$promoOrder, $promoPayment] = OrderService::placeFromCart(
        $orderPromoCustomer, 'counter', null, 'card', null,
        ['promo_code' => 'FP' . $suffix . 'P10']
    );
    fp_callback($promoPayment);
    $promoOrder = fp_order((int) $promoOrder['id']);
    check('P4 promo discount is snapshotted on the order',
        (int) $promoOrder['promo_discount_paisa'] === 2000
        && (int) $promoOrder['total_paisa'] === 18000
        && (int) $promoOrder['promo_code_id'] === $percentId);
    $reportRow = fp_find(PromoService::report(), 'code', 'FP' . $suffix . 'P10');
    check('P4 promo report counts uses and total discount',
        $reportRow !== null && (int) $reportRow['use_count'] === 1
        && (int) $reportRow['discount_total'] === 2000);

    section('Phase 4 — happy hour window');
    $windowId = PromoService::saveHappyHour([
        'name' => fp_unique('Monday happy hour'),
        'menu_item_id' => $comboB,
        'discount_pct' => 25,
        'days' => [1],
        'start_time' => '12:00', 'end_time' => '14:00',
    ], null, $admin);
    $windowLines = [[
        'menu_item_id' => $comboB, 'category_id' => $GLOBALS['fp_category_id'],
        'quantity' => 1, 'unit_paisa' => 40000, 'line_total_paisa' => 40000,
    ]];
    $karachi = new DateTimeZone('Asia/Karachi');
    // 2026-12-14 is a Monday, 2026-12-15 a Tuesday.
    check('P4 happy hour discounts inside its window',
        PromoService::happyHourDiscount($windowLines,
            new DateTime('2026-12-14 13:00', $karachi)) === 10000);
    check('P4 happy hour is off before its window',
        PromoService::happyHourDiscount($windowLines,
            new DateTime('2026-12-14 11:59', $karachi)) === 0);
    check('P4 happy hour is off at its end time',
        PromoService::happyHourDiscount($windowLines,
            new DateTime('2026-12-14 14:00', $karachi)) === 0);
    check('P4 happy hour is off on other days',
        PromoService::happyHourDiscount($windowLines,
            new DateTime('2026-12-15 13:00', $karachi)) === 0);
    PromoService::setHappyHourActive($windowId, false, $admin);
    check('P4 deactivated happy hour gives no discount',
        PromoService::happyHourDiscount($windowLines,
            new DateTime('2026-12-14 13:00', $karachi)) === 0);

    section('Phase 4 — loyalty');
    $loyalItem = fp_item('Loyalty dish', 1000);
    $earnCustomer = fp_customer('Loyalty earn');
    [$earnOrder] = fp_customer_order($earnCustomer, $loyalItem);
    check('P4 points are not earned before completion',
        LoyaltyService::balance((int) $earnCustomer['id']) === 0);
    fp_complete((int) $earnOrder['id']);
    check('P4 completed order earns one point per Rs 10',
        LoyaltyService::balance((int) $earnCustomer['id']) === 100);
    LoyaltyService::earnForOrder(fp_order((int) $earnOrder['id']));
    check('P4 earning the same order twice adds nothing',
        LoyaltyService::balance((int) $earnCustomer['id']) === 100);
    $topUpCustomer = fp_customer('Loyalty top-up');
    $loyalTopUp = WalletService::startOnlineTopUp($topUpCustomer, 100000, 'card');
    fp_callback($loyalTopUp);
    check('P4 wallet top-ups never earn points',
        LoyaltyService::balance((int) $topUpCustomer['id']) === 0);
    check('P4 redemption quote spends whole blocks',
        LoyaltyService::quoteRedemption((int) $earnCustomer['id'], 100, 50000) === [100, 1000]);
    check('P4 redemption below one block gives no discount',
        LoyaltyService::quoteRedemption((int) $earnCustomer['id'], 50, 50000) === [0, 0]);
    expectDomain('P4 redemption beyond the balance is refused',
        fn () => LoyaltyService::quoteRedemption((int) $topUpCustomer['id'], 100, 50000),
        'You need 100 points');

    $redeemItem = fp_item('Redeem dish', 200);
    CartService::add((int) $earnCustomer['id'], $redeemItem, [], 1);
    [$redeemOrder, $redeemPayment] = OrderService::placeFromCart(
        $earnCustomer, 'counter', null, 'card', null, ['loyalty_points' => 100]
    );
    fp_callback($redeemPayment);
    $redeemOrder = fp_order((int) $redeemOrder['id']);
    check('P4 redeemed points discount the order and leave the balance',
        (int) $redeemOrder['loyalty_discount_paisa'] === 1000
        && (int) $redeemOrder['loyalty_points_redeemed'] === 100
        && (int) $redeemOrder['total_paisa'] === 19000
        && LoyaltyService::balance((int) $earnCustomer['id']) === 0);

    // Free-item redemption.
    $freeItem = fp_item('Free dish', 80);
    $freeCustomer = fp_customer('Loyalty free item');
    LoyaltyService::adjust((int) $freeCustomer['id'], 100, 'FP seed points', $admin);
    fp_settings(['loyalty_free_item_id' => $freeItem]);
    CartService::add((int) $freeCustomer['id'], $freeItem, [], 1);
    CartService::add((int) $freeCustomer['id'], $redeemItem, [], 1);
    [$freeOrder, $freePayment] = OrderService::placeFromCart(
        $freeCustomer, 'counter', null, 'card', null, ['loyalty_free_item' => true]
    );
    fp_callback($freePayment);
    $freeOrder = fp_order((int) $freeOrder['id']);
    check('P4 free-item redemption makes that item free for one block',
        (int) $freeOrder['loyalty_discount_paisa'] === 8000
        && (int) $freeOrder['total_paisa'] === 20000
        && LoyaltyService::balance((int) $freeCustomer['id']) === 0);
    fp_settings(['loyalty_free_item_id' => 0]);

    // Refund reversal of earned points, in proportion.
    $reverseCustomer = fp_customer('Loyalty reversal');
    [$reverseOrder] = fp_customer_order($reverseCustomer, $loyalItem);
    fp_complete((int) $reverseOrder['id']);
    check('P4 reversal fixture earned 100 points',
        LoyaltyService::balance((int) $reverseCustomer['id']) === 100);
    RefundService::issue(fp_order((int) $reverseOrder['id']), 50000, 'wallet', 'FP half back', $admin);
    check('P4 half refund reverses half the earned points',
        LoyaltyService::balance((int) $reverseCustomer['id']) === 50);
    RefundService::issue(fp_order((int) $reverseOrder['id']), 50000, 'wallet', 'FP rest back', $admin);
    check('P4 full refund reverses all earned points',
        LoyaltyService::balance((int) $reverseCustomer['id']) === 0);

    // Refund returns redeemed points and reverses the new earnings.
    $returnCustomer = fp_customer('Loyalty return');
    LoyaltyService::adjust((int) $returnCustomer['id'], 200, 'FP seed points', $admin);
    CartService::add((int) $returnCustomer['id'], $redeemItem, [], 1);
    [$returnOrder, $returnPayment] = OrderService::placeFromCart(
        $returnCustomer, 'counter', null, 'card', null, ['loyalty_points' => 100]
    );
    fp_callback($returnPayment);
    fp_complete((int) $returnOrder['id']);
    check('P4 redeem-then-complete balance is seed minus block plus earnings',
        LoyaltyService::balance((int) $returnCustomer['id']) === 119,
        (string) LoyaltyService::balance((int) $returnCustomer['id']));
    RefundService::issue(fp_order((int) $returnOrder['id']), null, 'wallet', 'FP full back', $admin);
    check('P4 full refund returns redeemed points and reverses earnings',
        LoyaltyService::balance((int) $returnCustomer['id']) === 200,
        (string) LoyaltyService::balance((int) $returnCustomer['id']));
    $historyTypes = array_column(LoyaltyService::history((int) $returnCustomer['id']), 'type');
    check('P4 loyalty history shows earn, redeem and both refund entries',
        array_diff(['correction', 'redeem', 'earn', 'refund_reversal', 'refund_return'],
            $historyTypes) === [], json_encode($historyTypes));

    // Expiry, when switched on.
    $expiryCustomer = fp_customer('Loyalty expiry');
    Database::insert('loyalty_ledger', [
        'user_id' => (int) $expiryCustomer['id'], 'type' => 'earn', 'points' => 50,
        'balance_after' => 50, 'reason' => 'FP old points',
        'expires_at' => Clock::addSeconds(-86400),
        'dedupe_key' => 'fp-expiry-seed:' . fp_suffix(),
        'created_at' => Clock::addSeconds(-40 * 86400),
    ]);
    check('P4 expiry does nothing while switched off', LoyaltyService::expirePoints() === 0
        && LoyaltyService::balance((int) $expiryCustomer['id']) === 50);
    fp_settings(['loyalty_expiry_months' => 1]);
    check('P4 expired points are removed by an expiry entry',
        LoyaltyService::expirePoints() >= 1
        && LoyaltyService::balance((int) $expiryCustomer['id']) === 0
        && fp_find(LoyaltyService::history((int) $expiryCustomer['id']), 'type', 'expiry') !== null);
    check('P4 expiry runs only once per earning', LoyaltyService::expirePoints() === 0);
    fp_settings(['loyalty_expiry_months' => 0]);
    expectDomain('P4 loyalty correction needs points and a reason',
        fn () => LoyaltyService::adjust((int) $expiryCustomer['id'], 0, 'FP zero', $admin),
        'points and a reason');
}

function fp_phase4_operations(): void
{
    $admin = fp_admin();
    fp_sign_in($admin);
    fp_settings(['tax_rate_bp' => 0, 'student_discount_pct' => 0, 'staff_discount_pct' => 0]);

    section('Phase 4 — suppliers and purchase orders');
    $poStock = fp_stock('PO stock', 0);
    $supplierId = PurchasingService::saveSupplier([
        'name' => fp_unique('Supplier'), 'contact' => '0300-0000000',
        'payment_terms' => '7 days',
    ], [$poStock], null, $admin);
    $supplier = fp_find(PurchasingService::suppliers(), 'id', $supplierId);
    check('P4 supplier is listed with its stock items',
        $supplier !== null && fp_find($supplier['items'], 'id', $poStock) !== null);
    PurchasingService::setSupplierActive($supplierId, false, $admin);
    check('P4 deactivated supplier leaves the active list',
        fp_find(PurchasingService::suppliers(), 'id', $supplierId) === null);
    expectDomain('P4 purchase order needs an active supplier',
        fn () => PurchasingService::createPurchaseOrder($supplierId, [
            ['stock_item_id' => $poStock, 'quantity' => 1, 'expected_unit_cost_paisa' => 100],
        ], null, $admin),
        'active supplier');
    PurchasingService::setSupplierActive($supplierId, true, $admin);

    $po = PurchasingService::createPurchaseOrder($supplierId, [
        ['stock_item_id' => $poStock, 'quantity' => 10, 'expected_unit_cost_paisa' => 5000],
    ], 'FP weekly order', $admin);
    check('P4 purchase order starts as a draft with a number',
        $po['status'] === 'draft' && str_starts_with((string) $po['number'], 'PO-'));
    $poRow = fp_find(PurchasingService::purchaseOrders('draft'), 'id', $po['id']);
    check('P4 purchase order expected total is quantity times unit cost',
        $poRow !== null && (int) $poRow['expected_total_paisa'] === 50000);
    $po = PurchasingService::updateDraft((int) $po['id'], [
        ['stock_item_id' => $poStock, 'quantity' => 12, 'expected_unit_cost_paisa' => 5000],
    ], 'FP revised', $admin);
    check('P4 draft purchase order can be edited',
        (int) $po['items'][0]['quantity_milli'] === 12000);
    expectDomain('P4 draft cannot jump straight to received',
        fn () => PurchasingService::setStatus((int) $po['id'], 'received', $admin),
        'cannot become received');
    $poLineId = (int) $po['items'][0]['id'];
    expectDomain('P4 goods cannot be received on a draft',
        fn () => PurchasingService::receive($poLineId, 1, 'FP-B1', null, 6000, $admin),
        'Sent purchase order');
    $po = PurchasingService::setStatus((int) $po['id'], 'sent', $admin);
    check('P4 purchase order moves draft to sent', $po['status'] === 'sent' && $po['sent_at'] !== null);
    expectDomain('P4 sent purchase order can no longer be edited',
        fn () => PurchasingService::updateDraft((int) $po['id'], [
            ['stock_item_id' => $poStock, 'quantity' => 1, 'expected_unit_cost_paisa' => 1],
        ], null, $admin),
        'Only a Draft');
    $receipt = PurchasingService::receive($poLineId, 5, 'FP-B1', null, 6000, $admin);
    $po = PurchasingService::purchaseOrder((int) $po['id']);
    check('P4 part receipt marks the order partly received',
        $po['status'] === 'partly_received'
        && (int) $po['items'][0]['received_milli'] === 5000);
    check('P4 receipt adds stock with a batch and unit cost',
        StockService::balance($poStock) === 5000
        && (int) $receipt['unit_cost_paisa'] === 6000
        && (int) $receipt['batch_id'] > 0
        && PurchasingService::lastUnitCost($poStock) === 6000);
    PurchasingService::receive($poLineId, 7, 'FP-B2', null, 6500, $admin);
    $po = PurchasingService::purchaseOrder((int) $po['id']);
    check('P4 receiving the remainder completes the order',
        $po['status'] === 'received' && StockService::balance($poStock) === 12000
        && count($po['receipts']) === 2);
    expectDomain('P4 goods cannot be received twice on a completed order',
        fn () => PurchasingService::receive($poLineId, 1, 'FP-B3', null, 6500, $admin),
        'Sent purchase order');
    expectDomain('P4 supplier with purchase orders cannot be deleted',
        fn () => PurchasingService::deleteSupplier($supplierId, $admin), 'purchase orders');

    $lowStock = fp_stock('Low stock', 1, 10);
    $lowDraft = PurchasingService::draftFromLowStock($supplierId, $admin);
    $lowLine = fp_find($lowDraft['items'], 'stock_item_id', $lowStock);
    check('P4 draft from low stock covers the shortfall to twice threshold',
        $lowDraft['status'] === 'draft' && $lowLine !== null
        && (int) $lowLine['quantity_milli'] === 19000, json_encode($lowLine));

    section('Phase 4 — expiry batches and FEFO');
    $fefoStock = fp_stock('FEFO stock', 0, 1, true);
    $fefoItem = fp_item('FEFO dish', 55);
    StockService::saveRecipe($fefoItem, [$fefoStock => 1], $admin);
    expectDomain('P4 perishable receipt needs a batch number and expiry',
        fn () => StockService::receiveBatch($fefoStock, 1, '', null, 1000, null, $admin),
        'perishable');
    $lateBatch = StockService::receiveBatch(
        $fefoStock, 5, 'FP-LATE-' . fp_suffix(),
        gmdate('Y-m-d', strtotime('+10 days')), 1000, null, $admin
    );
    $earlyBatch = StockService::receiveBatch(
        $fefoStock, 5, 'FP-EARLY-' . fp_suffix(),
        gmdate('Y-m-d', strtotime('+2 days')), 1000, null, $admin
    );
    check('P4 batches record quantity, expiry and cost',
        (int) $earlyBatch['quantity_remaining_milli'] === 5000
        && $earlyBatch['expiry_date'] === gmdate('Y-m-d', strtotime('+2 days'))
        && (int) $earlyBatch['unit_cost_paisa'] === 1000
        && StockService::balance($fefoStock) === 10000);
    fp_counter_paid([fp_line($fefoItem, 6)]);
    $batches = [];
    foreach (StockService::batches($fefoStock) as $batch) {
        $batches[(int) $batch['id']] = (int) $batch['quantity_remaining_milli'];
    }
    check('P4 FEFO deducts the earliest-expiring batch first',
        ($batches[(int) $earlyBatch['id']] ?? -1) === 0
        && ($batches[(int) $lateBatch['id']] ?? -1) === 4000
        && StockService::balance($fefoStock) === 4000, json_encode($batches));

    fp_settings(['expiry_alert_days' => 3]);
    $alertBatch = StockService::receiveBatch(
        $fefoStock, 2, 'FP-ALERT-' . fp_suffix(),
        gmdate('Y-m-d', strtotime('+1 day')), 1000, null, $admin
    );
    StockService::alertExpiringBatches();
    StockService::alertExpiringBatches();
    check('P4 expiring batch alerts Admin exactly once',
        (int) Database::value(
            "SELECT COUNT(*) FROM notifications WHERE type = 'expiry' AND dedupe_key = ?",
            ['expiry-batch:' . $alertBatch['id']]
        ) === 1);
    $expiredBatch = StockService::receiveBatch(
        $fefoStock, 3, 'FP-EXPIRED-' . fp_suffix(),
        gmdate('Y-m-d', strtotime('-1 day')), 1000, null, $admin
    );
    $balanceBeforeWriteOff = StockService::balance($fefoStock);
    StockService::writeOffExpiredBatch((int) $expiredBatch['id'], $admin);
    check('P4 expired batch write-off removes its remaining stock as wastage',
        StockService::balance($fefoStock) === $balanceBeforeWriteOff - 3000
        && Database::exists(
            "SELECT 1 FROM stock_movements WHERE batch_id = ? AND type = 'wastage' AND reason = 'expired'",
            [(int) $expiredBatch['id']]
        ));
    expectDomain('P4 a batch cannot be written off twice',
        fn () => StockService::writeOffExpiredBatch((int) $expiredBatch['id'], $admin),
        'already written off');

    // Expired batches are skipped by FEFO deduction.
    $skipStock = fp_stock('FEFO skip stock', 0, 1, true);
    $skipItem = fp_item('FEFO skip dish', 55);
    StockService::saveRecipe($skipItem, [$skipStock => 1], $admin);
    $deadBatch = StockService::receiveBatch(
        $skipStock, 5, 'FP-DEAD-' . fp_suffix(),
        gmdate('Y-m-d', strtotime('-2 days')), 1000, null, $admin
    );
    $freshBatch = StockService::receiveBatch(
        $skipStock, 5, 'FP-FRESH-' . fp_suffix(),
        gmdate('Y-m-d', strtotime('+5 days')), 1000, null, $admin
    );
    fp_counter_paid([fp_line($skipItem, 3)]);
    $skipBatches = [];
    foreach (StockService::batches($skipStock) as $batch) {
        $skipBatches[(int) $batch['id']] = (int) $batch['quantity_remaining_milli'];
    }
    check('P4 FEFO skips expired batches',
        ($skipBatches[(int) $deadBatch['id']] ?? -1) === 5000
        && ($skipBatches[(int) $freshBatch['id']] ?? -1) === 2000);

    section('Phase 4 — wastage');
    $wasteStock = fp_stock('Wastage stock', 0);
    StockService::receiveBatch($wasteStock, 10, 'FP-WASTE-' . fp_suffix(), null, 1000, null, $admin);
    $costBefore = PurchasingService::wastageReport(Clock::today(), Clock::today())['cost_paisa'];
    expectDomain('P4 wastage needs a known reason',
        fn () => PurchasingService::logWastage([
            'stock_item_id' => $wasteStock, 'quantity' => 1, 'reason' => 'fp_unknown',
        ], fp_kitchen()),
        'wastage reason');
    expectDomain('P4 wastage reason other needs a note',
        fn () => PurchasingService::logWastage([
            'stock_item_id' => $wasteStock, 'quantity' => 1, 'reason' => 'other',
        ], fp_kitchen()),
        'needs a note');
    $wastage = PurchasingService::logWastage([
        'stock_item_id' => $wasteStock, 'quantity' => 2, 'reason' => 'dropped',
        'note' => 'FP tray fell',
    ], fp_kitchen());
    check('P4 wastage deducts stock and records who reported it',
        StockService::balance($wasteStock) === 8000
        && (int) $wastage['quantity_milli'] === 2000
        && (int) $wastage['reported_by_user_id'] === (int) fp_kitchen()['id']
        && $wastage['movement_id'] !== null);
    $wasteItem = fp_item('Wastage dish', 45);
    StockService::saveRecipe($wasteItem, [$wasteStock => 0.5], $admin);
    $menuWastage = PurchasingService::logWastage([
        'menu_item_id' => $wasteItem, 'quantity' => 2, 'reason' => 'overcooked',
    ], fp_kitchen());
    check('P4 prepared-item wastage deducts its recipe',
        StockService::balance($wasteStock) === 7000
        && (int) $menuWastage['quantity_units'] === 2);
    $reviewed = PurchasingService::reviewWastage((int) $wastage['id'], $admin, 'FP seen');
    check('P4 admin review stamps the wastage entry',
        $reviewed['reviewed_at'] !== null
        && (int) $reviewed['reviewed_by_user_id'] === (int) $admin['id']
        && $reviewed['review_comment'] === 'FP seen');
    expectDomain('P4 wastage cannot be reviewed twice',
        fn () => PurchasingService::reviewWastage((int) $wastage['id'], $admin), 'already reviewed');
    $wastageReport = PurchasingService::wastageReport(Clock::today(), Clock::today());
    $dropped = fp_find($wastageReport['by_reason'], 'reason', 'dropped');
    check('P4 wastage report groups by reason with quantities',
        $dropped !== null && (int) $dropped['quantity_milli'] >= 2000);
    check('P4 wastage report groups by item and staff',
        fp_find($wastageReport['by_item'], 'item_name', StockService::item($wasteStock)['name']) !== null
        && fp_find($wastageReport['by_staff'], 'reported_by_name', fp_kitchen()['full_name']) !== null);
    check('P4 wastage cost uses the latest batch unit cost',
        $wastageReport['cost_paisa'] - $costBefore === 2000,
        (string) ($wastageReport['cost_paisa'] - $costBefore));

    section('Phase 4 — group orders');
    fp_settings(['group_member_limit' => 3, 'group_idle_minutes' => 30]);
    $groupTable = 'FP' . fp_suffix() . '-G';
    TableService::saveTable(['number' => $groupTable]);
    $host = fp_customer('Group host');
    $member = fp_customer('Group member');
    $third = fp_customer('Group third');
    $fourth = fp_customer('Group fourth');
    $group = GroupOrderService::create($host, $groupTable);
    check('P4 group starts open with the host as first member',
        $group['status'] === 'open' && count($group['members']) === 1
        && $group['table_number'] === $groupTable && $group['join_code'] !== '');
    expectDomain('P4 wrong group join code is refused',
        fn () => GroupOrderService::join($member, 'FPNOPE' . fp_suffix()), 'does not exist');
    GroupOrderService::join($member, $group['join_code']);
    GroupOrderService::join($third, $group['join_code']);
    expectDomain('P4 group member limit is enforced',
        fn () => GroupOrderService::join($fourth, $group['join_code']), 'group is full');
    $groupItem = fp_item('Group dish', 100);
    GroupOrderService::addItem($host, (int) $group['id'], $groupItem, [], 1, null);
    $group = GroupOrderService::addItem($member, (int) $group['id'], $groupItem, [], 2, null);
    GroupOrderService::addItem($third, (int) $group['id'], $groupItem, [], 1, null);
    $memberRow = fp_find($group['members'], 'user_id', $member['id']);
    $hostRow = fp_find($group['members'], 'user_id', $host['id']);
    check('P4 each member share is their own items only',
        (int) $memberRow['share_paisa'] === 20000 && (int) $hostRow['share_paisa'] === 10000);
    $hostItemId = (int) $hostRow['items'][0]['id'];
    expectDomain('P4 a member cannot remove another member item',
        fn () => GroupOrderService::removeItem($member, (int) $group['id'], $hostItemId),
        'not yours');
    $group = GroupOrderService::removeItem($host, (int) $group['id'], $hostItemId);
    check('P4 a member can remove their own item',
        (int) fp_find($group['members'], 'user_id', $host['id'])['share_paisa'] === 0);
    GroupOrderService::addItem($host, (int) $group['id'], $groupItem, [], 1, null);
    expectDomain('P4 paying a share beyond the wallet balance is refused',
        fn () => GroupOrderService::payShare($member, (int) $group['id']), 'short by');
    WalletService::correct((int) $member['id'], 50000, 'FP group funds', $admin);
    $shareOrder = GroupOrderService::payShare($member, (int) $group['id']);
    check('P4 paid share becomes its own confirmed order linked to the group',
        $shareOrder['status'] === 'confirmed'
        && (int) $shareOrder['group_id'] === (int) $group['id']
        && (int) $shareOrder['total_paisa'] === 20000
        && $shareOrder['table_number'] === $groupTable);
    check('P4 share payment debits the member wallet',
        WalletService::balance((int) $member['id']) === 30000);
    expectDomain('P4 a paid member cannot add more items',
        fn () => GroupOrderService::addItem($member, (int) $group['id'], $groupItem, [], 1, null),
        'already paid');
    expectDomain('P4 only the host can close the group',
        fn () => GroupOrderService::close($member, (int) $group['id']), 'Only the host');
    $closedGroup = GroupOrderService::close($host, (int) $group['id']);
    $thirdRow = fp_find($closedGroup['members'], 'user_id', $third['id']);
    $paidRow = fp_find($closedGroup['members'], 'user_id', $member['id']);
    check('P4 host close removes unpaid shares and keeps paid ones',
        $closedGroup['status'] === 'closed'
        && $thirdRow['payment_status'] === 'removed'
        && $paidRow['payment_status'] === 'paid');
    check('P4 removed unpaid member is notified',
        Database::exists(
            "SELECT 1 FROM notifications WHERE type = 'group_closed' AND user_id = ?",
            [(int) $third['id']]
        ));
    expectDomain('P4 a closed group cannot be joined',
        fn () => GroupOrderService::join($fourth, $group['join_code']), 'closed');

    $idleHost = fp_customer('Idle group host');
    $idleGroup = GroupOrderService::create($idleHost, null);
    Database::update('group_carts', ['last_activity_at' => Clock::addMinutes(-31)],
        ['id' => (int) $idleGroup['id']]);
    check('P4 idle group closes by itself',
        GroupOrderService::autoCloseIdle() >= 1
        && GroupOrderService::detail((int) $idleGroup['id'])['status'] === 'closed');
    check('P4 auto-close does not repeat', GroupOrderService::autoCloseIdle() === 0);

    section('Phase 4 — Urdu locale and menu fallback');
    $urduItem = fp_item('Urdu dish', 65, ['name_ur' => 'اردو کھانا']);
    $plainItem = fp_item('Plain dish', 65);
    I18n::setLocale('ur');
    check('P4 Urdu locale is right-to-left', I18n::isRtl() === true && I18n::locale() === 'ur');
    check('P4 Urdu item name is shown in Urdu',
        MenuService::displayName(fp_item_row($urduItem)) === 'اردو کھانا');
    check('P4 missing Urdu description falls back to English',
        MenuService::displayDescription(fp_item_row($urduItem)) === 'Full-project test item.');
    check('P4 item without an Urdu name falls back to English',
        MenuService::displayName(fp_item_row($plainItem)) === fp_item_row($plainItem)['name']);
    check('P4 untranslated interface text falls back to English',
        I18n::get('FP untranslated string') === 'FP untranslated string');
    I18n::setLocale('en');
    check('P4 English locale shows the English name and is not RTL',
        MenuService::displayName(fp_item_row($urduItem)) === fp_item_row($urduItem)['name']
        && I18n::isRtl() === false);
    $catalogItem = null;
    foreach (MenuService::catalog() as $category) {
        $catalogItem ??= fp_find($category['items'], 'id', $urduItem);
    }
    check('P4 catalog carries the Urdu name for the customer menu',
        $catalogItem !== null && $catalogItem['name_ur'] === 'اردو کھانا');
}

// ---------- Phase 5: offline sync, insights, fraud flags, permissions ----------

function fp_phase5(): void
{
    $admin = fp_admin();
    fp_sign_in($admin);
    fp_settings(['tax_rate_bp' => 0, 'student_discount_pct' => 0, 'staff_discount_pct' => 0]);

    section('Phase 5 — offline sync');
    $offlineTaker = fp_taker('2468', 'Offline taker');
    $offlineStock = fp_stock('Offline stock', 10);
    $offlineItem = fp_item('Offline dish', 100);
    StockService::saveRecipe($offlineItem, [$offlineStock => 1], $admin);
    $clientId = 'fp-offline-' . fp_suffix() . '-1';
    $payload = [
        'client_order_id' => $clientId,
        'provisional_number' => 'OFF-1',
        'customer_name' => 'FP offline walk-in',
        'lines' => [[
            'menu_item_id' => $offlineItem, 'quantity' => 2,
            'option_ids' => [], 'unit_paisa' => 7000,
        ]],
        'amount_received_paisa' => 14000,
        'sold_at' => now_utc(),
    ];
    $results = OfflineSyncService::sync($offlineTaker, [$payload], 'fp-device');
    check('P5 offline order syncs with a final number',
        $results[0]['status'] === 'synced'
        && $results[0]['provisional_number'] === 'OFF-1'
        && $results[0]['order_number'] !== 'OFF-1'
        && preg_match('/^[A-Z]+-\d{3}$/', (string) $results[0]['order_number']) === 1,
        json_encode($results));
    $offlineOrder = OrderService::byPublicId($results[0]['order_public_id']);
    check('P5 offline order keeps the price it was sold at',
        (int) $offlineOrder['total_paisa'] === 14000
        && (int) OrderService::detail($offlineOrder)['items'][0]['unit_price_paisa'] === 7000
        && $offlineOrder['provisional_number'] === 'OFF-1'
        && $offlineOrder['status'] === 'confirmed');
    check('P5 offline order deducts stock on sync', StockService::balance($offlineStock) === 8000);
    $duplicate = OfflineSyncService::sync($offlineTaker, [$payload], 'fp-device');
    check('P5 syncing the same offline order twice creates no duplicate',
        $duplicate[0]['status'] === 'duplicate'
        && $duplicate[0]['order_number'] === $results[0]['order_number']
        && (int) Database::value(
            'SELECT COUNT(*) FROM orders WHERE offline_client_id = ?', [$clientId]
        ) === 1
        && StockService::balance($offlineStock) === 8000);

    $shortPayload = [
        'client_order_id' => 'fp-offline-' . fp_suffix() . '-2',
        'provisional_number' => 'OFF-2',
        'lines' => [[
            'menu_item_id' => $offlineItem, 'quantity' => 20,
            'option_ids' => [], 'unit_paisa' => 5000,
        ]],
        'amount_received_paisa' => 100000,
    ];
    $shortResult = OfflineSyncService::sync($offlineTaker, [$shortPayload], 'fp-device');
    $shortOrder = OrderService::byPublicId($shortResult[0]['order_public_id']);
    check('P5 offline stock shortage syncs flagged, never dropped',
        $shortResult[0]['status'] === 'synced'
        && $shortResult[0]['stock_problem'] === true
        && (int) $shortOrder['stock_problem'] === 1
        && $shortOrder['status'] === 'confirmed'
        && StockService::balance($offlineStock) === -12000);

    $failPayload = [
        'client_order_id' => 'fp-offline-' . fp_suffix() . '-3',
        'provisional_number' => 'OFF-3',
        'lines' => [['menu_item_id' => 999999, 'quantity' => 1, 'option_ids' => []]],
    ];
    $failResult = OfflineSyncService::sync($offlineTaker, [$failPayload], 'fp-device');
    check('P5 offline failure is reported back with the reason',
        $failResult[0]['status'] === 'failed'
        && str_contains((string) $failResult[0]['error'], 'no longer exists'));
    $queueRow = fp_find(OfflineSyncService::queue(), 'client_order_id', $failPayload['client_order_id']);
    check('P5 offline failure is stored in the sync queue',
        $queueRow !== null && $queueRow['status'] === 'failed' && $queueRow['error'] !== null);
    check('P5 offline failure notifies Admin',
        Database::exists(
            "SELECT 1 FROM notifications WHERE type = 'offline_sync_failed' AND dedupe_key = ?",
            ['offline-failed:' . $failPayload['client_order_id']]
        ));
    $retryResult = OfflineSyncService::sync($offlineTaker, [$failPayload], 'fp-device');
    check('P5 retrying a failed offline order does not duplicate its queue row',
        $retryResult[0]['status'] === 'failed'
        && (int) Database::value(
            'SELECT COUNT(*) FROM offline_sync_queue WHERE client_order_id = ?',
            [$failPayload['client_order_id']]
        ) === 1);
    $noIdResult = OfflineSyncService::sync($offlineTaker, [[
        'provisional_number' => 'OFF-X',
        'lines' => [['menu_item_id' => $offlineItem, 'quantity' => 1]],
    ]]);
    check('P5 offline order without a unique ID is refused',
        $noIdResult[0]['status'] === 'failed'
        && str_contains((string) $noIdResult[0]['error'], 'unique offline order ID'));
    expectDomain('P5 empty offline sync is refused',
        fn () => OfflineSyncService::sync($offlineTaker, []), 'No offline orders');

    section('Phase 5 — insights');
    fp_settings([
        'reorder_window_days' => 14,
        'supplier_lead_days' => 2,
        'slow_moving_threshold' => 5,
        'slow_moving_days' => 30,
        'also_added_enabled' => true,
    ]);
    $insightStock = fp_stock('Insight stock', 0, 10);
    StockService::receiveBatch($insightStock, 20, 'FP-INSIGHT-' . fp_suffix(), null, 3000, null, $admin);
    StockService::move($insightStock, 'sale', -14000, $admin, 'FP insight usage');
    $suggestion = fp_find(InsightService::reorderSuggestions(), 'stock_item_id', $insightStock);
    check('P5 reorder suggestion uses average daily use and lead time',
        $suggestion !== null
        && (int) $suggestion['on_hand_milli'] === 6000
        && (int) $suggestion['daily_use_milli'] === 1000
        && (float) $suggestion['days_left'] === 6.0
        && (int) $suggestion['suggested_milli'] === 14000,
        json_encode($suggestion));
    $insightSupplier = PurchasingService::saveSupplier(
        ['name' => fp_unique('Insight supplier')], [$insightStock], null, $admin
    );
    $draftPo = InsightService::draftPoFromSuggestion($insightSupplier, $insightStock, $admin);
    check('P5 one click drafts a purchase order from the suggestion',
        $draftPo['status'] === 'draft'
        && (int) $draftPo['items'][0]['quantity_milli'] === 14000
        && (int) $draftPo['items'][0]['expected_unit_cost_paisa'] === 3000);
    $plentyStock = fp_stock('Plenty stock', 100, 1);
    expectDomain('P5 no draft PO for an item that does not need reordering',
        fn () => InsightService::draftPoFromSuggestion($insightSupplier, $plentyStock, $admin),
        'no longer needs reordering');

    $forecast = InsightService::peakHourForecast();
    check('P5 forecast stays hidden before four weeks of data',
        $forecast['available'] === false
        && (float) $forecast['weeks_of_data'] < 4
        && $forecast['forecast'] === []
        && str_contains((string) $forecast['message'], '4 weeks'),
        json_encode($forecast));

    $slowItem = fp_item('Slow dish', 40);
    $popularItem = fp_item('Popular dish', 40);
    fp_counter_paid([fp_line($popularItem, 6)]);
    $slow = InsightService::slowMoving();
    $slowRow = fp_find($slow, 'id', $slowItem);
    check('P5 slow-moving list flags items under the threshold',
        $slowRow !== null && (int) $slowRow['sold'] === 0
        && str_contains((string) $slowRow['suggestion'], 'No sales'));
    check('P5 items at or above the threshold are not slow-moving',
        fp_find($slow, 'id', $popularItem) === null);

    $pairA = fp_item('Pair A', 50);
    $pairB = fp_item('Pair B', 50);
    fp_counter_paid([fp_line($pairA), fp_line($pairB)]);
    $also = InsightService::alsoAdded([$pairA]);
    $alsoRow = fp_find($also, 'id', $pairB);
    check('P5 also-added suggests items ordered together',
        $alsoRow !== null && (int) $alsoRow['together'] >= 1);
    fp_settings(['also_added_enabled' => false]);
    check('P5 also-added can be switched off', InsightService::alsoAdded([$pairA]) === []);
    fp_settings(['also_added_enabled' => true]);
    MenuService::setItemSoldOut($pairB, true, 'FP kitchen');
    check('P5 also-added hides sold-out suggestions',
        fp_find(InsightService::alsoAdded([$pairA]), 'id', $pairB) === null);
    MenuService::setItemSoldOut($pairB, false, 'FP kitchen');

    section('Phase 5 — fraud flags');
    fp_settings([
        'fraud_refund_rate_pct' => 100,
        'fraud_cash_shortages' => 50,
        'fraud_cancellations' => 500,
        'fraud_manual_confirmations' => 500,
        'fraud_wallet_corrections' => 2,
    ]);
    $correctedA = fp_customer('Fraud correction A');
    $correctedB = fp_customer('Fraud correction B');
    WalletService::correct((int) $correctedA['id'], 1000, 'FP correction one', $admin);
    WalletService::correct((int) $correctedB['id'], 1000, 'FP correction two', $admin);
    $raised = InsightService::scanFraud();
    $flag = null;
    foreach (InsightService::flags('new') as $row) {
        if ($row['rule_key'] === 'many_wallet_corrections'
            && (int) $row['subject_id'] === (int) $admin['id']) {
            $flag = $row;
        }
    }
    check('P5 fraud scan flags repeated wallet corrections',
        $raised >= 1 && $flag !== null && $flag['status'] === 'new');
    check('P5 fraud scan does not raise the same flag twice in a day',
        InsightService::scanFraud() === 0);
    $adminAfter = Database::fetch('SELECT * FROM users WHERE id = ?', [(int) $admin['id']]);
    check('P5 fraud flag blocks nobody automatically',
        (int) $adminAfter['is_active'] === 1 && (int) $adminAfter['order_blocked'] === 0);
    $canOrder = true;
    try {
        RateLimitService::assertCanPlaceOrder($correctedA);
    } catch (DomainException) {
        $canOrder = false;
    }
    check('P5 corrected customer can still order after a flag', $canOrder === true);
    expectDomain('P5 fraud flag review needs a valid outcome',
        fn () => InsightService::reviewFlag((int) $flag['id'], 'fp_bogus', null, $admin),
        'reviewed or dismissed');
    $reviewedFlag = InsightService::reviewFlag((int) $flag['id'], 'reviewed', 'FP checked', $admin);
    check('P5 admin can review a fraud flag',
        $reviewedFlag['status'] === 'reviewed'
        && (int) $reviewedFlag['reviewed_by_user_id'] === (int) $admin['id']
        && fp_find(InsightService::flags('reviewed'), 'id', $flag['id']) !== null);
}

function fp_phase5_permissions(): void
{
    section('Phase 5 — permission checks (routes that exist)');
    if (!function_exists('http')) {
        echo "  SKIP  HTTP permission checks: tests/run.php http() helper not available\n";
        return;
    }
    $admin = fp_admin();
    $customer = fp_customer('Permission customer');
    $taker = fp_taker('2468', 'Permission taker');

    // Admin-only screens: admin 200, customer 403, guest sent to sign-in.
    $adminPaths = [
        '/admin/stock', '/admin/finance', '/admin/approvals', '/admin/reports',
        '/admin/purchasing', '/admin/feedback', '/admin/insights', '/admin/promotions',
    ];
    $checkedAdmin = 0;
    foreach ($adminPaths as $path) {
        if (!fp_route_exists('GET', $path)) {
            continue;
        }
        $checkedAdmin++;
        fp_sign_in($admin);
        check("P5 admin GET $path", http('GET', $path)->status === 200);
        fp_sign_in($customer);
        check("P5 customer is refused $path", http('GET', $path)->status === 403);
        Auth::logout();
        check("P5 guest is sent to sign-in for $path", http('GET', $path)->status === 303);
    }
    if ($checkedAdmin === 0) {
        echo "  SKIP  admin Phase 2-5 routes not registered yet; checks enable themselves\n";
    }

    // Customer screens.
    $customerPaths = ['/wallet', '/notifications', '/groups'];
    $checkedCustomer = 0;
    foreach ($customerPaths as $path) {
        if (!fp_route_exists('GET', $path)) {
            continue;
        }
        $checkedCustomer++;
        fp_sign_in($customer);
        check("P5 customer GET $path", http('GET', $path)->status === 200);
        Auth::logout();
        check("P5 guest is sent to sign-in for $path", http('GET', $path)->status === 303);
    }
    if ($checkedCustomer === 0) {
        echo "  SKIP  customer Phase 2-5 routes not registered yet; checks enable themselves\n";
    }

    // Counter shift screen.
    if (fp_route_exists('GET', '/counter/shift')) {
        fp_sign_in($taker);
        check('P5 taker GET /counter/shift', http('GET', '/counter/shift')->status === 200);
        fp_sign_in($customer);
        check('P5 customer is refused /counter/shift',
            http('GET', '/counter/shift')->status === 403);
    } else {
        echo "  SKIP  /counter/shift route not registered yet; check enables itself\n";
    }
    fp_sign_in($admin);
}

// ---------- Entry point ----------

/**
 * Runs every Phase 2-5 check through the tests/run.php harness helpers.
 * $context may carry 'admin', 'kitchen' and 'taker' user rows; by default the
 * seeded demo accounts are used. Settings, payment-method switches and the
 * locale are restored after each phase, even when a phase throws.
 */
function run_full_project_tests(array $context = []): void
{
    foreach (['check', 'expectDomain', 'section'] as $helper) {
        if (!function_exists($helper)) {
            throw new RuntimeException(
                "tests/full_project.php needs the $helper() helper from tests/run.php; "
                . 'include it from there after the Phase 1 checks.'
            );
        }
    }
    $GLOBALS['fp_suffix'] = substr(bin2hex(random_bytes(3)), 0, 6);
    $GLOBALS['fp_counter'] = 0;
    $GLOBALS['fp_admin'] = $context['admin']
        ?? Database::fetch("SELECT * FROM users WHERE username = 'admin'");
    $GLOBALS['fp_kitchen'] = $context['kitchen']
        ?? Database::fetch("SELECT * FROM users WHERE username = 'omar'");
    if ($GLOBALS['fp_admin'] === null || $GLOBALS['fp_kitchen'] === null) {
        throw new RuntimeException('Seeded admin/kitchen demo accounts are missing.');
    }
    $GLOBALS['fp_settings_snapshot'] = Settings::all();
    $GLOBALS['fp_methods_snapshot'] = [];
    foreach (PaymentService::methods() as $method) {
        $GLOBALS['fp_methods_snapshot'][$method['code']] = (int) $method['is_enabled'] === 1;
    }
    fp_sign_in($GLOBALS['fp_admin']);
    $GLOBALS['fp_category_id'] = fp_category('Full project category');
    $GLOBALS['fp_counter_taker'] = $context['taker'] ?? fp_taker('2468', 'Counter taker');

    $phases = [
        'Phase 2' => 'fp_phase2',
        'Phase 3' => 'fp_phase3',
        'Phase 3 finance' => 'fp_phase3_finance',
        'Phase 4' => 'fp_phase4',
        'Phase 4 operations' => 'fp_phase4_operations',
        'Phase 5' => 'fp_phase5',
        'Phase 5 permissions' => 'fp_phase5_permissions',
    ];
    foreach ($phases as $label => $phase) {
        try {
            $phase();
        } catch (Throwable $e) {
            check($label . ' completed without an unexpected exception', false,
                get_class($e) . ': ' . $e->getMessage());
        } finally {
            try {
                fp_restore_environment();
                fp_sign_in($GLOBALS['fp_admin']);
            } catch (Throwable) {
                // Restoration is best-effort; the phase result already stands.
            }
        }
    }
}
