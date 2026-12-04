<?php

declare(strict_types=1);

namespace App\Modules\Mcp\Tools;

use App\Modules\Mcp\ToolError;
use App\Modules\Mcp\ToolKit as K;

/**
 * Leave and expense requests. Visibility mirrors the screens: everyone sees their own requests,
 * approvers see everyone's, finance also sees expense reports. Nobody approves their own request.
 */
final class HrTools
{
    /** @return list<array<string, mixed>> */
    public static function tools(K $k): array
    {
        $expenseItem = [
            'type' => 'object',
            'properties' => [
                'spent_on' => K::date('Data da despesa (não pode ser futura)'),
                'category' => K::enum('expense_category', 'Categoria'),
                'description' => K::str('Descrição', 255),
                'amount' => K::money('Valor'),
            ],
            'required' => ['spent_on', 'category', 'description', 'amount'],
        ];

        return [
            // ---------------------------------------------------------------- leave
            $k->tool('hr_list_leaves', 'Listar férias e ausências', 'Solicitações de férias e ausências. Colaboradores veem as próprias; gestores veem as de todos. Inclui o saldo de férias do ano.', 'hr',
                ['scope' => ['type' => 'string', 'enum' => ['mine', 'all'], 'description' => 'mine = só as minhas; all = todas (só para quem aprova).'], 'status' => K::enum('leave_status', 'Status'), 'user_id' => K::int('Colaborador (id), para quem aprova')] + K::paging(), [],
                function (array $a) use ($k) {
                    $where = [];
                    $params = [];
                    if (!$k->can('approve') || ($a['scope'] ?? '') === 'mine') {
                        $where[] = 'l.user_id = ?';
                        $params[] = $k->userId();
                    } else {
                        $k->filter($where, $params, $a, 'user_id', 'l.user_id');
                    }
                    $k->filter($where, $params, $a, 'status', 'l.status', 'leave_status');
                    $result = $k->page(
                        'SELECT l.id, l.user_id, u.name AS user_name, l.type, l.start_date, l.end_date, l.business_days, l.reason, l.status,
                                a.name AS approver_name, l.decided_at, l.decision_note
                         FROM leave_requests l JOIN users u ON u.id = l.user_id LEFT JOIN users a ON a.id = l.approver_id' . K::where($where),
                        $params, "CASE WHEN l.status = 'pending' THEN 0 ELSE 1 END, l.start_date DESC", $a
                    );
                    $year = date('Y');
                    $used = (int) $k->db->value(
                        "SELECT COALESCE(SUM(business_days), 0) FROM leave_requests WHERE user_id = ? AND type = 'vacation' AND status = 'approved' AND start_date BETWEEN ? AND ?",
                        [$k->userId(), "$year-01-01", "$year-12-31"]
                    );
                    $allowance = (int) $k->db->value('SELECT vacation_days_per_year FROM users WHERE id = ?', [$k->userId()]);
                    $result['my_vacation'] = ['year' => (int) $year, 'days_per_year' => $allowance, 'used_business_days' => $used];
                    return $result;
                }),

            $k->tool('hr_team_availability', 'Disponibilidade da equipe', 'Quem está ausente (aprovado) ou com pedido pendente num período, por pessoa.', 'hr',
                ['from' => K::date('Início; padrão hoje'), 'days' => K::int('Quantidade de dias (1 a 90, padrão 21)')], [],
                function (array $a) use ($k) {
                    $from = K::validDate($a['from'] ?? null) ?? date('Y-m-d');
                    $days = min(90, max(1, (int) ($a['days'] ?? 21)));
                    $to = date('Y-m-d', strtotime("$from +" . ($days - 1) . ' days'));
                    $people = $k->db->all('SELECT id, name, department, position FROM users WHERE active = 1 ORDER BY department, name');
                    $leaves = $k->db->all(
                        "SELECT user_id, type, status, start_date, end_date FROM leave_requests
                         WHERE status IN ('approved', 'pending') AND start_date <= ? AND end_date >= ? ORDER BY start_date",
                        [$to, $from]
                    );
                    $byUser = [];
                    foreach ($leaves as $l) {
                        $byUser[$l['user_id']][] = $l;
                    }
                    foreach ($people as &$p) {
                        $p['absences'] = $byUser[$p['id']] ?? [];
                        $p['available_whole_period'] = !array_filter($p['absences'], static fn ($l) => $l['status'] === 'approved');
                    }
                    unset($p);
                    return ['from' => $from, 'to' => $to, 'people' => $people];
                }),

            $k->tool('hr_request_leave', 'Pedir férias ou ausência', 'Cria uma solicitação de férias/ausência para você (gestores podem criar para outra pessoa). Fica pendente de aprovação.', 'hr',
                [
                    'type' => K::enum('leave_type', 'Tipo'),
                    'start_date' => K::date('Início'),
                    'end_date' => K::date('Fim'),
                    'reason' => K::str('Motivo', 2000),
                    'user_id' => K::int('Colaborador (id); só para quem aprova. Padrão: você'),
                ], ['type', 'start_date', 'end_date'],
                fn (array $a) => $k->bridge('POST', '/hr/leaves', $a, 'leave_requests'), 'write'),

            $k->tool('hr_decide_leave', 'Aprovar ou recusar ausência', 'Aprova (entra na agenda) ou recusa uma solicitação pendente de outra pessoa.', 'hr',
                ['id' => K::int('Id da solicitação'), 'decision' => ['type' => 'string', 'enum' => ['approve', 'reject'], 'description' => 'approve = aprovar; reject = recusar.'], 'note' => K::str('Observação para o colaborador', 2000)], ['id', 'decision'],
                fn (array $a) => $k->bridge('POST', '/hr/leaves/' . K::id($a) . '/decide', ['decision' => $a['decision'] ?? '', 'note' => $a['note'] ?? '']), 'write', 'approve'),

            $k->tool('hr_cancel_leave', 'Cancelar ausência', 'Cancela uma solicitação sua (ou de qualquer pessoa, para quem aprova).', 'hr',
                ['id' => K::int('Id da solicitação')], ['id'],
                fn (array $a) => $k->bridge('POST', '/hr/leaves/' . K::id($a) . '/cancel'), 'delete'),

            // ---------------------------------------------------------------- expenses
            $k->tool('hr_list_expense_reports', 'Listar reembolsos', 'Relatórios de despesas. Colaboradores veem os próprios; quem aprova vê os de todos.', 'hr',
                ['scope' => ['type' => 'string', 'enum' => ['mine', 'all'], 'description' => 'mine = só os meus; all = todos (só para quem aprova).'], 'status' => K::enum('expense_status', 'Status')] + K::paging(), [],
                function (array $a) use ($k) {
                    $where = [];
                    $params = [];
                    if (!$k->can('approve') || ($a['scope'] ?? '') === 'mine') {
                        $where[] = 'r.user_id = ?';
                        $params[] = $k->userId();
                    }
                    $k->filter($where, $params, $a, 'status', 'r.status', 'expense_status');
                    return $k->page(
                        'SELECT r.id, r.title, r.status, r.total, r.user_id, u.name AS user_name, r.project_id, p.code AS project_code, r.submitted_at, r.decided_at, r.reimbursed_at
                         FROM expense_reports r JOIN users u ON u.id = r.user_id LEFT JOIN projects p ON p.id = r.project_id' . K::where($where),
                        $params, "CASE WHEN r.status = 'submitted' THEN 0 ELSE 1 END, r.id DESC", $a
                    );
                }),

            $k->tool('hr_get_expense_report', 'Ver reembolso', 'Relatório de despesas com itens (e se há comprovante anexado).', 'hr',
                ['id' => K::int('Id do relatório')], ['id'],
                function (array $a) use ($k) {
                    $id = K::id($a);
                    $r = $k->findOr404(
                        'SELECT r.*, u.name AS user_name, a.name AS approver_name, p.code AS project_code FROM expense_reports r
                         JOIN users u ON u.id = r.user_id LEFT JOIN users a ON a.id = r.approver_id LEFT JOIN projects p ON p.id = r.project_id WHERE r.id = ?',
                        [$id]
                    );
                    if ((int) $r['user_id'] !== $k->userId() && !$k->can('approve') && !$k->can('finance')) {
                        throw new ToolError('Sem permissão para ver este relatório.');
                    }
                    $r['items'] = array_map(static function (array $i) use ($k): array {
                        $i['receipt_url'] = $i['receipt_path'] ? $k->app->url('/hr/expenses/items/' . $i['id'] . '/receipt') : null;
                        unset($i['receipt_path'], $i['receipt_mime']);
                        return $i;
                    }, $k->db->all('SELECT * FROM expense_items WHERE report_id = ? ORDER BY spent_on, id', [$id]));
                    return $r;
                }),

            $k->tool('hr_create_expense_report', 'Criar reembolso', 'Cria um relatório de despesas seu, como rascunho ou já enviado para aprovação. Comprovantes são anexados pela tela do ERP.', 'hr',
                [
                    'title' => K::str('Título (ex.: Visita ao cliente X)', 190),
                    'project_id' => K::int('Projeto (id), opcional'),
                    'items' => ['type' => 'array', 'description' => 'Despesas (pelo menos uma).', 'items' => $expenseItem],
                    'submit' => K::bool('true = enviar para aprovação já; false (padrão) = salvar rascunho'),
                ], ['title', 'items'],
                function (array $a) use ($k) {
                    $a['action'] = !empty($a['submit']) ? 'submit' : 'draft';
                    unset($a['submit']);
                    return $k->bridge('POST', '/hr/expenses', $a, 'expense_reports');
                }, 'write'),

            $k->tool('hr_add_expense_item', 'Adicionar despesa', 'Adiciona uma despesa a um relatório seu em rascunho ou recusado.', 'hr',
                ['report_id' => K::int('Id do relatório')] + $expenseItem['properties'], ['report_id', 'spent_on', 'category', 'description', 'amount'],
                fn (array $a) => $k->bridge('POST', '/hr/expenses/' . K::id($a, 'report_id') . '/items', $a, 'expense_items'), 'write'),

            $k->tool('hr_delete_expense_item', 'Remover despesa', 'Remove uma despesa de um relatório seu em rascunho ou recusado.', 'hr',
                ['item_id' => K::int('Id do item')], ['item_id'],
                fn (array $a) => $k->bridge('POST', '/hr/expenses/items/' . K::id($a, 'item_id') . '/delete'), 'delete'),

            $k->tool('hr_submit_expense_report', 'Enviar reembolso', 'Envia um relatório seu para aprovação.', 'hr',
                ['id' => K::int('Id do relatório')], ['id'],
                fn (array $a) => $k->bridge('POST', '/hr/expenses/' . K::id($a) . '/submit'), 'write'),

            $k->tool('hr_decide_expense_report', 'Aprovar ou recusar reembolso', 'Aprova (as despesas viram custos do projeto) ou recusa um relatório enviado por outra pessoa.', 'hr',
                ['id' => K::int('Id do relatório'), 'decision' => ['type' => 'string', 'enum' => ['approve', 'reject'], 'description' => 'approve = aprovar; reject = recusar.'], 'note' => K::str('Observação', 2000)], ['id', 'decision'],
                fn (array $a) => $k->bridge('POST', '/hr/expenses/' . K::id($a) . '/decide', ['decision' => $a['decision'] ?? '', 'note' => $a['note'] ?? '']), 'write', 'approve'),

            $k->tool('hr_reimburse_expense_report', 'Marcar como reembolsado', 'Marca um relatório aprovado como reembolsado (pago ao colaborador).', 'hr',
                ['id' => K::int('Id do relatório')], ['id'],
                fn (array $a) => $k->bridge('POST', '/hr/expenses/' . K::id($a) . '/reimburse'), 'write', 'finance'),

            $k->tool('hr_delete_expense_report', 'Excluir reembolso', 'Exclui um relatório seu em rascunho ou recusado.', 'hr',
                ['id' => K::int('Id do relatório')], ['id'],
                fn (array $a) => $k->bridge('POST', '/hr/expenses/' . K::id($a) . '/delete'), 'delete'),
        ];
    }
}
