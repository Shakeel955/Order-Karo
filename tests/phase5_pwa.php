<?php
declare(strict_types=1);

use App\Core\Settings;

/** Phase 5: installable app plumbing (service worker, offline page, asset links, Get-the-app settings). */
function run_phase5_pwa_tests(): void
{
    section('Phase 5 installable app');

    $sw = http('GET', '/sw.js');
    check('service worker is served as JavaScript', $sw->status === 200 && str_contains((string) ($sw->headers['Content-Type'] ?? ''), 'javascript'));
    check('service worker may control the whole site', ($sw->headers['Service-Worker-Allowed'] ?? '') === '/');
    check('service worker never caches page navigations', str_contains((string) $sw->content, "req.mode === 'navigate'") && str_contains((string) $sw->content, 'fetch(req).catch'));

    $off = http('GET', '/offline-shell');
    check('offline page is public and has no scripts', $off->status === 200 && !str_contains((string) $off->content, '<script'));

    Settings::setMany(['app_package_name' => '', 'app_sha256_fingerprint' => '']);
    check('asset links stay 404 until the signing key is entered', http('GET', '/.well-known/assetlinks.json')->status === 404);
    Settings::setMany(['app_package_name' => 'pk.orderkaro.app', 'app_sha256_fingerprint' => 'aa:bb:cc']);
    $links = http('GET', '/.well-known/assetlinks.json');
    $body = json_decode((string) $links->content, true) ?: [];
    check('asset links name the app and its key', ($body[0]['target']['package_name'] ?? '') === 'pk.orderkaro.app'
        && ($body[0]['target']['sha256_cert_fingerprints'][0] ?? '') === 'AA:BB:CC');
    Settings::setMany(['app_package_name' => '', 'app_sha256_fingerprint' => '']);

    check('manifest opens the app surface', str_contains((string) file_get_contents(BASE_PATH . '/public/assets/brand/manifest.webmanifest'), 'source=app'));
}

function run_phase5_guest_tests(): void
{
    section('Phase 5 guest ordering and landing');
    $table = \App\Core\Database::fetch('SELECT number FROM cafe_tables WHERE is_active = TRUE LIMIT 1');
    $number = (string) $table['number'];
    \App\Core\Auth::logout();
    Settings::setMany(['guest_ordering_enabled' => '1']);
    $page = http('GET', '/t/' . rawurlencode($number));
    check('table QR offers ordering without an account', $page->status === 200 && str_contains((string) $page->content, 'Order as guest'));

    $before = (int) \App\Core\Database::value('SELECT COUNT(*) FROM users');
    $start = http('POST', '/t/' . rawurlencode($number) . '/guest', ['_csrf' => \App\Core\Csrf::token(), 'name' => 'Test Guest']);
    check('guest start signs in and goes to the menu', in_array($start->status, [302, 303], true));
    $guest = \App\Core\Database::fetch('SELECT * FROM users ORDER BY id DESC LIMIT 1');
    check('guest is a customer with no identifiers', (int) \App\Core\Database::value('SELECT COUNT(*) FROM users') === $before + 1
        && \App\Services\UserService::isGuest($guest) && $guest['full_name'] === 'Test Guest');
    check('guests are hidden from the admin user list', !in_array((int) $guest['id'], array_map(fn ($u) => (int) $u['id'], \App\Controllers\Admin\UsersController::search('', '', '')[0]), true));

    \App\Core\Database::run('UPDATE users SET created_at = ? WHERE id = ?', [\App\Core\Clock::addSeconds(-200000), (int) $guest['id']]);
    check('idle guests are cleaned up', \App\Services\UserService::purgeIdleGuests() >= 1
        && \App\Core\Database::fetch('SELECT id FROM users WHERE id = ?', [(int) $guest['id']]) === null);

    Settings::setMany(['guest_ordering_enabled' => '0']);
    $off = http('GET', '/t/' . rawurlencode($number));
    check('guest ordering can be switched off', !str_contains((string) $off->content, 'Order as guest'));
    Settings::setMany(['guest_ordering_enabled' => '1']);

    \App\Core\Auth::logout();
    $landing = http('GET', '/');
    check('landing shows how it works and opening hours', str_contains((string) $landing->content, 'How it works') && str_contains((string) $landing->content, 'Opening hours'));
}

function run_phase5_push_tests(): void
{
    section('Phase 5 web push');
    $b64 = fn (string $r): string => rtrim(strtr(base64_encode($r), '+/', '-_'), '=');
    $point = function ($key): string {
        $d = openssl_pkey_get_details($key)['ec'];
        return "\x04" . str_pad($d['x'], 32, "\0", STR_PAD_LEFT) . str_pad($d['y'], 32, "\0", STR_PAD_LEFT);
    };
    $new = fn () => openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
    $server = $new();
    $sd = openssl_pkey_get_details($server)['ec'];
    \App\Core\Env::set('VAPID_PUBLIC_KEY', $b64($point($server)));
    \App\Core\Env::set('VAPID_PRIVATE_KEY', $b64(str_pad($sd['d'], 32, "\0", STR_PAD_LEFT)));
    check('push is on once VAPID keys exist', \App\Services\PushService::enabled());

    // A pretend phone: its own key pair and auth secret.
    $phone = $new();
    $phonePublic = $point($phone);
    $auth = random_bytes(16);
    $req = \App\Services\PushService::buildRequest('https://push.example.com/send/abc', $b64($phonePublic), $b64($auth), '{"title":"Order A-001 is ready"}');

    // Decrypt the way a browser would (RFC 8291) to prove the message is readable only with the phone's key.
    $body = $req['body'];
    $salt = substr($body, 0, 16);
    $idLen = ord($body[20]);
    $asPublic = substr($body, 21, $idLen);
    $rest = substr($body, 21 + $idLen);
    $cipher = substr($rest, 0, -16);
    $tag = substr($rest, -16);
    $der = hex2bin('3059301306072a8648ce3d020106082a8648ce3d030107034200') . $asPublic;
    $peer = openssl_pkey_get_public("-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END PUBLIC KEY-----\n");
    $shared = openssl_pkey_derive($peer, $phone, 32);
    $ikm = hash_hkdf('sha256', $shared, 32, "WebPush: info\0" . $phonePublic . $asPublic, $auth);
    $cek = hash_hkdf('sha256', $ikm, 16, "Content-Encoding: aes128gcm\0", $salt);
    $nonce = hash_hkdf('sha256', $ikm, 12, "Content-Encoding: nonce\0", $salt);
    $plain = openssl_decrypt($cipher, 'aes-128-gcm', $cek, OPENSSL_RAW_DATA, $nonce, $tag);
    check('push message decrypts with the phone key', $plain === '{"title":"Order A-001 is ready"}' . "\x02");

    // The VAPID signature verifies with the server public key.
    $auth = '';
    foreach ($req['headers'] as $h) { if (str_starts_with($h, 'Authorization:')) { $auth = $h; } }
    preg_match('/t=([^,]+), k=(.+)$/', $auth, $m);
    [$h, $c, $sig] = explode('.', $m[1]);
    $raw = base64_decode(strtr($sig, '-_', '+/') . '==');
    $trim = fn (string $n): string => (ord($n[0]) & 0x80 ? "\0" : '') . ltrim($n, "\0");
    $r = $trim(substr($raw, 0, 32)); $s = $trim(substr($raw, 32));
    $sigDer = "\x30" . chr(strlen($r) + strlen($s) + 4) . "\x02" . chr(strlen($r)) . $r . "\x02" . chr(strlen($s)) . $s;
    check('push signature verifies', strlen($raw) === 64 && openssl_verify("$h.$c", $sigDer, openssl_pkey_get_public(openssl_pkey_get_details($server)['key']), OPENSSL_ALGO_SHA256) === 1);

    $customer = fp_customer();
    \App\Services\PushService::subscribe((int) $customer['id'], 'https://push.example.com/send/abc', $b64($phonePublic), $b64(random_bytes(16)));
    check('subscription is stored once per phone', \App\Services\PushService::hasSubscription((int) $customer['id']));
    \App\Services\PushService::subscribe((int) $customer['id'], 'https://push.example.com/send/abc', $b64($phonePublic), $b64(random_bytes(16)));
    check('subscribing again does not duplicate', (int) \App\Core\Database::value('SELECT COUNT(*) FROM push_subscriptions WHERE user_id = ?', [(int) $customer['id']]) === 1);
    $bad = false;
    try { \App\Services\PushService::subscribe((int) $customer['id'], 'http://bad', 'x', 'y'); } catch (\App\Core\DomainException) { $bad = true; }
    check('invalid subscriptions are refused', $bad);
    \App\Services\PushService::unsubscribe((int) $customer['id'], 'https://push.example.com/send/abc');
    check('unsubscribe removes it', !\App\Services\PushService::hasSubscription((int) $customer['id']));
    \App\Core\Env::set('VAPID_PUBLIC_KEY', '');
    \App\Core\Env::set('VAPID_PRIVATE_KEY', '');
}

function run_phase6_tests(): void
{
    section('Phase 6 margins, tickets, scanning');
    $admin = fp_admin();
    signInAs($admin);
    $stockId = fp_stock('Margin flour', 10, 2, false, 'kg');
    \App\Core\Database::insert('stock_batches', [
        'stock_item_id' => $stockId, 'batch_number' => 'M1', 'expiry_date' => null, 'quantity_received_milli' => 1000,
        'quantity_remaining_milli' => 0, 'unit_cost_paisa' => 20000, 'supplier_id' => null, 'received_at' => now_utc(), 'created_at' => now_utc(),
    ]);
    $itemId = fp_item('Margin dish', 100);
    \App\Services\StockService::saveRecipe($itemId, [$stockId => 0.25], $admin);
    $dish = null;
    foreach (\App\Services\MarginService::dishMargins() as $d) { if ($d['id'] === $itemId) { $dish = $d; } }
    check('dish food cost is recipe quantity times latest price', $dish !== null && $dish['cost_paisa'] === 5000);
    check('dish margin and percent are calculated', $dish !== null && $dish['margin_paisa'] === 5000 && $dish['margin_percent'] === 50.0);

    $page = http('GET', '/admin/margins');
    check('admin margins page opens', $page->status === 200 && str_contains((string) $page->content, 'Margin dish'));

    $customer = fp_customer();
    [$placed] = fp_customer_order($customer, $itemId, 1, 'cash', [], [], false);
    $id = (int) $placed['id'];
    signInAs(fp_kitchen());
    $ticket = http('GET', '/kitchen/orders/' . $id . '/ticket');
    check('kitchen ticket prints items without prices', $ticket->status === 200 && str_contains((string) $ticket->content, 'Margin dish') && !str_contains((string) $ticket->content, 'Rs '));
    signInAs($customer);
    check('customers cannot open kitchen tickets', http('GET', '/kitchen/orders/' . $id . '/ticket')->status === 403);
    check('camera is allowed for scanning on this site', str_contains((string) file_get_contents(BASE_PATH . '/app/Core/App.php'), 'camera=(self)'));
}

function run_phase7_tests(): void
{
    section('Phase 7 accounting and staff');
    $admin = fp_admin();
    signInAs($admin);
    fp_settings(['tax_rate_bp' => 0, 'student_discount_pct' => 0, 'staff_discount_pct' => 0]);
    $itemId = fp_item('Ledger dish', 200);
    $customer = fp_customer();
    [$order] = fp_customer_order($customer, $itemId, 1, 'card', [], [], true);
    $from = \App\Core\Clock::today();
    $before = \App\Services\AccountingService::profitAndLoss($from, $from);
    $posted = \App\Services\AccountingService::post();
    check('paid order is posted to the journal', $posted >= 1);
    $after = \App\Services\AccountingService::profitAndLoss($from, $from);
    check('sales rise by the order amount (net of tax)', $after['sales'] - $before['sales'] >= 20000 - 1 && $after['sales'] > $before['sales']);
    check('posting twice adds nothing', \App\Services\AccountingService::post() === 0);
    $tb = \App\Services\AccountingService::trialBalance('2000-01-01', '2100-01-01');
    check('trial balance debits equal credits', array_sum(array_column($tb, 'debit')) === array_sum(array_column($tb, 'credit')) && array_sum(array_column($tb, 'debit')) > 0);

    $cat = (int) \App\Core\Database::value('SELECT id FROM expense_categories ORDER BY id LIMIT 1');
    if ($cat === 0) { \App\Services\ExpenseService::ensureDefaults(); $cat = (int) \App\Core\Database::value('SELECT id FROM expense_categories ORDER BY id LIMIT 1'); }
    \App\Core\Database::insert('expenses', ['expense_date' => $from, 'amount_paisa' => 5000, 'category_id' => $cat, 'description' => 'Test gas', 'created_at' => now_utc(), 'updated_at' => now_utc()]);
    \App\Services\AccountingService::post();
    $pl = \App\Services\AccountingService::profitAndLoss($from, $from);
    check('expenses reduce profit', $pl['expenses'] >= 5000 && $pl['profit'] === $pl['net_sales'] - $pl['expenses']);
    $book = \App\Services\AccountingService::cashBook($from, $from);
    check('cash book shows the expense going out', $book['rows'] !== [] && $book['closing'] === $book['opening'] + array_sum(array_column($book['rows'], 'debit_paisa')) - array_sum(array_column($book['rows'], 'credit_paisa')));
    check('accounting page opens for admin', http('GET', '/admin/accounting')->status === 200);

    // Staff HR
    $kitchen = fp_kitchen();
    signInAs($kitchen);
    \App\Services\StaffHrService::clockIn((int) $kitchen['id']);
    $twice = false;
    try { \App\Services\StaffHrService::clockIn((int) $kitchen['id']); } catch (\App\Core\DomainException) { $twice = true; }
    check('cannot clock in twice', $twice);
    \App\Core\Database::run('UPDATE staff_attendance SET clock_in = ? WHERE user_id = ? AND clock_out IS NULL', [\App\Core\Clock::addMinutes(-120), (int) $kitchen['id']]);
    \App\Services\StaffHrService::clockOut((int) $kitchen['id']);
    \App\Services\StaffHrService::setRate((int) $kitchen['id'], 10000);
    $sheet = \App\Services\StaffHrService::payroll(substr(\App\Core\Clock::today(), 0, 7));
    $mine = array_values(array_filter($sheet, fn ($r) => $r['name'] === $kitchen['full_name']))[0] ?? null;
    check('payroll counts hours times rate', $mine !== null && $mine['hours'] >= 2.0 && $mine['pay_paisa'] >= 20000);
    \App\Services\StaffHrService::addRoster((int) $kitchen['id'], $from, '08:00', '16:00');
    check('roster shows the planned shift', count(\App\Services\StaffHrService::roster($from, $from)) >= 1);
    signInAs($customer);
    check('customers cannot open staff pages', http('GET', '/admin/staff-hr')->status === 403 && http('GET', '/admin/accounting')->status === 403);
    signInAs($admin);
    check('payroll CSV downloads', str_contains((string) http('GET', '/admin/staff-hr/payroll.csv')->content, 'name,role,hours'));
}

function run_schema_drift_tests(): void
{
    section('Schema drift between MySQL and Postgres migrations');
    $tables = function (string $dir): array {
        $found = [];
        foreach (glob(BASE_PATH . '/database/' . $dir . '/*.sql') as $file) {
            if (preg_match_all('/CREATE TABLE\s+`?"?(\w+)/i', (string) file_get_contents($file), $m)) {
                foreach ($m[1] as $t) { $found[$t] = true; }
            }
        }
        $names = array_keys($found);
        sort($names);
        return $names;
    };
    $mysql = $tables('migrations');
    $pg = $tables('migrations-pgsql');
    check('both migration sets create the same tables', $mysql === $pg);
    if ($mysql !== $pg) {
        echo '    only MySQL: ' . implode(', ', array_diff($mysql, $pg)) . ' | only Postgres: ' . implode(', ', array_diff($pg, $mysql)) . "\n";
    }
}

function run_campaign_tests(): void
{
    section('Phase 7 campaigns');
    $admin = fp_admin();
    signInAs($admin);
    $c1 = fp_customer();
    $c2 = fp_customer();
    \App\Core\Database::run('UPDATE users SET email = ?, marketing_opt_in = TRUE WHERE id = ?', ['optin@example.test', (int) $c1['id']]);
    \App\Core\Database::run('UPDATE users SET email = ?, marketing_opt_in = FALSE WHERE id = ?', ['optout@example.test', (int) $c2['id']]);
    $emails = array_column(\App\Services\CampaignService::recipients('all'), 'email');
    check('only opted-in customers are recipients', in_array('optin@example.test', $emails, true) && !in_array('optout@example.test', $emails, true));
    check('a customer without orders is in the new group', in_array('optin@example.test', array_column(\App\Services\CampaignService::recipients('new'), 'email'), true));
    $r = \App\Services\CampaignService::send('all', 'Test offer', 'Free chai today', $admin);
    check('campaign sends and is logged', $r['sent'] >= 1 && \App\Services\CampaignService::sentToday() >= $r['sent']);
    $empty = false;
    try { \App\Services\CampaignService::send('all', '', 'x', $admin); } catch (\App\Core\DomainException) { $empty = true; }
    check('campaign needs a subject', $empty);
    \App\Core\Database::run('UPDATE campaigns SET sent_count = ?', [\App\Services\CampaignService::DAILY_CAP]);
    $capped = false;
    try { \App\Services\CampaignService::send('all', 'More', 'More offers', $admin); } catch (\App\Core\DomainException) { $capped = true; }
    check('daily email cap stops more campaigns', $capped);
    check('campaign page opens for admin', http('GET', '/admin/campaigns')->status === 200);
    signInAs($c1);
    $res = http('POST', '/profile/offers', ['_csrf' => \App\Core\Csrf::token(), 'offers' => '']);
    check('customer can turn offers off', (int) \App\Core\Database::value('SELECT marketing_opt_in FROM users WHERE id = ?', [(int) $c1['id']]) === 0);
}

function run_custom_role_tests(): void
{
    section('Phase 7 custom roles');
    $admin = fp_admin();
    signInAs($admin);
    $mgr = \App\Services\PermissionService::save(null, 'Test Manager', 'admin', ['admin_menu', 'admin_stock']);
    $cashier = \App\Services\PermissionService::save(null, 'Test Junior', 'order_taker', ['counter_cash']);
    $bad = false;
    try { \App\Services\PermissionService::save(null, 'Test Manager', 'admin', []); } catch (\App\Core\DomainException) { $bad = true; }
    check('role names must be unique', $bad);
    $g = \App\Services\PermissionService::save(null, 'Test Bogus', 'admin', ['counter_cash', 'admin_menu']);
    $bogus = \App\Core\Database::fetch('SELECT * FROM custom_roles WHERE id = ?', [$g]);
    check('features from another base role are ignored', \App\Services\PermissionService::granted($bogus) === ['admin_menu']);

    check('admin without a custom role is unchanged', http('GET', '/admin/users')->status === 200);

    \App\Core\Database::run('UPDATE users SET custom_role_id = ? WHERE id = ?', [$mgr, (int) $admin['id']]);
    $fresh = \App\Core\Database::fetch('SELECT * FROM users WHERE id = ?', [(int) $admin['id']]);
    signInAs($fresh);
    check('manager cannot open Users', http('GET', '/admin/users')->status === 403);
    check('manager cannot open Settings', http('GET', '/admin/settings')->status === 403);
    check('manager can open Menu', http('GET', '/admin/menu')->status === 200);
    check('manager can open Stock', http('GET', '/admin/stock')->status === 200);
    check('manager menu hides Users from the sidebar', !str_contains((string) http('GET', '/admin/menu')->content, 'href="/admin/users"'));
    \App\Core\Database::run('UPDATE users SET custom_role_id = NULL WHERE id = ?', [(int) $admin['id']]);
    signInAs(\App\Core\Database::fetch('SELECT * FROM users WHERE id = ?', [(int) $admin['id']]));
    check('removing the custom role restores full access', http('GET', '/admin/users')->status === 200);

    $taker = fp_taker('2468', 'Junior');
    \App\Core\Database::run('UPDATE users SET custom_role_id = ? WHERE id = ?', [$cashier, (int) $taker['id']]);
    signInAs(\App\Core\Database::fetch('SELECT * FROM users WHERE id = ?', [(int) $taker['id']]));
    check('junior cashier can open the cash screen', http('GET', '/counter/cash')->status === 200);
    check('junior cashier cannot open the shift screen', http('GET', '/counter/shift')->status === 403);
    check('junior cashier cannot refund', http('POST', '/counter/orders/1/refund', ['_csrf' => \App\Core\Csrf::token()])->status === 403);

    check('assign ignores a role of a different base', \App\Services\PermissionService::assign(1, 'order_taker', $mgr) === null);
    \App\Services\PermissionService::delete($mgr);
    check('deleting a role clears it from people', (int) \App\Core\Database::value('SELECT COUNT(*) FROM users WHERE custom_role_id = ?', [$mgr]) === 0);
}
