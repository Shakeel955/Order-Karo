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
    try { \App\Services\PushService::subscribe((int) $customer['id'], 'http://bad', 'x', 'y'); } catch (\DomainException) { $bad = true; }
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
