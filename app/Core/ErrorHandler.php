<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Last line of defence: anything not handled by App::handle() ends up here.
 */
final class ErrorHandler
{
    /** Turns PHP warnings and notices into exceptions, so a hidden bug cannot pass quietly. */
    public static function handleError(int $level, string $message, string $file = '', int $line = 0): bool
    {
        if (!(error_reporting() & $level) || in_array($level, [E_DEPRECATED, E_USER_DEPRECATED], true)) {
            return false;
        }
        throw new \ErrorException($message, 0, $level, $file, $line);
    }

    public static function handleException(\Throwable $e): void
    {
        Logger::exception($e);
        if (PHP_SAPI === 'cli') {
            fwrite(STDERR, 'Error: ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine() . "\n");
            exit(1);
        }
        if (!headers_sent()) {
            http_response_code(500);
            header('Content-Type: text/html; charset=UTF-8');
        }
        if (Env::bool('APP_DEBUG')) {
            echo '<pre style="font:14px/1.5 monospace;padding:24px;white-space:pre-wrap">', e((string) $e), '</pre>';
            return;
        }
        echo '<!doctype html><title>Order Karo</title><body style="font:16px system-ui;padding:48px;color:#2B2B2B;background:#F5EBDD">'
            . '<h1 style="color:#3B2A20">Something went wrong</h1><p>The problem has been logged. Please go back and try again.</p></body>';
    }

    public static function handleShutdown(): void
    {
        $error = error_get_last();
        if ($error !== null && in_array($error['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
            self::handleException(new \ErrorException($error['message'], 0, $error['type'], $error['file'], $error['line']));
        }
    }
}
