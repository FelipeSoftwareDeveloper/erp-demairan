<?php

declare(strict_types=1);

namespace App\Modules\Sales;

use App\Core\Module as BaseModule;
use App\Core\Router;

final class Module extends BaseModule
{
    public function key(): string
    {
        return 'sales';
    }

    public function name(): string
    {
        return 'Vendas e faturamento';
    }

    public function description(): string
    {
        return 'Propostas comerciais, pedidos de clientes, faturas e pagamentos recebidos.';
    }

    public function icon(): string
    {
        return 'file';
    }

    public function dependsOn(): array
    {
        return ['crm'];
    }

    public function nav(): array
    {
        return [
            ['label' => 'Propostas', 'url' => '/sales/proposals'],
            ['label' => 'Pedidos', 'url' => '/sales/orders'],
            ['label' => 'Faturas', 'url' => '/sales/invoices'],
            ['label' => 'Pagamentos', 'url' => '/sales/payments'],
        ];
    }

    public function routes(Router $router): void
    {
        $router->group(['prefix' => '/sales'], function (Router $r): void {
            $r->get('/proposals', [ProposalsController::class, 'index']);
            $r->get('/proposals/create', [ProposalsController::class, 'create']);
            $r->post('/proposals', [ProposalsController::class, 'store']);
            $r->get('/proposals/{id}', [ProposalsController::class, 'show']);
            $r->get('/proposals/{id}/edit', [ProposalsController::class, 'edit']);
            $r->post('/proposals/{id}', [ProposalsController::class, 'update']);
            $r->post('/proposals/{id}/status', [ProposalsController::class, 'status']);
            $r->post('/proposals/{id}/convert', [ProposalsController::class, 'convert']);
            $r->post('/proposals/{id}/delete', [ProposalsController::class, 'destroy']);

            $r->get('/orders', [OrdersController::class, 'index']);
            $r->get('/orders/{id}', [OrdersController::class, 'show']);
            $r->post('/orders/{id}/status', [OrdersController::class, 'status']);
            $r->post('/orders/{id}/reviewed', [OrdersController::class, 'reviewed']);
            $r->post('/orders/{id}/invoices', [OrdersController::class, 'invoice']);

            $r->get('/invoices', [InvoicesController::class, 'index']);
            $r->get('/invoices/{id}', [InvoicesController::class, 'show']);
            $r->post('/invoices/{id}/payments', [InvoicesController::class, 'addPayment']);
            $r->post('/invoices/{id}/cancel', [InvoicesController::class, 'cancel']);
            $r->post('/payments/{id}/delete', [InvoicesController::class, 'deletePayment']);
            $r->get('/payments', [InvoicesController::class, 'payments']);
        });
    }
}
