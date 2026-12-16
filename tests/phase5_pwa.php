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
