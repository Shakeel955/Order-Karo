<?php
declare(strict_types=1);

/**
 * Creates the database if it does not exist, applies the migrations and adds the seed data.
 *
 *   php scripts/setup.php              create or update the database, seed demo data
 *   php scripts/setup.php --no-seed    schema and base data only
 *   php scripts/setup.php --fresh      drop every table first (development only)
 */

define('BASE_PATH', dirname(__DIR__));
require BASE_PATH . '/app/bootstrap.php';

use App\Core\Database;
use App\Core\Env;
use App\Core\Migrator;
use App\Services\Seeder;

$options = getopt('', ['fresh', 'no-seed']);
$database = (string) Env::get('DB_DATABASE', 'order_karo');
if (!preg_match('/^[A-Za-z0-9_]+$/', $database)) {
    fwrite(STDERR, "DB_DATABASE may only contain letters, digits and underscores.\n");
    exit(1);
}

try {
    $server = Database::connect(null);
    $server->exec("CREATE DATABASE IF NOT EXISTS `$database` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $pdo = Database::connect($database);

    if (isset($options['fresh'])) {
        if (Env::get('APP_ENV') === 'production') {
            fwrite(STDERR, "--fresh is not allowed when APP_ENV=production.\n");
            exit(1);
        }
        Migrator::dropEverything($pdo);
        echo "Dropped all tables in `$database`.\n";
    }

    Database::useConnection($pdo);
    $applied = Migrator::run($pdo);
    echo $applied === []
        ? "Database `$database` is up to date.\n"
        : 'Applied migrations: ' . implode(', ', $applied) . "\n";

    Seeder::base();
    echo "Base data in place (roles, login methods).\n";

    if (Env::get('APP_ENV', 'development') === 'production') {
        echo "Production setup complete: demo data and demo accounts were skipped.\n";
        echo "Create the first Admin with scripts\\create-admin.php using ADMIN_* environment variables.\n";
    } elseif (!isset($options['no-seed'])) {
        Seeder::demo();
        echo "Demo data in place. Accounts and passwords are listed in README.md.\n";
    }
} catch (Throwable $e) {
    fwrite(STDERR, 'Setup failed: ' . $e->getMessage() . "\n");
    fwrite(STDERR, 'Check DB_HOST, DB_PORT, DB_USERNAME and DB_PASSWORD in .env, and that MySQL is running in XAMPP.' . "\n");
    exit(1);
}
