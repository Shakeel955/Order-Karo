<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Env;

final class IntegrationService
{
    public static function status(): array
    {
        $smsProvider = (string) (Env::get('SMS_PROVIDER', 'log') ?: 'log');
        $sms = match ($smsProvider) {
            'twilio' => self::twilioReady()
                ? ['name' => 'Twilio', 'state' => 'live', 'detail' => 'SMS delivery is configured.']
                : ['name' => 'Twilio', 'state' => 'missing', 'detail' => 'Account SID, auth token or from number is missing.'],
            'http' => (trim((string) Env::get('SMS_HTTP_URL', '')) !== '')
                ? ['name' => 'HTTP SMS gateway', 'state' => 'live', 'detail' => 'Custom SMS endpoint is configured.']
                : ['name' => 'HTTP SMS gateway', 'state' => 'missing', 'detail' => 'SMS_HTTP_URL is missing.'],
            default => Env::get('APP_ENV', 'development') === 'production'
                ? ['name' => 'Development log', 'state' => 'disabled', 'detail' => 'Log delivery is disabled in production.']
                : ['name' => 'Development log', 'state' => 'development', 'detail' => 'Codes are written to storage/logs/sms.log.'],
        };

        $emailProvider = (string) (Env::get('EMAIL_PROVIDER', 'log') ?: 'log');
        $email = match ($emailProvider) {
            'brevo' => trim((string) Env::get('BREVO_API_KEY', '')) !== ''
                && trim((string) Env::get('BREVO_SENDER_EMAIL', '')) !== ''
                ? ['name' => 'Brevo email', 'state' => 'live', 'detail' => 'Email delivery is configured.']
                : ['name' => 'Brevo email', 'state' => 'missing', 'detail' => 'Brevo API key or sender email is missing.'],
            'http' => trim((string) Env::get('EMAIL_HTTP_URL', '')) !== ''
                ? ['name' => 'HTTP email gateway', 'state' => 'live', 'detail' => 'Custom email endpoint is configured.']
                : ['name' => 'HTTP email gateway', 'state' => 'missing', 'detail' => 'EMAIL_HTTP_URL is missing.'],
            default => Env::get('APP_ENV', 'development') === 'production'
                ? ['name' => 'Development email', 'state' => 'disabled', 'detail' => 'Log delivery is disabled in production.']
                : ['name' => 'Development email', 'state' => 'development', 'detail' => 'Verification emails are written to storage/logs/email.log.'],
        };

        $google = GoogleClient::enabled()
            ? ['name' => 'Google OAuth', 'state' => 'live', 'detail' => 'Client ID and secret are configured.']
            : ['name' => 'Google OAuth', 'state' => 'missing', 'detail' => 'Google credentials are missing.'];

        $payments = [
            'card' => ['name' => 'Card', 'state' => 'missing', 'detail' => 'No live card adapter is configured.'],
            'jazzcash' => self::jazzcashReady()
                ? ['name' => 'JazzCash', 'state' => 'configured', 'detail' => 'Merchant credentials exist, but no live redirect adapter is implemented.']
                : ['name' => 'JazzCash', 'state' => 'missing', 'detail' => 'Merchant credentials are missing.'],
            'easypaisa' => self::easypaisaReady()
                ? ['name' => 'Easypaisa', 'state' => 'configured', 'detail' => 'Merchant credentials exist, but no live redirect adapter is implemented.']
                : ['name' => 'Easypaisa', 'state' => 'missing', 'detail' => 'Merchant credentials are missing.'],
        ];

        return ['email' => $email, 'sms' => $sms, 'google' => $google, 'payments' => $payments];
    }

    private static function twilioReady(): bool
    {
        return trim((string) Env::get('TWILIO_ACCOUNT_SID', '')) !== ''
            && trim((string) Env::get('TWILIO_AUTH_TOKEN', '')) !== ''
            && trim((string) Env::get('TWILIO_FROM_NUMBER', '')) !== '';
    }

    private static function jazzcashReady(): bool
    {
        return trim((string) Env::get('JAZZCASH_MERCHANT_ID', '')) !== ''
            && trim((string) Env::get('JAZZCASH_PASSWORD', '')) !== ''
            && trim((string) Env::get('JAZZCASH_INTEGRITY_SALT', '')) !== '';
    }

    private static function easypaisaReady(): bool
    {
        return trim((string) Env::get('EASYPAISA_STORE_ID', '')) !== ''
            && trim((string) Env::get('EASYPAISA_HASH_KEY', '')) !== '';
    }
}
