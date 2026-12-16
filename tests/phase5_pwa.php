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
