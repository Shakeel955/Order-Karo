<?php
declare(strict_types=1);

/**
 * Order Karo full-project test suite (Phases 1-5). Plain PHP, no framework.
 *
 *   php tests/run.php
 *   scripts/test.cmd          (Windows / XAMPP)
 *
 * It rebuilds a separate test database (DB_DATABASE + "_test", or
 * TEST_DB_DATABASE), applies every migration, seeds demo data, then runs
 * service-level and HTTP-level (App::handle) checks. Exit code 0 = all pass.
 * The real database is never touched: the test database name must end in
 * "_test" or the suite refuses to run.
 */

define('BASE_PATH', dirname(__DIR__));

// Point the app at the test database before bootstrap reads .env values.
// Real environment variables win over .env (see Env::get).
$testDb = getenv('TEST_DB_DATABASE') ?: '';
if ($testDb === '') {
    $envFile = BASE_PATH . '/.env';
    $baseDb = 'order_karo';
    if (is_file($envFile)) {
        foreach (file($envFile, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
            if (preg_match('/^DB_DATABASE=(.+)$/', trim($line), $m)) {
                $baseDb = trim($m[1], "\"' ");
            }
        }
    }
    $testDb = $baseDb . '_test';
}
if (!preg_match('/^[A-Za-z0-9_]+_test$/', $testDb)) {
    fwrite(STDERR, "Refusing to run: test database '$testDb' must end in _test.\n");
    exit(1);
}
putenv('DB_DATABASE=' . $testDb);
putenv('APP_ENV=testing');
putenv('APP_DEBUG=true');
putenv('SMS_PROVIDER=log');
putenv('PAYMENT_GATEWAY_SECRET=test-gateway-secret');
$_SERVER['HTTP_HOST'] = 'localhost';

require BASE_PATH . '/app/bootstrap.php';

// Start output buffering so the DB-backed session can start after test output.
ob_start();
register_shutdown_function(static function (): void {
    while (ob_get_level() > 0) {
        ob_end_flush();
    }
});

use App\Core\App;
use App\Core\Auth;
use App\Core\Csrf;
use App\Core\Database;
use App\Core\DomainException;
use App\Core\Migrator;
use App\Core\Request;
use App\Core\Session;
use App\Services\BackupService;
use App\Services\CartService;
use App\Services\CommunicationService;
use App\Services\MenuService;
use App\Services\NotificationService;
use App\Services\OrderService;
use App\Services\PasswordResetService;
use App\Services\PaymentService;
use App\Services\PinService;
use App\Services\ShiftService;
use App\Services\Seeder;
use App\Services\TableService;
use App\Services\UserService;

// ---------- Tiny test harness ----------

$passed = 0;
$failed = 0;
$failures = [];

function check(string $name, bool $condition, string $detail = ''): void
{
    global $passed, $failed, $failures;
    if ($condition) {
        $passed++;
        echo "  PASS  $name\n";
    } else {
        $failed++;
        $failures[] = $name . ($detail !== '' ? " — $detail" : '');
        echo "  FAIL  $name" . ($detail !== '' ? " — $detail" : '') . "\n";
    }
}

function expectDomain(string $name, callable $fn, string $messagePart = ''): void
{
    try {
        $fn();
        check($name, false, 'no exception was thrown');
    } catch (DomainException | \App\Core\ValidationException $e) {
        check($name, $messagePart === '' || str_contains($e->getMessage(), $messagePart), $e->getMessage());
    } catch (Throwable $e) {
        check($name, false, get_class($e) . ': ' . $e->getMessage());
    }
}

function section(string $title): void
{
    echo "\n$title\n";
}

/** One HTTP request through the real router, as the signed-in session. */
function http(string $method, string $path, array $post = [], array $query = [], bool $json = false): \App\Core\Response
{
    $server = ['HTTP_HOST' => 'localhost', 'REQUEST_METHOD' => $method];
    if ($json) {
        $server['HTTP_ACCEPT'] = 'application/json';
        $server['HTTP_X_REQUESTED_WITH'] = 'fetch';
    }
    $request = new Request($method, $path, '', $query, $post, [], $server, [], $json ? $post : null);
    return App::handle($request);
}

function signInAs(array $user): void
{
    Auth::login($user);
}

function userBy(string $column, string $value): array
{
    return Database::fetch("SELECT * FROM users WHERE $column = ?", [$value])
        ?? throw new RuntimeException("seed user $column=$value missing");
}

// ---------- Rebuild the test database ----------

echo "Order Karo tests — database `$testDb`\n";
$server = Database::connect(null);
$server->exec("DROP DATABASE IF EXISTS `$testDb`");
$server->exec("CREATE DATABASE `$testDb` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$pdo = Database::connect($testDb);
Database::useConnection($pdo);
$applied = Migrator::run($pdo);
echo 'Migrations applied: ' . implode(', ', $applied) . "\n";
Seeder::base();
Seeder::demo();
App::boot();

$admin = userBy('username', 'admin');
$taker = userBy('username', 'hira');
$kitchen = userBy('username', 'omar');
$ayesha = userBy('student_id', '2024-0153');
$sara = userBy('student_id', '2024-0211');
check('seed accounts exist', $admin['role'] === 'admin' && $taker['role'] === 'order_taker'
    && $kitchen['role'] === 'kitchen_staff' && $ayesha['role'] === 'customer');

// ---------- Accounts ----------

section('Accounts');
$user = UserService::attemptPassword('2024-0153', Seeder::DEMO_PASSWORD);
check('customer signs in with student ID + password', (int) $user['id'] === (int) $ayesha['id']);
expectDomain('wrong password is refused generically',
    fn () => UserService::attemptPassword('2024-0153', 'WrongPass1'), 'do not match');
check('password policy rejects short passwords', UserService::checkPasswordPolicy('abc1') !== null);
check('password policy rejects letters-only', UserService::checkPasswordPolicy('abcdefgh') !== null);
check('password policy rejects identifier as password',
    UserService::checkPasswordPolicy('2024-0153x', '2024-0153x') !== null);
check('password policy accepts a good password', UserService::checkPasswordPolicy('Chai2026ok', '2024-0153') === null);

// Lockout after 5 failures.
for ($i = 0; $i < 5; $i++) {
    try {
        UserService::attemptPassword('2024-0211', 'WrongPass1');
    } catch (DomainException) {
    }
}
expectDomain('account locks after 5 failed sign-ins',
    fn () => UserService::attemptPassword('2024-0211', Seeder::DEMO_PASSWORD), 'Too many failed attempts');
Database::update('users', ['locked_until' => null, 'failed_sign_ins' => 0], ['id' => (int) $sara['id']]);

// Role guard over HTTP.
signInAs($ayesha);
check('customer gets 403 on admin console', http('GET', '/admin')->status === 403);
check('customer gets 403 on kitchen board', http('GET', '/kitchen')->status === 403);
Auth::logout();
check('guest is sent to sign-in for customer home', http('GET', '/home')->status === 303);

// Password reset cannot be bypassed with a bare id.
$reset = PasswordResetService::request('student_id_otp', '2024-0153');
check('reset request sends a code', $reset['sent'] === true && !empty($reset['token']));
expectDomain('reset with the pre-verification token is refused after rotation check',
    function () use ($reset) {
        // Verify with a wrong code first: must fail and not rotate.
        PasswordResetService::verify($reset['token'], '000000');
    });
// Read the code the log provider wrote, like a student reading their SMS.
$smsLog = (string) @file_get_contents(BASE_PATH . '/storage/logs/sms.log');
preg_match_all('/code is (\d{6})/', $smsLog, $matches);
$code = end($matches[1]);
$verified = PasswordResetService::verify($reset['token'], (string) $code);
check('OTP verify returns a fresh token', !empty($verified['token']) && $verified['token'] !== $reset['token']);
expectDomain('old reset token no longer works',
    fn () => PasswordResetService::reset($reset['token'], 'NewPass2026'));
PasswordResetService::reset($verified['token'], 'NewPass2026');
check('password reset with verified token works',
    (int) UserService::attemptPassword('2024-0153', 'NewPass2026')['id'] === (int) $ayesha['id']);
expectDomain('reset token works only once',
    fn () => PasswordResetService::reset($verified['token'], 'OtherPass2026'));
// Restore demo password for later steps.
Database::update('users', ['password_hash' => password_hash(Seeder::DEMO_PASSWORD, PASSWORD_DEFAULT)], ['id' => (int) $ayesha['id']]);

// ---------- Menu visibility ----------

section('Menu');
$catalog = MenuService::catalog();
$names = [];
foreach ($catalog as $category) {
    foreach ($category['items'] as $item) {
        $names[] = $item['name'];
    }
}
check('customer catalog lists seeded items', in_array('Chicken Sandwich', $names, true) && in_array('Chai', $names, true));
$sandwich = Database::fetch("SELECT * FROM menu_items WHERE name = 'Chicken Sandwich'");
$club = Database::fetch("SELECT * FROM menu_items WHERE name = 'Club Sandwich'");
check('sold-out item is shown as sold out', MenuService::isSoldOut(MenuService::itemForSale((int) $club['id'])));
$search = MenuService::catalog(false, 'sandwich');
$searchNames = array_merge(...array_map(fn ($c) => array_column($c['items'], 'name'), $search ?: [[]]));
check('menu search filters by name', in_array('Chicken Sandwich', $searchNames, true) && !in_array('Chai', $searchNames, true));

// Hidden category disappears for customers, still sells at counter.
$snacks = Database::fetch("SELECT * FROM menu_categories WHERE name = 'Snacks'");
MenuService::setCategoryHidden((int) $snacks['id'], true);
$hiddenNames = [];
foreach (MenuService::catalog() as $category) {
    foreach ($category['items'] as $item) {
        $hiddenNames[] = $item['name'];
    }
}
check('hidden category leaves customer menu', !in_array('Chicken Sandwich', $hiddenNames, true));
$counterNames = [];
foreach (MenuService::catalog(true) as $category) {
    foreach ($category['items'] as $item) {
        $counterNames[] = $item['name'];
    }
}
check('hidden category still sells at counter', in_array('Chicken Sandwich', $counterNames, true));
MenuService::setCategoryHidden((int) $snacks['id'], false);

// ---------- Cart ----------

section('Cart');
CartService::empty((int) $ayesha['id']);
$bread = Database::fetch("SELECT o.id FROM options o JOIN option_groups g ON g.id = o.group_id WHERE g.name = 'Bread' AND o.name = 'Brown bread'");
$cheese = Database::fetch("SELECT o.id FROM options o JOIN option_groups g ON g.id = o.group_id WHERE g.name = 'Extras'");
expectDomain('required option group blocks adding without a choice',
    fn () => CartService::add((int) $ayesha['id'], (int) $sandwich['id'], [], 1), 'Bread');
$cart = CartService::add((int) $ayesha['id'], (int) $sandwich['id'], [(int) $bread['id'], (int) $cheese['id']], 2, 'Less spicy');
check('cart line priced with options', $cart['total_paisa'] === 2 * (28000 + 4000), (string) $cart['total_paisa']);
$cart = CartService::add((int) $ayesha['id'], (int) $sandwich['id'], [(int) $bread['id']], 1);
check('same item, different options = separate line', count($cart['lines']) === 2);
expectDomain('sold-out item cannot be added',
    fn () => CartService::add((int) $ayesha['id'], (int) $club['id'], [], 1), 'sold out');
$chai = Database::fetch("SELECT * FROM menu_items WHERE name = 'Chai'");
CartService::add((int) $ayesha['id'], (int) $chai['id'], [], 1);
Database::update('menu_items', ['price_paisa' => 9000], ['id' => (int) $chai['id']]);
$problems = CartService::checkoutProblems((int) $ayesha['id']);
check('checkout flags the price change', array_filter($problems, fn ($p) => $p['type'] === 'price_changed') !== []);
CartService::acceptPrices((int) $ayesha['id']);
check('accepting prices clears the problem', CartService::checkoutProblems((int) $ayesha['id']) === []);
Database::update('menu_items', ['price_paisa' => 8000], ['id' => (int) $chai['id']]);
CartService::acceptPrices((int) $ayesha['id']);

// ---------- Order + online payment (exit check 1) ----------

section('Ordering and payments');
[$order, $payment] = OrderService::placeFromCart($ayesha, 'table', 'A3', 'card', null);
check('order created with daily number', (bool) preg_match('/^A-\d{3}$/', $order['number']), $order['number']);
check('order awaits payment', $order['status'] === 'awaiting_payment');
check('cart cleared after placing', CartService::count((int) $ayesha['id']) === 0);
check('kitchen board hides awaiting-payment orders', OrderService::kitchenBoard() === []);
$history = Database::fetchAll('SELECT to_status FROM order_status_history WHERE order_id = ? ORDER BY id', [(int) $order['id']]);
check('history shows Placed then Awaiting payment',
    array_column($history, 'to_status') === ['placed', 'awaiting_payment']);

// Forged callback refused; signed callback confirms exactly once.
$payload = ['reference' => $payment['gateway_reference'], 'status' => 'paid', 'amount_paisa' => (int) $payment['amount_paisa']];
expectDomain('forged gateway callback is rejected',
    fn () => PaymentService::handleGatewayCallback($payload, 'forged-signature'));
$result = PaymentService::handleGatewayCallback($payload, PaymentService::signCallback($payload));
check('signed callback confirms the order', OrderService::byId((int) $order['id'])['status'] === 'confirmed');
$again = PaymentService::handleGatewayCallback($payload, PaymentService::signCallback($payload));
check('repeated callback creates no second payment',
    (int) Database::value("SELECT COUNT(*) FROM payments WHERE order_id = ? AND status = 'paid'", [(int) $order['id']]) === 1);
// Phase 3: a customer can cancel a Confirmed order before Preparing for a
// full refund (P3-CAN-09). Use a separate order so the main flow continues.
CartService::add((int) $sara['id'], (int) $chai['id'], [], 1);
[$cancelOrder, $cancelPayment] = OrderService::placeFromCart($sara, 'counter', null, 'card', null);
$cancelPayload = ['reference' => $cancelPayment['gateway_reference'], 'status' => 'paid', 'amount_paisa' => (int) $cancelPayment['amount_paisa']];
PaymentService::handleGatewayCallback($cancelPayload, PaymentService::signCallback($cancelPayload));
$cancelledConfirmed = OrderService::cancelByCustomer($sara, $cancelOrder['public_id'], 'Changed my mind');
check('customer cancels a confirmed order for a full refund',
    $cancelledConfirmed['status'] === 'refunded'
    && (int) $cancelledConfirmed['refunded_paisa'] === (int) $cancelOrder['total_paisa']);
expectDomain('lifecycle cannot skip Preparing to Completed',
    fn () => OrderService::complete((int) $order['id'], $taker));

// Kitchen flow: item Pending -> Preparing -> Ready; shelf item already Ready.
$board = OrderService::kitchenBoard();
check('confirmed order reaches kitchen board', count($board) === 1);
$items = $board[0]['items'];
$kitchenItem = null;
foreach ($items as $item) {
    if ($item['fulfilment_source'] === 'kitchen' && $item['status'] === 'pending') {
        $kitchenItem = $item;
    }
    if ($item['name'] === 'Chai') {
        check('kitchen item starts pending', $item['status'] === 'pending');
    }
}
expectDomain('item cannot skip Preparing',
    fn () => OrderService::setItemStatus((int) $kitchenItem['id'], 'ready', $kitchen));
foreach ($items as $item) {
    if ($item['status'] === 'pending') {
        OrderService::setItemStatus((int) $item['id'], 'preparing', $kitchen);
    }
}
check('first item preparing moves order to Preparing',
    OrderService::byId((int) $order['id'])['status'] === 'preparing');
foreach (OrderService::detail(OrderService::byId((int) $order['id']))['items'] as $item) {
    if ($item['status'] === 'preparing') {
        OrderService::setItemStatus((int) $item['id'], 'ready', $kitchen);
    }
}
check('all items ready moves order to Ready', OrderService::byId((int) $order['id'])['status'] === 'ready');
$queue = OrderService::counterQueue();
check('ready order is in the counter queue', array_filter($queue, fn ($o) => (int) $o['id'] === (int) $order['id']) !== []);
OrderService::complete((int) $order['id'], $taker);
check('order taker completes the order', OrderService::byId((int) $order['id'])['status'] === 'completed');

// ---------- Cash at counter (exit check 2) + Quick Add/barcode ----------

section('Counter and cash');
$shelf = MenuService::shelfItems();
check('Quick Add shelf lists packaged items', array_filter($shelf, fn ($i) => $i['name'] === 'Biscuits') !== []);
$biscuits = Database::fetch("SELECT * FROM menu_items WHERE name = 'Biscuits'");
$byBarcode = MenuService::byBarcode((string) $biscuits['barcode']);
check('barcode finds the shelf item', $byBarcode !== null && $byBarcode['name'] === 'Biscuits');
check('unknown barcode finds nothing', MenuService::byBarcode('0000000000000') === null);
[$walkIn] = OrderService::placeCounterOrder($taker, [
    ['menu_item_id' => (int) $biscuits['id'], 'option_ids' => [], 'quantity' => 2],
    ['menu_item_id' => (int) $chai['id'], 'option_ids' => [], 'quantity' => 1],
], 'Walk-in student', null, null, null);
check('walk-in order channel is counter', $walkIn['channel'] === 'counter');
// Phase 3: cash needs an open shift and the taker PIN (BR-07, P3-SHF-02).
expectDomain('cash without an open shift is refused',
    fn () => PaymentService::takeCash((int) $walkIn['id'], $taker, 20000, '1234'), 'shift');
check('demo taker PIN is seeded', PinService::hasPin($taker));
$taker = userBy('username', 'hira');
$shift = ShiftService::open($taker, 50000);
check('taker opens a shift with a float', $shift['status'] === 'open');
expectDomain('cash below the total is refused',
    fn () => PaymentService::takeCash((int) $walkIn['id'], $taker, 10000, '1234'), 'less than');
$paidCash = PaymentService::takeCash((int) $walkIn['id'], $taker, 20000, '1234');
check('cash records the shift', (int) $paidCash['shift_id'] === (int) $shift['id']);
check('cash taken with change due', (int) $paidCash['change_due_paisa'] === 20000 - (int) $walkIn['total_paisa']);
check('cash records the taker', (int) $paidCash['confirmed_by_user_id'] === (int) $taker['id']);
$cashToday = PaymentService::cashTodayFor((int) $taker['id']);
check('taker sees own cash today', $cashToday['total_paisa'] === (int) $walkIn['total_paisa']);
// Chai is kitchen, biscuits inventory: finish it.
foreach (OrderService::detail(OrderService::byId((int) $walkIn['id']))['items'] as $item) {
    if ($item['name'] === 'Biscuits') {
        check('inventory item is Ready on payment', $item['status'] === 'ready');
    }
    if ($item['status'] === 'pending') {
        OrderService::setItemStatus((int) $item['id'], 'preparing', $kitchen);
        OrderService::setItemStatus((int) $item['id'], 'ready', $kitchen);
    }
}
OrderService::complete((int) $walkIn['id'], $taker);
check('walk-in order completes', OrderService::byId((int) $walkIn['id'])['status'] === 'completed');

// ---------- Manual bank-transfer confirmation (exit check 3) ----------

section('Manual confirmation');
CartService::add((int) $sara['id'], (int) $chai['id'], [], 1);
[$bankOrder] = OrderService::placeFromCart($sara, 'counter', null, 'bank_transfer', null);
expectDomain('manual confirmation needs a reason',
    fn () => PaymentService::confirmManually($bankOrder['public_id'], $admin, ''));
$manual = PaymentService::confirmManually($bankOrder['public_id'], $admin, 'Transfer seen in bank app');
check('manual confirmation confirms the order', OrderService::byId((int) $bankOrder['id'])['status'] === 'confirmed');
check('order is flagged manual', (int) OrderService::byId((int) $bankOrder['id'])['manual_confirmation'] === 1);
check('manual payment records confirmer and reason',
    (int) $manual['confirmed_by_user_id'] === (int) $admin['id'] && $manual['reason'] !== '');
foreach (OrderService::detail(OrderService::byId((int) $bankOrder['id']))['items'] as $item) {
    if ($item['status'] === 'pending') {
        OrderService::setItemStatus((int) $item['id'], 'preparing', $kitchen);
        OrderService::setItemStatus((int) $item['id'], 'ready', $kitchen);
    }
}
OrderService::complete((int) $bankOrder['id'], $taker);

// Failed card payment, retry, cancel, expiry.
CartService::add((int) $sara['id'], (int) $chai['id'], [], 1);
[$retryOrder, $retryPayment] = OrderService::placeFromCart($sara, 'counter', null, 'card', null);
$failPayload = ['reference' => $retryPayment['gateway_reference'], 'status' => 'failed', 'amount_paisa' => (int) $retryPayment['amount_paisa']];
PaymentService::handleGatewayCallback($failPayload, PaymentService::signCallback($failPayload));
check('failed payment leaves order awaiting payment',
    OrderService::byId((int) $retryOrder['id'])['status'] === 'awaiting_payment');
[, $retry2] = PaymentService::retry(OrderService::byId((int) $retryOrder['id']), 'cash');
check('retry creates a fresh attempt', $retry2['method'] === 'cash' && $retry2['status'] === 'pending');
OrderService::cancelByCustomer($sara, $retryOrder['public_id']);
check('customer cancels an unpaid order', OrderService::byId((int) $retryOrder['id'])['status'] === 'cancelled');

CartService::add((int) $sara['id'], (int) $chai['id'], [], 1);
[$expiryOrder] = OrderService::placeFromCart($sara, 'counter', null, 'cash', null);
Database::update('orders', ['placed_at' => \App\Core\Clock::addMinutes(-30), 'expires_at' => \App\Core\Clock::addMinutes(-10)], ['id' => (int) $expiryOrder['id']]);
$alerts = NotificationService::alertOverdueUnpaid();
check('unpaid alert fires once', $alerts >= 1 && NotificationService::alertOverdueUnpaid() === 0);
$expired = OrderService::expireUnpaid();
check('unpaid order expires with reason expired',
    $expired >= 1 && OrderService::byId((int) $expiryOrder['id'])['cancel_reason'] === 'expired');

// ---------- Admin console, payments totals, audit ----------

section('Admin, audit, settings');
$adminOrders = OrderService::adminList([]);
check('admin list sees the orders', count($adminOrders) >= 4);
$paidOnly = OrderService::adminList(['payment' => 'paid']);
check('admin payment filter works', array_filter($paidOnly, fn ($o) => $o['status'] === 'awaiting_payment') === []);
$payments = PaymentService::adminList(['status' => 'paid']);
$sum = array_sum(array_map(fn ($p) => (int) $p['amount_paisa'], $payments['rows']));
check('payments total equals sum of rows shown', (int) $payments['totals']['paid_total'] === $sum);
$auditCount = (int) Database::value('SELECT COUNT(*) FROM audit_log');
check('audit log has entries', $auditCount > 10, (string) $auditCount);
try {
    Database::run('UPDATE audit_log SET action = ? WHERE id = 1', ['tampered']);
    check('audit log is add-only (update blocked)', false);
} catch (Throwable) {
    check('audit log is add-only (update blocked)', true);
}
try {
    Database::run('DELETE FROM audit_log WHERE id = 1');
    check('audit log is add-only (delete blocked)', false);
} catch (Throwable) {
    check('audit log is add-only (delete blocked)', true);
}
\App\Core\Settings::setMany(['unpaid_expiry_minutes' => 25]);
check('settings change applies at once', \App\Core\Settings::int('unpaid_expiry_minutes') === 25);
\App\Core\Settings::setMany(['unpaid_expiry_minutes' => 20]);

// ---------- Communication, presence, table board ----------

section('Communication and tables');
CommunicationService::sendMessage($taker, 'kitchen', 'A3 is in a hurry please');
check('kitchen sees the unread message', CommunicationService::unreadFor('kitchen') !== []);
CommunicationService::acknowledgeMessages('kitchen', $kitchen);
check('acknowledging clears the banner', CommunicationService::unreadFor('kitchen') === []);
expectDomain('message over 200 characters is refused',
    fn () => CommunicationService::sendMessage($taker, 'kitchen', str_repeat('x', 201)));
$alertOrder = OrderService::byId((int) $order['id']);
CommunicationService::addHandover($taker, 'counter', 'Chai milk runs low at 4pm');
check('handover waits for the next counter person',
    CommunicationService::pendingHandover($taker) === []); // author already read it
$otherTaker = $taker;
$otherTaker['id'] = 999999;
check('handover shows to another counter account', CommunicationService::pendingHandover($otherTaker) !== []);
CommunicationService::reportItem($kitchen, (int) $chai['id'], 'Chai', 'Milk finished');
check('item report notifies Admin', NotificationService::unreadCount() > 0);
$board = TableService::board(true);
check('table board lists tables', count($board) === 10);
$studentBoard = TableService::board(false);
check('student board hides totals', array_filter($studentBoard, fn ($t) => $t['total_paisa'] > 0) === []);

// Sold-out toggle reaches the catalog flag.
MenuService::setItemSoldOut((int) $chai['id'], true);
check('sold-out toggle marks the item', MenuService::isSoldOut(MenuService::itemForSale((int) $chai['id'])));
MenuService::setItemSoldOut((int) $chai['id'], false);

// Reorder keeps per-category order.
$chaiId = (int) $chai['id'];
$coffee = Database::fetch("SELECT * FROM menu_items WHERE name = 'Cold Coffee'");
MenuService::reorder('item', [(int) $coffee['id'], $chaiId]);
check('reorder renumbers inside the category',
    (int) Database::value('SELECT sort_order FROM menu_items WHERE id = ?', [(int) $coffee['id']]) === 0);

// ---------- HTTP screens per role ----------

section('HTTP screens');
signInAs($ayesha);
foreach (['/home', '/menu', '/menu/items/' . $sandwich['id'], '/cart', '/orders', '/profile'] as $path) {
    $response = http('GET', $path);
    check("customer GET $path", $response->status === 200, (string) $response->status);
}
$menuHtml = http('GET', '/menu')->content;
check('customer menu shows items', str_contains($menuHtml, 'Chicken Sandwich'));
signInAs($taker);
foreach (['/counter', '/counter/orders/new', '/counter/cash', '/counter/menu', '/tables'] as $path) {
    $response = http('GET', $path);
    check("counter GET $path", $response->status === 200, (string) $response->status);
}
signInAs($kitchen);
check('kitchen GET /kitchen', http('GET', '/kitchen')->status === 200);
signInAs($admin);
foreach (['/admin', '/admin/orders', '/admin/payments', '/admin/kitchen', '/admin/users', '/admin/menu',
          '/admin/tables', '/admin/messages', '/admin/audit', '/admin/notifications', '/admin/backups',
          '/admin/settings', '/tables'] as $path) {
    $response = http('GET', $path);
    check("admin GET $path", $response->status === 200, (string) $response->status);
}
$adminHtml = http('GET', '/admin')->content;
check('admin sidebar links the full-project sections',
    str_contains($adminHtml, '>Stock<') && str_contains($adminHtml, '>Finance<')
    && str_contains($adminHtml, '>Reports<'));
check('table link redirects a customer to the menu', (function () {
    signInAs(userBy('student_id', '2024-0153'));
    return http('GET', '/t/A3')->status === 303;
})());
check('health endpoint answers', http('GET', '/health')->status === 200);
// Mock gateway page renders for a pending attempt.
CartService::add((int) $sara['id'], (int) $chai['id'], [], 1);
[, $gatewayPayment] = OrderService::placeFromCart($sara, 'counter', null, 'card', null);
$gatewayPage = http('GET', '/gateway/mock/pay/' . $gatewayPayment['gateway_reference']);
check('mock gateway page renders', $gatewayPage->status === 200
    && str_contains($gatewayPage->content, 'Mock payment gateway'), (string) $gatewayPage->status);
OrderService::cancelByCustomer($sara, OrderService::byId((int) $gatewayPayment['order_id'])['public_id']);

// ---------- Phases 2-5 (full project) ----------

require __DIR__ . '/full_project.php';
run_full_project_tests();

require __DIR__ . '/phase2_storage.php';
run_phase2_storage_tests();
require __DIR__ . '/phase3_scheduler.php';
run_phase3_scheduler_tests();
require __DIR__ . '/phase4_manual.php';
run_phase4_manual_tests();
require __DIR__ . '/phase5_pwa.php';
run_phase5_pwa_tests();
run_phase5_guest_tests();
run_phase5_push_tests();
run_phase6_tests();
run_phase7_tests();
run_schema_drift_tests();
run_campaign_tests();
run_custom_role_tests();
require __DIR__ . '/a11y.php';
run_a11y_tests();
run_a11y_layout_tests();
run_phase9_tests();
require __DIR__ . '/order_changes.php';
run_order_change_tests();
run_table_admin_tests();
run_staff_login_tests();
run_legal_tests();
require __DIR__ . '/phase1_security.php';
run_phase1_security_tests();

// ---------- Backup and restore (exit check) ----------

section('Backup and restore');
putenv('MYSQLDUMP_PATH=');
$backup = BackupService::run('test');
check('backup succeeds and is logged', $backup['status'] === 'success' && (int) $backup['file_size'] > 0);
$backupPath = BackupService::backupDir() . '/' . $backup['file_name'];
check('backup file exists', is_file($backupPath));
$restoreDb = $testDb . '_restore';
$restoreDb = preg_replace('/_test_restore$/', '_restore_test', $restoreDb);
$command = sprintf(
    '%s %s %s --database=%s --yes 2>&1',
    escapeshellarg(PHP_BINARY),
    escapeshellarg(BASE_PATH . '/scripts/restore.php'),
    escapeshellarg($backupPath),
    escapeshellarg($restoreDb)
);
$output = [];
$exit = 0;
putenv('DB_DATABASE=' . $testDb);
exec($command, $output, $exit);
check('restore into a clean database passes', $exit === 0, implode(' ', $output));
$restored = Database::connect($restoreDb);
$restoredOrders = (int) $restored->query('SELECT COUNT(*) FROM orders')->fetchColumn();
check('restored database has the orders', $restoredOrders >= 4, (string) $restoredOrders);
$server->exec("DROP DATABASE IF EXISTS `$restoreDb`");
@unlink($backupPath);

// ---------- Summary ----------

echo "\n========================================\n";
echo "Passed: $passed   Failed: $failed\n";
if ($failures !== []) {
    echo "Failures:\n";
    foreach ($failures as $failure) {
        echo "  - $failure\n";
    }
    exit(1);
}
echo "All tests passed.\n";
exit(0);
