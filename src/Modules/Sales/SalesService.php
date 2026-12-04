<?php

declare(strict_types=1);

namespace App\Modules\Sales;

use App\Core\Database;
use App\Core\Hooks;
use App\Support\Labels;
use RuntimeException;

/**
 * Business rules for proposals, orders, invoices and payments. Every change runs in a transaction
 * and fires a hook inside it (listeners, such as the CRM integration, write in the same transaction):
 *  - sales.order.changed   (Database $db, int $orderId)       order created, status changed
 *  - sales.invoice.changed (Database $db, int $invoiceId)     invoice created, paid, partial, overdue or cancelled
 *  - sales.payment.changed (Database $db, array $payment, bool $reversed)  payment recorded or deleted (reversal)
 */
final class SalesService
{
    public function __construct(private readonly Database $db)
    {
    }

    /** Human number like PROP-2026-0007, unique because it carries the row id. */
    public function number(string $prefix, int $id, ?string $date = null): string
    {
        return sprintf('%s-%s-%04d', $prefix, date('Y', strtotime($date ?? 'now')), $id);
    }

    /**
     * Normalizes and validates line items from a form.
     *
     * @param array<mixed> $rows
     * @return array{items: list<array<string, mixed>>, errors: array<string, string>}
     */
    public function parseItems(array $rows): array
    {
        $items = [];
        $errors = [];
        $kinds = array_keys(Labels::GROUPS['item_kind']);
        $position = 0;

        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $description = trim((string) ($row['description'] ?? ''));
            $quantityRaw = trim((string) ($row['quantity'] ?? ''));
            $priceRaw = trim((string) ($row['unit_price'] ?? ''));
            if ($description === '' && $priceRaw === '' && empty($row['product_id'])) {
                continue; // blank row
            }
            $line = $position + 1;
            $quantity = parse_decimal($quantityRaw === '' ? '1' : $quantityRaw);
            $price = parse_decimal($priceRaw === '' ? '0' : $priceRaw);
            $kind = in_array($row['kind'] ?? '', $kinds, true) ? $row['kind'] : 'other';
            $productId = ctype_digit((string) ($row['product_id'] ?? '')) ? (int) $row['product_id'] : null;

            if ($description === '') {
                $errors["items.$position"] = "Linha $line: descreva o item.";
            } elseif (mb_strlen($description) > 255) {
                $errors["items.$position"] = "Linha $line: a descrição passou de 255 caracteres.";
            } elseif ($quantity === null || (float) $quantity <= 0) {
                $errors["items.$position"] = "Linha $line: a quantidade deve ser maior que zero.";
            } elseif ($price === null || (float) $price < 0) {
                $errors["items.$position"] = "Linha $line: informe um preço válido.";
            }
            if ($productId !== null && !$this->db->value('SELECT id FROM products WHERE id = ?', [$productId])) {
                $productId = null;
            }

            $items[] = [
                'product_id' => $productId,
                'kind' => $kind,
                'description' => $description,
                'quantity' => $quantity ?? '0',
                'unit_price' => $price ?? '0',
                'total' => number_format((float) $quantity * (float) $price, 2, '.', ''),
                'position' => $position++,
            ];
        }

        if ($items === [] && $errors === []) {
            $errors['items'] = 'Adicione pelo menos um item.';
        }
        return ['items' => $items, 'errors' => $errors];
    }

    /**
     * Replaces the items of a proposal or order and returns the subtotal.
     *
     * @param 'proposal_items'|'order_items' $table
     * @param list<array<string, mixed>> $items
     */
    public function replaceItems(string $table, string $foreignKey, int $parentId, array $items): float
    {
        $this->db->delete($table, "$foreignKey = ?", [$parentId]);
        $subtotal = 0.0;
        foreach ($items as $item) {
            $this->db->insert($table, [$foreignKey => $parentId] + $item);
            $subtotal += (float) $item['total'];
        }
        return round($subtotal, 2);
    }

    /** Turns an approved proposal into an order and marks the contact as a won client. */
    public function convertProposal(int $proposalId): int
    {
        return $this->db->transaction(function (Database $db) use ($proposalId): int {
            $proposal = $db->find('proposals', $proposalId) ?? throw new RuntimeException('Proposta não encontrada.');
            if ($proposal['status'] !== 'approved') {
                throw new RuntimeException('Só propostas aprovadas viram pedido.');
            }
            $now = date('Y-m-d H:i:s');
            $orderId = $db->insert('orders', [
                'number' => 'tmp-' . bin2hex(random_bytes(6)),
                'proposal_id' => $proposalId,
                'contact_id' => $proposal['contact_id'],
                'project_id' => $proposal['project_id'],
                'title' => $proposal['title'],
                'status' => 'open',
                'order_date' => date('Y-m-d'),
                'total' => $proposal['total'],
                'notes' => "Gerado a partir da proposta {$proposal['number']}.",
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $db->update('orders', ['number' => $this->number('PED', $orderId)], 'id = ?', [$orderId]);

            $items = $db->all('SELECT product_id, kind, description, quantity, unit_price, total, position FROM proposal_items WHERE proposal_id = ? ORDER BY position', [$proposalId]);
            $this->replaceItems('order_items', 'order_id', $orderId, $items);

            // A discount on the proposal becomes a negative line so the order total matches.
            if ((float) $proposal['discount'] > 0) {
                $db->insert('order_items', [
                    'order_id' => $orderId,
                    'product_id' => null,
                    'kind' => 'other',
                    'description' => 'Desconto comercial',
                    'quantity' => '1',
                    'unit_price' => '-' . $proposal['discount'],
                    'total' => '-' . $proposal['discount'],
                    'position' => count($items),
                ]);
            }

            $db->update('proposals', ['status' => 'converted', 'updated_at' => $now], 'id = ?', [$proposalId]);
            // Contacts managed by the CRM get their type and stage from the CRM, not from here.
            $db->update('contacts', ['type' => 'client', 'funnel_stage' => 'won', 'updated_at' => $now], "id = ? AND type IN ('lead', 'client') AND (source IS NULL OR source <> 'crm')", [$proposal['contact_id']]);
            Hooks::fire('sales.order.changed', $db, $orderId);
            return $orderId;
        });
    }

    /** Allowed order status changes: from => list of targets. */
    public const ORDER_TRANSITIONS = [
        'open' => ['in_progress', 'cancelled'],
        'in_progress' => ['delivered', 'cancelled', 'open'],
        'delivered' => ['in_progress'],
        'cancelled' => ['open'],
    ];

    /**
     * Changes an order status. Cancelling needs no payment received and cancels its unpaid invoices.
     *
     * @throws RuntimeException with a message for the user when the change is not allowed
     */
    public function changeOrderStatus(int $orderId, string $target): void
    {
        $this->db->transaction(function (Database $db) use ($orderId, $target): void {
            $order = $db->find('orders', $orderId) ?? throw new RuntimeException('Pedido não encontrado.');
            if (!in_array($target, self::ORDER_TRANSITIONS[$order['status']] ?? [], true)) {
                throw new RuntimeException('Esta mudança de status não é permitida.');
            }
            $now = date('Y-m-d H:i:s');
            if ($target === 'cancelled') {
                $paid = (float) $db->value("SELECT COALESCE(SUM(paid_amount), 0) FROM invoices WHERE order_id = ? AND status <> 'cancelled'", [$orderId]);
                if ($paid > 0) {
                    throw new RuntimeException('Há pagamentos recebidos neste pedido. Estorne-os antes de cancelar.');
                }
                $open = $db->all("SELECT id FROM invoices WHERE order_id = ? AND status NOT IN ('paid', 'cancelled')", [$orderId]);
                foreach ($open as $invoice) {
                    $db->update('invoices', ['status' => 'cancelled', 'updated_at' => $now], 'id = ?', [$invoice['id']]);
                    Hooks::fire('sales.invoice.changed', $db, (int) $invoice['id']);
                }
            }
            $db->update('orders', ['status' => $target, 'updated_at' => $now], 'id = ?', [$orderId]);
            Hooks::fire('sales.order.changed', $db, $orderId);
        });
    }

    /** Amount of an order not yet covered by non-cancelled invoices. */
    public function uninvoiced(array $order): float
    {
        $invoiced = (float) $this->db->value(
            "SELECT COALESCE(SUM(amount), 0) FROM invoices WHERE order_id = ? AND status <> 'cancelled'",
            [$order['id']]
        );
        return round((float) $order['total'] - $invoiced, 2);
    }

    /** @param array{amount: string, issue_date: string, due_date: string, description: ?string, notes: ?string} $data */
    public function createInvoice(array $order, array $data): int
    {
        return $this->db->transaction(function (Database $db) use ($order, $data): int {
            $remaining = $this->uninvoiced($order);
            if ((float) $data['amount'] > $remaining + 0.001) {
                throw new RuntimeException('O valor passa do saldo a faturar do pedido (' . money($remaining) . ').');
            }
            $now = date('Y-m-d H:i:s');
            $id = $db->insert('invoices', [
                'number' => 'tmp-' . bin2hex(random_bytes(6)),
                'order_id' => $order['id'],
                'contact_id' => $order['contact_id'],
                'description' => $data['description'] ?: $order['title'],
                'issue_date' => $data['issue_date'],
                'due_date' => $data['due_date'],
                'amount' => $data['amount'],
                'paid_amount' => '0',
                'status' => 'pending',
                'notes' => $data['notes'],
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $db->update('invoices', ['number' => $this->number('FAT', $id, $data['issue_date'])], 'id = ?', [$id]);
            $this->refreshInvoice($id, created: true);
            return $id;
        });
    }

    /**
     * Recomputes paid amount and status from the payments. Writes (and fires the hook) only when
     * something changed, so calling it on every invoice view stays free.
     */
    public function refreshInvoice(int $invoiceId, bool $created = false): void
    {
        $invoice = $this->db->find('invoices', $invoiceId);
        if ($invoice === null || $invoice['status'] === 'cancelled') {
            return;
        }
        $paid = round((float) $this->db->value('SELECT COALESCE(SUM(amount), 0) FROM payments WHERE invoice_id = ?', [$invoiceId]), 2);
        $amount = (float) $invoice['amount'];

        $status = match (true) {
            $paid >= $amount - 0.001 => 'paid',
            $invoice['due_date'] < date('Y-m-d') => 'overdue',
            $paid > 0 => 'partial',
            default => 'pending',
        };
        $paidText = number_format($paid, 2, '.', '');
        $changed = $status !== $invoice['status'] || abs($paid - (float) $invoice['paid_amount']) > 0.001;
        if (!$changed && !$created) {
            return;
        }
        $this->db->update('invoices', [
            'paid_amount' => $paidText,
            'status' => $status,
            'updated_at' => date('Y-m-d H:i:s'),
        ], 'id = ?', [$invoiceId]);
        Hooks::fire('sales.invoice.changed', $this->db, $invoiceId);
    }

    /**
     * Records a payment and updates the invoice.
     *
     * @param array{amount: string, paid_at: string, method: string, reference?: ?string, notes?: ?string} $data
     * @throws RuntimeException when the invoice takes no payment or the amount passes the open balance
     */
    public function addPayment(int $invoiceId, array $data, ?int $userId): int
    {
        return $this->db->transaction(function (Database $db) use ($invoiceId, $data, $userId): int {
            $invoice = $db->find('invoices', $invoiceId) ?? throw new RuntimeException('Fatura não encontrada.');
            if (in_array($invoice['status'], ['paid', 'cancelled'], true)) {
                throw new RuntimeException('Esta fatura não aceita novos pagamentos.');
            }
            $balance = round((float) $invoice['amount'] - (float) $invoice['paid_amount'], 2);
            if ((float) $data['amount'] > $balance + 0.001) {
                throw new RuntimeException('O valor passa do saldo em aberto (' . money($balance) . ').');
            }
            $id = $db->insert('payments', [
                'invoice_id' => $invoiceId,
                'amount' => $data['amount'],
                'paid_at' => $data['paid_at'],
                'method' => $data['method'],
                'reference' => $data['reference'] ?? null,
                'notes' => $data['notes'] ?? null,
                'user_id' => $userId,
                'created_at' => date('Y-m-d H:i:s'),
            ]);
            Hooks::fire('sales.payment.changed', $db, $db->find('payments', $id), false);
            $this->refreshInvoice($invoiceId);
            return $id;
        });
    }

    /** Reverses a payment: deletes it and updates the invoice. Returns the invoice id. */
    public function deletePayment(int $paymentId): int
    {
        return $this->db->transaction(function (Database $db) use ($paymentId): int {
            $payment = $db->find('payments', $paymentId) ?? throw new RuntimeException('Pagamento não encontrado.');
            $db->delete('payments', 'id = ?', [$paymentId]);
            Hooks::fire('sales.payment.changed', $db, $payment, true);
            $this->refreshInvoice((int) $payment['invoice_id']);
            return (int) $payment['invoice_id'];
        });
    }

    /** @throws RuntimeException when the invoice has payments (reverse them first) */
    public function cancelInvoice(int $invoiceId): void
    {
        $this->db->transaction(function (Database $db) use ($invoiceId): void {
            $invoice = $db->find('invoices', $invoiceId) ?? throw new RuntimeException('Fatura não encontrada.');
            if ($invoice['status'] === 'cancelled') {
                return;
            }
            if ((float) $invoice['paid_amount'] > 0) {
                throw new RuntimeException('Estorne os pagamentos antes de cancelar a fatura.');
            }
            $db->update('invoices', ['status' => 'cancelled', 'updated_at' => date('Y-m-d H:i:s')], 'id = ?', [$invoiceId]);
            Hooks::fire('sales.invoice.changed', $db, $invoiceId);
        });
    }

    /**
     * Flags open invoices past their due date, one by one so each change fires its hook.
     * Cheap when nothing is late: one indexed SELECT. Runs on list/dashboard views and in the worker.
     */
    public function refreshOverdue(): void
    {
        $late = $this->db->all(
            "SELECT id FROM invoices WHERE status IN ('pending', 'partial') AND due_date < ?",
            [date('Y-m-d')]
        );
        if ($late === []) {
            return;
        }
        $this->db->transaction(function (Database $db) use ($late): void {
            $now = date('Y-m-d H:i:s');
            foreach ($late as $invoice) {
                $db->update('invoices', ['status' => 'overdue', 'updated_at' => $now], "id = ? AND status IN ('pending', 'partial')", [$invoice['id']]);
                Hooks::fire('sales.invoice.changed', $db, (int) $invoice['id']);
            }
        });
    }
}
