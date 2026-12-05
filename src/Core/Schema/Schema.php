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

    /**
     * Adds columns (and indexes) to an existing table. New columns must be nullable
     * or have a default, with no UNIQUE or foreign key, so it works on SQLite too.
     *
     * @param Closure(Blueprint): void $definition
     */
    public function table(string $table, Closure $definition): void
    {
        $blueprint = new Blueprint($table);
        $definition($blueprint);
        foreach ($this->grammar->addColumns($blueprint) as $sql) {
            $this->statement($sql);
        }
    }

    /** True when the column exists (needs a connection). Lets down() run safely on a partial database. */
    public function hasColumn(string $table, string $column): bool
    {
        if ($this->db === null) {
            return false;
        }
        if ($this->driver === 'sqlite') {
            foreach ($this->db->all("PRAGMA table_info($table)") as $row) {
                if ($row['name'] === $column) {
                    return true;
                }
            }
            return false;
        }
        $schemaFilter = $this->driver === 'mysql' ? 'table_schema = DATABASE()' : 'table_schema = current_schema()';
        return (bool) $this->db->value(
            "SELECT COUNT(*) FROM information_schema.columns WHERE $schemaFilter AND table_name = ? AND column_name = ?",
            [$table, $column]
        );
    }

    /** Drops columns (drop their indexes first with dropIndex). */
    public function dropColumns(string $table, string ...$columns): void
    {
        foreach ($columns as $column) {
            $this->statement($this->grammar->dropColumn($table, $column));
        }
    }

    /** @param list<string> $columns the same list given to index()/uniqueIndex() */
    public function dropIndex(string $table, array $columns, bool $unique = false): void
    {
        $this->statement($this->grammar->dropIndex($table, $columns, $unique));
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
