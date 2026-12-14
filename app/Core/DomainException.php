<?php
declare(strict_types=1);

namespace App\Core;

/**
 * A business rule refused the action, for example "Only a Ready order can be completed".
 * Shown to the user as it is written.
 */
class DomainException extends \RuntimeException
{
}
