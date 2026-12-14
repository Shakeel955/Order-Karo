<?php
declare(strict_types=1);

/**
 * Boots the application: autoloader, configuration, error handling and helpers.
 * BASE_PATH (the project root) is defined by public/index.php or by a script.
 */

use App\Core\Env;
use App\Core\ErrorHandler;

error_reporting(E_ALL);
ini_set('display_errors', '0');
ini_set('log_errors', '1');
date_default_timezone_set('UTC');
mb_internal_encoding('UTF-8');

// App\ maps to app/, one class per file: App\Core\Router is app/Core/Router.php
spl_autoload_register(static function (string $class): void {
    if (!str_starts_with($class, 'App\\')) {
        return;
    }
    $file = BASE_PATH . '/app/' . str_replace('\\', '/', substr($class, 4)) . '.php';
    if (is_file($file)) {
        require $file;
    }
});

Env::load(BASE_PATH . '/.env');

if (Env::get('APP_ENV', 'development') === 'production') {
    if (Env::bool('APP_DEBUG', false)) {
        throw new \RuntimeException('APP_DEBUG must be false when APP_ENV=production.');
    }
    if (Env::get('PAYMENT_GATEWAY_SECRET', '') === '') {
        throw new \RuntimeException('PAYMENT_GATEWAY_SECRET must be set in production.');
    }
}

set_exception_handler([ErrorHandler::class, 'handleException']);
set_error_handler([ErrorHandler::class, 'handleError']);
register_shutdown_function([ErrorHandler::class, 'handleShutdown']);

require BASE_PATH . '/app/helpers.php';
