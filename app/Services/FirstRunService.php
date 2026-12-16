<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\AuditLog;
use App\Core\Database;
use App\Core\DomainException;
use App\Core\Env;

/**
 * First-run admin setup and demo-account removal (Phase 1).
 * The page is open only while FIRST_RUN_TOKEN is set and no real (non-demo) admin exists.
 */
final class FirstRunService
{
    /** Active users that still have the published demo password. */
    public static function demoAccounts(): array
    {
        $found = [];
        foreach (Database::fetchAll('SELECT id, username, role, password_hash FROM users WHERE is_active = TRUE AND password_hash IS NOT NULL') as $row) {
            if (password_verify(Seeder::DEMO_PASSWORD, (string) $row['password_hash'])) {
                $found[] = $row;
            }
        }
        return $found;
    }

    /** Switches every demo account off except the signed-in admin. Returns how many were switched off. */
    public static function disableDemoAccounts(?int $exceptUserId): int
    {
        $count = 0;
        foreach (self::demoAccounts() as $row) {
            if ($exceptUserId !== null && (int) $row['id'] === $exceptUserId) {
                continue;
            }
            Database::update('users', ['is_active' => false, 'updated_at' => now_utc()], ['id' => (int) $row['id']]);
            $count++;
        }
        if ($count > 0) {
            AuditLog::record('demo_accounts_disabled', 'user', null, null, ['count' => $count]);
        }
        return $count;
    }

    public static function hasRealAdmin(): bool
    {
        foreach (Database::fetchAll("SELECT password_hash FROM users WHERE role = 'admin' AND is_active = TRUE") as $row) {
            if ($row['password_hash'] === null || !password_verify(Seeder::DEMO_PASSWORD, (string) $row['password_hash'])) {
                return true;
            }
        }
        return false;
    }

    public static function token(): string
    {
        return trim((string) Env::get('FIRST_RUN_TOKEN', ''));
    }

    public static function available(): bool
    {
        return self::token() !== '' && !self::hasRealAdmin();
    }

    /** Creates the first admin, then switches every demo account off. Returns the new user id. */
    public static function createAdmin(string $token, string $username, string $fullName, string $password): int
    {
        if (!self::available() || !hash_equals(self::token(), $token)) {
            throw new DomainException('Setup is not available or the setup token is wrong.');
        }
        if (!preg_match('/^[A-Za-z0-9._-]{3,30}$/', $username)) {
            throw new DomainException('Username must be 3-30 characters: letters, digits, dots, underscores or hyphens.');
        }
        if (trim($fullName) === '') {
            throw new DomainException('Full name is required.');
        }
        if (strlen($password) < 12 || !preg_match('/[A-Za-z]/', $password) || !preg_match('/\d/', $password)) {
            throw new DomainException('Password must be at least 12 characters and contain letters and digits.');
        }
        if ($password === Seeder::DEMO_PASSWORD) {
            throw new DomainException('Choose a password that is not the demo password.');
        }
        // A demo account may hold the username (for example "admin"): retire it first.
        $demoIds = array_map(fn ($r) => (int) $r['id'], self::demoAccounts());
        if ($demoIds !== []) {
            Database::run('UPDATE users SET is_active = FALSE, username = CONCAT(\'disabled-demo-\', id) WHERE id IN (' . implode(',', $demoIds) . ')');
        }
        if (Database::exists('SELECT 1 FROM users WHERE username = ?', [$username])) {
            throw new DomainException('That username is already taken.');
        }
        $now = now_utc();
        $id = Database::insert('users', [
            'role' => 'admin',
            'full_name' => trim($fullName),
            'username' => $username,
            'password_hash' => password_hash($password, PASSWORD_DEFAULT),
            'must_change_password' => false,
            'approval_status' => 'approved',
            'is_active' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        AuditLog::record('first_run_admin_created', 'user', $id, null, ['demo_accounts_disabled' => count($demoIds)], ['id' => $id, 'name' => trim($fullName), 'role' => 'admin']);
        return $id;
    }
}
