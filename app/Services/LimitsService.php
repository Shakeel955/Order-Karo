<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Clock;
use App\Core\Database;
use App\Services\Storage\Storage;
use App\Services\Storage\StorageDriver;

/** How close the app is to the free-plan limits, so nothing stops by surprise (Phase 9). */
final class LimitsService
{
    private const MB = 1048576;

    /** @return list<array{name:string,used:float,limit:float,unit:string,note:string}> */
    public static function meters(): array
    {
        $meters = [];
        $meters[] = ['name' => 'Database size (Supabase free: 500 MB)', 'used' => round(self::databaseBytes() / self::MB, 1), 'limit' => 500.0, 'unit' => 'MB',
            'note' => 'Old logs are cleaned automatically. If this nears the limit, export and archive old orders.'];
        $meters[] = ['name' => 'File storage (Supabase free: 1 GB)', 'used' => round(self::storageBytes() / self::MB, 1), 'limit' => 1024.0, 'unit' => 'MB',
            'note' => 'Menu photos, payment proofs, receipts and backups. Backups older than the retention period are deleted automatically.'];
        $meters[] = ['name' => 'Campaign emails today (own limit 200, Brevo free: 300 a day)', 'used' => (float) CampaignService::sentToday(), 'limit' => (float) CampaignService::DAILY_CAP, 'unit' => 'emails',
            'note' => 'Sign-up codes and receipts also use the Brevo daily allowance, so campaigns stop early on purpose.'];
        $meters[] = ['name' => 'Errors in the last 24 hours', 'used' => (float) Database::value('SELECT COUNT(*) FROM error_logs WHERE created_at >= ?', [Clock::addSeconds(-86400)]), 'limit' => 50.0, 'unit' => 'errors',
            'note' => 'More than a handful means something needs attention: see Admin > Errors.'];
        return $meters;
    }

    public static function databaseBytes(): int
    {
        try {
            if (Database::driver() === 'pgsql') {
                return (int) Database::value('SELECT pg_database_size(current_database())');
            }
            return (int) Database::value('SELECT COALESCE(SUM(data_length + index_length), 0) FROM information_schema.tables WHERE table_schema = DATABASE()');
        } catch (\Throwable) {
            return 0;
        }
    }

    public static function storageBytes(): int
    {
        $total = 0;
        try {
            $driver = Storage::driver();
            foreach ([[StorageDriver::PRIVATE, 'backups'], [StorageDriver::PRIVATE, 'proofs'], [StorageDriver::PRIVATE, 'receipts'], [StorageDriver::PRIVATE, 'qr'], [StorageDriver::PUBLIC, '']] as [$vis, $prefix]) {
                foreach ($driver->list($vis, $prefix) as $file) {
                    $total += (int) $file['size'];
                }
            }
        } catch (\Throwable) {
            // storage not reachable: show what we know
        }
        return $total;
    }

    /** The biggest tables by row count: where growth will come from. */
    public static function biggestTables(int $n = 6): array
    {
        try {
            if (Database::driver() === 'pgsql') {
                return Database::fetchAll('SELECT relname AS name, n_live_tup AS row_count FROM pg_stat_user_tables ORDER BY n_live_tup DESC LIMIT ' . (int) $n);
            }
            return Database::fetchAll('SELECT table_name AS name, table_rows AS row_count FROM information_schema.tables WHERE table_schema = DATABASE() ORDER BY table_rows DESC LIMIT ' . (int) $n);
        } catch (\Throwable) {
            return [];
        }
    }
}
