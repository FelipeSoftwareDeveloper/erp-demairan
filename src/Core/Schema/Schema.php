<?php

declare(strict_types=1);

namespace App\Core\Schema;

use App\Core\Database;
use Closure;

/**
 * Schema builder used by migrations. With a Database it executes DDL;
 * without one it only records the statements (used by `schema:dump`).
 */
final class Schema
{
    /** @var list<string> */
    public array $statements = [];
    private Grammar $grammar;

    public function __construct(public readonly string $driver, private readonly ?Database $db = null)
    {
        $this->grammar = new Grammar($driver);
    }

    /** @param Closure(Blueprint): void $definition */
    public function create(string $table, Closure $definition): void
    {
        $blueprint = new Blueprint($table);
        $definition($blueprint);
        foreach ($this->grammar->create($blueprint) as $sql) {
            $this->statement($sql);
        }
    }

    public function drop(string $table): void
    {
        $this->statement($this->grammar->drop($table));
    }

    public function statement(string $sql): void
    {
        $this->statements[] = $sql;
        $this->db?->exec($sql);
    }
}
