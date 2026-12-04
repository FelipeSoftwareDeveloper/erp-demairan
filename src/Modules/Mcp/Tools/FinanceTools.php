<?php

declare(strict_types=1);

namespace App\Modules\Mcp\Tools;

use App\Modules\Finance\CostsController;
use App\Modules\Finance\FinanceService;
use App\Modules\Finance\ProjectsController;
use App\Modules\Mcp\ToolKit as K;

/** Everything here needs the "finance" ability, like the /finance screens. */
final class FinanceTools
{
    /** @return list<array<string, mixed>> */
    public static function tools(K $k): array
    {
        [$costFields, $costRequired] = $k->crudSchema(CostsController::class);
        [$projectFields, $projectRequired] = $k->crudSchema(ProjectsController::class);
        $range = static function (array $a): array {
            $from = K::validDate($a['from'] ?? null) ?? date('Y-01-01');
            $to = K::validDate($a['to'] ?? null) ?? date('Y-12-31');
            return [$from, $to];
        };

        return [
            $k->tool('finance_summary', 'Resumo financeiro', 'Faturado, recebido, custos diretos e indiretos, margem e a receber no período; custos por categoria, margem por projeto e por cliente, e a série mensal dos últimos 12 meses.', 'finance',
                ['from' => K::date('Início; padrão 1º de janeiro deste ano'), 'to' => K::date('Fim; padrão 31 de dezembro deste ano')], [],
                function (array $a) use ($k, $range) {
                    [$from, $to] = $range($a);
                    $f = new FinanceService($k->db);
                    return [
                        'from' => $from,
                        'to' => $to,
                        'summary' => $f->summary($from, $to),
                        'costs_by_category' => $f->costsByCategory($from, $to),
                        'by_project' => $f->byProject($from, $to),
                        'by_client' => $f->byClient($from, $to),
                        'monthly' => $f->monthly(12),
                    ];
                }, 'read', 'finance'),

            $k->tool('finance_list_costs', 'Listar custos', 'Custos lançados (nuvem, ferramentas, terceiros, folha, operação…), com projeto e fornecedor.', 'finance',
                [
                    'q' => K::str('Busca por descrição, referência, fornecedor ou projeto'),
                    'category' => K::enum('cost_category', 'Categoria'),
                    'nature' => K::enum('cost_nature', 'Natureza'),
                    'source' => K::enum('cost_source', 'Origem'),
                    'project_id' => K::int('Projeto (id)'),
                    'client_id' => K::int('Cliente (id)'),
                    'from' => K::date('Competência desde'),
                    'to' => K::date('Competência até'),
                ] + K::paging(), [],
                function (array $a) use ($k) {
                    $where = [];
                    $params = [];
                    $k->search($where, $params, $a['q'] ?? null, ['t.description', 't.reference', 's.name', 'p.code']);
                    $k->filter($where, $params, $a, 'category', 't.category', 'cost_category');
                    $k->filter($where, $params, $a, 'nature', 't.nature', 'cost_nature');
                    $k->filter($where, $params, $a, 'source', 't.source', 'cost_source');
                    $k->filter($where, $params, $a, 'project_id', 't.project_id');
                    $k->filter($where, $params, $a, 'client_id', 't.client_id');
                    if ($from = K::validDate($a['from'] ?? null)) {
                        $where[] = 't.incurred_on >= ?';
                        $params[] = $from;
                    }
                    if ($to = K::validDate($a['to'] ?? null)) {
                        $where[] = 't.incurred_on <= ?';
                        $params[] = $to;
                    }
                    $result = $k->page(
                        'SELECT t.id, t.incurred_on, t.description, t.category, t.nature, t.amount, t.source, t.reference, t.recurring,
                                t.project_id, p.code AS project_code, t.client_id, t.supplier_id, s.name AS supplier_name, t.product_id
                         FROM costs t LEFT JOIN projects p ON p.id = t.project_id LEFT JOIN contacts s ON s.id = t.supplier_id' . K::where($where),
                        $params, 't.incurred_on DESC, t.id DESC', $a
                    );
                    $result['sum'] = number_format((float) $k->db->value(
                        'SELECT COALESCE(SUM(t.amount), 0) FROM costs t LEFT JOIN projects p ON p.id = t.project_id LEFT JOIN contacts s ON s.id = t.supplier_id' . K::where($where),
                        $params
                    ), 2, '.', '');
                    return $result;
                }, 'read', 'finance'),

            $k->tool('finance_create_cost', 'Lançar custo', 'Lança um custo direto ou indireto, opcionalmente ligado a projeto, produto, cliente e fornecedor.', 'finance',
                $costFields, $costRequired,
                fn (array $a) => $k->bridge('POST', '/finance/costs', $a, 'costs'), 'write', 'finance'),

            $k->tool('finance_update_cost', 'Alterar custo', 'Altera um custo. Envie só os campos que mudam.', 'finance',
                ['id' => K::int('Id do custo')] + $costFields, ['id'],
                function (array $a) use ($k) {
                    $id = K::id($a);
                    $row = $k->findOr404('SELECT * FROM costs WHERE id = ?', [$id]);
                    return $k->bridge('POST', "/finance/costs/$id", $k->mergeForm(CostsController::class, $row, $a));
                }, 'write', 'finance'),

            $k->tool('finance_delete_cost', 'Excluir custo', 'Exclui um custo lançado.', 'finance',
                ['id' => K::int('Id do custo')], ['id'],
                fn (array $a) => $k->bridge('POST', '/finance/costs/' . K::id($a) . '/delete'), 'delete', 'finance'),

            $k->tool('finance_list_projects', 'Listar projetos', 'Projetos / centros de custo com cliente, status e orçamento.', 'finance',
                ['q' => K::str('Busca por código ou nome'), 'status' => K::enum('project_status', 'Status')] + K::paging(), [],
                function (array $a) use ($k) {
                    $where = [];
                    $params = [];
                    $k->search($where, $params, $a['q'] ?? null, ['p.code', 'p.name']);
                    $k->filter($where, $params, $a, 'status', 'p.status', 'project_status');
                    return $k->page(
                        'SELECT p.id, p.code, p.name, p.status, p.budget, p.start_date, p.end_date, p.client_id, c.name AS client_name, p.product_id
                         FROM projects p LEFT JOIN contacts c ON c.id = p.client_id' . K::where($where),
                        $params, 'p.code', $a
                    );
                }, 'read', 'finance'),

            $k->tool('finance_create_project', 'Criar projeto', 'Cria um projeto / centro de custo.', 'finance',
                $projectFields, $projectRequired,
                fn (array $a) => $k->bridge('POST', '/finance/projects', $a, 'projects'), 'write', 'finance'),

            $k->tool('finance_update_project', 'Alterar projeto', 'Altera um projeto. Envie só os campos que mudam.', 'finance',
                ['id' => K::int('Id do projeto')] + $projectFields, ['id'],
                function (array $a) use ($k) {
                    $id = K::id($a);
                    $row = $k->findOr404('SELECT * FROM projects WHERE id = ?', [$id]);
                    return $k->bridge('POST', "/finance/projects/$id", $k->mergeForm(ProjectsController::class, $row, $a));
                }, 'write', 'finance'),

            $k->tool('finance_delete_project', 'Excluir projeto', 'Exclui um projeto sem vínculos.', 'finance',
                ['id' => K::int('Id do projeto')], ['id'],
                fn (array $a) => $k->bridge('POST', '/finance/projects/' . K::id($a) . '/delete'), 'delete', 'finance'),

            $k->tool('finance_book_payroll', 'Lançar folha do mês', 'Lança nos custos o custo mensal de cada colaborador ativo (não duplica quem já foi lançado).', 'finance',
                ['month' => K::str('Mês no formato AAAA-MM, até o mês atual; padrão o mês atual')], [],
                fn (array $a) => $k->bridge('POST', '/finance/payroll', ['month' => $a['month'] ?? date('Y-m')]), 'write', 'finance'),
        ];
    }
}
