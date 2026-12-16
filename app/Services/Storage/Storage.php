<?php
declare(strict_types=1);

namespace App\Services\Storage;

use App\Core\Env;

/** Picks the storage driver from STORAGE_DRIVER (local | supabase). Production on Vercel must use supabase. */
final class Storage
{
    private static ?StorageDriver $override = null;

    public static function driver(): StorageDriver
    {
        if (self::$override !== null) {
            return self::$override;
        }
        $name = strtolower(trim((string) Env::get('STORAGE_DRIVER', 'local')));
        if ($name === 'supabase') {
            if (!SupabaseStorage::configured()) {
                throw new \RuntimeException('STORAGE_DRIVER=supabase needs SUPABASE_URL and SUPABASE_SERVICE_KEY.');
            }
            return new SupabaseStorage();
        }
        if (Env::get('APP_ENV', 'development') === 'production' && (string) (getenv('VERCEL') ?: '') !== '') {
            throw new \RuntimeException('Vercel has no persistent disk: set STORAGE_DRIVER=supabase.');
        }
        return new LocalStorage();
    }

    /** Tests only. */
    public static function use(?StorageDriver $driver): void
    {
        self::$override = $driver;
    }

    /** Keys may hold letters, digits, / _ . - only, and never "..". */
    public static function cleanKey(string $key): string
    {
        $key = ltrim($key, '/');
        if ($key === '' || !preg_match('#^[A-Za-z0-9/_.-]+$#', $key) || str_contains($key, '..') || str_contains($key, '//')) {
            throw new \InvalidArgumentException('Invalid storage key.');
        }
        return $key;
    }

    public static function publicUrl(string $key): string
    {
        return self::driver()->url(StorageDriver::PUBLIC, $key) ?? '';
    }
}
