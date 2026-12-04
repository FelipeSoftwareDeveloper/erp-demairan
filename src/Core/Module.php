<?php

declare(strict_types=1);

namespace App\Core;

/** Base class for a feature module. Each module registers its routes and navigation. */
abstract class Module
{
    abstract public function key(): string;

    abstract public function name(): string;

    abstract public function description(): string;

    /** Icon name from views/partials/icon.php */
    abstract public function icon(): string;

    abstract public function routes(Router $router): void;

    /**
     * Sidebar entries.
     *
     * @return list<array{label: string, url: string, can?: string}>
     */
    public function nav(): array
    {
        return [];
    }

    /** Core modules are always on. */
    public function isCore(): bool
    {
        return false;
    }

    /** @return list<string> keys of modules this one needs */
    public function dependsOn(): array
    {
        return [];
    }
}
