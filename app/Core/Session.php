<?php
declare(strict_types=1);

namespace App\Core;

/**
 * The visitor's session. It is stored in the database (table sessions) so that a user can
 * see and end their sessions (LOG-07) and a deactivated account loses its open sessions.
 */
final class Session
{
    private static ?int $userId = null;
    private static ?string $screen = null;

    public static function start(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            return;
        }
        $forwardedProto = strtolower(trim((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')));
        $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || (string) ($_SERVER['SERVER_PORT'] ?? '') === '443'
            || str_starts_with($forwardedProto, 'https')
            || ((string) Env::get('APP_ENV', 'development') === 'production');
        session_set_save_handler(new DbSessionHandler(), true);
        session_name(Env::get('SESSION_COOKIE', 'orderkaro_session'));
        // The cookie holds only the session id: HttpOnly, SameSite and Secure on HTTPS (NFR-06).
        session_set_cookie_params([
            'lifetime' => 0,
            'path' => '/',
            'domain' => '',
            'secure' => $https,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_only_cookies', '1');
        ini_set('session.use_trans_sid', '0');
        ini_set('session.gc_maxlifetime', (string) (3 * 24 * 3600));
        session_cache_limiter('');
        session_start();
    }

    public static function get(string $key, mixed $default = null): mixed
    {
        return $_SESSION[$key] ?? $default;
    }

    public static function put(string $key, mixed $value): void
    {
        $_SESSION[$key] = $value;
    }

    public static function has(string $key): bool
    {
        return isset($_SESSION[$key]);
    }

    public static function forget(string $key): void
    {
        unset($_SESSION[$key]);
    }

    /** Keeps data for the next request only, for example a toast after a redirect. */
    public static function flash(string $key, mixed $value): void
    {
        $_SESSION['_flash'][$key] = $value;
    }

    /** Reads and removes one flashed value. */
    public static function pullFlash(string $key, mixed $default = null): mixed
    {
        $value = $_SESSION['_flash'][$key] ?? $default;
        unset($_SESSION['_flash'][$key]);
        return $value;
    }

    /** Reads and removes everything flashed for this request. */
    public static function flashes(): array
    {
        $flashed = $_SESSION['_flash'] ?? [];
        unset($_SESSION['_flash']);
        return $flashed;
    }

    /** New session id. Called at sign-in and sign-out so an old id cannot be reused. */
    public static function regenerate(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_regenerate_id(true);
        }
    }

    /** Forgets everything in the session and starts a fresh one. */
    public static function destroy(): void
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            return;
        }
        $_SESSION = [];
        session_destroy();
        self::$userId = null;
        self::$screen = null;
        self::start();
    }

    public static function id(): string
    {
        return session_id() ?: '';
    }

    /** The session id as stored: only its hash is kept in the database. */
    public static function key(): string
    {
        return self::keyFor(self::id());
    }

    public static function keyFor(string $id): string
    {
        return hash('sha256', $id);
    }

    /** Records who this session belongs to and which screen it is on (COM-07). */
    public static function describe(?int $userId, ?string $screen): void
    {
        self::$userId = $userId;
        self::$screen = $screen;
    }

    /** @return array{user_id: ?int, screen: ?string, ip: string, user_agent: string} */
    public static function description(): array
    {
        return [
            'user_id' => self::$userId,
            'screen' => self::$screen,
            'ip' => substr((string) ($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45),
            'user_agent' => substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255),
        ];
    }
}
