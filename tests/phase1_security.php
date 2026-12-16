<?php
declare(strict_types=1);

use App\Core\DomainException;
use App\Core\Env;
use App\Core\Request;
use App\Services\FirstRunService;
use App\Services\PaymentService;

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

    // First-run admin setup.
    check('demo accounts are detected', FirstRunService::demoAccounts() !== []);
    // Other tests created real admins; switch them off so this test starts from a fresh install.
    foreach (\App\Core\Database::fetchAll("SELECT id, password_hash FROM users WHERE role = 'admin'") as $a) {
        if (!password_verify(\App\Services\Seeder::DEMO_PASSWORD, (string) $a['password_hash'])) {
            \App\Core\Database::update('users', ['is_active' => 0], ['id' => $a['id']]);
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
