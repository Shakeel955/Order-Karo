<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Input that failed validation. Carries one message per field plus what was typed.
 */
class ValidationException extends \RuntimeException
{
    public function __construct(public readonly array $errors, public readonly array $input = [])
    {
        parent::__construct('Please correct the highlighted fields.');
    }
}
