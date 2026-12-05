<?php

declare(strict_types=1);

namespace App\Modules\Sales;

use App\Core\Controller;
use App\Core\Database;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Support\Labels;
use RuntimeException;

final class ProposalsController extends Controller
{
    private const EDITABLE = ['draft', 'sent'];

    private function service(): SalesService
    {
        return new SalesService($this->db);
    }

    public function index(Request $request): Response
    {
        $where = [];
        $params = [];
        if (($q = $request->str('q')) !== '') {
            $where[] = '(' . $this->db->like('p.number') . ' OR ' . $this->db->like('p.title') . ' OR ' . $this->db->like('c.name') . ')';
            array_push($params, ...array_fill(0, 3, '%' . mb_strtolower($q) . '%'));
        }
        $status = $request->str('status');
        if (array_key_exists($status, Labels::GROUPS['proposal_status'])) {
            $where[] = 'p.status = ?';
            $params[] = $status;
        }
        $sql = 'SELECT p.*, c.name AS contact_name, u.name AS owner_name
                FROM proposals p JOIN contacts c ON c.id = p.contact_id LEFT JOIN users u ON u.id = p.owner_id'
            . ($where ? ' WHERE ' . implode(' AND ', $where) : '');

        $totals = $this->db->pairs("SELECT status, COALESCE(SUM(total), 0) FROM proposals WHERE status IN ('draft', 'sent', 'approved') GROUP BY status");

        return $this->view('sales/proposals/index', [
            'title' => 'Propostas',
            'page' => $this->db->paginate($sql, $params, 'p.id DESC', max(1, $request->int('page', 1))),
            'q' => $q,
            'status' => $status,
            'totals' => $totals,
        ]);
    }

    public function create(Request $request): Response
    {
        $contactId = $request->int('contact_id');
        return $this->form([
            'contact_id' => $contactId ?: null,
            'valid_until' => date('Y-m-d', strtotime('+15 days')),
            'discount' => '0',
            'terms' => 'Validade de 15 dias. Pagamento conforme cronograma de faturas. Valores sem impostos retidos.',
        ], [], null);
    }

    public function store(Request $request): Response
    {
        [$data, $items] = $this->validated($request, '/sales/proposals/create');
        $id = $this->db->transaction(function (Database $db) use ($data, $items): int {
            $now = $this->now();
            $id = $db->insert('proposals', $data + [
                'number' => 'tmp-' . bin2hex(random_bytes(6)),
                'status' => 'draft',
                'owner_id' => $this->auth->id(),
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $this->saveItems($id, $items, (string) $data['discount']);
            $db->update('proposals', ['number' => $this->service()->number('PROP', $id)], 'id = ?', [$id]);
            return $id;
        });
        $this->touchLead((int) $data['contact_id']);
        return $this->redirect("/sales/proposals/$id", 'Proposta criada como rascunho.');
    }

    public function show(Request $request, int $id): Response
    {
        $proposal = $this->db->one(
            'SELECT p.*, c.name AS contact_name, c.email AS contact_email, c.document AS contact_document, c.contact_person,
                    u.name AS owner_name, pr.code AS project_code, pr.name AS project_name
             FROM proposals p JOIN contacts c ON c.id = p.contact_id
             LEFT JOIN users u ON u.id = p.owner_id LEFT JOIN projects pr ON pr.id = p.project_id
             WHERE p.id = ?',
            [$id]
        ) ?? throw new HttpException(404);

        return $this->view('sales/proposals/show', [
            'title' => 'Proposta ' . $proposal['number'],
            'proposal' => $proposal,
            'items' => $this->db->all('SELECT * FROM proposal_items WHERE proposal_id = ? ORDER BY position', [$id]),
            'order' => $this->db->one('SELECT id, number FROM orders WHERE proposal_id = ?', [$id]),
            'editable' => in_array($proposal['status'], self::EDITABLE, true),
        ]);
    }

    public function edit(Request $request, int $id): Response
    {
        $proposal = $this->findOrFail('proposals', $id);
        $this->assertEditable($proposal);
        $items = $this->db->all('SELECT * FROM proposal_items WHERE proposal_id = ? ORDER BY position', [$id]);
        return $this->form($proposal, $items, $proposal);
    }

    public function update(Request $request, int $id): Response
    {
        $proposal = $this->findOrFail('proposals', $id);
        $this->assertEditable($proposal);
        [$data, $items] = $this->validated($request, "/sales/proposals/$id/edit");
        $this->db->transaction(function (Database $db) use ($id, $data, $items): void {
            $db->update('proposals', $data + ['updated_at' => $this->now()], 'id = ?', [$id]);
            $this->saveItems($id, $items, (string) $data['discount']);
        });
        return $this->redirect("/sales/proposals/$id", 'Proposta atualizada.');
    }

    public function status(Request $request, int $id): Response
    {
        $proposal = $this->findOrFail('proposals', $id);
        $target = $request->str('status');
        $allowed = [
            'draft' => ['sent'],
            'sent' => ['approved', 'rejected', 'draft'],
            'approved' => ['sent'],
            'rejected' => ['draft'],
        ];
        if (!in_array($target, $allowed[$proposal['status']] ?? [], true)) {
            return $this->redirect("/sales/proposals/$id", 'Esta mudança de status não é permitida.', 'danger');
        }
        $update = ['status' => $target, 'updated_at' => $this->now()];
        if ($target === 'sent') {
            $update['sent_at'] = $this->now();
        }
        if (in_array($target, ['approved', 'rejected'], true)) {
            $update['decided_at'] = $this->now();
        }
        $this->db->update('proposals', $update, 'id = ?', [$id]);

        // Keep the CRM funnel in step with the proposal.
        $stage = match ($target) {
            'sent' => 'proposal',
            'approved' => 'negotiation',
            'rejected' => 'lost',
            default => null,
        };
        if ($stage) {
            $this->db->update('contacts', ['funnel_stage' => $stage, 'updated_at' => $this->now()], "id = ? AND type = 'lead'", [$proposal['contact_id']]);
        }
        return $this->redirect("/sales/proposals/$id", 'Status alterado para ' . mb_strtolower(Labels::label('proposal_status', $target)) . '.');
    }

    public function convert(Request $request, int $id): Response
    {
        try {
            $orderId = $this->service()->convertProposal($id);
        } catch (RuntimeException $e) {
            return $this->redirect("/sales/proposals/$id", $e->getMessage(), 'danger');
        }
        return $this->redirect("/sales/orders/$orderId", 'Pedido criado a partir da proposta. O contato agora é cliente.');
    }

    public function destroy(Request $request, int $id): Response
    {
        $proposal = $this->findOrFail('proposals', $id);
        if (!in_array($proposal['status'], ['draft', 'rejected'], true)) {
            return $this->redirect("/sales/proposals/$id", 'Só rascunhos e propostas recusadas podem ser excluídos.', 'danger');
        }
        $this->db->delete('proposals', 'id = ?', [$id]);
        return $this->redirect('/sales/proposals', 'Proposta excluída.');
    }

    /** @param list<array<string, mixed>> $items */
    private function form(array $values, array $items, ?array $proposal): Response
    {
        if (has_old()) {
            $items = array_values(array_filter((array) old('items', []), 'is_array'));
        }
        return $this->view('sales/proposals/form', [
            'title' => $proposal ? 'Editar proposta ' . $proposal['number'] : 'Nova proposta',
            'values' => $values,
            'items' => $items ?: [['kind' => 'license', 'quantity' => '1']],
            'proposal' => $proposal,
            'contacts' => $this->db->pairs("SELECT id, name FROM contacts WHERE type IN ('lead', 'client') AND archived_at IS NULL ORDER BY name"),
            'projects' => $this->projectOptions(),
            'products' => $this->app->modules->enabled('catalog')
                ? $this->db->all('SELECT id, sku, name, price, type FROM products WHERE active = 1 ORDER BY name')
                : [],
        ]);
    }

    /** @return array{0: array<string, mixed>, 1: list<array<string, mixed>>} */
    private function validated(Request $request, string $backTo): array
    {
        $data = $this->validate($request, [
            'contact_id' => 'required|int',
            'project_id' => 'int',
            'title' => 'required|max:190',
            'valid_until' => 'date',
            'discount' => 'money|min:0',
            'scope' => 'max:10000',
            'terms' => 'max:5000',
        ], [
            'contact_id' => 'Cliente ou lead', 'project_id' => 'Projeto', 'title' => 'Título',
            'valid_until' => 'Validade', 'discount' => 'Desconto', 'scope' => 'Escopo', 'terms' => 'Condições',
        ], $backTo);

        $errors = [];
        if (!$this->db->value("SELECT id FROM contacts WHERE id = ? AND type IN ('lead', 'client')", [$data['contact_id']])) {
            $errors['contact_id'] = 'Escolha um cliente ou lead.';
        }
        if ($data['project_id'] && !$this->db->value('SELECT id FROM projects WHERE id = ?', [$data['project_id']])) {
            $errors['project_id'] = 'Projeto não encontrado.';
        }
        $parsed = $this->service()->parseItems($request->array('items'));
        $errors += $parsed['errors'];
        $subtotal = array_sum(array_map(static fn ($i) => (float) $i['total'], $parsed['items']));
        $data['discount'] ??= '0';
        if ((float) $data['discount'] > $subtotal) {
            $errors['discount'] = 'O desconto não pode ser maior que o subtotal.';
        }
        if ($errors) {
            $this->fail($errors, $backTo, $errors['items'] ?? reset($errors) ?: 'Revise os campos destacados.');
        }
        return [$data, $parsed['items']];
    }

    /** @param list<array<string, mixed>> $items */
    private function saveItems(int $id, array $items, string $discount): void
    {
        $subtotal = $this->service()->replaceItems('proposal_items', 'proposal_id', $id, $items);
        $this->db->update('proposals', [
            'subtotal' => number_format($subtotal, 2, '.', ''),
            'discount' => number_format((float) $discount, 2, '.', ''),
            'total' => number_format($subtotal - (float) $discount, 2, '.', ''),
        ], 'id = ?', [$id]);
    }

    private function assertEditable(array $proposal): void
    {
        if (!in_array($proposal['status'], self::EDITABLE, true)) {
            throw new HttpException(403, 'Propostas aprovadas, recusadas ou convertidas não podem ser editadas.');
        }
    }

    private function touchLead(int $contactId): void
    {
        $this->db->update(
            'contacts',
            ['funnel_stage' => 'proposal', 'updated_at' => $this->now()],
            "id = ? AND type = 'lead' AND funnel_stage IN ('new', 'qualified')",
            [$contactId]
        );
    }
}
