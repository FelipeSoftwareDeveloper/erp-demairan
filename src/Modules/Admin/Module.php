<?php

declare(strict_types=1);

namespace App\Modules\Admin;

use App\Core\CrudController;
use App\Core\Module as BaseModule;
use App\Core\Router;

final class Module extends BaseModule
{
    public function key(): string
    {
        return 'admin';
    }

    public function name(): string
    {
        return 'Administração';
    }

    public function description(): string
    {
        return 'Usuários, papéis e módulos ativos.';
    }

    public function icon(): string
    {
        return 'settings';
    }

    public function isCore(): bool
    {
        return true;
    }

    public function nav(): array
    {
        return [
            ['label' => 'Módulos', 'url' => '/admin/modules', 'can' => 'admin'],
            ['label' => 'Usuários', 'url' => '/admin/users', 'can' => 'admin'],
        ];
    }

    public function routes(Router $router): void
    {
        $router->group(['prefix' => '/admin', 'can' => 'admin'], function (Router $r): void {
            $r->get('/modules', [ModulesController::class, 'index']);
            $r->post('/modules/{key}', [ModulesController::class, 'toggle']);
            CrudController::routes($r, '/users', UsersController::class);
        });
    }
}
