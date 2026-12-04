<?php

declare(strict_types=1);

namespace App\Modules\Finance;

use App\Core\CrudController;
use App\Core\Module as BaseModule;
use App\Core\Router;

final class Module extends BaseModule
{
    public function key(): string
    {
        return 'finance';
    }

    public function name(): string
    {
        return 'Custos e financeiro';
    }

    public function description(): string
    {
        return 'Custos diretos e indiretos por projeto, produto e cliente, folha, nuvem e terceiros, com margem sobre o recebido.';
    }

    public function icon(): string
    {
        return 'chart';
    }

    public function nav(): array
    {
        return [
            ['label' => 'Visão financeira', 'url' => '/finance', 'can' => 'finance'],
            ['label' => 'Custos', 'url' => '/finance/costs', 'can' => 'finance'],
            ['label' => 'Projetos e centros de custo', 'url' => '/finance/projects', 'can' => 'finance'],
        ];
    }

    public function routes(Router $router): void
    {
        $router->group(['prefix' => '/finance', 'can' => 'finance'], function (Router $r): void {
            $r->get('', [FinanceController::class, 'index']);
            $r->post('/payroll', [FinanceController::class, 'payroll']);
            CrudController::routes($r, '/costs', CostsController::class);
            CrudController::routes($r, '/projects', ProjectsController::class);
        });
    }
}
