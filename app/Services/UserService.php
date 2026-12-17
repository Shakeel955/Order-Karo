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
use App\Core\Session;

/**
 * Sign-in with student ID, username or verified mobile number, and password (LOG-01, LOG-02).
 * Failed attempts lock the account for 15 minutes (P1-AUTH-08) and every attempt is audited (LOG-06).
 */
final class UserService
{
    /** SQL that is true for a table-QR guest: a customer with no sign-in identifier at all. */
    public const GUEST_SQL = "(role = 'customer' AND password_hash IS NULL AND student_id IS NULL AND username IS NULL AND email IS NULL AND mobile_number IS NULL)";

    public static function isGuest(?array $user): bool
    {
        return $user !== null && ($user['role'] ?? '') === 'customer' && empty($user['password_hash']) && empty($user['student_id'])
            && empty($user['username']) && empty($user['email']) && empty($user['mobile_number']);
    }

    /** A guest ordering from a table QR code (Phase 5): no password, no personal details, only a name for the counter to call out. */
    public static function createGuest(string $name, string $tableNumber): array
    {
        $name = trim(preg_replace('/\s+/u', ' ', $name) ?? '');
        $label = $name !== '' ? mb_substr($name, 0, 40) : 'Guest, table ' . $tableNumber;
        $now = now_utc();
        $id = Database::insert('users', [
            'role' => 'customer', 'full_name' => $label, 'class_name' => 'Guest',
            'approval_status' => 'approved', 'language' => \App\Core\I18n::locale(),
            'created_at' => $now, 'updated_at' => $now,
        ]);
        return Database::fetch('SELECT * FROM users WHERE id = ?', [$id]);
    }

    /** Job: guests who never ordered are removed after a day; guests with orders stay (the orders need them). */
    public static function purgeIdleGuests(): int
    {
        $ids = Database::fetchAll(
            'SELECT id FROM users WHERE ' . self::GUEST_SQL . ' AND created_at < ? AND NOT EXISTS (SELECT 1 FROM orders o WHERE o.customer_user_id = users.id) LIMIT 200',
            [\App\Core\Clock::addSeconds(-86400)]
        );
        $count = 0;
        foreach ($ids as $row) {
            try {
                Database::run('DELETE FROM users WHERE id = ?', [(int) $row['id']]);
                $count++;
            } catch (\Throwable) {
                // something still points at this guest; leave it
            }
        }
        return $count;
    }

    /** Finds a user by any login identifier. */
    public static function findByIdentifier(string $identifier): ?array
    {
        $identifier = trim($identifier);
        if ($identifier === '') {
            return null;
        }
        $mobile = Phone::normalize($identifier);
        if ($mobile !== null) {
            $user = Database::fetch('SELECT * FROM users WHERE mobile_number = ?', [$mobile]);
            if ($user !== null) {
                return $user;
            }
        }
        $email = mb_strtolower(trim(filter_var($identifier, FILTER_VALIDATE_EMAIL) ? $identifier : ''));
        if ($email !== '') {
            $user = Database::fetch('SELECT * FROM users WHERE email = ?', [$email]);
            if ($user !== null) {
                return $user;
            }
        }
        // Usernames are not case-sensitive: Postgres compares exactly, MySQL does not, so fold both.
        return Database::fetch('SELECT * FROM users WHERE student_id = ? OR LOWER(username) = LOWER(?)', [$identifier, $identifier]);
    }

    /**
     * Checks identifier and password. Returns the user array on success; otherwise throws
     * DomainException with one generic message that does not reveal which field was wrong (P1-AUTH-01).
     */
    public static function attemptPassword(string $identifier, string $password): array
    {
        $user = self::findByIdentifier($identifier);
        $generic = 'Those details do not match an account. Check them and try again.';
        if ($user === null) {
            AuditLog::record('sign_in_failed', 'user', null, null, ['identifier' => self::loggableIdentifier($identifier), 'method' => 'password', 'reason' => 'unknown identifier']);
            throw new \App\Core\DomainException($generic);
        }
        if ($user['locked_until'] !== null && strtotime((string) $user['locked_until'] . ' UTC') > time()) {
            $minutes = (int) ceil((strtotime((string) $user['locked_until'] . ' UTC') - time()) / 60);
            AuditLog::record('sign_in_failed', 'user', (int) $user['id'], null, ['identifier' => self::loggableIdentifier($identifier), 'method' => 'password', 'reason' => 'locked']);
            throw new \App\Core\DomainException("Too many failed attempts. Try again in $minutes minute" . ($minutes === 1 ? '' : 's') . '.');
        }
        if (!(int) $user['is_active'] || (int) ($user['is_blocked'] ?? 0)) {
            AuditLog::record('sign_in_failed', 'user', (int) $user['id'], null, ['identifier' => self::loggableIdentifier($identifier), 'method' => 'password', 'reason' => 'inactive']);
            throw new \App\Core\DomainException($generic);
        }
        if (!password_verify($password, (string) ($user['password_hash'] ?? ''))) {
            self::recordFailure($user, $identifier);
            throw new \App\Core\DomainException($generic);
        }
        self::clearFailures((int) $user['id']);
        AuditLog::record('sign_in', 'user', (int) $user['id'], null, ['identifier' => self::loggableIdentifier($identifier), 'method' => 'password']);
        return $user;
    }

    private static function recordFailure(array $user, string $identifier): void
    {
        $failed = (int) $user['failed_sign_ins'] + 1;
        $max = (int) Config::get('lockout.max_attempts');
        $update = ['failed_sign_ins' => $failed];
        if ($failed >= $max) {
            $update['locked_until'] = \App\Core\Clock::addMinutes((int) Config::get('lockout.minutes'));
            $update['failed_sign_ins'] = 0;
        }
        Database::update('users', $update, ['id' => (int) $user['id']]);
        AuditLog::record('sign_in_failed', 'user', (int) $user['id'], null, ['identifier' => self::loggableIdentifier($identifier), 'method' => 'password', 'reason' => 'wrong password', 'attempt' => $failed]);
    }

    private static function clearFailures(int $userId): void
    {
        Database::update('users', ['failed_sign_ins' => 0, 'locked_until' => null], ['id' => $userId]);
    }

    /** Identifiers go to the audit log as typed, but mobile numbers are masked. */
    private static function loggableIdentifier(string $identifier): string
    {
        $mobile = Phone::normalize($identifier);
        return $mobile !== null ? Phone::mask($mobile) : mb_substr($identifier, 0, 40);
    }

    /**
     * Completes a sign-in: checks approval (P1-AUTH-13), forces a password change for
     * admin-created accounts (P1-AUTH-05) and opens the session.
     */
    public static function completeLogin(array $user): void
    {
        if ((string) $user['approval_status'] === 'pending') {
            throw new \App\Core\DomainException('Your account is waiting for Admin approval. You will be able to sign in once it is approved.');
        }
        Auth::login($user);
    }

    public static function signOut(): void
    {
        $user = Auth::user();
        if ($user !== null) {
            AuditLog::record('sign_out', 'user', (int) $user['id']);
        }
        Auth::logout();
    }

    /**
     * Validates a new password against the policy (P1-AUTH-16):
     * at least 8 characters, letters and digits, and not the same as the login identifier.
     */
    public static function checkPasswordPolicy(string $password, ?string $identifier = null): ?string
    {
        $min = (int) Config::get('password.min_length');
        if (mb_strlen($password) < $min) {
            return "Use at least $min characters.";
        }
        if (!preg_match('/[A-Za-z]/u', $password) || !preg_match('/\d/', $password)) {
            return 'Use both letters and digits.';
        }
        if ($identifier !== null && trim($identifier) !== '' && strcasecmp($password, trim($identifier)) === 0) {
            return 'The password cannot be the same as your student ID or username.';
        }
        return null;
    }

    /** Lists sessions of a user, newest activity first (LOG-07). */
    public static function sessionsOf(int $userId): array
    {
        return Database::fetchAll(
            'SELECT id, screen, ip_address, user_agent, last_activity_at, created_at, revoked_at FROM sessions WHERE user_id = ? ORDER BY last_activity_at DESC LIMIT 20',
            [$userId]
        );
    }

    /** Ends one session of the user, or every session except the current one (LOG-07). */
    public static function endSession(int $userId, string $sessionId): void
    {
        Database::run('UPDATE sessions SET revoked_at = ?, revoked_by = ? WHERE id = ? AND user_id = ? AND revoked_at IS NULL', [now_utc(), $userId, $sessionId, $userId]);
        AuditLog::record('session_ended', 'session', $sessionId);
    }

    public static function endOtherSessions(int $userId): int
    {
        $count = Database::run('UPDATE sessions SET revoked_at = ?, revoked_by = ? WHERE user_id = ? AND id <> ? AND revoked_at IS NULL', [now_utc(), $userId, $userId, Session::key()])->rowCount();
        AuditLog::record('other_sessions_ended', 'user', $userId, null, ['count' => $count]);
        return $count;
    }
}
