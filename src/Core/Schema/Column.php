<?php

declare(strict_types=1);

namespace App\Core\Schema;

final class Column
{
    public bool $nullable = false;
    public bool $hasDefault = false;
    public string|int|float|null $default = null;
    public bool $unique = false;
    /** @var array{table: string, onDelete: string}|null */
    public ?array $foreign = null;

    /** @param list<int> $params */
    public function __construct(public readonly string $name, public readonly string $type, public readonly array $params = [])
    {
    }

    public function nullable(): self
    {
        $this->nullable = true;
        return $this;
    }

    public function default(string|int|float|null $value): self
    {
        $this->hasDefault = true;
        $this->default = $value;
        return $this;
    }

    public function unique(): self
    {
        $this->unique = true;
        return $this;
    }

    /** @param 'RESTRICT'|'CASCADE'|'SET NULL' $onDelete */
    public function references(string $table, string $onDelete = 'RESTRICT'): self
    {
        $this->foreign = ['table' => $table, 'onDelete' => $onDelete];
        return $this;
    }
}
