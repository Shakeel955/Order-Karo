<?php
declare(strict_types=1);

/**
 * Applies new migrations. Run it after pulling changes that add files to database/migrations.
 *
 *   php scripts/migrate.php
 */

define('BASE_PATH', dirname(__DIR__));
require BASE_PATH . '/app/bootstrap.php';

use App\Core\Env;
use App\Core\Migrator;

try {
    $applied = App\Core\Migrator::run();
    echo $applied === [] ? "Database is up to date.\n" : 'Applied: ' . implode(', ', $applied) . "\n";
} catch (Throwable $e) {
    fwrite(STDERR, 'Migration failed: ' . $e->getMessage() . "\n");
    exit(1);
}
