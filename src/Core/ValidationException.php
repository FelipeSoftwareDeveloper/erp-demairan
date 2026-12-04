<?php

declare(strict_types=1);

namespace App\Core;

use RuntimeException;

final class ValidationException extends RuntimeException
{
    /** @param array<string, string> $errors */
    public function __construct(public readonly array $errors, public readonly string $redirectTo, string $message = 'Revise os campos destacados.')
    {
        parent::__construct($message);
    }
}
