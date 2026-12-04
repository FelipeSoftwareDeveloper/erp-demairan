<?php

declare(strict_types=1);

namespace App\Modules\Hr;

use App\Core\Module as BaseModule;
use App\Core\Router;

final class Module extends BaseModule
{
    public function key(): string
    {
        return 'hr';
    }

    public function name(): string
    {
        return 'RH e equipe';
    }

    public function description(): string
    {
        return 'Férias e ausências com aprovação, disponibilidade da equipe e relatórios de reembolso com comprovantes.';
    }

    public function icon(): string
    {
        return 'briefcase';
    }

    public function nav(): array
    {
        return [
            ['label' => 'Férias e ausências', 'url' => '/hr/leaves'],
            ['label' => 'Reembolsos', 'url' => '/hr/expenses'],
            ['label' => 'Disponibilidade da equipe', 'url' => '/hr/team'],
        ];
    }

    public function routes(Router $router): void
    {
        $router->group(['prefix' => '/hr'], function (Router $r): void {
            $r->get('/leaves', [LeavesController::class, 'index']);
            $r->get('/leaves/create', [LeavesController::class, 'create']);
            $r->post('/leaves', [LeavesController::class, 'store']);
            $r->post('/leaves/{id}/decide', [LeavesController::class, 'decide'], ['can' => 'approve']);
            $r->post('/leaves/{id}/cancel', [LeavesController::class, 'cancel']);
            $r->get('/team', [LeavesController::class, 'team']);

            $r->get('/expenses', [ExpensesController::class, 'index']);
            $r->get('/expenses/create', [ExpensesController::class, 'create']);
            $r->post('/expenses', [ExpensesController::class, 'store']);
            $r->get('/expenses/{id}', [ExpensesController::class, 'show']);
            $r->post('/expenses/{id}/items', [ExpensesController::class, 'addItem']);
            $r->post('/expenses/items/{itemId}/delete', [ExpensesController::class, 'deleteItem']);
            $r->get('/expenses/items/{itemId}/receipt', [ExpensesController::class, 'receipt']);
            $r->post('/expenses/{id}/submit', [ExpensesController::class, 'submit']);
            $r->post('/expenses/{id}/decide', [ExpensesController::class, 'decide'], ['can' => 'approve']);
            $r->post('/expenses/{id}/reimburse', [ExpensesController::class, 'reimburse'], ['can' => 'finance']);
            $r->post('/expenses/{id}/delete', [ExpensesController::class, 'destroy']);
        });
    }
}
