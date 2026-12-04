<?php

declare(strict_types=1);

namespace App\Core\Schema;

/**
 * Portable table definition. Only types that behave the same on MySQL and PostgreSQL are offered:
 * booleans are stored as SMALLINT 0/1 and money as DECIMAL.
 */
final class Blueprint
{
    /** @var list<Column> */
    public array $columns = [];
    /** @var list<array{columns: list<string>, unique: bool}> */
    public array $indexes = [];

    public function __construct(public readonly string $table)
    {
    }

    public function id(): void
    {
        $this->add('id', 'id');
    }

    public function string(string $name, int $length = 255): Column
    {
        return $this->add($name, 'string', [$length]);
    }

    public function text(string $name): Column
    {
        return $this->add($name, 'text');
    }

    public function integer(string $name): Column
    {
        return $this->add($name, 'integer');
    }

    public function decimal(string $name, int $precision = 14, int $scale = 2): Column
    {
        return $this->add($name, 'decimal', [$precision, $scale]);
    }

    public function boolean(string $name): Column
    {
        return $this->add($name, 'smallint')->default(0);
    }

    public function date(string $name): Column
    {
        return $this->add($name, 'date');
    }

    public function dateTime(string $name): Column
    {
        return $this->add($name, 'datetime');
    }

    public function foreignId(string $name, string $table, string $onDelete = 'RESTRICT'): Column
    {
        return $this->add($name, 'fk')->references($table, $onDelete);
    }

    public function timestamps(): void
    {
        $this->dateTime('created_at')->nullable();
        $this->dateTime('updated_at')->nullable();
    }

    /** @param list<string> $columns */
    public function index(array $columns): void
    {
        $this->indexes[] = ['columns' => $columns, 'unique' => false];
    }

    /** @param list<string> $columns */
    public function uniqueIndex(array $columns): void
    {
        $this->indexes[] = ['columns' => $columns, 'unique' => true];
    }

    /** @param list<int> $params */
    private function add(string $name, string $type, array $params = []): Column
    {
        $column = new Column($name, $type, $params);
        $this->columns[] = $column;
        return $column;
    }
}
