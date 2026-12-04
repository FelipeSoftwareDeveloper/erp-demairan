<?php

declare(strict_types=1);

namespace App\Modules\Crm;

use App\Core\CrudController;
use App\Core\Hooks;
use App\Core\HttpException;
use App\Core\Request;
use DomainException;
use App\Core\Response;
use App\Support\Labels;

final class ContactsController extends CrudController
{
    /**
     * Fields the CRM owns on contacts with source = 'crm' (docs/integracao-crm.md §2):
     * read-only here, written only by the integration.
     */
    public const CRM_FIELDS = [
        'type', 'name', 'document', 'contact_person', 'email', 'phone', 'website',
        'address', 'city', 'state', 'postal_code', 'country', 'funnel_stage', 'lead_source', 'owner_id',
    ];

    public const CRM_MANAGED = 'Gerenciado no CRM: altere este dado no CRM.';

    protected function table(): string
    {
        return 'contacts';
    }

    protected function basePath(): string
    {
        return '/crm/contacts';
    }

    protected function titles(): array
    {
        return ['Contatos', 'Contato'];
    }

    protected function description(): string
    {
        return 'Clientes, leads, fornecedores (nuvem, APIs, licenças, serviços) e parceiros em um só lugar.';
    }

    protected function fields(): array
    {
        return [
            ['name' => 'type', 'label' => 'Tipo', 'type' => 'select', 'required' => true, 'options' => Labels::options('contact_type'), 'default' => 'lead'],
            ['name' => 'name', 'label' => 'Razão social ou nome', 'required' => true, 'rules' => 'max:150'],
            ['name' => 'trade_name', 'label' => 'Nome fantasia', 'rules' => 'max:150'],
            ['name' => 'document', 'label' => 'CNPJ / CPF', 'rules' => 'max:30'],
            ['name' => 'contact_person', 'label' => 'Pessoa de contato', 'rules' => 'max:150'],
            ['name' => 'email', 'label' => 'E-mail', 'type' => 'email'],
            ['name' => 'phone', 'label' => 'Telefone', 'type' => 'tel', 'rules' => 'max:40'],
            ['name' => 'website', 'label' => 'Site', 'type' => 'url'],
            ['name' => 'address', 'label' => 'Endereço', 'rules' => 'max:255'],
            ['name' => 'city', 'label' => 'Cidade', 'rules' => 'max:100'],
            ['name' => 'state', 'label' => 'UF', 'rules' => 'max:2', 'placeholder' => 'SP'],
            ['name' => 'postal_code', 'label' => 'CEP', 'rules' => 'max:20'],
            ['name' => 'country', 'label' => 'País', 'rules' => 'max:60'],
            ['name' => 'funnel_stage', 'label' => 'Etapa do funil', 'type' => 'select', 'options' => Labels::options('funnel_stage'),
                'help' => 'Para leads e clientes.', 'show_if' => 'type:lead,client'],
            ['name' => 'lead_source', 'label' => 'Origem', 'type' => 'select', 'options' => Labels::options('lead_source'), 'show_if' => 'type:lead,client,partner'],
            ['name' => 'expected_value', 'label' => 'Valor potencial', 'type' => 'money', 'show_if' => 'type:lead,client'],
            ['name' => 'supplier_category', 'label' => 'Categoria do fornecedor', 'type' => 'select', 'options' => Labels::options('supplier_category'), 'show_if' => 'type:supplier'],
            ['name' => 'owner_id', 'label' => 'Responsável', 'type' => 'select', 'options' => fn () => $this->db->pairs('SELECT id, name FROM users WHERE active = 1 ORDER BY name')],
            ['name' => 'notes', 'label' => 'Observações', 'type' => 'textarea', 'span' => 'full'],
        ];
    }

    protected function columns(): array
    {
        return [
            'name' => ['Nome', 'link'],
            'type' => ['Tipo', 'badge:contact_type'],
            'source' => ['Origem', 'badge:contact_source'],
            'funnel_stage' => ['Etapa', 'badge:funnel_stage'],
            'contact_person' => ['Contato'],
            'email' => ['E-mail'],
            'city' => ['Cidade'],
            'owner_name' => ['Responsável'],
        ];
    }

    protected function listSql(): string
    {
        return 'SELECT t.*, u.name AS owner_name FROM contacts t LEFT JOIN users u ON u.id = t.owner_id';
    }

    protected function searchColumns(): array
    {
        return ['t.name', 't.trade_name', 't.email', 't.document', 't.contact_person', 't.city'];
    }

    protected function filters(): array
    {
        return [
            'type' => ['label' => 'Tipo', 'column' => 't.type', 'options' => Labels::options('contact_type')],
            'funnel_stage' => ['label' => 'Etapa', 'column' => 't.funnel_stage', 'options' => Labels::options('funnel_stage')],
            'supplier_category' => ['label' => 'Fornecedor', 'column' => 't.supplier_category', 'options' => Labels::options('supplier_category')],
        ];
    }

    protected function orderBy(): string
    {
        return 't.name';
    }

    protected function rowUrl(array $row): string
    {
        return '/crm/contacts/' . $row['id'];
    }

    protected function afterSaveUrl(int $id): string
    {
        return '/crm/contacts/' . $id;
    }

    protected function lockedFields(array $row): array
    {
        return ($row['source'] ?? null) === 'crm' ? self::CRM_FIELDS : [];
    }

    protected function lockedMessage(): string
    {
        return self::CRM_MANAGED;
    }

    protected function formNotice(array $row): ?string
    {
        if (($row['source'] ?? null) !== 'crm') {
            return null;
        }
        return 'Este contato é gerenciado no CRM. Os dados cadastrais vêm de lá e ficam bloqueados aqui; '
            . 'você pode editar nome fantasia, valor potencial e observações.'
            . ($row['archived_at'] ? ' Ele foi excluído no CRM e está arquivado.' : '');
    }

    protected function resolvedFields(?array $row = null): array
    {
        return array_map(static function (array $field): array {
            if ($field['locked']) {
                $field['locked_help'] = 'Gerenciado no CRM.';
            }
            return $field;
        }, parent::resolvedFields($row));
    }

    /** Archived contacts (deleted in the CRM) stay out of the list unless ?archived=1. */
    protected function listScope(Request $request): ?string
    {
        return $request->str('archived') === '1' ? 't.archived_at IS NOT NULL' : 't.archived_at IS NULL';
    }

    protected function listToggles(Request $request): array
    {
        return ['archived' => ['Ver arquivados', $request->str('archived') === '1']];
    }

    protected function deleteBlocker(array $row): ?string
    {
        return ($row['source'] ?? null) === 'crm'
            ? 'Este contato é gerenciado no CRM. Exclua no CRM: aqui ele será arquivado, preservando pedidos e faturas.'
            : null;
    }

    protected function beforeSave(array $data, ?array $existing, Request $request): array
    {
        // With the CRM integration on, leads and clients are born in the CRM (§2). The integration module
        // answers through this hook; suppliers and partners stay free.
        $becomesSales = in_array($data['type'], ['lead', 'client'], true)
            && ($existing === null || !in_array($existing['type'], ['lead', 'client'], true));
        if ($becomesSales) {
            try {
                Hooks::fire('crm.contact.creating', $this->db, $data);
            } catch (DomainException $e) {
                $this->fail(['type' => $e->getMessage()], $existing ? "/crm/contacts/{$existing['id']}/edit" : '/crm/contacts/create', $e->getMessage());
            }
        }
        if (!in_array($data['type'], ['lead', 'client'], true)) {
            $data['funnel_stage'] = null;
            $data['expected_value'] = null;
        } elseif ($data['funnel_stage'] === null) {
            $data['funnel_stage'] = $data['type'] === 'client' ? 'won' : 'new';
        }
        if ($data['type'] !== 'supplier') {
            $data['supplier_category'] = null;
        }
        if ($data['state'] !== null) {
            $data['state'] = mb_strtoupper($data['state']);
        }
        return $data;
    }

    public function show(Request $request, int $id): Response
    {
        $contact = $this->db->one(
            'SELECT c.*, u.name AS owner_name FROM contacts c LEFT JOIN users u ON u.id = c.owner_id WHERE c.id = ?',
            [$id]
        ) ?? throw new HttpException(404);

        $modules = $this->app->modules;
        $data = [
            'title' => $contact['trade_name'] ?: $contact['name'],
            'contact' => $contact,
            'interactions' => $this->db->all(
                'SELECT i.*, u.name AS user_name FROM interactions i LEFT JOIN users u ON u.id = i.user_id
                 WHERE i.contact_id = ? ORDER BY i.occurred_at DESC',
                [$id]
            ),
        ];
        if ($modules->enabled('sales')) {
            $data['proposals'] = $this->db->all('SELECT id, number, title, status, total, created_at FROM proposals WHERE contact_id = ? ORDER BY id DESC', [$id]);
            $data['orders'] = $this->db->all('SELECT id, number, title, status, total, order_date FROM orders WHERE contact_id = ? ORDER BY id DESC', [$id]);
            $data['invoices'] = $this->db->all('SELECT id, number, status, amount, paid_amount, due_date FROM invoices WHERE contact_id = ? ORDER BY due_date DESC', [$id]);
        }
        if ($modules->enabled('finance') && $this->auth->can('finance')) {
            $data['costs'] = $this->db->all(
                'SELECT id, description, category, amount, incurred_on FROM costs WHERE supplier_id = ? OR client_id = ? ORDER BY incurred_on DESC LIMIT 15',
                [$id, $id]
            );
            $data['costTotal'] = (float) $this->db->value('SELECT COALESCE(SUM(amount), 0) FROM costs WHERE supplier_id = ? OR client_id = ?', [$id, $id]);
            $data['projects'] = $this->db->all('SELECT id, code, name, status FROM projects WHERE client_id = ? ORDER BY code', [$id]);
        }
        return $this->view('crm/show', $data);
    }

    public function addInteraction(Request $request, int $id): Response
    {
        $this->findOrFail('contacts', $id);
        $data = $this->validate($request, [
            'kind' => 'required|' . Labels::in('interaction_kind'),
            'subject' => 'required|max:190',
            'body' => 'max:5000',
            'occurred_at' => 'required|datetime',
        ], ['kind' => 'Tipo', 'subject' => 'Assunto', 'body' => 'Detalhes', 'occurred_at' => 'Data e hora'], "/crm/contacts/$id#interactions");

        $this->db->insert('interactions', $data + [
            'contact_id' => $id,
            'user_id' => $this->auth->id(),
            'created_at' => $this->now(),
        ]);
        $this->db->update('contacts', ['updated_at' => $this->now()], 'id = ?', [$id]);
        return $this->redirect("/crm/contacts/$id#interactions", 'Interação registrada.');
    }

    public function deleteInteraction(Request $request, int $id): Response
    {
        $interaction = $this->findOrFail('interactions', $id);
        if ((int) $interaction['user_id'] !== $this->auth->id() && !$this->auth->can('manage')) {
            throw new HttpException(403);
        }
        $this->db->delete('interactions', 'id = ?', [$id]);
        return $this->redirect('/crm/contacts/' . $interaction['contact_id'] . '#interactions', 'Interação excluída.');
    }

    public function moveStage(Request $request, int $id): Response
    {
        $contact = $this->findOrFail('contacts', $id);
        $stage = $request->str('stage');
        if (!array_key_exists($stage, Labels::GROUPS['funnel_stage']) || !in_array($contact['type'], ['lead', 'client'], true)) {
            return $this->redirect('/crm/pipeline', 'Etapa inválida.', 'danger');
        }
        if (($contact['source'] ?? null) === 'crm') {
            return $this->redirect($request->str('back') === 'contact' ? "/crm/contacts/$id" : '/crm/pipeline', 'A etapa do funil deste contato é gerenciada no CRM: altere no CRM.', 'danger');
        }
        $update = ['funnel_stage' => $stage, 'updated_at' => $this->now()];
        if ($stage === 'won') {
            $update['type'] = 'client';
        }
        $this->db->update('contacts', $update, 'id = ?', [$id]);
        $back = $request->str('back') === 'contact' ? "/crm/contacts/$id" : '/crm/pipeline';
        return $this->redirect($back, sprintf('%s movido para %s.', $contact['name'], Labels::label('funnel_stage', $stage)));
    }

    public function pipeline(Request $request): Response
    {
        $rows = $this->db->all(
            "SELECT c.id, c.name, c.trade_name, c.type, c.funnel_stage, c.expected_value, c.source, c.updated_at, u.name AS owner_name
             FROM contacts c LEFT JOIN users u ON u.id = c.owner_id
             WHERE c.type IN ('lead', 'client') AND c.funnel_stage IS NOT NULL AND c.archived_at IS NULL
             ORDER BY c.updated_at DESC"
        );
        $columns = [];
        foreach (array_keys(Labels::GROUPS['funnel_stage']) as $stage) {
            $columns[$stage] = ['items' => [], 'total' => 0.0];
        }
        foreach ($rows as $row) {
            // Clients already won stay out of the board unless they are in a new negotiation.
            if ($row['type'] === 'client' && $row['funnel_stage'] === 'won') {
                $wonAt = strtotime((string) $row['updated_at']);
                if ($wonAt < strtotime('-90 days')) {
                    continue;
                }
            }
            $columns[$row['funnel_stage']]['items'][] = $row;
            $columns[$row['funnel_stage']]['total'] += (float) $row['expected_value'];
        }
        return $this->view('crm/pipeline', ['title' => 'Funil comercial', 'columns' => $columns]);
    }
}
