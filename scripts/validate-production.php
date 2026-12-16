<?php
declare(strict_types=1);

/**
 * Production configuration validator. Read-only and safe to run before deployment.
 */

define('BASE_PATH', dirname(__DIR__));
require BASE_PATH . '/app/bootstrap.php';

use App\Core\Database;
use App\Core\Env;

$errors = [];
$warnings = [];

if (Env::get('APP_ENV', 'development') !== 'production') {
    $errors[] = 'APP_ENV must be production.';
}
if (Env::bool('APP_DEBUG', false)) {
    $errors[] = 'APP_DEBUG must be false.';
}
if (trim((string) Env::get('APP_URL', '')) === '') {
    $errors[] = 'APP_URL is required.';
} elseif (!preg_match('#^https://[^\s]+$#', rtrim((string) Env::get('APP_URL', ''), '/'))) {
    $errors[] = 'APP_URL must use HTTPS in production.';
}
if (trim((string) Env::get('PAYMENT_GATEWAY_SECRET', '')) === '') {
    $errors[] = 'PAYMENT_GATEWAY_SECRET is required.';
} elseif (strlen((string) Env::get('PAYMENT_GATEWAY_SECRET', '')) < 32) {
    $errors[] = 'PAYMENT_GATEWAY_SECRET must be at least 32 characters.';
}

$storageDriver = strtolower((string) (Env::get('STORAGE_DRIVER', 'local') ?: 'local'));
if ($storageDriver === 'supabase') {
    foreach (['SUPABASE_URL', 'SUPABASE_SERVICE_KEY'] as $key) {
        if (trim((string) Env::get($key, '')) === '') {
            $errors[] = "$key is required when STORAGE_DRIVER=supabase.";
        }
    }
} elseif ((string) (getenv('VERCEL') ?: '') !== '') {
    $errors[] = 'Vercel has no persistent disk: set STORAGE_DRIVER=supabase so uploads and backups survive a redeploy.';
} else {
    $warnings[] = 'STORAGE_DRIVER=local keeps files on this server\'s disk only.';
}

$emailProvider = strtolower((string) (Env::get('EMAIL_PROVIDER', 'log') ?: 'log'));
if ($emailProvider === 'log') {
    $errors[] = 'EMAIL_PROVIDER=log is not allowed in production. Configure Brevo or an HTTP email gateway.';
} elseif ($emailProvider === 'brevo') {
    foreach (['BREVO_API_KEY', 'BREVO_SENDER_EMAIL'] as $key) {
        if (trim((string) Env::get($key, '')) === '') {
            $errors[] = "$key is required for Brevo email delivery.";
        }
    }
} elseif ($emailProvider === 'http') {
    if (trim((string) Env::get('EMAIL_HTTP_URL', '')) === '') {
        $errors[] = 'EMAIL_HTTP_URL is required for HTTP email delivery.';
    }
} else {
    $errors[] = 'EMAIL_PROVIDER must be brevo or http in production.';
}

$smsProvider = (string) (Env::get('SMS_PROVIDER', 'log') ?: 'log');
if ($smsProvider === 'log') {
    $warnings[] = 'SMS is optional and currently development-only; email verification is primary.';
} elseif ($smsProvider === 'twilio') {
    foreach (['TWILIO_ACCOUNT_SID', 'TWILIO_AUTH_TOKEN', 'TWILIO_FROM_NUMBER'] as $key) {
        if (trim((string) Env::get($key, '')) === '') {
            $errors[] = "$key is required for Twilio.";
        }
    }
} elseif ($smsProvider === 'http') {
    if (trim((string) Env::get('SMS_HTTP_URL', '')) === '') {
        $errors[] = 'SMS_HTTP_URL is required for HTTP SMS delivery.';
    }
} else {
    $errors[] = 'SMS_PROVIDER must be twilio or http in production.';
}

try {
    Database::value('SELECT 1');
    echo "DATABASE=connected\n";
    if (\App\Services\FirstRunService::demoAccounts() !== []) {
        $errors[] = 'Demo accounts with the published password are still active. Open /first-run (set FIRST_RUN_TOKEN) to create an admin and switch them off.';
    }
} catch (Throwable $e) {
    $errors[] = 'Database connection failed.';
}

if (trim((string) Env::get('GOOGLE_CLIENT_ID', '')) !== ''
    && trim((string) Env::get('GOOGLE_CLIENT_SECRET', '')) !== ''
    && trim((string) Env::get('GOOGLE_REDIRECT_URI', '')) === '') {
    $warnings[] = 'GOOGLE_REDIRECT_URI should be set explicitly.';
}

foreach ($warnings as $warning) {
    echo "WARNING: $warning\n";
}
foreach ($errors as $error) {
    echo "ERROR: $error\n";
}

exit($errors === [] ? 0 : 1);
