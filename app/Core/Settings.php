<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Settings the Admin can change while the app runs (P1-SYS-02). Defaults are in
 * app/config.php under "settings"; a saved value in the settings table replaces the default.
 */
final class Settings
{
    private static ?array $values = null;

    public static function get(string $key): mixed
    {
        self::load();
        return self::$values[$key] ?? null;
    }

    public static function int(string $key): int
    {
        return (int) self::get($key);
    }

    public static function bool(string $key): bool
    {
        return (bool) self::get($key);
    }

    /** Every setting with its current value. */
    public static function all(): array
    {
        self::load();
        return self::$values;
    }

    /** @return array{0: mixed, 1: string, 2: string, 3: int, 4: int}|null default, label, unit, min, max */
    public static function definition(string $key): ?array
    {
        $definition = Config::get('settings.' . $key);
        return is_array($definition) && array_key_exists(0, $definition) ? $definition : null;
    }

    /**
     * Saves changed settings in one transaction and audits each change with old and new values.
     * $values: key => new value. Keys that are not defined settings are ignored.
     */
    public static function setMany(array $values): void
    {
        self::load();
        Database::transaction(function () use ($values): void {
            foreach ($values as $key => $value) {
                if (self::definition($key) === null || self::$values[$key] === $value) {
                    continue;
                }
                $json = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
                Database::run(
                    'INSERT INTO settings (setting_key, setting_value, updated_by, updated_at) VALUES (?, ?, ?, ?)
                     ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_by = VALUES(updated_by), updated_at = VALUES(updated_at)',
                    [$key, $json, Auth::id(), now_utc()]
                );
                AuditLog::record('settings_changed', 'setting', $key, ['value' => self::$values[$key]], ['value' => $value]);
                self::$values[$key] = $value;
            }
        });
    }

    public static function flush(): void
    {
        self::$values = null;
    }

    private static function load(): void
    {
        if (self::$values !== null) {
            return;
        }
        $values = [];
        foreach ((array) Config::get('settings', []) as $key => $definition) {
            $values[$key] = $definition[0];
        }
        foreach (Database::fetchAll('SELECT setting_key, setting_value FROM settings') as $row) {
            if (array_key_exists($row['setting_key'], $values)) {
                $values[$row['setting_key']] = json_decode((string) $row['setting_value'], true);
            }
        }
        self::$values = $values;
    }
}
