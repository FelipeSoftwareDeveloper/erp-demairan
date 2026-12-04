<?php

declare(strict_types=1);

namespace App\Modules\Crm;

use App\Core\CrudController;
use App\Core\Module as BaseModule;
use App\Core\Router;

final class Module extends BaseModule
{
    public function key(): string
    {
        return 'crm';
    }

    public function name(): string
    {
        return 'CRM e contatos';
    }

    public function description(): string
    {
        return 'Clientes, leads, fornecedores e parceiros, com histórico de interações e funil comercial.';
    }

    public function icon(): string
    {
        return 'users';
    }

    public function nav(): array
    {
        return [
            ['label' => 'Contatos', 'url' => '/crm/contacts'],
            ['label' => 'Funil comercial', 'url' => '/crm/pipeline'],
        ];
    }

    public function routes(Router $router): void
    {
        $router->group(['prefix' => '/crm'], function (Router $r): void {
            CrudController::routes($r, '/contacts', ContactsController::class, show: true);
            $r->post('/contacts/{id}/interactions', [ContactsController::class, 'addInteraction']);
            $r->post('/contacts/{id}/stage', [ContactsController::class, 'moveStage']);
            $r->post('/interactions/{id}/delete', [ContactsController::class, 'deleteInteraction']);
            $r->get('/pipeline', [ContactsController::class, 'pipeline']);
        });
    }
}
