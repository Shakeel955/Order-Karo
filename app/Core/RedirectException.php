<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Stops a request and sends the browser somewhere else instead.
 */
class RedirectException extends \RuntimeException
{
    public function __construct(public readonly string $url, public readonly ?string $flash = null)
    {
        parent::__construct('Redirect to ' . $url);
    }
}
