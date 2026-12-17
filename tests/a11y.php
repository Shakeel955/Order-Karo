<?php
declare(strict_types=1);

/** Phase 8: automated accessibility scan of every static screen, for each role and both languages. */
function a11y_issues(string $html): array
{
    $issues = [];
    $dom = new DOMDocument();
    libxml_use_internal_errors(true);
    $dom->loadHTML('<?xml encoding="utf-8"?>' . $html);
    libxml_clear_errors();
    $x = new DOMXPath($dom);

    $root = $dom->getElementsByTagName('html')->item(0);
    if ($root === null || !$root->getAttribute('lang')) { $issues[] = 'html has no lang'; }
    if ($x->query('//h1')->length === 0) { $issues[] = 'no h1'; }

    $ids = [];
    foreach ($x->query('//*[@id]') as $n) {
        $id = $n->getAttribute('id');
        if (isset($ids[$id])) { $issues[] = "duplicate id #$id"; }
        $ids[$id] = true;
    }
    $labelFor = [];
    foreach ($x->query('//label[@for]') as $l) { $labelFor[$l->getAttribute('for')] = true; }

    foreach ($x->query('//input|//select|//textarea') as $f) {
        $type = strtolower($f->getAttribute('type'));
        if (in_array($type, ['hidden', 'submit', 'button', 'image', 'reset'], true)) { continue; }
        $named = $f->getAttribute('aria-label') !== '' || $f->getAttribute('aria-labelledby') !== '' || $f->getAttribute('title') !== ''
            || ($f->getAttribute('id') !== '' && isset($labelFor[$f->getAttribute('id')]));
        for ($p = $f->parentNode; !$named && $p instanceof DOMElement; $p = $p->parentNode) {
            if ($p->tagName === 'label') { $named = true; }
        }
        if (!$named) { $issues[] = 'form field without a label: ' . ($f->getAttribute('name') ?: $f->getAttribute('id') ?: $type); }
    }
    foreach ($x->query('//img') as $i) {
        if (!$i->hasAttribute('alt')) { $issues[] = 'img without alt: ' . $i->getAttribute('src'); }
    }
    foreach ($x->query('//button|//a[@href]') as $b) {
        $text = trim(preg_replace('/\s+/u', ' ', $b->textContent));
        $named = $text !== '' || $b->getAttribute('aria-label') !== '' || $b->getAttribute('title') !== '' || $b->getAttribute('aria-labelledby') !== ''
            || $x->query('.//img[@alt!=""]', $b)->length > 0;
        if (!$named) { $issues[] = ($b->tagName === 'a' ? 'link' : 'button') . ' without a name: ' . ($b->getAttribute('href') ?: $b->getAttribute('class')); }
    }
    foreach ($x->query('//table') as $t) {
        if ($x->query('.//th', $t)->length === 0) { $issues[] = 'table without header cells'; }
    }
    foreach ($x->query('//*[@aria-labelledby or @aria-describedby]') as $n) {
        foreach (['aria-labelledby', 'aria-describedby'] as $a) {
            foreach (preg_split('/\s+/', $n->getAttribute($a), -1, PREG_SPLIT_NO_EMPTY) as $ref) {
                if (!isset($ids[$ref])) { $issues[] = "$a points to missing #$ref"; }
            }
        }
    }
    return array_values(array_unique($issues));
}

function run_a11y_tests(): void
{
    section('Phase 8 accessibility scan');
    $screens = [
        'guest' => ['/', '/sign-in', '/sign-up', '/forgot-password'],
        'customer' => ['/home', '/menu', '/cart', '/orders', '/profile', '/wallet', '/notifications', '/favourites', '/groups', '/loyalty'],
        'order_taker' => ['/counter', '/counter/orders/new', '/counter/cash', '/counter/menu', '/counter/shift', '/counter/tables', '/counter/offline', '/profile'],
        'kitchen_staff' => ['/kitchen', '/kitchen/stock', '/kitchen/wastage', '/profile'],
        'admin' => ['/admin', '/admin/orders', '/admin/payments', '/admin/kitchen', '/admin/stock', '/admin/staff-hr', '/admin/campaigns', '/admin/accounting',
            '/admin/margins', '/admin/purchasing', '/admin/finance', '/admin/approvals', '/admin/promotions', '/admin/reports', '/admin/users', '/admin/roles',
            '/admin/menu', '/admin/tables', '/admin/insights', '/admin/feedback', '/admin/messages', '/admin/audit', '/admin/notifications', '/admin/backups', '/admin/security', '/admin/limits', '/admin/settings'],
    ];
    $users = ['customer' => fp_customer(), 'order_taker' => fp_taker('2468', 'A11y'), 'kitchen_staff' => fp_kitchen(), 'admin' => fp_admin()];
    $failures = 0;
    foreach (['en', 'ur'] as $lang) {
        foreach ($screens as $role => $paths) {
            if ($lang === 'ur' && !in_array($role, ['guest', 'customer'], true)) { continue; } // staff screens are English only by design
            \App\Core\Auth::logout();
            if ($role !== 'guest') { signInAs($users[$role]); }
            \App\Core\I18n::setLocale($lang);
            foreach ($paths as $path) {
                $res = http('GET', $path);
                if ($res->status >= 300) { continue; } // redirects (e.g. shift required) are not screens
                $issues = a11y_issues((string) $res->content);
                if ($lang === 'ur' && !str_contains((string) $res->content, 'dir="rtl"')) { $issues[] = 'Urdu page is not right-to-left'; }
                if ($issues !== []) { $failures++; }
                check("a11y $lang $role $path", $issues === []);
                foreach ($issues as $i) { echo "      - $i\n"; }
            }
        }
    }
    \App\Core\I18n::setLocale('en');
    \App\Core\Auth::logout();
}

function run_a11y_layout_tests(): void
{
    foreach (['admin', 'auth', 'customer', 'staff'] as $layout) {
        $src = (string) file_get_contents(BASE_PATH . '/app/Views/layouts/' . $layout . '.php');
        check("layout $layout has a skip link to #main", str_contains($src, 'class="skip-link" href="#main"') && str_contains($src, 'id="main"'));
    }
}

function run_phase9_tests(): void
{
    section('Phase 9 hardening');
    $attempts = 0;
    $result = \App\Core\Database::transaction(function () use (&$attempts): string {
        $attempts++;
        if ($attempts < 3) {
            $e = new \PDOException('Deadlock found');
            $e->errorInfo = ['40001', 1213, 'Deadlock found'];
            throw $e;
        }
        return 'done';
    });
    check('a deadlock is retried and then succeeds', $result === 'done' && $attempts === 3);

    $other = 0;
    try {
        \App\Core\Database::transaction(function () use (&$other): void { $other++; throw new \RuntimeException('real bug'); });
    } catch (\RuntimeException) {
    }
    check('other errors are never retried', $other === 1);

    $always = 0;
    try {
        \App\Core\Database::transaction(function () use (&$always): void {
            $always++;
            $e = new \PDOException('Deadlock found');
            $e->errorInfo = ['40001', 1213, 'Deadlock found'];
            throw $e;
        });
    } catch (\PDOException) {
    }
    check('retrying gives up after a few attempts', $always === 6);

    signInAs(fp_admin());
    $page = http('GET', '/admin/limits');
    check('limits page opens for admin', $page->status === 200 && str_contains((string) $page->content, 'Free-plan usage'));
    check('limits meters are reported', count(\App\Services\LimitsService::meters()) === 4 && \App\Services\LimitsService::databaseBytes() > 0);
    \App\Core\Auth::logout();

    $mk = fn (array $server) => new \App\Core\Request('POST', '/api/kitchen/items/1/status', '', [], [], [], $server + ['HTTP_HOST' => 'localhost', 'REQUEST_METHOD' => 'POST'], [], null);
    check('a browser form posted to an /api path gets a page, not JSON', $mk(['HTTP_ACCEPT' => 'text/html,application/xhtml+xml'])->wantsJson() === false);
    check('a script posting to an /api path still gets JSON', $mk([])->wantsJson() === true);
    check('fetch with Accept JSON gets JSON', $mk(['HTTP_ACCEPT' => 'application/json'])->wantsJson() === true);

    // Receipts: digital view + emailed copy (never a real email in tests).
    putenv('EMAIL_PROVIDER=log');
    $logFile = BASE_PATH . '/storage/logs/email.log';
    $customer = fp_customer('Receipt customer');
    $email = 'receipt-' . bin2hex(random_bytes(3)) . '@example.test';
    \App\Core\Database::run('UPDATE users SET email = ? WHERE id = ?', [$email, (int) $customer['id']]);
    $customer = \App\Core\Database::fetch('SELECT * FROM users WHERE id = ?', [(int) $customer['id']]);
    [$rOrder] = fp_customer_order($customer, fp_item('Receipt dish', 120));
    $logText = is_file($logFile) ? (string) file_get_contents($logFile) : '';
    check('receipt is emailed when the order is confirmed', str_contains($logText, 'TO ' . $email) && str_contains($logText, 'Your Order Karo receipt RCP-'));
    $rOrder = fp_order((int) $rOrder['id']);
    $receipt = \App\Services\ReceiptService::forOrder($rOrder);
    $html = \App\Services\ReceiptService::emailHtml($receipt);
    check('receipt email HTML has the total and inline styles', str_contains($html, 'Rs 120') && str_contains($html, 'style=') && !str_contains($html, '<link'));
    signInAs($customer);
    $page = http('GET', '/orders/' . $rOrder['public_id'] . '/receipt');
    check('customer sees a digital receipt (no print button)', $page->status === 200 && str_contains((string) $page->content, 'digital-receipt') && !str_contains((string) $page->content, 'data-print'));
    check('customer receipt has an email-me button', str_contains((string) $page->content, '/receipt/email'));
    $resp = http('POST', '/orders/' . $rOrder['public_id'] . '/receipt/email');
    check('emailing the receipt again redirects back to it', $resp->status === 303);
    $prof = http('GET', '/profile');
    check('customer profile has a Sign out button', str_contains((string) $prof->content, '/sign-out'));
    \App\Core\Auth::logout();

    $css = (string) file_get_contents(BASE_PATH . '/public/assets/css/components.css');
    check('plain-link hover colour no longer applies to buttons styled as links', !preg_match('/^a:hover\\s*\\{/m', $css) && str_contains($css, 'a:not([class]):hover'));
    check('every button variant fixes its text colour in the hover state', str_contains($css, '.btn--primary:hover, .btn--primary:focus') && str_contains($css, '.btn--danger:hover') && str_contains($css, '.btn--ghost:hover'));
    check('the hidden attribute always hides an element (update banner bug)', str_contains($css, '[hidden] { display: none !important; }'));
    $appCss = (string) file_get_contents(BASE_PATH . '/public/assets/css/customer.css');
    check('the phone-alerts card is not hidden inside the installed app', str_contains($appCss, 'html.surface-app .get-app:not([data-push-card])'));
    $pwa = (string) file_get_contents(BASE_PATH . '/app/Controllers/PwaController.php');
    check('service worker install survives a damaged cache', str_contains($pwa, 'caches.delete(SHELL)') && str_contains($pwa, '.catch(() => {})'));
    $push = (string) file_get_contents(BASE_PATH . '/app/Services/PushService.php');
    check('push key generation does not depend on the server openssl config', str_contains($push, "'private_key_bits' => 2048"));
    $insight = (string) file_get_contents(BASE_PATH . '/app/Services/InsightService.php');
    check('fraud checks use HAVING COUNT(*) (works on MySQL and Postgres)', !preg_match('/HAVING\\s+(shortages|total)\\b/', $insight));
    check('unread-notification link colour skips buttons', str_contains($css, '.notification-card.is-unread a:not(.btn)'));

    $scan = shell_exec('"' . PHP_BINARY . '" ' . escapeshellarg(BASE_PATH . '/scripts/secret-scan.php') . ' 2>&1');
    check('secret scan finds nothing in the repository', str_contains((string) $scan, 'clean'));
}
