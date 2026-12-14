<?php
declare(strict_types=1);

define('BASE_PATH', dirname(__DIR__));
require BASE_PATH . '/app/bootstrap.php';

use App\Core\Database;
use App\Core\Migrator;

try {
    $pdo = Database::pdo();
    $applied = Migrator::run($pdo);
    echo $applied === [] ? "Database is up to date.\n" : 'Applied migrations: ' . implode(', ', $applied) . "\n";
} catch (Throwable $e) {
    fwrite(STDERR, 'Migration failed: ' . $e->getMessage() . "\n");
    exit(1);
}
