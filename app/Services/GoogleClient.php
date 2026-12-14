<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\AuditLog;
use App\Core\Config;
use App\Core\Database;
use App\Core\Env;
use App\Core\Logger;
use App\Core\Session;

/**
 * Sign in with Google (LOG-04). OAuth 2.0 code flow with PKCE.
 * A Google account is linked to one user only, and sign-in never creates an account by itself:
 * a visitor without a link is sent to sign-up with the Google profile held in the session.
 */
final class GoogleClient
{
    private const AUTH_URL = 'https://accounts.google.com/o/oauth2/v2/auth';
    private const TOKEN_URL = 'https://oauth2.googleapis.com/token';
    private const USERINFO_URL = 'https://openidconnect.googleapis.com/v1/userinfo';

    public static function enabled(): bool
    {
        return (string) Env::get('GOOGLE_CLIENT_ID', '') !== '' && (string) Env::get('GOOGLE_CLIENT_SECRET', '') !== '';
    }

    /** The sign-in page address at Google. */
    public static function authUrl(string $purpose = 'sign_in'): string
    {
        $state = bin2hex(random_bytes(16));
        $verifier = bin2hex(random_bytes(32));
        Session::put('google_oauth', [
            'state' => $state,
            'verifier' => $verifier,
            'purpose' => $purpose,
        ]);
        return self::AUTH_URL . '?' . http_build_query([
            'client_id' => Env::get('GOOGLE_CLIENT_ID', ''),
            'redirect_uri' => self::redirectUri(),
            'response_type' => 'code',
            'scope' => 'openid email profile',
            'state' => $state,
            'code_challenge' => self::pkce($verifier),
            'code_challenge_method' => 'S256',
        ]);
    }

    /** The sign-up page address at Google (sign-up is verified by Google, P1-AUTH-09). */
    public static function signUpUrl(): string
    {
        $state = bin2hex(random_bytes(16));
        $verifier = bin2hex(random_bytes(32));
        Session::put('google_oauth', ['state' => $state, 'verifier' => $verifier, 'purpose' => 'sign_up']);
        return self::AUTH_URL . '?' . http_build_query([
            'client_id' => Env::get('GOOGLE_CLIENT_ID', ''),
            'redirect_uri' => self::redirectUri(),
            'response_type' => 'code',
            'scope' => 'openid email profile',
            'state' => $state,
            'code_challenge' => self::pkce($verifier),
            'code_challenge_method' => 'S256',
        ]);
    }

    /**
     * Exchanges the code for a profile. Returns ['sub', 'email', 'name'].
     * The state is checked once and the entry is cleared, so a reply cannot be replayed.
     */
    public static function profileFromCallback(string $state, string $code): array
    {
        $pending = Session::get('google_oauth');
        Session::forget('google_oauth');
        if (!is_array($pending) || !hash_equals((string) ($pending['state'] ?? ''), $state)) {
            throw new \App\Core\DomainException('The Google sign-in reply did not match this browser. Please start again.');
        }
        $token = self::tokenRequest([
            'code' => $code,
            'client_id' => Env::get('GOOGLE_CLIENT_ID', ''),
            'client_secret' => Env::get('GOOGLE_CLIENT_SECRET', ''),
            'redirect_uri' => self::redirectUri(),
            'grant_type' => 'authorization_code',
            'code_verifier' => (string) ($pending['verifier'] ?? ''),
        ]);
        $profile = self::jsonRequest(self::USERINFO_URL, 'Bearer ' . (string) ($token['access_token'] ?? ''));
        if (empty($profile['sub'])) {
            throw new \App\Core\DomainException('Google did not return an account. Please try another way.');
        }
        return ['sub' => (string) $profile['sub'], 'email' => (string) ($profile['email'] ?? ''), 'name' => (string) ($profile['name'] ?? ''), 'purpose' => (string) ($pending['purpose'] ?? 'sign_in')];
    }

    /** Finds the user a Google account is linked to, or null (LOG-04). */
    public static function userByGoogleSub(string $sub): ?array
    {
        return Database::fetch(
            'SELECT u.* FROM user_identities i JOIN users u ON u.id = i.user_id WHERE i.provider = ? AND i.provider_user_id = ?',
            ['google', $sub]
        );
    }

    /** Links a Google account to a user. One Google account per user (LOG-04). */
    public static function link(int $userId, string $sub, string $email): void
    {
        if (Database::exists('SELECT 1 FROM user_identities WHERE provider = ? AND provider_user_id = ?', ['google', $sub])) {
            throw new \App\Core\DomainException('That Google account is already linked to another user.');
        }
        if (Database::exists('SELECT 1 FROM user_identities WHERE user_id = ? AND provider = ?', [$userId, 'google'])) {
            throw new \App\Core\DomainException('Your account already has a linked Google account.');
        }
        Database::insert('user_identities', ['user_id' => $userId, 'provider' => 'google', 'provider_user_id' => $sub, 'email' => $email, 'created_at' => now_utc()]);
        AuditLog::record('google_linked', 'user', $userId, null, ['email' => $email]);
    }

    /** Removes the link. The Admin can unlink any user (LOG-04). */
    public static function unlink(int $userId): void
    {
        $count = Database::delete('user_identities', ['user_id' => $userId, 'provider' => 'google']);
        if ($count > 0) {
            AuditLog::record('google_unlinked', 'user', $userId);
        }
    }

    private static function redirectUri(): string
    {
        // The callback must match what is registered in the Google Cloud project.
        $configured = trim((string) Env::get('GOOGLE_REDIRECT_URI', ''));
        if ($configured !== '') {
            return $configured;
        }
        $scheme = \App\Core\App::request()?->isSecure() ? 'https' : 'http';
        $host = (string) ($_SERVER['HTTP_HOST'] ?? parse_url((string) Env::get('APP_URL', 'http://localhost'), PHP_URL_HOST) ?? 'localhost');
        $port = (int) ($_SERVER['SERVER_PORT'] ?? 0);
        $hostHeader = $host . (($port > 0 && !in_array($port, [80, 443], true) && str_contains($host, ':') === false) ? ':' . $port : '');
        return $scheme . '://' . $hostHeader . \App\Core\App::url('/auth/google/callback');
    }

    private static function pkce(string $verifier): string
    {
        return rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
    }

    private static function tokenRequest(array $fields): array
    {
        return self::jsonRequest(self::TOKEN_URL, null, $fields);
    }

    private static function jsonRequest(string $url, ?string $bearer = null, array $postFields = []): array
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_HTTPHEADER => $bearer === null ? ['Content-Type: application/x-www-form-urlencoded'] : ["Authorization: $bearer"],
        ] + ($postFields === [] ? [] : [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => http_build_query($postFields),
        ]));
        $body = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $error = curl_error($ch);
        curl_close($ch);
        if ($body === false || $error !== '') {
            Logger::error("Google request failed: $error");
            throw new \App\Core\DomainException('Google could not be reached. Please try again.');
        }
        $data = json_decode((string) $body, true);
        if (!is_array($data) || $status >= 400) {
            Logger::error("Google reply HTTP $status: " . substr((string) $body, 0, 300));
            throw new \App\Core\DomainException('Google refused the request. Please try again.');
        }
        return $data;
    }
}
