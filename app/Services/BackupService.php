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
            $dir = self::backupDir();
            if (!is_dir($dir) && !@mkdir($dir, 0775, true)) {
                throw new DomainException('The backup folder could not be created: ' . $dir);
            }
            $database = (string) Env::get('DB_DATABASE', 'order_karo');
            if (!preg_match('/^[A-Za-z0-9_]+$/', $database)) {
                throw new DomainException('DB_DATABASE may only contain letters, digits and underscores.');
            }
            $fileName = $database . '_' . gmdate('Ymd_His') . '.sql';
            $path = $dir . '/' . $fileName;
            self::dump($database, $path);
            $size = (int) @filesize($path);
            if ($size <= 0) {
                throw new DomainException('The backup file is empty. Check that mysqldump is available (MYSQLDUMP_PATH in .env).');
            }
            $offsite = trim((string) Env::get('BACKUP_OFFSITE_DIR', ''));
            $offsiteLocation = null;
            if ($offsite !== '') {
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
