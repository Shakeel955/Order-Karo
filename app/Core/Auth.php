<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Who is signed in for the current request.
 */
final class Auth
{
    private static ?array $user = null;
    private static bool $twoFactorPending = false;

    /**
     * Loads the signed-in user from the session. Ends the session when the account is
     * deactivated (P1-AUTH-03) or was idle longer than its role allows (P1-AUTH-07).
     */
    public static function resume(): void
    {
        self::$user = null;
        self::$twoFactorPending = false;
        $userId = (int) Session::get('user_id', 0);
        if ($userId <= 0) {
            return;
        }
        $user = Database::fetch('SELECT * FROM users WHERE id = ?', [$userId]);
        $idleSeconds = time() - (int) Session::get('last_activity', time());

        if ($user === null || !(int) $user['is_active'] || (int) ($user['is_blocked'] ?? 0)) {
            self::logout();
            return;
        }
        if ($idleSeconds > self::lifetime((string) $user['role'])) {
            self::logout();
            Session::flash('toast', ['type' => 'info', 'message' => 'You were signed out after a period of inactivity. Please sign in again.']);
            return;
        }

        // Signed in with a password but the authenticator step is not done: not signed in yet.
        if (\App\Services\TwoFactorService::isEnabled($user) && !Session::get('twofa_ok')) {
            self::$twoFactorPending = true;
            return;
        }

        Session::put('last_activity', time());
        self::$user = $user;
        Session::describe((int) $user['id'], Session::get('screen'));
    }

    /** Seconds of inactivity before a session of this role ends (P1-AUTH-07). */
    public static function lifetime(string $role): int
    {
        return $role === 'customer'
            ? Settings::int('customer_session_minutes') * 60
            : Settings::int('staff_session_hours') * 3600;
    }

    public static function user(): ?array
    {
        return self::$user;
    }

    public static function id(): ?int
    {
        return self::$user === null ? null : (int) self::$user['id'];
    }

    public static function role(): ?string
    {
        return self::$user['role'] ?? null;
    }

    public static function check(): bool
    {
        return self::$user !== null;
    }

    /**
     * Stops the request unless someone with one of these roles is signed in.
     * Not signed in is 401; signed in with the wrong role is 403 (P1-AUTH-02).
     */
    public static function require(array $roles = []): array
    {
        if (self::$user === null) {
            throw new HttpException(401);
        }
        if ($roles !== [] && !in_array(self::$user['role'], $roles, true)) {
            throw new HttpException(403);
        }
        return self::$user;
    }

    public static function requireGuest(): void
    {
        if (self::$user !== null) {
            throw new RedirectException(App::url(self::home()));
        }
    }

    public static function twoFactorPending(): bool
    {
        return self::$twoFactorPending;
    }

    public static function login(array $user): void
    {
        Session::regenerate();
        Session::forget('twofa_ok');
        Session::put('user_id', (int) $user['id']);
        Session::put('last_activity', time());
        Session::forget('screen');
        self::$user = $user;
        Session::describe((int) $user['id'], null);
    }

    public static function logout(): void
    {
        Session::forget('twofa_ok');
        self::$twoFactorPending = false;
        Session::forget('user_id');
        Session::forget('last_activity');
        Session::forget('screen');
        Session::regenerate();
        self::$user = null;
        Session::describe(null, null);
    }

    /** The role's home screen, for example /counter for an Order Taker. */
    public static function home(?string $role = null): string
    {
        return (string) Config::get('homes.' . ($role ?? (string) self::role()), '/sign-in');
    }

    public static function roleName(string $role): string
    {
        return (string) Config::get('roles.' . $role, $role);
    }
}
