<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Writes errors to storage/logs, outside the web root. OTP codes and passwords are never logged (P1-AUTH-06).
 */
final class Logger
{
    public static function error(string $message, array $context = []): void
    {
        self::write('error', $message, $context);
    }

    public static function info(string $message, array $context = []): void
    {
        self::write('info', $message, $context);
    }

    public static function exception(\Throwable $e): void
    {
        self::write('error', get_class($e) . ': ' . $e->getMessage(), [
            'at' => $e->getFile() . ':' . $e->getLine(),
            'url' => $_SERVER['REQUEST_URI'] ?? null,
            'trace' => array_slice(explode("\n", $e->getTraceAsString()), 0, 12),
        ]);
    }

    private static function write(string $level, string $message, array $context): void
    {
        $dir = BASE_PATH . '/storage/logs';
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        $line = sprintf(
            "[%s] %s: %s %s\n",
            gmdate('Y-m-d H:i:s'),
            $level,
            $message,
            $context === [] ? '' : (json_encode($context, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR) ?: '')
        );
        @file_put_contents($dir . '/' . gmdate('Y-m-d') . '.log', $line, FILE_APPEND | LOCK_EX);
        // Vercel has no writable disk: also send errors to stderr, which its runtime logs capture.
        if ($level === 'error' && PHP_SAPI !== 'cli') {
            @file_put_contents('php://stderr', $line);
        }
        if ($level === 'error') {
            self::toDatabase($message, $context);
        }
    }

    private static bool $busy = false;

    /** Errors are also kept in the error_logs table so the admin can read them (Phase 3). Never throws. */
    private static function toDatabase(string $message, array $context): void
    {
        if (self::$busy) {
            return;
        }
        self::$busy = true;
        try {
            Database::insert('error_logs', [
                'level' => 'error',
                'message' => mb_substr($message, 0, 500),
                'context' => $context === [] ? null : mb_substr((string) json_encode($context, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR), 0, 4000),
                'url' => isset($_SERVER['REQUEST_URI']) ? mb_substr((string) $_SERVER['REQUEST_URI'], 0, 255) : null,
                'created_at' => gmdate('Y-m-d H:i:s'),
            ]);
        } catch (\Throwable) {
            // the log must never break the request (table missing, database down)
        } finally {
            self::$busy = false;
        }
    }
}
