<?php
declare(strict_types=1);

/**
 * Non-destructive live smoke test.
 * Usage: php scripts/smoke.php https://your-domain.example
 */

$url = rtrim((string) ($argv[1] ?? getenv('APP_URL') ?: ''), '/');
if (!preg_match('#^https?://[^\s]+$#', $url)) {
    fwrite(STDERR, "Usage: php scripts/smoke.php https://your-domain.example\n");
    exit(1);
}

$paths = ['/health', '/sign-in', '/sign-up', '/forgot-password'];
$failed = false;
foreach ($paths as $path) {
    $ch = curl_init($url . $path);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 15,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_HTTPHEADER => ['Accept: application/json'],
    ]);
    $body = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $error = curl_error($ch);
    curl_close($ch);

    $pass = $error === '' && $status >= 200 && $status < 400;
    echo ($pass ? 'PASS ' : 'FAIL ') . $path . ' HTTP ' . $status . ($error !== '' ? ' ' . $error : '') . PHP_EOL;
    if (!$pass) {
        $failed = true;
        continue;
    }
    if ($path === '/health') {
        $data = json_decode((string) $body, true);
        if (!is_array($data) || ($data['ok'] ?? false) !== true) {
            echo "FAIL /health database or readiness payload missing\n";
            $failed = true;
        }
    }
}
exit($failed ? 1 : 0);
