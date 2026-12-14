<?php
declare(strict_types=1);

/**
 * Restores a backup file into a database. Command line only, on purpose:
 * restoring replaces data, so it must never be one web click away.
 *
 *   php scripts/restore.php storage/backups/order_karo_20261213_120000.sql
 *   php scripts/restore.php <file.sql> --database=order_karo_restore_test
 *   php scripts/restore.php <file.sql> --yes        skip the confirmation prompt
 *
 * Without --database it restores into DB_DATABASE from .env and asks first.
 */

define('BASE_PATH', dirname(__DIR__));
require BASE_PATH . '/app/bootstrap.php';

use App\Core\Database;
use App\Core\Env;

$args = array_slice($argv, 1);
$file = null;
$database = (string) Env::get('DB_DATABASE', 'order_karo');
$yes = false;
foreach ($args as $arg) {
    if ($arg === '--yes') {
        $yes = true;
    } elseif (str_starts_with($arg, '--database=')) {
        $database = substr($arg, strlen('--database='));
    } elseif ($file === null) {
        $file = $arg;
    }
}
if ($file === null) {
    fwrite(STDERR, "Usage: php scripts/restore.php <backup-file.sql> [--database=name] [--yes]\n");
    exit(1);
}
$path = is_file($file) ? $file : BASE_PATH . '/' . ltrim($file, '/');
if (!is_file($path)) {
    fwrite(STDERR, "Backup file not found: $file\n");
    exit(1);
}
if (!preg_match('/^[A-Za-z0-9_]+$/', $database)) {
    fwrite(STDERR, "Database name may only contain letters, digits and underscores.\n");
    exit(1);
}

if (!$yes) {
    echo "This replaces the contents of database `$database` with $path.\n";
    echo 'Type the database name to continue: ';
    $answer = trim((string) fgets(STDIN));
    if ($answer !== $database) {
        echo "Cancelled. Nothing was changed.\n";
        exit(1);
    }
}

try {
    $server = Database::connect(null);
    $server->exec("CREATE DATABASE IF NOT EXISTS `$database` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    if (trim((string) file_get_contents($path)) === '') {
        fwrite(STDERR, "Backup file is empty.\n");
        exit(1);
    }
    // Restore through the mysql client: dump files contain DELIMITER blocks
    // (the audit triggers) that only the client understands.
    $mysql = trim((string) Env::get('MYSQL_PATH', ''));
    if ($mysql === '' || !is_file($mysql)) {
        $mysql = 'mysql';
    }
    $command = [
        $mysql,
        '--host=' . Env::get('DB_HOST', '127.0.0.1'),
        '--port=' . Env::get('DB_PORT', '3306'),
        '--user=' . Env::get('DB_USERNAME', 'root'),
        $database,
    ];
    $env = getenv();
    $password = (string) Env::get('DB_PASSWORD', '');
    if ($password !== '') {
        $env['MYSQL_PWD'] = $password;
    }
    $sql = (string) file_get_contents($path);
    $sql = preg_replace(
        '/\/\*!\d+\s+DEFINER=`[^`]*`(?:@`[^`]*`)?\*\/\s*/',
        '',
        $sql
    ) ?? $sql;
    $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env);
    if (!is_resource($process)) {
        fwrite(STDERR, "The mysql client could not be started. Check MYSQL_PATH in .env.\n");
        exit(1);
    }
    $offset = 0;
    $length = strlen($sql);
    while ($offset < $length) {
        $written = @fwrite($pipes[0], substr($sql, $offset, 8192));
        if ($written === false || $written === 0) {
            break;
        }
        $offset += $written;
    }
    fclose($pipes[0]);
    stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    $stderr = (string) stream_get_contents($pipes[2]);
    fclose($pipes[2]);
    $exit = proc_close($process);
    if ($exit !== 0 || $offset < $length) {
        $detail = trim($stderr);
        if ($detail === '' && $offset < $length) {
            $detail = 'mysql client closed the input before the backup was fully restored';
        }
        fwrite(STDERR, 'Restore failed: ' . $detail . "\n");
        exit(1);
    }
    $pdo = Database::connect($database);
    $tables = (int) $pdo->query('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()')->fetchColumn();
    echo "Restore complete into `$database` ($tables tables).\n";
} catch (Throwable $e) {
    fwrite(STDERR, 'Restore failed: ' . $e->getMessage() . "\n");
    exit(1);
}
