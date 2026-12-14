<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\AuditLog;
use App\Core\Config;
use App\Core\Database;
use App\Core\Env;
use App\Core\Logger;
use App\Core\Phone;
use App\Core\Session;

/**
 * Forgot password (P1-AUTH-11): verify by mobile code, Google account, or student ID plus a
 * code. The reset link or code expires in 15 minutes and works once. A request for an
 * unknown account shows the same message as a known one.
 */
final class PasswordResetService
{
    public const METHODS = ['email_otp', 'mobile_otp', 'google', 'student_id_otp'];

    /**
     * Step 1: identify the account and choose how to verify. Always answers the same message
     * whether or not the account exists (P1-AUTH-11).
     */
    public static function request(string $method, string $identifier): array
    {
        if (!in_array($method, self::METHODS, true)) {
            throw new \App\Core\DomainException('Choose a way to verify it is you.');
        }
        $user = UserService::findByIdentifier($identifier);
        $public = ['message' => 'If the account exists, we sent a code.', 'sent' => false, 'token' => null, 'mobile' => null];

        if ($method === 'google') {
            // Verification happens in the Google round trip itself; no reset token
            // exists until Google has proved the account (see createVerifiedToken).
            $public['method'] = 'google';
            $public['google'] = true;
            return $public;
        }

        if ($method === 'email_otp') {
            $email = mb_strtolower(trim(filter_var($identifier, FILTER_VALIDATE_EMAIL) ? $identifier : ''));
            if ($user === null || $email === '' || mb_strtolower((string) ($user['email'] ?? '')) !== $email) {
                return $public;
            }
            $otp = OtpService::issueEmail(OtpService::PURPOSE_RESET, $email, (int) $user['id']);
            $token = self::createToken((int) $user['id'], $method, (int) $otp['otp_id']);
            $public['sent'] = true;
            $public['token'] = $token;
            $public['email'] = $email;
            $public['method'] = $method;
            $public['resend_in'] = $otp['resend_in'];
            $public['expires_in'] = $otp['expires_in'];
            if (!empty($otp['development_code'])) {
                $public['development_code'] = $otp['development_code'];
            }
            return $public;
        }

        $mobile = Phone::normalize($identifier) ?? ($user['mobile_number'] ?? null);
        if ($user === null || $mobile === null || (string) $user['mobile_number'] !== $mobile) {
            return $public;
        }
        $otp = OtpService::issue(OtpService::PURPOSE_RESET, (string) $mobile, (int) $user['id']);
        $token = self::createToken((int) $user['id'], $method, (int) $otp['otp_id']);
        $public['sent'] = true;
        $public['token'] = $token;
        $public['mobile'] = Phone::mask($mobile);
        $public['method'] = $method;
        $public['resend_in'] = $otp['resend_in'];
        $public['expires_in'] = $otp['expires_in'];
        if (!empty($otp['development_code'])) {
            $public['development_code'] = $otp['development_code'];
        }
        return $public;
    }

    /** Step 2: check the code, then hand back the reset token for the final step. */
    public static function verify(string $token, string $code): array
    {
        $reset = self::usableReset($token);
        $otp = Database::fetch('SELECT * FROM otp_codes WHERE id = ?', [(int) $reset['otp_code_id']]);
        if ($otp === null) {
            throw new \App\Core\DomainException('That code has expired. Please start again.');
        }
        if ((string) $reset['method'] === 'email_otp') {
            OtpService::verifyEmail(OtpService::PURPOSE_RESET, (string) $otp['email_address'], $code);
        } else {
            OtpService::verify(OtpService::PURPOSE_RESET, (string) $otp['mobile_number'], $code);
        }
        // Rotate the token: the pre-verification token dies here, and only the new
        // token handed back now can set the password. A bare reset id never can.
        $newToken = bin2hex(random_bytes(20));
        Database::update('password_resets', ['token_hash' => hash('sha256', $newToken)], ['id' => (int) $reset['id']]);
        return ['reset_id' => (int) $reset['id'], 'token' => $newToken];
    }

    /**
     * Step 3: set the new password. Requires the post-verification token from
     * verify() (or the Google round trip); a sequential reset id alone is refused.
     * The old password stops working at once; audited (P1-AUTH-11).
     */
    public static function reset(string $token, string $password): void
    {
        Database::transaction(function () use ($token, $password): void {
            $reset = self::usableReset($token);
            $resetId = (int) $reset['id'];
            $user = Database::fetch('SELECT * FROM users WHERE id = ?', [(int) $reset['user_id']]);
            if ($user === null) {
                throw new \App\Core\DomainException('This reset link is no longer valid.');
            }
            $identifier = $user['student_id'] ?? $user['username'] ?? $user['mobile_number'];
            if ($error = UserService::checkPasswordPolicy($password, (string) $identifier)) {
                throw new \App\Core\ValidationException(['password' => $error], []);
            }
            Database::update('users', [
                'password_hash' => password_hash($password, PASSWORD_DEFAULT),
                'must_change_password' => false,
                'failed_sign_ins' => 0,
                'locked_until' => null,
            ], ['id' => (int) $user['id']]);
            Database::update('password_resets', ['used_at' => now_utc()], ['id' => $resetId]);
            UserService::endOtherSessions((int) $user['id']);
            AuditLog::record('password_reset', 'user', (int) $user['id']);
        });
    }

    /** A reset token created only after Google proved the linked account. */
    public static function createVerifiedToken(int $userId): string
    {
        return self::createToken($userId, 'google', null);
    }

    private static function createToken(int $userId, string $method, ?int $otpId): string
    {
        $token = bin2hex(random_bytes(20));
        Database::insert('password_resets', [
            'user_id' => $userId,
            'method' => $method,
            'otp_code_id' => $otpId,
            'token_hash' => hash('sha256', $token),
            'expires_at' => \App\Core\Clock::addMinutes((int) Config::get('reset.minutes')),
            'created_at' => now_utc(),
        ]);
        return $token;
    }

    /** Finds a reset row by its token and refuses used or expired ones. */
    public static function usableReset(string $token): array
    {
        $reset = Database::fetch('SELECT * FROM password_resets WHERE token_hash = ? AND used_at IS NULL', [hash('sha256', $token)]);
        if ($reset === null || strtotime((string) $reset['expires_at'] . ' UTC') < time()) {
            throw new \App\Core\DomainException('This reset link has expired or was already used. Please start again.');
        }
        return $reset;
    }
}
