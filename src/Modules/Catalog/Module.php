<?php

declare(strict_types=1);

namespace App\Modules\Catalog;

use App\Core\CrudController;
use App\Core\Module as BaseModule;
use App\Core\Router;

final class Module extends BaseModule
{
    public function key(): string
    {
        return 'catalog';
    }

    public function name(): string
    {
        return 'Catálogo e estoque';
    }

    public function description(): string
    {
        return 'Softwares, planos SaaS, módulos, serviços e itens com controle de entradas, saídas e saldo.';
    }

    public function icon(): string
    {
        return 'box';
    }

    public function nav(): array
    {
        return [
            ['label' => 'Catálogo', 'url' => '/catalog/products'],
            ['label' => 'Movimentações', 'url' => '/catalog/movements'],
        ];
    }

    public function routes(Router $router): void
    {
        $router->group(['prefix' => '/catalog'], function (Router $r): void {
            CrudController::routes($r, '/products', ProductsController::class, show: true);
            $r->post('/products/{id}/movements', [ProductsController::class, 'addMovement']);
            $r->get('/movements', [ProductsController::class, 'movements']);
        });
    }
}
