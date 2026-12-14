<?php
declare(strict_types=1);

/**
 * Adds base data (roles, login methods) and, outside production, the demo
 * accounts, menu and tables. Safe to run again: existing records are kept.
 *
 *   php scripts/seed.php
 */

define('BASE_PATH', dirname(__DIR__));
require BASE_PATH . '/app/bootstrap.php';

use App\Core\Env;
use App\Services\Seeder;

try {
    Seeder::base();
    echo "Base data in place (roles, login methods).\n";
    if (Env::get('APP_ENV', 'development') !== 'production') {
        Seeder::demo();
        echo "Demo data in place. Accounts and passwords are listed in README.md.\n";
    } else {
        echo "Demo data skipped in production.\n";
    }
} catch (Throwable $e) {
    fwrite(STDERR, 'Seed failed: ' . $e->getMessage() . "\n");
    exit(1);
}
