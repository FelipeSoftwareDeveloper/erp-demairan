<?php

declare(strict_types=1);

namespace App\Modules\Sales;

use App\Core\Database;
use App\Support\Labels;
use RuntimeException;

/** Business rules for proposals, orders, invoices and payments. */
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
            $db->update('contacts', ['type' => 'client', 'funnel_stage' => 'won', 'updated_at' => $now], "id = ? AND type IN ('lead', 'client')", [$proposal['contact_id']]);
            return $orderId;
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
            $this->refreshInvoice($id);
            return $id;
        });
    }

    /** Recomputes paid amount and status from the payments. */
    public function refreshInvoice(int $invoiceId): void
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
        $this->db->update('invoices', [
            'paid_amount' => number_format($paid, 2, '.', ''),
            'status' => $status,
            'updated_at' => date('Y-m-d H:i:s'),
        ], 'id = ?', [$invoiceId]);
    }

    /** Flags open invoices past their due date. Cheap enough to run on every list/dashboard view. */
    public function refreshOverdue(): void
    {
        $this->db->run(
            "UPDATE invoices SET status = 'overdue' WHERE status IN ('pending', 'partial') AND due_date < ?",
            [date('Y-m-d')]
        );
    }
}
