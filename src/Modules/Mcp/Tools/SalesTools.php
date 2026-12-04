<?php

declare(strict_types=1);

namespace App\Modules\Mcp\Tools;

use App\Modules\Mcp\ToolKit as K;
use App\Modules\Sales\SalesService;

final class SalesTools
{
    /** @return list<array<string, mixed>> */
    public static function tools(K $k): array
    {
        $items = [
            'type' => 'array',
            'description' => 'Itens da proposta (pelo menos um).',
            'items' => [
                'type' => 'object',
                'properties' => [
                    'product_id' => K::int('Produto do catálogo (opcional)'),
                    'kind' => K::enum('item_kind', 'Tipo do item'),
                    'description' => K::str('Descrição', 255),
                    'quantity' => ['type' => 'number', 'description' => 'Quantidade (padrão 1).'],
                    'unit_price' => K::money('Preço unitário'),
                ],
                'required' => ['description', 'unit_price'],
            ],
        ];
        $proposalFields = [
            'contact_id' => K::int('Cliente ou lead (id do contato)'),
            'project_id' => K::int('Projeto (id), opcional'),
            'title' => K::str('Título', 190),
            'valid_until' => K::date('Validade'),
            'discount' => K::money('Desconto em valor'),
            'scope' => K::str('Escopo', 10000),
            'terms' => K::str('Condições comerciais', 5000),
            'items' => $items,
        ];
        $refresh = static fn () => (new SalesService($k->db))->refreshOverdue();

        return [
            // ---------------------------------------------------------------- proposals
            $k->tool('sales_list_proposals', 'Listar propostas', 'Propostas comerciais com cliente, status e valor.', 'sales',
                ['q' => K::str('Busca por número, título ou cliente'), 'status' => K::enum('proposal_status', 'Status'), 'contact_id' => K::int('Cliente (id)')] + K::paging(), [],
                function (array $a) use ($k) {
                    $where = [];
                    $params = [];
                    $k->search($where, $params, $a['q'] ?? null, ['p.number', 'p.title', 'c.name']);
                    $k->filter($where, $params, $a, 'status', 'p.status', 'proposal_status');
                    $k->filter($where, $params, $a, 'contact_id', 'p.contact_id');
                    return $k->page(
                        'SELECT p.id, p.number, p.title, p.status, p.total, p.valid_until, p.contact_id, c.name AS contact_name, u.name AS owner_name, p.created_at
                         FROM proposals p JOIN contacts c ON c.id = p.contact_id LEFT JOIN users u ON u.id = p.owner_id' . K::where($where),
                        $params, 'p.id DESC', $a
                    );
                }),

            $k->tool('sales_get_proposal', 'Ver proposta', 'Proposta completa com itens e o pedido gerado (se houver).', 'sales',
                ['id' => K::int('Id da proposta')], ['id'],
                function (array $a) use ($k) {
                    $id = K::id($a);
                    $p = $k->findOr404(
                        'SELECT p.*, c.name AS contact_name, u.name AS owner_name, pr.code AS project_code FROM proposals p
                         JOIN contacts c ON c.id = p.contact_id LEFT JOIN users u ON u.id = p.owner_id LEFT JOIN projects pr ON pr.id = p.project_id WHERE p.id = ?',
                        [$id]
                    );
                    $p['items'] = $k->db->all('SELECT product_id, kind, description, quantity, unit_price, total FROM proposal_items WHERE proposal_id = ? ORDER BY position', [$id]);
                    $p['order'] = $k->db->one('SELECT id, number, status FROM orders WHERE proposal_id = ?', [$id]);
                    return $p;
                }),

            $k->tool('sales_create_proposal', 'Criar proposta', 'Cria uma proposta (rascunho) para um cliente ou lead.', 'sales',
                $proposalFields, ['contact_id', 'title', 'items'],
                fn (array $a) => $k->bridge('POST', '/sales/proposals', $a, 'proposals'), 'write'),

            $k->tool('sales_update_proposal', 'Alterar proposta', 'Altera uma proposta em rascunho ou enviada. Envie só o que muda; se mandar items, a lista substitui a anterior inteira.', 'sales',
                ['id' => K::int('Id da proposta')] + $proposalFields, ['id'],
                function (array $a) use ($k) {
                    $id = K::id($a);
                    $row = $k->findOr404('SELECT * FROM proposals WHERE id = ?', [$id]);
                    $body = [];
                    foreach (['contact_id', 'project_id', 'title', 'valid_until', 'discount', 'scope', 'terms'] as $f) {
                        $body[$f] = array_key_exists($f, $a) ? $a[$f] : $row[$f];
                    }
                    $body['items'] = $a['items'] ?? $k->db->all(
                        'SELECT product_id, kind, description, quantity, unit_price FROM proposal_items WHERE proposal_id = ? ORDER BY position', [$id]
                    );
                    return $k->bridge('POST', "/sales/proposals/$id", $body);
                }, 'write'),

            $k->tool('sales_set_proposal_status', 'Mudar status da proposta', 'Rascunho → enviada → aprovada/recusada (ou volta). Mantém o funil do lead em dia.', 'sales',
                ['id' => K::int('Id da proposta'), 'status' => K::enum('proposal_status', 'Novo status', ['draft', 'sent', 'approved', 'rejected'])], ['id', 'status'],
                fn (array $a) => $k->bridge('POST', '/sales/proposals/' . K::id($a) . '/status', ['status' => $a['status'] ?? '']), 'write'),

            $k->tool('sales_convert_proposal', 'Converter em pedido', 'Converte uma proposta aprovada em pedido de venda.', 'sales',
                ['id' => K::int('Id da proposta')], ['id'],
                fn (array $a) => $k->bridge('POST', '/sales/proposals/' . K::id($a) . '/convert', [], 'orders'), 'write'),

            $k->tool('sales_delete_proposal', 'Excluir proposta', 'Exclui uma proposta que ainda não virou pedido.', 'sales',
                ['id' => K::int('Id da proposta')], ['id'],
                fn (array $a) => $k->bridge('POST', '/sales/proposals/' . K::id($a) . '/delete'), 'delete'),

            // ---------------------------------------------------------------- orders
            $k->tool('sales_list_orders', 'Listar pedidos', 'Pedidos de venda com cliente, status e total.', 'sales',
                ['q' => K::str('Busca por número, título ou cliente'), 'status' => K::enum('order_status', 'Status'), 'contact_id' => K::int('Cliente (id)')] + K::paging(), [],
                function (array $a) use ($k) {
                    $where = [];
                    $params = [];
                    $k->search($where, $params, $a['q'] ?? null, ['o.number', 'o.title', 'c.name']);
                    $k->filter($where, $params, $a, 'status', 'o.status', 'order_status');
                    $k->filter($where, $params, $a, 'contact_id', 'o.contact_id');
                    return $k->page(
                        'SELECT o.id, o.number, o.title, o.status, o.total, o.order_date, o.contact_id, c.name AS contact_name
                         FROM orders o JOIN contacts c ON c.id = o.contact_id' . K::where($where),
                        $params, 'o.id DESC', $a
                    );
                }),

            $k->tool('sales_get_order', 'Ver pedido', 'Pedido com itens, faturas emitidas e o saldo ainda não faturado.', 'sales',
                ['id' => K::int('Id do pedido')], ['id'],
                function (array $a) use ($k, $refresh) {
                    $refresh();
                    $id = K::id($a);
                    $order = $k->findOr404('SELECT o.*, c.name AS contact_name FROM orders o JOIN contacts c ON c.id = o.contact_id WHERE o.id = ?', [$id]);
                    $order['items'] = $k->db->all('SELECT product_id, kind, description, quantity, unit_price, total FROM order_items WHERE order_id = ? ORDER BY position', [$id]);
                    $order['invoices'] = $k->db->all('SELECT id, number, status, amount, paid_amount, issue_date, due_date FROM invoices WHERE order_id = ? ORDER BY due_date', [$id]);
                    $order['uninvoiced'] = (new SalesService($k->db))->uninvoiced($order);
                    return $order;
                }),

            $k->tool('sales_set_order_status', 'Mudar status do pedido', 'Aberto → em andamento → entregue, ou cancelado (cancela faturas não pagas; bloqueado se houver pagamentos).', 'sales',
                ['id' => K::int('Id do pedido'), 'status' => K::enum('order_status', 'Novo status')], ['id', 'status'],
                fn (array $a) => $k->bridge('POST', '/sales/orders/' . K::id($a) . '/status', ['status' => $a['status'] ?? '']), 'write'),

            $k->tool('sales_create_invoice', 'Emitir fatura', 'Emite uma fatura (ou parcela) de um pedido, até o saldo não faturado.', 'sales',
                [
                    'order_id' => K::int('Id do pedido'),
                    'amount' => K::money('Valor'),
                    'issue_date' => K::date('Emissão; padrão hoje'),
                    'due_date' => K::date('Vencimento'),
                    'description' => K::str('Descrição (ex.: Parcela 1/3)', 190),
                    'notes' => K::str('Observações', 2000),
                ], ['order_id', 'amount', 'due_date'],
                function (array $a) use ($k) {
                    $a['issue_date'] ??= date('Y-m-d');
                    return $k->bridge('POST', '/sales/orders/' . K::id($a, 'order_id') . '/invoices', $a, 'invoices');
                }, 'write'),

            // ---------------------------------------------------------------- invoices and payments
            $k->tool('sales_list_invoices', 'Listar faturas', 'Faturas com status (pendente, parcial, pago, atrasado, cancelado), vencimento e saldo.', 'sales',
                [
                    'q' => K::str('Busca por número ou cliente'),
                    'status' => K::enum('invoice_status', 'Status'),
                    'contact_id' => K::int('Cliente (id)'),
                    'due_from' => K::date('Vencimento desde'),
                    'due_to' => K::date('Vencimento até'),
                ] + K::paging(), [],
                function (array $a) use ($k, $refresh) {
                    $refresh();
                    $where = [];
                    $params = [];
                    $k->search($where, $params, $a['q'] ?? null, ['i.number', 'c.name']);
                    $k->filter($where, $params, $a, 'status', 'i.status', 'invoice_status');
                    $k->filter($where, $params, $a, 'contact_id', 'i.contact_id');
                    if ($from = K::validDate($a['due_from'] ?? null)) {
                        $where[] = 'i.due_date >= ?';
                        $params[] = $from;
                    }
                    if ($to = K::validDate($a['due_to'] ?? null)) {
                        $where[] = 'i.due_date <= ?';
                        $params[] = $to;
                    }
                    $result = $k->page(
                        'SELECT i.id, i.number, i.description, i.status, i.amount, i.paid_amount, i.issue_date, i.due_date, i.order_id, i.contact_id, c.name AS contact_name
                         FROM invoices i JOIN contacts c ON c.id = i.contact_id' . K::where($where),
                        $params, 'i.due_date DESC, i.id DESC', $a
                    );
                    foreach ($result['items'] as &$row) {
                        $row['balance'] = number_format((float) $row['amount'] - (float) $row['paid_amount'], 2, '.', '');
                    }
                    unset($row);
                    return $result;
                }),

            $k->tool('sales_get_invoice', 'Ver fatura', 'Fatura com pagamentos recebidos e saldo em aberto.', 'sales',
                ['id' => K::int('Id da fatura')], ['id'],
                function (array $a) use ($k, $refresh) {
                    $refresh();
                    $id = K::id($a);
                    $inv = $k->findOr404(
                        'SELECT i.*, c.name AS contact_name, o.number AS order_number FROM invoices i
                         JOIN contacts c ON c.id = i.contact_id JOIN orders o ON o.id = i.order_id WHERE i.id = ?',
                        [$id]
                    );
                    $inv['balance'] = number_format((float) $inv['amount'] - (float) $inv['paid_amount'], 2, '.', '');
                    $inv['payments'] = $k->db->all(
                        'SELECT p.id, p.amount, p.paid_at, p.method, p.reference, p.notes, u.name AS user_name FROM payments p
                         LEFT JOIN users u ON u.id = p.user_id WHERE p.invoice_id = ? ORDER BY p.paid_at, p.id',
                        [$id]
                    );
                    return $inv;
                }),

            $k->tool('sales_add_payment', 'Registrar pagamento', 'Registra um pagamento recebido (total ou parcial) numa fatura; o status é recalculado.', 'sales',
                [
                    'invoice_id' => K::int('Id da fatura'),
                    'amount' => K::money('Valor recebido'),
                    'paid_at' => K::date('Data do pagamento; padrão hoje'),
                    'method' => K::enum('payment_method', 'Meio de pagamento'),
                    'reference' => K::str('Referência (ex.: id do PIX)', 100),
                    'notes' => K::str('Observações', 2000),
                ], ['invoice_id', 'amount', 'method'],
                function (array $a) use ($k) {
                    $a['paid_at'] ??= date('Y-m-d');
                    return $k->bridge('POST', '/sales/invoices/' . K::id($a, 'invoice_id') . '/payments', $a, 'payments');
                }, 'write'),

            $k->tool('sales_list_payments', 'Listar pagamentos', 'Pagamentos recebidos, por período e meio.', 'sales',
                ['method' => K::enum('payment_method', 'Meio'), 'from' => K::date('Desde'), 'to' => K::date('Até')] + K::paging(), [],
                function (array $a) use ($k) {
                    $where = [];
                    $params = [];
                    $k->filter($where, $params, $a, 'method', 'p.method', 'payment_method');
                    if ($from = K::validDate($a['from'] ?? null)) {
                        $where[] = 'p.paid_at >= ?';
                        $params[] = $from;
                    }
                    if ($to = K::validDate($a['to'] ?? null)) {
                        $where[] = 'p.paid_at <= ?';
                        $params[] = $to;
                    }
                    return $k->page(
                        'SELECT p.id, p.amount, p.paid_at, p.method, p.reference, p.invoice_id, i.number AS invoice_number, c.name AS contact_name
                         FROM payments p JOIN invoices i ON i.id = p.invoice_id JOIN contacts c ON c.id = i.contact_id' . K::where($where),
                        $params, 'p.paid_at DESC, p.id DESC', $a
                    );
                }),

            $k->tool('sales_delete_payment', 'Estornar pagamento', 'Estorna (exclui) um pagamento e recalcula a fatura.', 'sales',
                ['id' => K::int('Id do pagamento')], ['id'],
                fn (array $a) => $k->bridge('POST', '/sales/payments/' . K::id($a) . '/delete'), 'delete', 'manage'),

            $k->tool('sales_cancel_invoice', 'Cancelar fatura', 'Cancela uma fatura sem pagamentos.', 'sales',
                ['id' => K::int('Id da fatura')], ['id'],
                fn (array $a) => $k->bridge('POST', '/sales/invoices/' . K::id($a) . '/cancel'), 'delete', 'manage'),
        ];
    }
}
