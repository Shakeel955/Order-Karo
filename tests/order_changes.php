<?php
declare(strict_types=1);

use App\Core\Database;
use App\Core\Session;
use App\Services\CartService;
use App\Services\OrderChangeService;
use App\Services\OrderService;
use App\Services\PaymentService;
use App\Services\WalletService;

/** Customer changes after placing: edit unpaid orders, add-ons and rebuild for paid ones. */
function run_order_change_tests(): void
{
    section('Order changes after placing');

    $customer = fp_customer('Changer');
    $other = fp_customer('Other changer');
    $burger = fp_item('Change burger', 400);
    $fries = fp_item('Change fries', 150);
    $cola = fp_item('Change cola', 100);

    // ---- unpaid (cash) order: free editing ----
    CartService::empty((int) $customer['id']);
    CartService::add((int) $customer['id'], $burger, [], 1);
    CartService::add((int) $customer['id'], $fries, [], 1);
    [$order] = OrderService::placeFromCart($customer, 'counter', null, 'cash');
    $token = $order['public_id'];
    check('an unpaid order can be edited', OrderChangeService::canEdit($order) && OrderChangeService::canAddMore($order));
    $items = OrderService::detail($order)['items'];
    $burgerLine = array_values(array_filter($items, fn ($i) => (int) $i['menu_item_id'] === $burger))[0];
    $friesLine = array_values(array_filter($items, fn ($i) => (int) $i['menu_item_id'] === $fries))[0];

    $order = OrderChangeService::setQuantity($customer, $token, (int) $burgerLine['id'], 3);
    check('raising a quantity re-prices the order', (int) $order['subtotal_paisa'] === 3 * 40000 + 15000, (string) $order['subtotal_paisa']);
    $pending = Database::fetch("SELECT * FROM payments WHERE order_id = ? AND status = 'pending'", [(int) $order['id']]);
    check('the waiting payment asks for the new total', $pending !== null && (int) $pending['amount_paisa'] === (int) $order['total_paisa']);

    CartService::empty((int) $customer['id']);
    CartService::add((int) $customer['id'], $cola, [], 2);
    $order = OrderChangeService::addCartToOrder($customer, $token);
    check('cart items are added to the unpaid order', (int) $order['subtotal_paisa'] === 3 * 40000 + 15000 + 2 * 10000
        && count(OrderService::detail($order)['items']) === 3);
    check('the cart is empty after adding', CartService::count((int) $customer['id']) === 0);

    $order = OrderChangeService::setQuantity($customer, $token, (int) $friesLine['id'], 0);
    check('removing an item re-prices the order', (int) $order['subtotal_paisa'] === 3 * 40000 + 2 * 10000
        && count(OrderService::detail($order)['items']) === 2);
    $pending = Database::fetch("SELECT * FROM payments WHERE order_id = ? AND status = 'pending'", [(int) $order['id']]);
    check('the waiting payment follows the removal', (int) $pending['amount_paisa'] === (int) $order['total_paisa']);
    $history = Database::fetchAll("SELECT reason FROM order_status_history WHERE order_id = ? AND reason LIKE 'Items changed%'", [(int) $order['id']]);
    check('every change is recorded in the order history', count($history) === 3);
    check('every change is audited', (int) Database::value(
        "SELECT COUNT(*) FROM audit_log WHERE action = 'order_items_changed_by_customer' AND record_id = ?", [(int) $order['id']]
    ) === 3);

    $items = OrderService::detail($order)['items'];
    expectDomain('the last item cannot be removed', function () use ($customer, $token, $items): void {
        OrderChangeService::setQuantity($customer, $token, (int) $items[0]['id'], 0);
        OrderChangeService::setQuantity($customer, $token, (int) $items[1]['id'], 0);
    }, 'at least one item');
    expectDomain('a silly quantity is refused', fn () => OrderChangeService::setQuantity($customer, $token, (int) $items[0]['id'], 99), 'between 1 and 20');
    expectDomain('another customer cannot edit the order', fn () => OrderChangeService::setQuantity($other, $token, (int) $items[0]['id'], 2), 'does not exist');

    // ---- promo / loyalty orders are not edited in place ----
    $blocked = fp_order((int) $order['id']);
    Database::update('orders', ['loyalty_points_redeemed' => 50], ['id' => (int) $order['id']]);
    check('an order with loyalty points cannot be edited', OrderChangeService::editBlocker(fp_order((int) $order['id'])) !== null);
    Database::update('orders', ['loyalty_points_redeemed' => 0], ['id' => (int) $order['id']]);

    // ---- confirmed order: the customer cannot change it, staff can ----
    [$paidOrder] = fp_customer_order($customer, $burger, 1, 'card');
    $paidOrder = fp_order((int) $paidOrder['id']);
    check('a paid order is Confirmed', $paidOrder['status'] === 'confirmed');
    check('the customer cannot edit a confirmed order', !OrderChangeService::canEdit($paidOrder) && !OrderChangeService::canAddMore($paidOrder));
    $paidItem = OrderService::detail($paidOrder)['items'][0];
    expectDomain('changing a confirmed order quantity is refused', fn () => OrderChangeService::setQuantity($customer, $paidOrder['public_id'], (int) $paidItem['id'], 2), 'cannot be changed');
    expectDomain('adding the cart to a confirmed order is refused', function () use ($customer, $paidOrder, $cola): void {
        CartService::add((int) $customer['id'], $cola, [], 1);
        OrderChangeService::addCartToOrder($customer, $paidOrder['public_id']);
    }, 'cannot be changed');
    check('staff can add items to a confirmed order', OrderChangeService::staffCanAdd($paidOrder));

    $taker = fp_taker('2468', 'Changer taker');
    $addOn = OrderChangeService::staffAddOn($taker, $paidOrder, [fp_line($cola, 2)], 'no ice');
    check('the Order Taker adds items as a linked add-on', OrderChangeService::isAddOn($addOn)
        && str_contains((string) $addOn['customer_note'], 'no ice') && (int) $addOn['subtotal_paisa'] === 2 * 10000);
    check('the add-on belongs to the same customer and table', (int) $addOn['customer_user_id'] === (int) $customer['id']
        && ($addOn['table_number'] ?? null) === ($paidOrder['table_number'] ?? null));
    check('the add-on is listed on the original bill', count(OrderChangeService::addOns($paidOrder)) === 1
        && (int) OrderChangeService::addOns($paidOrder)[0]['id'] === (int) $addOn['id']);
    check('the add-on knows its parent', (int) (OrderChangeService::parentOf($addOn)['id'] ?? 0) === (int) $paidOrder['id']);
    expectDomain('an add-on cannot take add-ons', fn () => OrderChangeService::staffAddOn($taker, $addOn, [fp_line($cola, 1)]), 'cannot be added');
    $admin = fp_admin();
    $adminAddOn = OrderChangeService::staffAddOn($admin, $paidOrder, [fp_line($fries, 1)]);
    check('an Admin can add items too', OrderChangeService::isAddOn($adminAddOn) && count(OrderChangeService::addOns($paidOrder)) === 2);
    expectDomain('a customer cannot use the staff add-on', fn () => OrderChangeService::staffAddOn($customer, $paidOrder, [fp_line($cola, 1)]), 'Only the counter');
    check('add-ons are audited', (int) Database::value(
        "SELECT COUNT(*) FROM audit_log WHERE action = 'order_add_on_created' AND record_id = ?", [(int) $paidOrder['id']]
    ) === 2);

    // pages
    signInAs($customer);
    $page = http('GET', '/orders/' . $paidOrder['public_id']);
    check('confirmed order page says to ask at the counter', $page->status === 200
        && str_contains($page->content, 'ask at the counter') && !str_contains($page->content, '/add-more')
        && str_contains($page->content, 'Added later'), (string) $page->status);
    $unpaidPage = http('GET', '/orders/' . $token);
    check('unpaid order page shows quantity controls', str_contains($unpaidPage->content, '/items/')
        && str_contains($unpaidPage->content, 'Add more items'));
    $addMore = http('GET', '/orders/' . $paidOrder['public_id'] . '/add-more');
    check('add more is refused for a confirmed order', !in_array($addMore->status, [200], true)
        && Session::get('add_to_order') !== $paidOrder['public_id']);
    $addMoreUnpaid = http('GET', '/orders/' . $token . '/add-more');
    check('add more works for an unpaid order', in_array($addMoreUnpaid->status, [302, 303], true)
        && Session::get('add_to_order') === $token);
    CartService::empty((int) $customer['id']);
    CartService::add((int) $customer['id'], $cola, [], 1);
    $cartPage = http('GET', '/cart');
    check('the cart offers Add to order for an unpaid order', str_contains($cartPage->content, '/add-cart') && str_contains($cartPage->content, $order['number']));
    Session::forget('add_to_order');
    CartService::empty((int) $customer['id']);

    signInAs($taker);
    $counterForm = http('GET', '/counter/orders/' . $paidOrder['id'] . '/add-items');
    check('the counter add-items page renders', $counterForm->status === 200 && str_contains($counterForm->content, 'Change cola'), (string) $counterForm->status);
    $counterPost = http('POST', '/counter/orders/' . $paidOrder['id'] . '/add-items', ['qty' => [$cola => 1], '_csrf' => \App\Core\Csrf::token()]);
    check('the counter can post an add-on', in_array($counterPost->status, [302, 303], true) && count(OrderChangeService::addOns($paidOrder)) === 3, $counterPost->status . ' ' . json_encode(Session::get('_flash', Session::flashes())) . ' ' . count(OrderChangeService::addOns($paidOrder)));
    signInAs($admin);
    $adminForm = http('GET', '/admin/orders/' . $paidOrder['public_id'] . '/add-items');
    check('the admin add-items page renders', $adminForm->status === 200 && str_contains($adminForm->content, 'Remove items (refund)'), (string) $adminForm->status);
    check('the admin order page links to Add items', str_contains(http('GET', '/admin/orders/' . $paidOrder['public_id'])->content, '/add-items'));
    signInAs($customer);
    check('a customer cannot open the staff page', http('GET', '/counter/orders/' . $paidOrder['id'] . '/add-items')->status !== 200);

    // started orders can still take an add-on; completed ones cannot
    $late = fp_customer('Late changer');
    [$started] = fp_customer_order($late, $burger, 1, 'card');
    $startItem = OrderService::detail(fp_order((int) $started['id']))['items'][0];
    OrderService::setItemStatus((int) $startItem['id'], 'preparing', fp_kitchen());
    check('a started order still takes an add-on', OrderChangeService::staffCanAdd(fp_order((int) $started['id'])));
    $done = fp_complete((int) fp_customer_order($late, $burger, 1, 'card')[0]['id']);
    check('a completed order takes no add-on', !OrderChangeService::staffCanAdd($done));
}

/** Admin tables and areas through the real routes (adding an area used to hit the table-rename route). */
function run_table_admin_tests(): void
{
    section('Admin tables and areas over HTTP');
    signInAs(fp_admin());
    $csrf = \App\Core\Csrf::token();
    $name = 'HTTP area ' . fp_suffix();
    $r = http('POST', '/admin/tables/areas', ['name' => $name, '_csrf' => $csrf]);
    $area = Database::fetch('SELECT * FROM table_areas WHERE name = ?', [$name]);
    check('an area can be added', in_array($r->status, [302, 303], true) && $area !== null);
    $r = http('POST', '/admin/tables/areas/' . $area['id'], ['name' => $name . ' renamed', '_csrf' => $csrf]);
    check('an area can be renamed', Database::value('SELECT name FROM table_areas WHERE id = ?', [(int) $area['id']]) === $name . ' renamed');
    $number = 'T' . fp_suffix();
    http('POST', '/admin/tables', ['number' => $number, 'area_id' => $area['id'], '_csrf' => $csrf]);
    $table = Database::fetch('SELECT * FROM cafe_tables WHERE number = ?', [$number]);
    check('a table can be added to the area', $table !== null && (int) $table['area_id'] === (int) $area['id']);
    http('POST', '/admin/tables/areas/' . $area['id'] . '/delete', ['_csrf' => $csrf]);
    check('an area in use cannot be deleted', Database::exists('SELECT 1 FROM table_areas WHERE id = ?', [(int) $area['id']]));
    http('POST', '/admin/tables/' . $table['id'] . '/deactivate', ['_csrf' => $csrf]);
    check('a table can be deactivated', (int) Database::value('SELECT is_active FROM cafe_tables WHERE id = ?', [(int) $table['id']]) === 0);
    http('POST', '/admin/tables/' . $table['id'] . '/delete', ['_csrf' => $csrf]);
    check('an unused table can be deleted', !Database::exists('SELECT 1 FROM cafe_tables WHERE id = ?', [(int) $table['id']]));
    http('POST', '/admin/tables/areas/' . $area['id'] . '/delete', ['_csrf' => $csrf]);
    check('an empty area can be deleted', !Database::exists('SELECT 1 FROM table_areas WHERE id = ?', [(int) $area['id']]));
}

/** Staff sign in with their username however it is capitalised, and the admin edit page loads. */
function run_staff_login_tests(): void
{
    section('Staff username sign-in and user edit page');
    $name = 'Mixed.' . fp_suffix();
    $staff = fp_user('order_taker', 'Mixed case staff');
    Database::update('users', ['username' => $name], ['id' => (int) $staff['id']]);
    check('username lookup ignores case', (int) (\App\Services\UserService::findByIdentifier(strtoupper($name))['id'] ?? 0) === (int) $staff['id']
        && (int) (\App\Services\UserService::findByIdentifier(strtolower($name))['id'] ?? 0) === (int) $staff['id']);
    signInAs(fp_admin());
    $page = http('GET', '/admin/users/' . $staff['id']);
    check('the admin edit-user page loads', $page->status === 200 && str_contains($page->content, 'Mixed case staff'), (string) $page->status);
}

/** Public legal pages. */
function run_legal_tests(): void
{
    section('Privacy, terms and robots');
    \App\Core\Auth::logout();
    $privacy = http('GET', '/privacy');
    $terms = http('GET', '/terms');
    $robots = http('GET', '/robots.txt');
    check('the privacy policy is public', $privacy->status === 200 && str_contains($privacy->content, 'Privacy policy') && str_contains($privacy->content, 'What we collect'));
    check('the terms are public', $terms->status === 200 && str_contains($terms->content, 'Terms of use') && str_contains($terms->content, 'Payments and refunds'));
    check('robots.txt hides staff areas', $robots->status === 200 && str_contains((string) $robots->content, 'Disallow: /admin'));
    check('sign-in links to both pages', str_contains(http('GET', '/sign-in')->content, '/privacy') && str_contains(http('GET', '/sign-in')->content, '/terms'));
    check('sign-up links to both pages', str_contains(http('GET', '/sign-up')->content, '/terms') && str_contains(http('GET', '/sign-up')->content, '/privacy'));
}
