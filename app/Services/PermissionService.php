<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use App\Core\DomainException;
use App\Core\HttpException;

/**
 * Custom roles (Phase 7). A custom role is one of the built-in roles (its "base") with some features switched
 * off, so a Manager can be an Admin without Users and Settings, or a Junior cashier an Order Taker without
 * refunds. Built-in access rules are never widened, only narrowed, and a user with no custom role behaves
 * exactly as before.
 */
final class PermissionService
{
    /** feature key => [label, base role, path patterns (regex on the request path)] */
    public const FEATURES = [
        'admin_users' => ['Users and access', 'admin', ['#^/admin/users#', '#^/admin/roles#']],
        'admin_settings' => ['Settings', 'admin', ['#^/admin/settings#']],
        'admin_security' => ['Security, audit, backups and logs', 'admin', ['#^/admin/(security|audit|errors|backups|files|limits)#']],
        'admin_finance' => ['Finance, accounting, reports and approvals', 'admin', ['#^/admin/(finance|accounting|reports|approvals|margins)#']],
        'admin_stock' => ['Stock, purchasing and insights', 'admin', ['#^/admin/(stock|purchasing|insights)#']],
        'admin_menu' => ['Menu and tables', 'admin', ['#^/admin/(menu|tables)#']],
        'admin_staff' => ['Staff and payroll', 'admin', ['#^/admin/staff-hr#']],
        'admin_marketing' => ['Campaigns and promotions', 'admin', ['#^/admin/(campaigns|promotions)#']],
        'counter_cash' => ['Take cash and wallet top-ups', 'order_taker', ['#^/counter/(cash|wallet)#', '#^/api/counter/orders/\d+/cash#']],
        'counter_refunds' => ['Refunds and cancelling paid orders', 'order_taker', ['#^/counter/orders/\d+/(refund|override-cancel)#']],
        'counter_payments' => ['Approve JazzCash/Easypaisa payments', 'order_taker', ['#^/counter/payments#']],
        'counter_shift' => ['Shifts and PIN', 'order_taker', ['#^/counter/(shift|pin)#']],
        'kitchen_stock' => ['Stock and wastage screens', 'kitchen_staff', ['#^/kitchen/(stock|wastage)#']],
    ];

    private static array $cache = [];

    public static function featuresFor(string $baseRole): array
    {
        return array_filter(self::FEATURES, fn (array $f) => $f[1] === $baseRole);
    }

    public static function all(): array
    {
        return Database::fetchAll('SELECT * FROM custom_roles ORDER BY name');
    }

    public static function forBase(string $baseRole): array
    {
        return Database::fetchAll('SELECT * FROM custom_roles WHERE base_role = ? ORDER BY name', [$baseRole]);
    }

    public static function granted(array $role): array
    {
        return (array) (json_decode((string) $role['permissions'], true) ?: []);
    }

    public static function save(?int $id, string $name, string $baseRole, array $granted): int
    {
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > 60) {
            throw new DomainException('Give the role a name.');
        }
        if (!in_array($baseRole, ['admin', 'order_taker', 'kitchen_staff'], true)) {
            throw new DomainException('Choose which built-in role this one is based on.');
        }
        $valid = array_keys(self::featuresFor($baseRole));
        $granted = array_values(array_intersect($valid, array_map('strval', $granted)));
        $row = ['name' => $name, 'base_role' => $baseRole, 'permissions' => json_encode($granted)];
        $dup = Database::value('SELECT id FROM custom_roles WHERE name = ?', [$name]);
        if ($dup !== null && (int) $dup !== (int) $id) {
            throw new DomainException('A role with that name already exists.');
        }
        if ($id === null) {
            $id = Database::insert('custom_roles', $row + ['created_at' => now_utc()]);
        } else {
            Database::update('custom_roles', $row, ['id' => $id]);
        }
        self::$cache = [];
        return $id;
    }

    public static function delete(int $id): void
    {
        Database::run('UPDATE users SET custom_role_id = NULL WHERE custom_role_id = ?', [$id]);
        Database::run('DELETE FROM custom_roles WHERE id = ?', [$id]);
        self::$cache = [];
    }

    /** Features this person's role does NOT grant (empty for everyone without a custom role). */
    private static function blocked(array $user): array
    {
        $roleId = (int) ($user['custom_role_id'] ?? 0);
        if ($roleId === 0) {
            return [];
        }
        return self::$cache[$roleId] ??= (function () use ($roleId, $user): array {
            $role = Database::fetch('SELECT * FROM custom_roles WHERE id = ?', [$roleId]);
            if ($role === null || $role['base_role'] !== $user['role']) {
                return [];
            }
            $granted = self::granted($role);
            return array_values(array_diff(array_keys(self::featuresFor($user['role'])), $granted));
        })();
    }

    public static function allowsPath(?array $user, string $path): bool
    {
        if ($user === null) {
            return true;
        }
        foreach (self::blocked($user) as $key) {
            foreach (self::FEATURES[$key][2] as $pattern) {
                if (preg_match($pattern, $path)) {
                    return false;
                }
            }
        }
        return true;
    }

    public static function enforce(?array $user, string $path): void
    {
        if (!self::allowsPath($user, $path)) {
            throw new HttpException(403, 'Your role does not include this feature.');
        }
    }

    public static function assign(int $userId, string $userRole, ?int $customRoleId): ?int
    {
        if ($customRoleId === null || $customRoleId === 0) {
            return null;
        }
        $role = Database::fetch('SELECT * FROM custom_roles WHERE id = ?', [$customRoleId]);
        return $role !== null && $role['base_role'] === $userRole ? $customRoleId : null;
    }
}
