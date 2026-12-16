<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\AuditLog;
use App\Core\Database;
use App\Core\DomainException;
use App\Core\Env;

/**
 * Database backups (P1-SYS-03/04). A backup is a mysqldump file in storage/backups,
 * copied to the off-site folder from .env when one is set. Every attempt is logged
 * in backup_log, success or failure. Restore is a command-line script only
 * (scripts/restore.php) so it can never be triggered from the web by accident.
 */
final class BackupService
{
    public static function backupDir(): string
    {
        $dir = (string) Env::get('BACKUP_DIR', 'storage/backups');
        return str_starts_with($dir, '/') || preg_match('/^[A-Za-z]:[\\\\\/]/', $dir)
            ? $dir
            : BASE_PATH . '/' . trim($dir, '/');
    }

    /** Runs a backup now. $trigger is 'manual', 'scheduled' or 'test'. */
    public static function run(string $trigger = 'manual'): array
    {
        $started = now_utc();
        $logId = Database::insert('backup_log', [
            'started_at' => $started,
            'status' => 'running',
            'trigger_type' => mb_substr($trigger, 0, 10),
        ]);
        try {
            // Postgres/Supabase (and Vercel, with no disk) export in PHP and keep the file in private storage.
            $useStorage = Database::driver() === 'pgsql' || strtolower((string) Env::get('STORAGE_DRIVER', 'local')) === 'supabase';
            $dir = $useStorage ? sys_get_temp_dir() : self::backupDir();
            if (!is_dir($dir) && !@mkdir($dir, 0775, true)) {
                throw new DomainException('The backup folder could not be created: ' . $dir);
            }
            $database = (string) Env::get('DB_DATABASE', 'order_karo');
            if (!preg_match('/^[A-Za-z0-9_]+$/', $database)) {
                throw new DomainException('DB_DATABASE may only contain letters, digits and underscores.');
            }
            $fileName = $database . '_' . gmdate('Ymd_His') . ($useStorage ? '.sql.gz' : '.sql');
            $path = $dir . '/' . $fileName;
            $useStorage ? self::exportSql($path) : self::dump($database, $path);
            $size = (int) @filesize($path);
            if ($size <= 0) {
                throw new DomainException('The backup file is empty. Check that mysqldump is available (MYSQLDUMP_PATH in .env).');
            }
            $offsite = trim((string) Env::get('BACKUP_OFFSITE_DIR', ''));
            $offsiteLocation = null;
            if ($useStorage) {
                $storage = \App\Services\Storage\Storage::driver();
                $storage->put(\App\Services\Storage\StorageDriver::PRIVATE, 'backups/' . $fileName, $path, 'application/gzip');
                $offsiteLocation = 'private storage: backups/' . $fileName;
                self::pruneStorage($storage, Env::int('BACKUP_RETENTION_DAYS', 14));
                $offsite = '';
            } elseif ($offsite !== '') {
                if (!is_dir($offsite)) {
                    @mkdir($offsite, 0775, true);
                }
                if (@copy($path, rtrim($offsite, '/\\') . '/' . $fileName)) {
                    $offsiteLocation = rtrim($offsite, '/\\') . '/' . $fileName;
                }
            }
            Database::update('backup_log', [
                'finished_at' => now_utc(),
                'status' => 'success',
                'file_name' => $fileName,
                'file_size' => $size,
                'offsite_location' => $offsiteLocation,
                'message' => $offsite !== '' && $offsiteLocation === null
                    ? 'Backup saved, but the off-site copy failed. Check BACKUP_OFFSITE_DIR.'
                    : 'Backup completed.',
            ], ['id' => $logId]);
            AuditLog::record('backup_completed', 'backup', $logId, null, [
                'file_name' => $fileName, 'file_size' => $size, 'offsite' => $offsiteLocation,
            ]);
            return self::byId($logId);
        } catch (\Throwable $e) {
            Database::update('backup_log', [
                'finished_at' => now_utc(),
                'status' => 'failed',
                'message' => mb_substr($e->getMessage(), 0, 500),
            ], ['id' => $logId]);
            AuditLog::record('backup_failed', 'backup', $logId, null, ['message' => $e->getMessage()]);
            NotificationService::notifyAdmin(
                'backup_failed',
                'Backup failed',
                $e->getMessage(),
                '/admin/backups',
                'backup-failed-' . $logId
            );
            throw $e instanceof DomainException ? $e : new DomainException('Backup failed: ' . $e->getMessage());
        }
    }

    private static function prune(int $days): void
    {
        $days = max(1, $days);
        $cutoff = time() - ($days * 86400);
        $dir = self::backupDir();
        if (!is_dir($dir)) {
            return;
        }
        foreach (glob(rtrim($dir, '/\\') . '/*.sql') ?: [] as $file) {
            $mtime = @filemtime($file);
            if ($mtime !== false && $mtime < $cutoff) {
                @unlink($file);
            }
        }
    }

    /** Deletes backups older than $days, always keeping the newest three. */
    private static function pruneStorage(\App\Services\Storage\StorageDriver $storage, int $days): void
    {
        $files = $storage->list(\App\Services\Storage\StorageDriver::PRIVATE, 'backups');
        usort($files, fn ($a, $b) => $b['modified'] <=> $a['modified']);
        $cutoff = time() - max(1, $days) * 86400;
        foreach (array_slice($files, 3) as $file) {
            if ($file['modified'] < $cutoff) {
                $storage->delete(\App\Services\Storage\StorageDriver::PRIVATE, $file['key']);
            }
        }
    }

    /**
     * Portable logical export (works on MySQL and Postgres, no external tools): INSERT statements, gzip.
     * Schema comes from the migrations; restoring = run migrations on an empty database, then this file.
     */
    public static function exportSql(string $path): void
    {
        $pdo = Database::pdo();
        $pg = Database::driver() === 'pgsql';
        $q = fn (string $name) => $pg ? '"' . str_replace('"', '""', $name) . '"' : '`' . str_replace('`', '``', $name) . '`';
        $tables = $pg
            ? $pdo->query("SELECT table_name FROM information_schema.tables WHERE table_schema = current_schema() AND table_type = 'BASE TABLE' ORDER BY table_name")->fetchAll(\PDO::FETCH_COLUMN)
            : $pdo->query('SHOW FULL TABLES WHERE Table_type = \'BASE TABLE\'')->fetchAll(\PDO::FETCH_COLUMN);
        $gz = gzopen($path, 'wb6');
        if ($gz === false) {
            throw new DomainException('The backup file could not be created.');
        }
        gzwrite($gz, "-- Order Karo logical backup " . gmdate('c') . " (" . Database::driver() . ")\n");
        foreach ($tables as $table) {
            if ($table === 'sessions' || $table === 'rate_limit_hits') {
                continue; // temporary data
            }
            $stmt = $pdo->query('SELECT * FROM ' . $q((string) $table));
            while ($row = $stmt->fetch(\PDO::FETCH_ASSOC)) {
                $values = array_map(fn ($v) => $v === null ? 'NULL' : (is_int($v) || is_float($v) ? (string) $v : (is_bool($v) ? ($v ? '1' : '0') : $pdo->quote((string) $v))), array_values($row));
                gzwrite($gz, 'INSERT INTO ' . $q((string) $table) . ' (' . implode(', ', array_map($q, array_keys($row))) . ') VALUES (' . implode(', ', $values) . ");\n");
            }
        }
        gzclose($gz);
    }

    private static function dump(string $database, string $path): void
    {
        $mysqldump = trim((string) Env::get('MYSQLDUMP_PATH', ''));
        if ($mysqldump === '' || !is_file($mysqldump)) {
            $candidates = [
                'C:/xampp/mysql/bin/mysqldump.exe',
                'D:/xampp/mysql/bin/mysqldump.exe',
                'C:/xampp/mysql/bin/mysqldump',
                'D:/xampp/mysql/bin/mysqldump',
            ];
            $mysqldump = 'mysqldump';
            foreach ($candidates as $candidate) {
                if (is_file($candidate)) {
                    $mysqldump = $candidate;
                    break;
                }
            }
        }
        $command = [
            $mysqldump,
            '--host=' . Env::get('DB_HOST', '127.0.0.1'),
            '--port=' . Env::get('DB_PORT', '3306'),
            '--user=' . Env::get('DB_USERNAME', 'root'),
            '--single-transaction',
            '--routines',
            '--triggers',
            '--events',
            $database,
        ];
        $password = (string) Env::get('DB_PASSWORD', '');
        $env = getenv();
        if ($password !== '') {
            // Through the environment, never on the command line where ps can see it.
            $env['MYSQL_PWD'] = $password;
        }
        $process = proc_open($command, [1 => ['file', $path, 'w'], 2 => ['pipe', 'w']], $pipes, null, $env);
        if (!is_resource($process)) {
            throw new DomainException('mysqldump could not be started. Check MYSQLDUMP_PATH in .env.');
        }
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[2]);
        $exit = proc_close($process);
        if ($exit !== 0) {
            @unlink($path);
            throw new DomainException('mysqldump failed: ' . trim(mb_substr($stderr, 0, 300)));
        }
    }

    public static function byId(int $id): array
    {
        return Database::fetch('SELECT * FROM backup_log WHERE id = ?', [$id])
            ?? throw new DomainException('That backup record does not exist.');
    }

    public static function history(int $limit = 30): array
    {
        return Database::fetchAll('SELECT * FROM backup_log ORDER BY started_at DESC, id DESC LIMIT ' . (int) $limit);
    }

    public static function lastSuccess(): ?array
    {
        return Database::fetch("SELECT * FROM backup_log WHERE status = 'success' ORDER BY finished_at DESC LIMIT 1");
    }
}
