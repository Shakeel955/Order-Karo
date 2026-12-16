<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\AuditLog;
use App\Core\Database;
use App\Core\DomainException;

/** Authenticator-app sign-in with one-time recovery codes. Optional per account; no vendor. */
final class TwoFactorService
{
    private const RECOVERY_COUNT = 8;

    public static function isEnabled(array $user): bool
    {
        return !empty($user['totp_secret']) && !empty($user['totp_enabled_at']);
    }

    /** Confirms the first code from the authenticator app, turns 2FA on and returns the recovery codes (shown once). */
    public static function enable(int $userId, string $secret, string $code): array
    {
        $step = TotpService::verify($secret, $code);
        if ($step === null) {
            throw new DomainException('That code is not right. Check the time on your phone and try again.');
        }
        return Database::transaction(function () use ($userId, $secret, $step): array {
            Database::update('users', [
                'totp_secret' => TotpService::seal($secret),
                'totp_enabled_at' => now_utc(),
                'totp_last_step' => $step,
            ], ['id' => $userId]);
            Database::delete('user_recovery_codes', ['user_id' => $userId]);
            $codes = [];
            for ($i = 0; $i < self::RECOVERY_COUNT; $i++) {
                $plain = substr($raw = bin2hex(random_bytes(5)), 0, 5) . '-' . substr($raw, 5, 5);
                $codes[] = $plain;
                Database::insert('user_recovery_codes', [
                    'user_id' => $userId,
                    'code_hash' => hash('sha256', $plain),
                    'created_at' => now_utc(),
                ]);
            }
            AuditLog::record('two_factor_enabled', 'user', $userId);
            return $codes;
        });
    }

    /** Accepts an authenticator code (once per 30 s step) or an unused recovery code. */
    public static function verifyLogin(array $user, string $input): bool
    {
        $input = trim($input);
        $secret = TotpService::open((string) ($user['totp_secret'] ?? ''));
        if ($secret !== null) {
            $step = TotpService::verify($secret, $input);
            if ($step !== null && $step > (int) ($user['totp_last_step'] ?? 0)) {
                Database::update('users', ['totp_last_step' => $step], ['id' => (int) $user['id']]);
                return true;
            }
        }
        $hash = hash('sha256', strtolower($input));
        $row = Database::fetch('SELECT id FROM user_recovery_codes WHERE user_id = ? AND code_hash = ? AND used_at IS NULL', [(int) $user['id'], $hash]);
        if ($row !== null) {
            Database::update('user_recovery_codes', ['used_at' => now_utc()], ['id' => (int) $row['id']]);
            AuditLog::record('two_factor_recovery_code_used', 'user', (int) $user['id'], null, null, ['id' => (int) $user['id'], 'name' => (string) $user['full_name'], 'role' => (string) $user['role']]);
            return true;
        }
        return false;
    }

    public static function disable(int $userId): void
    {
        Database::update('users', ['totp_secret' => null, 'totp_enabled_at' => null, 'totp_last_step' => null], ['id' => $userId]);
        Database::delete('user_recovery_codes', ['user_id' => $userId]);
        AuditLog::record('two_factor_disabled', 'user', $userId);
    }

    public static function recoveryRemaining(int $userId): int
    {
        return (int) Database::value('SELECT COUNT(*) FROM user_recovery_codes WHERE user_id = ? AND used_at IS NULL', [$userId]);
    }
}
