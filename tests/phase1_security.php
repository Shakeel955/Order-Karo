<?php
declare(strict_types=1);

use App\Core\DomainException;
use App\Core\Env;
use App\Core\Request;
use App\Services\FirstRunService;
use App\Services\PaymentService;
use App\Services\TotpService;
use App\Services\TwoFactorService;
use App\Core\Auth;
use App\Core\Csrf;
use App\Core\Database;

/** Phase 1 security tests. Run last-but-one: it switches the demo accounts off. */
function run_phase1_security_tests(): void
{
    section('Phase 1 security');

    // Payment secret: no built-in fallback in production.
    $oldEnv = Env::get('APP_ENV'); $oldSecret = Env::get('PAYMENT_GATEWAY_SECRET', '');
    putenv('APP_ENV=' . 'production'); putenv('PAYMENT_GATEWAY_SECRET=' . '');
    $threw = false;
    try { PaymentService::gatewaySecret(); } catch (RuntimeException) { $threw = true; }
    check('production refuses an empty payment gateway secret', $threw);
    putenv('APP_ENV=' . (string) $oldEnv); putenv('PAYMENT_GATEWAY_SECRET=' . (string) $oldSecret);

    // Client IP: forwarded headers are ignored unless the proxy is trusted.
    $mk = fn (array $server) => new Request('GET', '/', '', [], [], [], $server, []);
    $server = ['REMOTE_ADDR' => '10.0.0.1', 'HTTP_X_FORWARDED_FOR' => '203.0.113.9'];
    putenv('TRUST_PROXY_HEADERS=' . '');
    check('forged X-Forwarded-For is ignored by default', $mk($server)->ip() === '10.0.0.1');
    putenv('TRUST_PROXY_HEADERS=' . 'true');
    check('trusted proxy: real client IP is used', $mk($server)->ip() === '203.0.113.9');
    check('trusted proxy: invalid header falls back to socket', $mk(['REMOTE_ADDR' => '10.0.0.1', 'HTTP_X_FORWARDED_FOR' => 'nonsense'])->ip() === '10.0.0.1');
    putenv('TRUST_PROXY_HEADERS=' . '');

    // Two-factor (TOTP).
    $rfc = TotpService::base32Encode('12345678901234567890');
    check('TOTP matches RFC 6238 test vector (t=59)', TotpService::code($rfc, 59, 8) === '94287082');
    check('TOTP matches RFC 6238 test vector (t=1111111109)', TotpService::code($rfc, 1111111109, 8) === '07081804');
    check('TOTP verify accepts one step of drift', TotpService::verify($rfc, TotpService::code($rfc, 1000030), 1000000) !== null);
    check('TOTP verify rejects a wrong code', TotpService::verify($rfc, '000000', 59) === null || TotpService::code($rfc, 59) === '000000');
    check('TOTP secret seals and opens', TotpService::open(TotpService::seal($rfc)) === $rfc);
    check('tampered sealed secret is refused', TotpService::open(substr(TotpService::seal($rfc), 0, -4) . 'AAAA') === null);

    $taker = fp_user('order_taker', '2FA Taker');
    $secret = TotpService::newSecret();
    $threw = false;
    try { TwoFactorService::enable((int) $taker['id'], $secret, '000000'); } catch (DomainException) { $threw = true; }
    check('enabling with a wrong code is refused', $threw);
    $codes = TwoFactorService::enable((int) $taker['id'], $secret, TotpService::code($secret, time()));
    $taker = userBy('id', (string) $taker['id']);
    check('2FA enabled with 8 recovery codes', TwoFactorService::isEnabled($taker) && count($codes) === 8);
    check('stored secret is not plain text', !str_contains((string) $taker['totp_secret'], $secret));
    check('same authenticator code cannot be replayed', !TwoFactorService::verifyLogin($taker, TotpService::code($secret, time())));
    Auth::logout();
    signInAs($taker);
    Auth::resume();
    check('password sign-in alone is not a session when 2FA is on', !Auth::check() && Auth::twoFactorPending());
    $r = http('GET', '/counter');
    check('protected page redirects to the 2FA step', $r->status === 303 && str_contains((string) ($r->headers['Location'] ?? ''), '/two-factor'));
    http('POST', '/two-factor', ['code' => '123456', '_csrf' => Csrf::token()]);
    Auth::resume();
    check('wrong 2FA code does not sign in', !Auth::check());
    $rr = http('POST', '/two-factor', ['code' => $codes[0], '_csrf' => Csrf::token()]);
    Auth::resume();
    check('recovery code completes sign-in', Auth::check() && (int) Auth::id() === (int) $taker['id']);
    check('recovery code works only once', !TwoFactorService::verifyLogin($taker, $codes[0]));
    Auth::logout();

    // Content-Security-Policy: nonce for our scripts, no unsafe-inline for scripts, no inline handlers.
    $page = http('GET', '/sign-in');
    $csp = (string) ($page->headers['Content-Security-Policy'] ?? '');
    check('CSP has a script nonce and no unsafe-inline for scripts', preg_match("/script-src 'self' 'nonce-[A-Za-z0-9_-]+';/", $csp) === 1);
    $viewsDir = dirname(__DIR__) . '/app/Views';
    $bad = 0;
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($viewsDir)) as $file) {
        if ($file->getExtension() !== 'php') { continue; }
        $src = (string) file_get_contents($file->getPathname());
        $bad += preg_match_all("/<script(?![^>]*\\bsrc=)(?![^>]*nonce=)[^>]*>/i", $src) + preg_match_all("/\\son(click|submit|change|input|load|error)=\"/i", $src);
    }
    check('no inline scripts without nonce and no inline event handlers in views', $bad === 0, "found $bad");

    // Admin "switch off demo accounts" page.
    $demoCountBefore = count(FirstRunService::demoAccounts());
    $adm = fp_user('admin', 'Security Admin');
    signInAs($adm); Auth::resume();
    $page = http('GET', '/admin/security');
    check('admin security page lists demo accounts', $page->status === 200 && str_contains($page->content, 'Switch off'));
    http('POST', '/admin/security/disable-demo', ['_csrf' => Csrf::token()]);
    check('demo accounts are switched off from the admin page', $demoCountBefore > 0 && FirstRunService::demoAccounts() === []);
    Auth::logout();
    signInAs(fp_customer('Sec Customer')); Auth::resume();
    check('customers cannot open the security page', http('GET', '/admin/security')->status === 403);
    Auth::logout();
    Database::run('UPDATE users SET is_active = TRUE'); // restore the seed state for the first-run tests below

    // First-run admin setup.
    check('demo accounts are detected', FirstRunService::demoAccounts() !== []);
    // Other tests created real admins; switch them off so this test starts from a fresh install.
    foreach (\App\Core\Database::fetchAll("SELECT id, password_hash FROM users WHERE role = 'admin'") as $a) {
        if (!password_verify(\App\Services\Seeder::DEMO_PASSWORD, (string) $a['password_hash'])) {
            \App\Core\Database::update('users', ['is_active' => false], ['id' => $a['id']]);
        }
    }
    putenv('FIRST_RUN_TOKEN=' . '');
    check('first-run closed without a token', !FirstRunService::available());
    putenv('FIRST_RUN_TOKEN=' . 'test-first-run-token');
    check('first-run open with token while only demo admins exist', FirstRunService::available());
    $fail = function (string $token, string $user, string $pass): bool {
        try { FirstRunService::createAdmin($token, $user, 'Real Owner', $pass); return false; }
        catch (DomainException) { return true; }
    };
    check('wrong setup token is rejected', $fail('nope', 'owner1', 'LongPassword123'));
    check('weak password is rejected', $fail('test-first-run-token', 'owner1', 'short1'));
    check('demo password is rejected', $fail('test-first-run-token', 'owner1', 'password123'));
    $id = FirstRunService::createAdmin('test-first-run-token', 'owner1', 'Real Owner', 'LongPassword123');
    check('first admin is created', $id > 0);
    check('demo accounts are switched off afterwards', FirstRunService::demoAccounts() === []);
    check('first-run closes once a real admin exists', !FirstRunService::available());
    putenv('FIRST_RUN_TOKEN=' . '');
}
