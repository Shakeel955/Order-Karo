<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\AuditLog;
use App\Core\Clock;
use App\Core\Database;
use App\Core\DomainException;
use App\Core\Settings;

/**
 * Order Taker PIN checks (P3-PIN-01 to 04). The PIN is 4 to 6 digits, stored
 * only as a hash, required every time for refunds, overrides and cash wallet
 * top-ups, and once per window for cash acceptance. Five wrong PINs lock PIN
 * entry for 15 minutes and alert Admin.
 */
final class PinService
{
    public static function hasPin(array $user): bool
    {
        $row = Database::fetch('SELECT pin_hash FROM users WHERE id = ?', [(int) $user['id']]);
        return $row !== null && !empty($row['pin_hash']);
    }

    public static function setPin(array $user, string $pin, ?string $currentPin = null): void
    {
        if (!preg_match('/^\d{4,6}$/', $pin)) {
            throw new DomainException('The PIN must be 4 to 6 digits.');
        }
        $row = Database::fetch('SELECT * FROM users WHERE id = ?', [(int) $user['id']]);
        if ($row !== null && !empty($row['pin_hash'])) {
            if ($currentPin === null || !password_verify($currentPin, (string) $row['pin_hash'])) {
                throw new DomainException('Enter your current PIN to change it.');
            }
        }
        Database::update('users', [
            'pin_hash' => password_hash($pin, PASSWORD_DEFAULT),
            'pin_failed_attempts' => 0,
            'pin_locked_until' => null,
            'pin_verified_until' => null,
            'updated_at' => now_utc(),
        ], ['id' => (int) $user['id']]);
        AuditLog::record('pin_set', 'user', (int) $user['id']);
    }

    /** Admin resets a PIN; a new one is set at next use (P3-PIN-04). */
    public static function resetPin(int $userId, array $admin): void
    {
        Database::update('users', [
            'pin_hash' => null,
            'pin_failed_attempts' => 0,
            'pin_locked_until' => null,
            'pin_verified_until' => null,
            'updated_at' => now_utc(),
        ], ['id' => $userId]);
        AuditLog::record('pin_reset_by_admin', 'user', $userId);
    }

    public static function isLocked(array $user): bool
    {
        $row = Database::fetch('SELECT pin_locked_until FROM users WHERE id = ?', [(int) $user['id']]);
        return $row !== null && $row['pin_locked_until'] !== null && $row['pin_locked_until'] > now_utc();
    }

    /** Verifies a PIN now (refunds, overrides, cash top-ups: every time). */
    public static function verify(array $user, ?string $pin): void
    {
        $row = Database::fetch('SELECT * FROM users WHERE id = ?', [(int) $user['id']]);
        if ($row === null || empty($row['pin_hash'])) {
            throw new DomainException('Set your PIN first (Counter → Shift), then try again.');
        }
        if ($row['pin_locked_until'] !== null && $row['pin_locked_until'] > now_utc()) {
            throw new DomainException(
                'PIN entry is locked until ' . Clock::format($row['pin_locked_until'])
                . ' after too many wrong PINs. Ask Admin if you need help.'
            );
        }
        if ($pin === null || $pin === '' || !password_verify($pin, (string) $row['pin_hash'])) {
            $attempts = (int) $row['pin_failed_attempts'] + 1;
            $fields = ['pin_failed_attempts' => $attempts];
            if ($attempts >= 5) {
                $fields['pin_locked_until'] = Clock::addMinutes(15);
                $fields['pin_failed_attempts'] = 0;
                NotificationService::notifyAdmin(
                    'pin_locked',
                    'PIN locked for ' . $row['full_name'],
                    $row['full_name'] . ' entered a wrong PIN 5 times. PIN entry is locked for 15 minutes.',
                    '/admin/users/' . $row['id'],
                    'pin-locked:' . $row['id'] . ':' . gmdate('Y-m-d-H-i')
                );
            }
            Database::update('users', $fields, ['id' => (int) $user['id']]);
            AuditLog::record('pin_failed', 'user', (int) $user['id'], null, ['attempts' => $attempts]);
            throw new DomainException('That PIN is not correct.');
        }
        Database::update('users', [
            'pin_failed_attempts' => 0,
            'pin_verified_until' => Clock::addMinutes(max(0, Settings::int('pin_window_minutes'))),
        ], ['id' => (int) $user['id']]);
    }

    /**
     * Cash acceptance: PIN once per window (P3-PIN-02). A supplied PIN is
     * always verified; without one, a still-valid window is enough.
     */
    public static function verifyForCash(array $user, ?string $pin): void
    {
        if ($pin !== null && $pin !== '') {
            self::verify($user, $pin);
            return;
        }
        $row = Database::fetch('SELECT pin_hash, pin_verified_until FROM users WHERE id = ?', [(int) $user['id']]);
        if ($row === null || empty($row['pin_hash'])) {
            throw new DomainException('Set your PIN first (Counter → Shift), then take cash.');
        }
        if ($row['pin_verified_until'] === null || $row['pin_verified_until'] <= now_utc()) {
            throw new DomainException('Enter your PIN to accept cash.');
        }
    }

    public static function windowValid(array $user): bool
    {
        $row = Database::fetch('SELECT pin_verified_until FROM users WHERE id = ?', [(int) $user['id']]);
        return $row !== null && $row['pin_verified_until'] !== null && $row['pin_verified_until'] > now_utc();
    }
}
