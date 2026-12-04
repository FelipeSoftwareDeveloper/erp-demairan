<?php

declare(strict_types=1);

namespace App\Modules\Mcp\Tools;

use App\Modules\Mcp\ToolError;
use App\Modules\Mcp\ToolKit as K;
use App\Modules\Sales\SalesService;

/**
 * Who am I, people directory and administration. User records are read-only here:
 * no tool changes passwords or personal data (the connection's one exclusion).
 */
final class CoreTools
{
    /** @return list<array<string, mixed>> */
    public static function tools(K $k): array
    {
        return [
            $k->tool('erp_whoami', 'Quem sou eu', 'Seu usuário no ERP (papel e permissões), módulos ligados, data de hoje e pendências: aprovações, faturas em atraso e propostas abertas.', 'dashboard',
                [], [],
                function () use ($k) {
                    $u = $k->app->auth->user();
                    $out = [
                        'user' => ['id' => (int) $u['id'], 'name' => $u['name'], 'email' => $u['email'], 'role' => $u['role'], 'department' => $u['department'], 'position' => $u['position']],
                        'abilities' => $k->app->auth->abilities(),
                        'modules' => array_values(array_map(fn ($m) => ['key' => $m->key(), 'name' => $m->name()], $k->app->modules->enabledModules())),
                        'today' => date('Y-m-d'),
                        'timezone' => date_default_timezone_get(),
                        'currency' => 'BRL',
                        'restrictions' => 'Esta conexão não altera senhas, dados pessoais nem usuários.',
                    ];
                    $pending = [];
                    if ($k->moduleOn('hr') && $k->can('approve')) {
                        $pending['leaves_to_approve'] = (int) $k->db->value("SELECT COUNT(*) FROM leave_requests WHERE status = 'pending' AND user_id <> ?", [$k->userId()]);
                        $pending['expenses_to_approve'] = (int) $k->db->value("SELECT COUNT(*) FROM expense_reports WHERE status = 'submitted' AND user_id <> ?", [$k->userId()]);
                    }
                    if ($k->moduleOn('sales')) {
                        (new SalesService($k->db))->refreshOverdue();
                        $pending['overdue_invoices'] = (int) $k->db->value("SELECT COUNT(*) FROM invoices WHERE status = 'overdue'");
                        $pending['open_proposals'] = (int) $k->db->value("SELECT COUNT(*) FROM proposals WHERE status IN ('draft', 'sent')");
                    }
                    $out['pending'] = $pending;
                    return $out;
                }),

            $k->tool('erp_list_people', 'Listar pessoas', 'Colaboradores ativos (id, nome, área, cargo), para atribuir responsáveis ou consultar a equipe.', 'dashboard',
                ['q' => K::str('Busca por nome ou área')], [],
                function (array $a) use ($k) {
                    $where = ['active = 1'];
                    $params = [];
                    $k->search($where, $params, $a['q'] ?? null, ['name', 'department']);
                    return $k->db->all('SELECT id, name, department, position FROM users' . K::where($where) . ' ORDER BY name', $params);
                }),

            $k->tool('admin_list_users', 'Listar usuários', 'Usuários do sistema com papel e situação (somente leitura: esta conexão não altera usuários).', 'admin',
                [], [],
                fn () => $k->db->all('SELECT id, name, email, role, department, position, hire_date, active, last_login_at FROM users ORDER BY name'),
                'read', 'admin'),

            $k->tool('admin_list_modules', 'Listar módulos', 'Módulos da instância, ligados ou não, e dependências.', 'admin',
                [], [],
                function () use ($k) {
                    $r = $k->app->modules;
                    return array_values(array_map(fn ($m) => [
                        'key' => $m->key(), 'name' => $m->name(), 'enabled' => $r->enabled($m->key()),
                        'core' => $m->isCore(), 'forced_off' => $r->isForcedOff($m->key()), 'depends_on' => $m->dependsOn(),
                    ], $r->all()));
                }, 'read', 'admin'),

            $k->tool('admin_set_module', 'Ligar ou desligar módulo', 'Liga ou desliga um módulo da instância (dados são mantidos). Dependências são respeitadas.', 'admin',
                ['key' => K::str('Chave do módulo (crm, sales, catalog, finance, hr, calendar)'), 'enabled' => K::bool('true = ligar; false = desligar')], ['key', 'enabled'],
                function (array $a) use ($k) {
                    $key = (string) ($a['key'] ?? '');
                    if ($key === 'mcp') {
                        throw new ToolError('A conexão com IA só pode ser desligada pela tela de Módulos.');
                    }
                    if (!preg_match('/^[a-z_]+$/', $key)) {
                        throw new ToolError('Chave de módulo inválida.');
                    }
                    return $k->bridge('POST', "/admin/modules/$key", ['enabled' => !empty($a['enabled'])]);
                }, 'write', 'admin'),
        ];
    }
}
