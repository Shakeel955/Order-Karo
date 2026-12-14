<?php
declare(strict_types=1);

namespace App\Core;

/**
 * A request that cannot be served. The status becomes the HTTP status code.
 * 401 not signed in, 403 wrong role, 404 not found, 405 wrong method, 419 CSRF or expired page.
 */
class HttpException extends \RuntimeException
{
    public function __construct(
        public readonly int $status,
        string $message = '',
        public readonly string $errorCode = '',
    ) {
        parent::__construct($message !== '' ? $message : match ($status) {
            401 => 'Please sign in to continue.',
            403 => 'Forbidden',
            404 => 'Page not found',
            405 => 'Method not allowed',
            419 => 'Your session expired. Reload the page and try again.',
            default => 'Something went wrong.',
        });
    }
}
