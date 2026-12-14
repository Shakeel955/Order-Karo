<?php
declare(strict_types=1);

/**
 * Takes a database backup now and records it in backup_log.
 *
 *   php scripts/backup.php
 *
 * Schedule it daily (Windows Task Scheduler with scripts/backup.cmd, or cron).
 * Backups land in storage/backups (or BACKUP_DIR) and are copied to
 * BACKUP_OFFSITE_DIR when that is set in .env.
 */

define('BASE_PATH', dirname(__DIR__));
require BASE_PATH . '/app/bootstrap.php';

use App\Services\BackupService;

try {
    $backup = BackupService::run('scheduled');
    echo 'Backup completed: ' . $backup['file_name']
        . ' (' . number_format((int) $backup['file_size'] / 1024, 1) . " KB)\n";
    if (!empty($backup['offsite_location'])) {
        echo 'Off-site copy: ' . $backup['offsite_location'] . "\n";
    }
    if (!empty($backup['message']) && $backup['message'] !== 'Backup completed.') {
        echo $backup['message'] . "\n";
    }
} catch (Throwable $e) {
    fwrite(STDERR, 'Backup failed: ' . $e->getMessage() . "\n");
    exit(1);
}
