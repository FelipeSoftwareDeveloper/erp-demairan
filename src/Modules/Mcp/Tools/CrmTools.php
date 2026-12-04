<?php

declare(strict_types=1);

namespace App\Modules\Mcp\Tools;

use App\Modules\Crm\ContactsController;
use App\Modules\Mcp\ToolKit as K;

final class CrmTools
{
    /** @return list<array<string, mixed>> */
    public static function tools(K $k): array
    {
        [$fields, $required] = $k->crudSchema(ContactsController::class);

        return [
            $k->tool('crm_search_contacts', 'Buscar contatos', 'Lista clientes, leads, fornecedores e parceiros do CRM, com busca por nome, documento, e-mail ou cidade.', 'crm',
                ['q' => K::str('Texto para buscar'), 'type' => K::enum('contact_type', 'Tipo de contato'), 'funnel_stage' => K::enum('funnel_stage', 'Etapa do funil'), 'owner_id' => K::int('Responsável (id do usuário)')] + K::paging(), [],
                function (array $a) use ($k) {
                    $where = [];
                    $params = [];
                    $k->search($where, $params, $a['q'] ?? null, ['c.name', 'c.trade_name', 'c.document', 'c.email', 'c.city']);
                    $k->filter($where, $params, $a, 'type', 'c.type', 'contact_type');
                    $k->filter($where, $params, $a, 'funnel_stage', 'c.funnel_stage', 'funnel_stage');
                    $k->filter($where, $params, $a, 'owner_id', 'c.owner_id');
                    $where[] = 'c.archived_at IS NULL';
                    return $k->page(
                        'SELECT c.id, c.type, c.name, c.trade_name, c.document, c.email, c.phone, c.city, c.state, c.funnel_stage,
                                c.expected_value, c.supplier_category, c.owner_id, u.name AS owner_name, c.source, c.updated_at
                         FROM contacts c LEFT JOIN users u ON u.id = c.owner_id' . K::where($where),
                        $params, 'c.name', $a
                    );
                }),

            $k->tool('crm_get_contact', 'Ver contato', 'Ficha completa de um contato: dados, histórico de interações, propostas, pedidos e faturas (e custos ligados, para quem vê o financeiro).', 'crm',
                ['id' => K::int('Id do contato')], ['id'],
                function (array $a) use ($k) {
                    $id = K::id($a);
                    $contact = $k->findOr404('SELECT c.*, u.name AS owner_name FROM contacts c LEFT JOIN users u ON u.id = c.owner_id WHERE c.id = ?', [$id]);
                    $contact['interactions'] = $k->db->all(
                        'SELECT i.id, i.kind, i.subject, i.body, i.occurred_at, u.name AS user_name FROM interactions i
                         LEFT JOIN users u ON u.id = i.user_id WHERE i.contact_id = ? ORDER BY i.occurred_at DESC LIMIT 50', [$id]
                    );
                    if ($k->moduleOn('sales')) {
                        $contact['proposals'] = $k->db->all('SELECT id, number, title, status, total, valid_until FROM proposals WHERE contact_id = ? ORDER BY id DESC LIMIT 30', [$id]);
                        $contact['orders'] = $k->db->all('SELECT id, number, title, status, total, order_date FROM orders WHERE contact_id = ? ORDER BY id DESC LIMIT 30', [$id]);
                        $contact['invoices'] = $k->db->all('SELECT id, number, status, amount, paid_amount, due_date FROM invoices WHERE contact_id = ? ORDER BY due_date DESC LIMIT 30', [$id]);
                    }
                    if ($k->moduleOn('finance') && $k->can('finance')) {
                        $contact['costs'] = $k->db->all(
                            'SELECT id, description, category, nature, amount, incurred_on FROM costs WHERE client_id = ? OR supplier_id = ? ORDER BY incurred_on DESC LIMIT 30',
                            [$id, $id]
                        );
                    }
                    return $contact;
                }),

            $k->tool('crm_pipeline', 'Funil comercial', 'Leads e clientes agrupados por etapa do funil, com valor potencial somado por etapa.', 'crm',
                [], [],
                function () use ($k) {
                    $rows = $k->db->all(
                        "SELECT c.id, c.name, c.type, c.funnel_stage, c.expected_value, u.name AS owner_name FROM contacts c
                         LEFT JOIN users u ON u.id = c.owner_id WHERE c.type IN ('lead', 'client') AND c.funnel_stage IS NOT NULL AND c.archived_at IS NULL ORDER BY c.updated_at DESC"
                    );
                    $stages = [];
                    foreach ($rows as $row) {
                        $s = $row['funnel_stage'];
                        $stages[$s] ??= ['stage' => $s, 'count' => 0, 'expected_value' => 0.0, 'contacts' => []];
                        $stages[$s]['count']++;
                        $stages[$s]['expected_value'] += (float) $row['expected_value'];
                        $stages[$s]['contacts'][] = $row;
                    }
                    return array_values($stages);
                }),

            $k->tool('crm_create_contact', 'Cadastrar contato', 'Cadastra cliente, lead, fornecedor ou parceiro. Com a integração com o CRM ligada, leads e clientes só podem ser criados no CRM.', 'crm',
                $fields, $required,
                fn (array $a) => $k->bridge('POST', '/crm/contacts', $a, 'contacts'), 'write'),

            $k->tool('crm_update_contact', 'Alterar contato', 'Altera um contato. Envie só os campos que mudam; os demais ficam como estão. Em contatos com source = crm (gerenciados no CRM), os dados cadastrais (tipo, nome, documento, contato, e-mail, telefone, site, endereço, etapa, origem e responsável) só mudam no CRM.', 'crm',
                ['id' => K::int('Id do contato')] + $fields, ['id'],
                function (array $a) use ($k) {
                    $id = K::id($a);
                    $row = $k->findOr404('SELECT * FROM contacts WHERE id = ?', [$id]);
                    return $k->bridge('POST', "/crm/contacts/$id", $k->mergeForm(ContactsController::class, $row, $a));
                }, 'write'),

            $k->tool('crm_delete_contact', 'Excluir contato', 'Exclui um contato sem vínculos (propostas, pedidos, faturas). Contatos gerenciados no CRM não são excluídos aqui.', 'crm',
                ['id' => K::int('Id do contato')], ['id'],
                fn (array $a) => $k->bridge('POST', '/crm/contacts/' . K::id($a) . '/delete'), 'delete'),

            $k->tool('crm_add_interaction', 'Registrar interação', 'Registra ligação, e-mail, reunião, nota etc. no histórico do contato.', 'crm',
                [
                    'contact_id' => K::int('Id do contato'),
                    'kind' => K::enum('interaction_kind', 'Tipo'),
                    'subject' => K::str('Assunto', 190),
                    'body' => K::str('Detalhes', 5000),
                    'occurred_at' => K::datetime('Quando aconteceu; padrão agora'),
                ], ['contact_id', 'kind', 'subject'],
                function (array $a) use ($k) {
                    $a['occurred_at'] ??= date('Y-m-d H:i');
                    return $k->bridge('POST', '/crm/contacts/' . K::id($a, 'contact_id') . '/interactions', $a, 'interactions');
                }, 'write'),

            $k->tool('crm_delete_interaction', 'Excluir interação', 'Exclui uma interação (sua, ou de qualquer pessoa se você for gestor).', 'crm',
                ['id' => K::int('Id da interação')], ['id'],
                fn (array $a) => $k->bridge('POST', '/crm/interactions/' . K::id($a) . '/delete'), 'delete'),

            $k->tool('crm_move_stage', 'Mover no funil', 'Move um lead ou cliente para outra etapa do funil. Ganho transforma o lead em cliente.', 'crm',
                ['id' => K::int('Id do contato'), 'stage' => K::enum('funnel_stage', 'Nova etapa')], ['id', 'stage'],
                fn (array $a) => $k->bridge('POST', '/crm/contacts/' . K::id($a) . '/stage', ['stage' => $a['stage'] ?? '']), 'write'),
        ];
    }
}
