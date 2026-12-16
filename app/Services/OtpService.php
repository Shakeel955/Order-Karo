<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\AuditLog;
use App\Core\Auth;
use App\Core\Config;
use App\Core\Database;
use App\Core\Env;
use App\Core\Logger;
use App\Core\Phone;

/**
 * Creates, stores and checks one-time codes. Codes are stored only as hashes (P1-AUTH-06).
 * Rules (P1-AUTH-10): 6 digits, 5 minutes, one use; 5 wrong codes lock for 15 minutes;
 * resend after 60 seconds, at most 5 per hour.
 */
final class OtpService
{
    public const PURPOSE_SIGNIN = 'sign_in';
    public const PURPOSE_SIGNUP = 'sign_up';
    public const PURPOSE_RESET = 'reset';
    public const PURPOSE_MOBILE_CHANGE = 'mobile_change';

    private static function config(string $key): int
    {
        return (int) Config::get('otp.' . $key);
    }

    /**
     * Creates a code for a mobile number and sends it. Returns
     * ['otp' => row, 'sent' => bool, 'resend_in' => seconds] or throws on rate limits.
     */
    public static function issue(string $purpose, string $mobile, ?int $userId = null, ?int $subjectId = null, string $channel = 'sms'): array
    {
        $lock = Database::fetch('SELECT otp_locked_until FROM users WHERE id = ?', [$userId]);
        if ($userId !== null && $lock !== null && $lock['otp_locked_until'] !== null && strtotime((string) $lock['otp_locked_until'] . ' UTC') > time()) {
            $seconds = strtotime((string) $lock['otp_locked_until'] . ' UTC') - time();
            throw new \App\Core\DomainException("Too many wrong codes. Verification is locked for another $seconds seconds.");
        }
        if (self::resendWait($purpose, $mobile) > 0) {
            throw new \App\Core\DomainException('A code was sent recently. Please wait before asking for another.');
        }
        if (self::sentInLastHour($purpose, $mobile) >= self::config('resend_per_hour')) {
            throw new \App\Core\DomainException('The hourly limit for codes has been reached. Please try again later.');
        }

        $code = str_pad((string) random_int(0, 10 ** self::config('length') - 1), self::config('length'), '0', STR_PAD_LEFT);
        $otpId = Database::insert('otp_codes', [
            'purpose' => $purpose,
            'channel' => $channel === 'whatsapp' && SmsProvider::whatsappAvailable() ? 'whatsapp' : 'sms',
            'mobile_number' => $mobile,
            'user_id' => $userId,
            'subject_id' => $subjectId,
            'code_hash' => password_hash($code, PASSWORD_DEFAULT),
            'expires_at' => \App\Core\Clock::addMinutes(self::config('minutes')),
            'created_at' => now_utc(),
        ]);
        $sent = SmsProvider::send($mobile, "Your Order Karo code is $code. It expires in " . self::config('minutes') . " minutes.", $purpose, $channel === 'whatsapp' && SmsProvider::whatsappAvailable() ? 'whatsapp' : 'sms');
        if ($sent['status'] !== 'sent') {
            // A code that never arrived must not stay live or count against limits.
            Database::delete('otp_codes', ['id' => $otpId]);
            NotificationService::notifyAdmin('otp_delivery_failed', 'A verification code could not be sent',
                'SMS delivery failed for a ' . str_replace('_', ' ', $purpose) . ' code. Check the SMS provider settings.',
                '/admin/settings', 'otp-failed-' . gmdate('YmdH'));
            throw new \App\Core\DomainException('The code could not be sent right now. Please try again in a moment.');
        }
        $result = [
            'otp_id' => $otpId,
            'sent' => true,
            'resend_in' => self::config('resend_seconds'),
            'expires_in' => self::config('minutes') * 60,
        ];
        $smsProvider = (string) (Env::get('SMS_PROVIDER', 'log') ?: 'log');
        if (Env::get('APP_ENV', 'development') !== 'production' && $smsProvider === 'log') {
            $result['development_code'] = $code;
        }
        return $result;
    }

    /**
     * Checks a code. On success the code is consumed and cannot be used again.
     * Throws DomainException with the reason on failure; 5 wrong codes lock verification (P1-AUTH-10).
     */
    public static function verify(string $purpose, string $mobile, string $code): array
    {
        $otp = Database::fetch(
            'SELECT * FROM otp_codes WHERE purpose = ? AND mobile_number = ? AND consumed_at IS NULL ORDER BY id DESC LIMIT 1',
            [$purpose, $mobile]
        );
        if ($otp === null || strtotime((string) $otp['expires_at'] . ' UTC') < time()) {
            throw new \App\Core\DomainException('That code has expired or was already used. Please request a new one.');
        }
        if ($otp['user_id'] !== null) {
            $lockedUntil = Database::value('SELECT otp_locked_until FROM users WHERE id = ?', [(int) $otp['user_id']]);
            if ($lockedUntil !== null && strtotime((string) $lockedUntil . ' UTC') > time()) {
                throw new \App\Core\DomainException('Too many wrong codes. Verification is locked for a while.');
            }
        }
        if (password_verify(trim($code), (string) $otp['code_hash'])) {
            Database::update('otp_codes', ['consumed_at' => now_utc()], ['id' => (int) $otp['id']]);
            if ($otp['user_id'] !== null) {
                Database::update('users', ['otp_locked_until' => null], ['id' => (int) $otp['user_id']]);
            }
            return $otp;
        }
        $attempts = (int) $otp['attempts'] + 1;
        Database::update('otp_codes', ['attempts' => $attempts], ['id' => (int) $otp['id']]);
        if ($attempts >= self::config('max_attempts')) {
            // Consume the code even without a user account (sign-up), so a fresh
            // code cannot be guessed against the same attempt budget forever.
            Database::update('otp_codes', ['consumed_at' => now_utc()], ['id' => (int) $otp['id']]);
            if ($otp['user_id'] !== null) {
                Database::update('users', ['otp_locked_until' => \App\Core\Clock::addMinutes(self::config('lock_minutes'))], ['id' => (int) $otp['user_id']]);
            }
            throw new \App\Core\DomainException('Too many wrong codes. Verification is locked for ' . self::config('lock_minutes') . ' minutes.');
        }
        $left = self::config('max_attempts') - $attempts;
        throw new \App\Core\DomainException("That code is not right. $left attempt" . ($left === 1 ? '' : 's') . ' left.');
    }

    /** Creates and sends a 6-digit email verification code. */
    public static function issueEmail(string $purpose, string $email, ?int $userId = null, ?int $subjectId = null): array
    {
        if (self::emailResendWait($purpose, $email) > 0) {
            throw new \App\Core\DomainException('A code was sent recently. Please wait before asking for another.');
        }
        if (self::emailSentInLastHour($purpose, $email) >= self::config('resend_per_hour')) {
            throw new \App\Core\DomainException('The hourly limit for codes has been reached. Please try again later.');
        }

        $email = mb_strtolower(trim($email));
        $code = str_pad((string) random_int(0, 10 ** self::config('length') - 1), self::config('length'), '0', STR_PAD_LEFT);
        $otpId = Database::insert('otp_codes', [
            'purpose' => $purpose,
            'channel' => 'email',
            'mobile_number' => null,
            'email_address' => $email,
            'user_id' => $userId,
            'subject_id' => $subjectId,
            'code_hash' => password_hash($code, PASSWORD_DEFAULT),
            'expires_at' => \App\Core\Clock::addMinutes(self::config('minutes')),
            'created_at' => now_utc(),
        ]);
        $sent = EmailProvider::send(
            $email,
            'Your Order Karo verification code',
            "Your Order Karo verification code is $code.\n\nIt expires in " . self::config('minutes') . " minutes and may only be used once."
        );
        if ($sent['status'] !== 'sent') {
            NotificationService::notifyAdmin('otp_delivery_failed', 'A verification email could not be sent',
                'Email delivery failed: ' . (string) ($sent['error'] ?? 'unknown error') . '. If Brevo reports an unrecognised IP, turn off Security > Authorised IPs blocking in Brevo.',
                '/admin/settings', 'email-otp-failed-' . gmdate('YmdH'));
            Database::delete('otp_codes', ['id' => $otpId]);
            throw new \App\Core\DomainException('The verification email could not be sent right now. Please try again in a moment.');
        }

        $result = [
            'otp_id' => $otpId,
            'sent' => true,
            'resend_in' => self::config('resend_seconds'),
            'expires_in' => self::config('minutes') * 60,
        ];
        if ((string) Env::get('APP_ENV', 'development') !== 'production'
            && strtolower((string) (Env::get('EMAIL_PROVIDER', 'log') ?: 'log')) === 'log') {
            $result['development_code'] = $code;
        }
        return $result;
    }

    public static function verifyEmail(string $purpose, string $email, string $code): array
    {
        $email = mb_strtolower(trim($email));
        $otp = Database::fetch(
            'SELECT * FROM otp_codes WHERE purpose = ? AND email_address = ? AND consumed_at IS NULL ORDER BY id DESC LIMIT 1',
            [$purpose, $email]
        );
        if ($otp === null || strtotime((string) $otp['expires_at'] . ' UTC') < time()) {
            throw new \App\Core\DomainException('That code has expired or was already used. Please request a new one.');
        }
        if (!password_verify(trim($code), (string) $otp['code_hash'])) {
            $attempts = (int) $otp['attempts'] + 1;
            Database::update('otp_codes', ['attempts' => $attempts], ['id' => (int) $otp['id']]);
            if ($attempts >= self::config('max_attempts')) {
                Database::update('otp_codes', ['consumed_at' => now_utc()], ['id' => (int) $otp['id']]);
                throw new \App\Core\DomainException('Too many wrong codes. Verification is locked for ' . self::config('lock_minutes') . ' minutes.');
            }
            $left = self::config('max_attempts') - $attempts;
            throw new \App\Core\DomainException('That code is not right. ' . $left . ' attempt' . ($left === 1 ? '' : 's') . ' left.');
        }
        Database::update('otp_codes', ['consumed_at' => now_utc()], ['id' => (int) $otp['id']]);
        if ($otp['user_id'] !== null) {
            Database::update('users', ['otp_locked_until' => null], ['id' => (int) $otp['user_id']]);
        }
        return $otp;
    }

    public static function emailResendWait(string $purpose, string $email): int
    {
        $email = mb_strtolower(trim($email));
        $last = Database::value('SELECT MAX(created_at) FROM otp_codes WHERE purpose = ? AND email_address = ?', [$purpose, $email]);
        if ($last === null) {
            return 0;
        }
        $elapsed = time() - strtotime((string) $last . ' UTC');
        return max(0, self::config('resend_seconds') - $elapsed);
    }

    public static function emailExpiresWait(string $purpose, string $email): int
    {
        $email = mb_strtolower(trim($email));
        $otp = Database::fetch(
            'SELECT expires_at FROM otp_codes WHERE purpose = ? AND email_address = ? AND consumed_at IS NULL ORDER BY id DESC LIMIT 1',
            [$purpose, $email]
        );
        return $otp === null ? 0 : max(0, strtotime((string) $otp['expires_at'] . ' UTC') - time());
    }

    private static function emailSentInLastHour(string $purpose, string $email): int
    {
        return (int) Database::value(
            'SELECT COUNT(*) FROM otp_codes WHERE purpose = ? AND email_address = ? AND created_at > ?',
            [$purpose, mb_strtolower(trim($email)), \App\Core\Clock::addSeconds(-3600)]
        );
    }

    /** Seconds remaining until the latest code expires, or 0. */
    public static function expiresWait(string $purpose, string $mobile): int
    {
        $otp = Database::fetch(
            'SELECT expires_at FROM otp_codes WHERE purpose = ? AND mobile_number = ? AND consumed_at IS NULL ORDER BY id DESC LIMIT 1',
            [$purpose, $mobile]
        );
        if ($otp === null) {
            return 0;
        }
        return max(0, strtotime((string) $otp['expires_at'] . ' UTC') - time());
    }

    /** Seconds until a new code may be requested, or 0. */
    public static function resendWait(string $purpose, string $mobile): int
    {
        $last = Database::value('SELECT MAX(created_at) FROM otp_codes WHERE purpose = ? AND mobile_number = ?', [$purpose, $mobile]);
        if ($last === null) {
            return 0;
        }
        $elapsed = time() - strtotime((string) $last . ' UTC');
        return max(0, self::config('resend_seconds') - $elapsed);
    }

    private static function sentInLastHour(string $purpose, string $mobile): int
    {
        return (int) Database::value(
            'SELECT COUNT(*) FROM otp_codes WHERE purpose = ? AND mobile_number = ? AND created_at > ?',
            [$purpose, $mobile, \App\Core\Clock::addSeconds(-3600)]
        );
    }
}
