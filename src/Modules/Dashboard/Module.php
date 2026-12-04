<?php

declare(strict_types=1);

namespace App\Modules\Dashboard;

use App\Core\Module as BaseModule;
use App\Core\Router;

final class Module extends BaseModule
{
    public function key(): string
    {
        return 'dashboard';
    }

    public function name(): string
    {
        return 'Início';
    }

    public function description(): string
    {
        return 'Painel com indicadores, pendências e acesso.';
    }

    public function icon(): string
    {
        return 'home';
    }

    public function isCore(): bool
    {
        return true;
    }

    public function nav(): array
    {
        return [['label' => 'Painel', 'url' => '/']];
    }

    public function routes(Router $router): void
    {
        $router->get('/login', [AuthController::class, 'showLogin'], ['auth' => false]);
        $router->post('/login', [AuthController::class, 'login'], ['auth' => false]);
        $router->post('/logout', [AuthController::class, 'logout']);
        $router->get('/password/setup', [PasswordSetupController::class, 'show'], ['auth' => false]);
        $router->post('/password/setup', [PasswordSetupController::class, 'store'], ['auth' => false]);
        $router->get('/', [DashboardController::class, 'index']);
    }
}
