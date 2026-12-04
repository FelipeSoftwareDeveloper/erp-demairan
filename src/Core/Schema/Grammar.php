<?php

declare(strict_types=1);

namespace App\Core\Schema;

use InvalidArgumentException;

/** Compiles a Blueprint into DDL for MySQL, PostgreSQL or SQLite. */
final class Grammar
{
    public function __construct(private readonly string $driver)
    {
        if (!in_array($driver, ['mysql', 'pgsql', 'sqlite'], true)) {
            throw new InvalidArgumentException("Unsupported driver [$driver].");
        }
    }

    /** @return list<string> */
    public function create(Blueprint $table): array
    {
        $lines = [];
        $constraints = [];

        foreach ($table->columns as $column) {
            $lines[] = '    ' . $this->columnDefinition($column);
            if ($column->foreign !== null) {
                $constraints[] = sprintf(
                    '    CONSTRAINT fk_%s_%s FOREIGN KEY (%s) REFERENCES %s (id) ON DELETE %s',
                    $table->table,
                    $column->name,
                    $column->name,
                    $column->foreign['table'],
                    $column->foreign['onDelete']
                );
            }
        }

        $sql = "CREATE TABLE {$table->table} (\n" . implode(",\n", [...$lines, ...$constraints]) . "\n)";
        if ($this->driver === 'mysql') {
            $sql .= ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
        }

        return [$sql, ...$this->indexStatements($table)];
    }

    /**
     * ALTER TABLE ... ADD COLUMN for each new column, then its indexes.
     * Portable on the three drivers only for columns that are nullable or have a default,
     * without UNIQUE or a foreign key (SQLite cannot add those to an existing table).
     *
     * @return list<string>
     */
    public function addColumns(Blueprint $table): array
    {
        $statements = [];
        foreach ($table->columns as $column) {
            if ($column->type === 'id' || $column->foreign !== null || $column->unique) {
                throw new InvalidArgumentException("Column [{$column->name}] cannot be added to an existing table portably (id, foreign key or unique). Use an index instead.");
            }
            if (!$column->nullable && !$column->hasDefault) {
                throw new InvalidArgumentException("Column [{$column->name}] added to an existing table must be nullable or have a default.");
            }
            $statements[] = "ALTER TABLE {$table->table} ADD COLUMN " . $this->columnDefinition($column);
        }
        return [...$statements, ...$this->indexStatements($table)];
    }

    public function dropColumn(string $table, string $column): string
    {
        return "ALTER TABLE $table DROP COLUMN $column";
    }

    /** @param list<string> $columns */
    public function dropIndex(string $table, array $columns, bool $unique = false): string
    {
        $name = $this->indexName($table, $columns, $unique);
        return $this->driver === 'mysql' ? "DROP INDEX $name ON $table" : "DROP INDEX IF EXISTS $name";
    }

    public function drop(string $table): string
    {
        return $this->driver === 'pgsql' ? "DROP TABLE IF EXISTS $table CASCADE" : "DROP TABLE IF EXISTS $table";
    }

    /** @return list<string> */
    private function indexStatements(Blueprint $table): array
    {
        $statements = [];
        foreach ($table->indexes as $index) {
            $statements[] = sprintf(
                'CREATE %sINDEX %s ON %s (%s)',
                $index['unique'] ? 'UNIQUE ' : '',
                $this->indexName($table->table, $index['columns'], $index['unique']),
                $table->table,
                implode(', ', $index['columns'])
            );
        }
        return $statements;
    }

    /** @param list<string> $columns */
    private function indexName(string $table, array $columns, bool $unique): string
    {
        return ($unique ? 'uq_' : 'idx_') . $table . '_' . implode('_', $columns);
    }

    private function columnDefinition(Column $column): string
    {
        $sql = $column->name . ' ' . $this->type($column);
        if ($column->type === 'id') {
            return $sql;
        }
        $sql .= $column->nullable ? ' NULL' : ' NOT NULL';
        if ($column->hasDefault) {
            $sql .= ' DEFAULT ' . $this->literal($column->default);
        }
        if ($column->unique) {
            $sql .= ' UNIQUE';
        }
        return $sql;
    }

    private function type(Column $column): string
    {
        $p = $column->params;
        return match ($this->driver) {
            'mysql' => match ($column->type) {
                'id' => 'BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY',
                'fk' => 'BIGINT UNSIGNED',
                'string' => "VARCHAR({$p[0]})",
                'text' => 'TEXT',
                'integer' => 'INT',
                'smallint' => 'SMALLINT',
                'decimal' => "DECIMAL({$p[0]},{$p[1]})",
                'date' => 'DATE',
                'datetime' => 'DATETIME',
            },
            'pgsql' => match ($column->type) {
                'id' => 'BIGSERIAL PRIMARY KEY',
                'fk' => 'BIGINT',
                'string' => "VARCHAR({$p[0]})",
                'text' => 'TEXT',
                'integer' => 'INTEGER',
                'smallint' => 'SMALLINT',
                'decimal' => "NUMERIC({$p[0]},{$p[1]})",
                'date' => 'DATE',
                'datetime' => 'TIMESTAMP(0)',
            },
            'sqlite' => match ($column->type) {
                'id' => 'INTEGER PRIMARY KEY AUTOINCREMENT',
                'fk', 'integer', 'smallint' => 'INTEGER',
                'string' => "VARCHAR({$p[0]})",
                'text' => 'TEXT',
                'decimal' => "NUMERIC({$p[0]},{$p[1]})",
                'date' => 'DATE',
                'datetime' => 'DATETIME',
            },
        };
    }

    private function literal(string|int|float|null $value): string
    {
        return match (true) {
            $value === null => 'NULL',
            is_int($value), is_float($value) => (string) $value,
            default => "'" . str_replace("'", "''", $value) . "'",
        };
    }
}
