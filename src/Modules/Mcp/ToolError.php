<?php

declare(strict_types=1);

namespace App\Modules\Mcp;

use RuntimeException;

/** A tool failed in a way the assistant should read and fix (validation, permission, not found). */
final class ToolError extends RuntimeException
{
    /** @param array<string, string> $fields */
    public function __construct(string $message, public readonly array $fields = [])
    {
        parent::__construct($message);
    }
}
