<?php

declare(strict_types=1);

namespace App\Core;

use RuntimeException;

/**
 * Knows every registered module and which ones are on for this instance.
 * State lives in the `modules` table; MODULES_DISABLED in .env forces modules off.
 * Each instance (database) is one tenant, so toggles are per tenant.
 */
final class ModuleRegistry
{
    /** @var array<string, Module> */
    private array $modules = [];
    /** @var array<string, bool>|null */
    private ?array $state = null;

    /**
     * @param list<class-string<Module>> $classes
     * @param list<string> $forcedOff
     */
    public function __construct(private readonly Database $db, array $classes, private readonly array $forcedOff = [])
    {
        foreach ($classes as $class) {
            $module = new $class();
            $this->modules[$module->key()] = $module;
        }
    }

    /** @return array<string, Module> */
    public function all(): array
    {
        return $this->modules;
    }

    public function get(string $key): ?Module
    {
        return $this->modules[$key] ?? null;
    }

    public function isForcedOff(string $key): bool
    {
        return in_array($key, $this->forcedOff, true);
    }

    public function enabled(string $key): bool
    {
        $module = $this->modules[$key] ?? null;
        if ($module === null) {
            return false;
        }
        if ($module->isCore()) {
            return true;
        }
        if ($this->isForcedOff($key)) {
            return false;
        }
        $this->state ??= array_map(
            static fn ($v) => (int) $v === 1,
            $this->db->pairs('SELECT module_key, enabled FROM modules')
        );
        // A module never saved in the table is on by default.
        $on = $this->state[$key] ?? true;
        foreach ($module->dependsOn() as $dependency) {
            $on = $on && $this->enabled($dependency);
        }
        return $on;
    }

    /** @return array<string, Module> */
    public function enabledModules(): array
    {
        return array_filter($this->modules, fn (Module $m) => $this->enabled($m->key()));
    }

    /** Keys of enabled modules that depend on $key. */
    public function dependents(string $key): array
    {
        $out = [];
        foreach ($this->modules as $module) {
            if (in_array($key, $module->dependsOn(), true) && $this->enabled($module->key())) {
                $out[] = $module->key();
            }
        }
        return $out;
    }

    public function setEnabled(string $key, bool $enabled): void
    {
        $module = $this->modules[$key] ?? throw new RuntimeException('Módulo desconhecido.');
        if ($module->isCore()) {
            throw new RuntimeException('Este módulo é essencial e fica sempre ligado.');
        }
        if ($enabled) {
            foreach ($module->dependsOn() as $dependency) {
                if (!$this->enabled($dependency)) {
                    throw new RuntimeException(sprintf('Ligue antes o módulo %s.', $this->modules[$dependency]->name()));
                }
            }
        } elseif ($dependents = $this->dependents($key)) {
            $names = array_map(fn ($k) => $this->modules[$k]->name(), $dependents);
            throw new RuntimeException('Desligue antes: ' . implode(', ', $names) . '.');
        }

        $exists = $this->db->value('SELECT COUNT(*) FROM modules WHERE module_key = ?', [$key]);
        $data = ['enabled' => $enabled ? 1 : 0, 'updated_at' => date('Y-m-d H:i:s')];
        if ((int) $exists > 0) {
            $this->db->update('modules', $data, 'module_key = ?', [$key]);
        } else {
            $this->db->insert('modules', ['module_key' => $key] + $data);
        }
        $this->state = null;
    }

    /** Registers every module's hook listeners; each runs only while its module is enabled. */
    public function registerListeners(): void
    {
        foreach ($this->modules as $key => $module) {
            foreach ($module->listeners() as $hook => $listener) {
                Hooks::listen($hook, function (mixed ...$args) use ($key, $listener): void {
                    if ($this->enabled($key)) {
                        $listener(...$args);
                    }
                });
            }
        }
    }

    public function registerRoutes(Router $router): void
    {
        foreach ($this->modules as $module) {
            $router->group(['module' => $module->key()], fn (Router $r) => $module->routes($r));
        }
    }
}
