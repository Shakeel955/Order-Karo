<?php
declare(strict_types=1);

use App\Core\Auth;
use App\Services\BackupService;
use App\Services\MenuService;
use App\Services\Storage\LocalStorage;
use App\Services\Storage\Storage;
use App\Services\Storage\StorageDriver;
use App\Services\Storage\SupabaseStorage;

/** Phase 2: storage adapter, menu images, private receipts, backups. */
function run_phase2_storage_tests(): void
{
    section('Phase 2 storage');

    // Keys
    $bad = fn (string $k) => (function () use ($k) { try { Storage::cleanKey($k); return false; } catch (InvalidArgumentException) { return true; } })();
    check('storage key with .. is refused', $bad('../secret.txt') && $bad('a/../b') && $bad('a//b') && $bad('x y') && $bad(''));
    check('normal storage key is accepted', Storage::cleanKey('receipts/expense-1.jpg') === 'receipts/expense-1.jpg');

    // Local driver, private files
    $local = new LocalStorage();
    $tmp = tempnam(sys_get_temp_dir(), 'okt');
    file_put_contents($tmp, 'hello');
    $key = 'tests/phase2-' . bin2hex(random_bytes(3)) . '.txt';
    $local->put(StorageDriver::PRIVATE, $key, $tmp, 'text/plain');
    check('local private put then read', $local->read(StorageDriver::PRIVATE, $key) === 'hello');
    check('local private files have no public link', $local->url(StorageDriver::PRIVATE, $key) === null);
    check('local list finds the file', count(array_filter($local->list(StorageDriver::PRIVATE, 'tests'), fn ($f) => $f['key'] === $key)) === 1);
    $local->delete(StorageDriver::PRIVATE, $key);
    check('local delete removes it', $local->read(StorageDriver::PRIVATE, $key) === null);

    // Supabase driver against a fake HTTP transport (no network)
    putenv('SUPABASE_URL=https://example.supabase.co');
    putenv('SUPABASE_SERVICE_KEY=service-key-test');
    $calls = [];
    $fake = function (string $method, string $url, array $headers, ?string $body) use (&$calls): array {
        $calls[] = compact('method', 'url', 'headers', 'body');
        if (str_contains($url, '/object/sign/')) { return [200, '{"signedURL":"/object/sign/private-files/backups/a.gz?token=abc"}']; }
        if (str_contains($url, '/object/list/')) { return [200, '[{"name":"old.gz","id":"1","created_at":"2020-01-01T00:00:00Z","metadata":{"size":5}},{"name":"folder","id":null}]']; }
        if ($method === 'POST' && str_contains($url, 'fail-me')) { return [500, 'boom']; }
        return [200, 'ok'];
    };
    $sb = new SupabaseStorage($fake);
    $tmp = tempnam(sys_get_temp_dir(), 'okt'); file_put_contents($tmp, 'data');
    $sb->put(StorageDriver::PUBLIC, 'item-1.jpg', $tmp, 'image/jpeg');
    $c = $calls[0];
    check('supabase upload goes to the public bucket with the service key', $c['method'] === 'POST'
        && $c['url'] === 'https://example.supabase.co/storage/v1/object/public-files/item-1.jpg'
        && in_array('Authorization: Bearer service-key-test', $c['headers'], true) && $c['body'] === 'data');
    putenv('SUPABASE_SERVICE_KEY=sb_secret_test');
    $tmp2 = tempnam(sys_get_temp_dir(), 'okt'); file_put_contents($tmp2, 'd');
    $sb->put(StorageDriver::PRIVATE, 'backups/x.gz', $tmp2, 'application/gzip');
    $h = $calls[count($calls) - 1]['headers'];
    check('new-style sb_secret key is sent as apikey only', in_array('apikey: sb_secret_test', $h, true) && count(array_filter($h, fn ($x) => str_starts_with($x, 'Authorization'))) === 0);
    putenv('SUPABASE_SERVICE_KEY=service-key-test');
    check('supabase upload removes the temp file', !is_file($tmp));
    check('supabase public url is permanent and direct', $sb->url(StorageDriver::PUBLIC, 'item-1.jpg') === 'https://example.supabase.co/storage/v1/object/public/public-files/item-1.jpg');
    check('supabase private url is a signed link', str_contains((string) $sb->url(StorageDriver::PRIVATE, 'backups/a.gz'), '/storage/v1/object/sign/private-files/backups/a.gz?token=abc'));
    $list = $sb->list(StorageDriver::PRIVATE, 'backups');
    check('supabase list skips folders and reads size and date', count($list) === 1 && $list[0]['key'] === 'backups/old.gz' && $list[0]['size'] === 5 && $list[0]['modified'] === 1577836800);
    $tmp = tempnam(sys_get_temp_dir(), 'okt');
    $threw = false;
    try { $sb->put(StorageDriver::PRIVATE, 'fail-me.txt', $tmp, 'text/plain'); } catch (RuntimeException $e) { $threw = !str_contains($e->getMessage(), 'service-key-test'); }
    check('supabase upload failure throws without leaking the key', $threw);
    @unlink($tmp);

    // Production on Vercel must not fall back to the local disk
    $oldEnv = getenv('APP_ENV'); putenv('APP_ENV=production'); putenv('VERCEL=1'); putenv('STORAGE_DRIVER=local');
    $threw = false;
    try { Storage::driver(); } catch (RuntimeException) { $threw = true; }
    check('Vercel production refuses local storage', $threw);
    putenv('VERCEL'); putenv('STORAGE_DRIVER'); putenv('APP_ENV=' . $oldEnv);

    // Photos on Supabase must be allowed by the Content-Security-Policy (img-src), and only that host.
    putenv('STORAGE_DRIVER=supabase');
    $csp = (string) (http('GET', '/sign-in')->headers['Content-Security-Policy'] ?? '');
    putenv('STORAGE_DRIVER');
    check('CSP lets images load from the Supabase host only', str_contains($csp, "img-src 'self' data: blob: https://example.supabase.co;") && !str_contains($csp, '*'));

    // Menu image: processed in temp, stored through the driver, thumbnail made
    if (function_exists('imagecreatetruecolor')) {
        $img = imagecreatetruecolor(1200, 900);
        $png = tempnam(sys_get_temp_dir(), 'okp');
        imagepng($img, $png);
        $stored = [];
        $recorder = new class($stored) implements StorageDriver {
            public function __construct(public array &$stored) {}
            public function put(string $v, string $k, string $f, string $t): void { $this->stored[$k] = [$v, $t, filesize($f)]; @unlink($f); }
            public function delete(string $v, string $k): void {}
            public function read(string $v, string $k): ?string { return null; }
            public function url(string $v, string $k, int $ttl = 60): ?string { return null; }
            public function list(string $v, string $p): array { return []; }
        };
        Storage::use($recorder);
        $paths = MenuService::storeImage(['name' => 'dish.png', 'size' => filesize($png), 'tmp_name' => $png, 'error' => 0]);
        Storage::use(null);
        check('menu image and thumbnail go to public storage', isset($stored[$paths['image_path']], $stored[$paths['thumb_path']])
            && $stored[$paths['image_path']][0] === StorageDriver::PUBLIC && $stored[$paths['image_path']][1] === 'image/png');
        check('menu thumbnail is smaller than the detail image', $stored[$paths['thumb_path']][2] < $stored[$paths['image_path']][2]);
        @unlink($png);
    }
    $txt = tempnam(sys_get_temp_dir(), 'okx'); file_put_contents($txt, 'not an image');
    $rejected = false;
    try { MenuService::storeImage(['name' => 'x.png', 'size' => 12, 'tmp_name' => $txt, 'error' => 0]); } catch (\App\Core\ValidationException) { $rejected = true; }
    check('a non-image upload is rejected', $rejected);
    @unlink($txt);

    // Backup export (pure PHP, used on Supabase/Postgres and Vercel)
    $gz = sys_get_temp_dir() . '/okbackup-' . bin2hex(random_bytes(3)) . '.sql.gz';
    BackupService::exportSql($gz);
    $sql = (string) gzdecode((string) file_get_contents($gz));
    check('logical backup holds data and skips sessions', str_contains($sql, 'INSERT INTO `roles`') && !str_contains($sql, 'INSERT INTO `sessions`'));
    @unlink($gz);

    // Private files route: admin only, strict keys
    $admin = fp_user('admin', 'Files Admin');
    $key = 'receipts/test-' . bin2hex(random_bytes(3)) . '.png';
    $tmp = tempnam(sys_get_temp_dir(), 'okt'); file_put_contents($tmp, 'PNGDATA');
    (new LocalStorage())->put(StorageDriver::PRIVATE, $key, $tmp, 'image/png');
    Auth::logout(); Auth::resume();
    check('guests cannot open private files', http('GET', '/admin/files', [], ['key' => $key])->status === 303);
    $customer = fp_customer('Files Customer');
    signInAs($customer); Auth::resume();
    check('customers cannot open private files', http('GET', '/admin/files', [], ['key' => $key])->status === 403);
    signInAs($admin); Auth::resume();
    $r = http('GET', '/admin/files', [], ['key' => $key]);
    check('admin opens a private receipt', $r->status === 200 && $r->content === 'PNGDATA' && ($r->headers['Cache-Control'] ?? '') === 'no-store');
    check('path traversal in the files route is a 404', http('GET', '/admin/files', [], ['key' => 'receipts/../../.env'])->status === 404);
    check('files route only serves receipts and backups', http('GET', '/admin/files', [], ['key' => 'tests/x.txt'])->status === 404);
    (new LocalStorage())->delete(StorageDriver::PRIVATE, $key);
    Auth::logout();
}
