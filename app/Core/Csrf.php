<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Protects every form post and API call that changes data (NFR-06).
 * Each session has one random token. Forms send it in a hidden field, JavaScript in a header.
 */
final class Csrf
{
    public static function token(): string
    {
        $token = Session::get('_csrf');
        if (!is_string($token) || $token === '') {
            $token = bin2hex(random_bytes(32));
            Session::put('_csrf', $token);
        }
        return $token;
    }

    public static function field(): string
    {
        return '<input type="hidden" name="_csrf" value="' . e(self::token()) . '">';
    }

    public static function verify(Request $request): void
    {
        $sent = (string) ($request->header('X-CSRF-Token') ?? $request->input('_csrf', ''));
        if ($sent === '' || !hash_equals(self::token(), $sent)) {
            throw new HttpException(419);
        }
    }
}
