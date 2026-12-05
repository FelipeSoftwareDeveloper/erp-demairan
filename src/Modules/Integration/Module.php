<?php

declare(strict_types=1);

namespace App\Modules\Integration;

use App\Core\Database;
use App\Core\Module as BaseModule;
use App\Core\Router;
use DomainException;

/**
 * Integration with the CRM Demairan (docs/integracao-crm.md).
 * The API routes skip the module switch of the router ('module' => null): the controller answers 503
 * itself when the module or the integration is off, as the contract asks (§10).
 */
final class Module extends BaseModule
{
    public const API_PREFIX = '/api/integration/v1';

    public function key(): string
    {
        return 'integration';
    }

    public function name(): string
    {
        return 'Integração com o CRM';
    }

    public function description(): string
    {
        return 'Recebe clientes, leads e negócios ganhos do CRM Demairan e publica catálogo, pedidos e faturas para ele.';
    }

    public function icon(): string
    {
        return 'plug';
    }

    public function dependsOn(): array
    {
        return ['crm', 'sales', 'catalog'];
    }

    public function nav(): array
    {
        return [['label' => 'Integração com o CRM', 'url' => '/admin/integration', 'can' => 'admin']];
    }

    public function listeners(): array
    {
        return Publisher::listeners() + [
            // With the integration on, leads and clients are created in the CRM, never here (§2).
            'crm.contact.creating' => static function (Database $db): void {
                if ((new Settings($db))->enabled()) {
                    throw new DomainException('Com a integração ligada, leads e clientes são criados no CRM e chegam aqui sozinhos. Fornecedores e parceiros continuam sendo cadastrados no ERP.');
                }
            },
        ];
    }

    public function routes(Router $router): void
    {
        // Machine-to-machine: no session, no CSRF, no CORS, JSON errors; signed requests only (Verifier).
        $api = ['auth' => false, 'stateless' => true, 'integration' => true, 'module' => null];
        $router->group(['prefix' => self::API_PREFIX], function (Router $r) use ($api): void {
            $r->get('/ping', [ApiController::class, 'ping'], $api);
            $r->post('/events', [ApiController::class, 'events'], $api);
            $r->get('/products', [ApiController::class, 'products'], $api);
            $r->get('/products/{id}', [ApiController::class, 'product'], $api);
            $r->get('/customers/{account}/orders', [ApiController::class, 'customerOrders'], $api);
            $r->get('/customers/{account}/invoices', [ApiController::class, 'customerInvoices'], $api);
        });

        $router->group(['prefix' => '/admin/integration', 'can' => 'admin'], function (Router $r): void {
            $r->get('', [AdminController::class, 'index']);
            $r->post('/settings', [AdminController::class, 'saveSettings']);
            $r->post('/test', [AdminController::class, 'test']);
            $r->post('/keys/inbound', [AdminController::class, 'generateKey']);
            $r->post('/keys/outbound', [AdminController::class, 'addOutboundKey']);
            $r->post('/keys/{id}/revoke', [AdminController::class, 'revokeKey']);
            $r->post('/outbox/resend', [AdminController::class, 'resendAll']);
            $r->post('/outbox/{id}/resend', [AdminController::class, 'resend']);
            $r->post('/inbox/{id}/retry', [AdminController::class, 'retry']);
            $r->post('/inbox/{id}/resolve', [AdminController::class, 'resolve']);
            $r->post('/sync/catalog', [AdminController::class, 'syncCatalog']);
            $r->post('/sync/accounts', [AdminController::class, 'syncAccounts']);
        });
    }
}
