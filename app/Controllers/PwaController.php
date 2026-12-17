<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Core\Settings;

/**
 * Installable-app plumbing (Phase 5): the service worker (must live at the site root to cover
 * every page), a small offline page, and the Digital Asset Links file that lets the Android APK
 * open full screen with no browser bar.
 */
final class PwaController extends Controller
{
    /** Bump when the worker's behaviour changes so phones pick up the new one. */
    private const VERSION = 'ok-v2';

    public function worker(Request $request): Response
    {
        $js = <<<'JS'
const VERSION = '__VERSION__';
const SHELL = VERSION + '-shell';
const STATIC = VERSION + '-static';
const OFFLINE_URL = '/offline-shell';

self.addEventListener('install', (event) => {
  event.waitUntil(
    // A damaged shell cache must never stop the worker installing (phone alerts depend on it): start clean and ignore cache errors.
    caches.delete(SHELL).then(() => caches.open(SHELL))
      .then((cache) => cache.addAll([OFFLINE_URL, '/assets/brand/icon-192.png']))
      .catch(() => {})
      .then(() => self.skipWaiting())
  );
});

self.addEventListener('activate', (event) => {
  event.waitUntil(
    caches.keys()
      .then((keys) => Promise.all(keys.filter((k) => !k.startsWith(VERSION)).map((k) => caches.delete(k))))
      .then(() => self.clients.claim())
  );
});

self.addEventListener('push', (event) => {
  let data = {};
  try { data = event.data ? event.data.json() : {}; } catch (e) { data = {}; }
  event.waitUntil(self.registration.showNotification(data.title || 'Order Karo', {
    body: data.body || '', icon: '/assets/brand/icon-192.png', badge: '/assets/brand/icon-192.png', data: { url: data.url || '/' },
  }));
});

self.addEventListener('notificationclick', (event) => {
  event.notification.close();
  const target = new URL((event.notification.data && event.notification.data.url) || '/', self.location.origin).href;
  event.waitUntil(self.clients.matchAll({ type: 'window', includeUncontrolled: true }).then((list) => {
    for (const c of list) { if ('focus' in c) { c.navigate(target); return c.focus(); } }
    return self.clients.openWindow(target);
  }));
});

self.addEventListener('fetch', (event) => {
  const req = event.request;
  if (req.method !== 'GET') return;
  const url = new URL(req.url);
  if (url.origin !== self.location.origin) return;

  // Pages always come from the network (orders and wallets change); offline shows the friendly page.
  if (req.mode === 'navigate') {
    event.respondWith(fetch(req).catch(() => caches.match(OFFLINE_URL)));
    return;
  }
  // Styles, scripts, fonts and images: show the cached copy at once, refresh it in the background.
  if (url.pathname.startsWith('/assets/')) {
    event.respondWith(
      caches.open(STATIC).then((cache) =>
        cache.match(req).then((hit) => {
          const fresh = fetch(req).then((res) => { if (res.ok) cache.put(req, res.clone()); return res; }).catch(() => hit);
          return hit || fresh;
        })
      )
    );
  }
});
JS;
        return new Response(str_replace('__VERSION__', self::VERSION, $js), 200, [
            'Content-Type' => 'application/javascript; charset=UTF-8',
            'Service-Worker-Allowed' => '/',
            'Cache-Control' => 'no-cache',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /** Shown by the service worker when the phone has no connection. No scripts, so it works under the CSP. */
    public function offline(Request $request): Response
    {
        $name = htmlspecialchars((string) Settings::get('cafe_name'), ENT_QUOTES);
        $html = '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<title>Offline · ' . $name . '</title><meta name="theme-color" content="#D63416">'
            . '<style>body{margin:0;min-height:100vh;display:grid;place-items:center;background:#FFFBF8;color:#343632;font-family:system-ui,-apple-system,Segoe UI,Roboto,sans-serif;text-align:center;padding:24px}'
            . 'main{max-width:320px}img{width:88px;height:88px;border-radius:22px}h1{font-size:1.5rem;margin:16px 0 8px}p{color:#686760;line-height:1.5;margin:0 0 20px}'
            . 'a{display:inline-block;background:#D63416;color:#fff;text-decoration:none;font-weight:600;padding:14px 24px;border-radius:999px}</style></head><body><main>'
            . '<img src="/assets/brand/icon-192.png" alt="" width="88" height="88"><h1>You are offline</h1>'
            . '<p>' . $name . ' needs an internet connection to show the menu and your orders. Check your connection and try again.</p>'
            . '<a href="/home">Try again</a></main></body></html>';
        return new Response($html, 200, ['Content-Type' => 'text/html; charset=UTF-8', 'Cache-Control' => 'no-cache']);
    }

    /** Android verifies the APK against this file; it stays 404 until the owner enters the signing fingerprint. */
    public function assetLinks(Request $request): Response
    {
        $package = trim((string) Settings::get('app_package_name'));
        $fingerprint = strtoupper(trim((string) Settings::get('app_sha256_fingerprint')));
        if ($package === '' || $fingerprint === '') {
            throw new HttpException(404);
        }
        $links = [[
            'relation' => ['delegate_permission/common.handle_all_urls'],
            'target' => ['namespace' => 'android_app', 'package_name' => $package, 'sha256_cert_fingerprints' => [$fingerprint]],
        ]];
        return Response::json($links);
    }
}
