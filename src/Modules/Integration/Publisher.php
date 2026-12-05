<?php

declare(strict_types=1);

namespace App\Modules\Integration;

use App\Core\Database;

/**
 * Turns local changes (Core\Hooks) into outbox events for the CRM (docs/integracao-crm.md, §7.3).
 * Runs inside the caller's transaction. Does nothing while the integration is switched off (§10).
 */
final class Publisher
{
    public function __construct(private readonly Database $db)
    {
    }

    /** @return array<string, callable> hook => listener, for Module::listeners() */
    public static function listeners(): array
    {
        return [
            'catalog.product.saved' => static fn (Database $db, int $id, ?array $before = null) => (new self($db))->productChanged($id),
            'catalog.stock.changed' => static fn (Database $db, int $id) => (new self($db))->productChanged($id, stockOnly: true),
            'catalog.product.deleted' => static fn (Database $db, array $row) => (new self($db))->productDeleted($row),
            'sales.order.changed' => static fn (Database $db, int $id) => (new self($db))->orderChanged($id),
            'sales.invoice.changed' => static fn (Database $db, int $id) => (new self($db))->invoiceChanged($id),
            'sales.payment.changed' => static fn (Database $db, array $payment, bool $reversed) => (new self($db))->paymentChanged($payment, $reversed),
        ];
    }

    /**
     * order.updated, only for clients linked to a CRM account. An order still being created
     * from a deal.won (its proposal already linked to the CRM quote) is announced by deal.accepted instead.
     */
    public function orderChanged(int $id): void
    {
        if (!$this->on()) {
            return;
        }
        $order = $this->db->find('orders', $id);
        $account = $order === null ? null : $this->account((int) $order['contact_id']);
        if ($account === null) {
            return;
        }
        $links = new Links($this->db);
        $opportunity = $links->remote('order', $id, 'opportunity');
        if ($opportunity === null && $order['proposal_id'] !== null && $links->remote('proposal', (int) $order['proposal_id'], 'quote') !== null) {
            return;
        }
        (new Outbox($this->db))->record('order.updated', 'order', $id, Representations::order($order, $account, $opportunity));
    }

    /** invoice.upserted, only for clients linked to a CRM account. */
    public function invoiceChanged(int $id): void
    {
        if (!$this->on()) {
            return;
        }
        $invoice = $this->db->find('invoices', $id);
        $account = $invoice === null ? null : $this->account((int) $invoice['contact_id']);
        if ($account !== null) {
            (new Outbox($this->db))->record('invoice.upserted', 'invoice', $id, Representations::invoice($invoice, $account));
        }
    }

    /**
     * payment.received (reversed: false) or its reversal (reversed: true, the payment was deleted),
     * only for clients linked to a CRM account.
     *
     * @param array<string, mixed> $payment payments row
     */
    public function paymentChanged(array $payment, bool $reversed): void
    {
        if (!$this->on()) {
            return;
        }
        $contactId = $this->db->value('SELECT contact_id FROM invoices WHERE id = ?', [$payment['invoice_id']]);
        if ($contactId !== null && $this->account((int) $contactId) !== null) {
            (new Outbox($this->db))->record('payment.received', 'payment', (int) $payment['id'], Representations::payment($payment, $reversed));
        }
    }

    /** CRM account id of a contact, or null when the contact is not linked to one (leads included). */
    private function account(int $contactId): ?string
    {
        return (new Links($this->db))->remote('contact', $contactId, 'account');
    }

    /**
     * Active product → product.upserted with the full representation; inactive → product.deactivated.
     * A stock movement on an inactive product publishes nothing (the CRM copy is already inactive).
     */
    public function productChanged(int $id, bool $stockOnly = false): void
    {
        if (!$this->on()) {
            return;
        }
        $row = $this->db->one('SELECT ' . Representations::PRODUCT_COLUMNS . ' FROM products WHERE id = ?', [$id]);
        if ($row === null) {
            return;
        }
        if ((int) $row['active'] === 1) {
            (new Outbox($this->db))->record('product.upserted', 'product', $id, Representations::product($row));
        } elseif (!$stockOnly) {
            (new Outbox($this->db))->record('product.deactivated', 'product', $id, ['id' => $id, 'sku' => (string) $row['sku']]);
        }
    }

    /** @param array<string, mixed> $row the deleted product */
    public function productDeleted(array $row): void
    {
        if (!$this->on()) {
            return;
        }
        (new Outbox($this->db))->record('product.deactivated', 'product', (int) $row['id'], ['id' => (int) $row['id'], 'sku' => (string) $row['sku']]);
    }

    private function on(): bool
    {
        return (new Settings($this->db))->enabled();
    }
}
