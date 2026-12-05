<?php

declare(strict_types=1);

namespace App\Modules\Integration\Handlers;

use App\Core\Database;
use App\Modules\Catalog\StockService;
use App\Modules\Integration\Links;
use App\Modules\Integration\Outbox;
use App\Modules\Integration\Representations;
use App\Modules\Sales\SalesService;

/**
 * deal.won → client, accepted proposal and order; deal.reopened (docs/integracao-crm.md §7.4).
 * Runs inside the inbox transaction: either everything is created and deal.accepted is queued,
 * or nothing is created and deal.rejected is queued.
 */
final class DealHandler
{
    /** Product type → kind of the proposal/order line. */
    private const ITEM_KIND = [
        'software' => 'license',
        'module' => 'license',
        'saas_plan' => 'subscription',
        'service' => 'implementation',
        'item' => 'other',
    ];

    public function __construct(private readonly Database $db, private readonly Links $links)
    {
    }

    /**
     * @param array<string, mixed> $data
     */
    public function won(array $data, string $entityId, string $occurredAt, int|string|null $force = null): Outcome
    {
        $opportunity = is_array($data['opportunity'] ?? null) ? $data['opportunity'] : throw new InvalidEventData('deal.won sem opportunity.');
        $account = is_array($data['account'] ?? null) ? $data['account'] : throw new InvalidEventData('deal.won sem account.');
        $opportunityId = AccountHandler::accountId($opportunity['id'] ?? null);
        if ($opportunityId !== $entityId) {
            throw new InvalidEventData('O id da oportunidade não confere com o da entidade do evento.');
        }

        // Rule 6: one order per opportunity. A repeated deal.won confirms the order that already exists.
        $existingOrder = $this->links->local('opportunity', $opportunityId, 'order');
        if ($existingOrder !== null) {
            $order = $this->db->find('orders', $existingOrder);
            if ($order !== null && $order['status'] !== 'cancelled') {
                $this->accepted($opportunityId, (int) $order['contact_id'], $order);
                return Outcome::processed('Pedido já existente: ' . $order['number']);
            }
        }

        $quote = is_array($data['quote'] ?? null) ? $data['quote'] : null;
        $items = $quote !== null && is_array($quote['items'] ?? null) ? array_values($quote['items']) : [];

        // Rule 3 first: an invalid item means nothing is created, not even the client.
        $errors = [];
        if (($opportunity['currency'] ?? 'BRL') !== 'BRL') {
            $errors[] = ['code' => 'unsupported_currency', 'message' => 'O ERP só fatura em BRL.'];
        }
        $lines = [];
        foreach ($items as $index => $item) {
            [$line, $error] = $this->checkItem($item, $index);
            if ($error !== null) {
                $errors[] = $error;
            } else {
                $lines[] = $line;
            }
        }
        $totals = $quote !== null && $items !== [] ? $this->quoteTotals($quote) : null;
        if ($items !== [] && $totals === null) {
            $errors[] = ['code' => 'invalid_totals', 'message' => 'Totais do orçamento ausentes ou inválidos.'];
        }
        if ($errors !== []) {
            (new Outbox($this->db))->record('deal.rejected', 'opportunity', $opportunityId, [
                'opportunity_id' => self::idOut($opportunityId),
                'errors' => $errors,
            ]);
            return Outcome::processed('Rejeitado: ' . implode('; ', array_column($errors, 'code')));
        }

        // Rule 1: the account becomes (or updates) an ERP client.
        $contactId = $this->client($account, $occurredAt, $force);
        if ($contactId instanceof Outcome) {
            return $contactId; // ambiguous first match: waits for a person
        }
        $this->links->link('contact', $contactId, 'opportunity', $opportunityId);

        // Rule 2: nothing to sell → just the client and a note.
        if ($lines === []) {
            $now = date('Y-m-d H:i:s');
            $this->db->insert('interactions', [
                'contact_id' => $contactId,
                'user_id' => null,
                'kind' => 'note',
                'subject' => 'Negócio ganho no CRM',
                'body' => ContactSync::str($opportunity['name'] ?? null, 190),
                'occurred_at' => $now,
                'created_at' => $now,
            ]);
            $this->accepted($opportunityId, $contactId, null);
            return Outcome::processed('Ganho sem itens: só o cliente.');
        }

        // Rule 4: the price agreed with the client wins; differences from the catalog are flagged.
        $review = [];
        foreach ($lines as $line) {
            foreach (['unit_price' => 'preço vendido', 'catalog_price' => 'preço de catálogo no CRM'] as $field => $label) {
                if ($line[$field] !== null && $line[$field] !== $line['current_price']) {
                    $review[] = sprintf('Item %d (%s): %s %s difere do catálogo atual %s.', $line['index'] + 1, $line['sku'], $label, $line[$field], $line['current_price']);
                }
            }
        }
        if (abs($totals['items_sum'] - (float) $totals['subtotal']) > 0.01) {
            $review[] = "Soma dos itens ({$this->fmt($totals['items_sum'])}) difere do subtotal do orçamento ({$totals['subtotal']}).";
        }
        $expected = (float) $totals['subtotal'] - (float) $totals['discount'] + (float) $totals['tax'] + (float) $totals['shipping'];
        if (abs($expected - (float) $totals['total']) > 0.01) {
            $review[] = "Total do orçamento ({$totals['total']}) não confere com subtotal − desconto + impostos + frete ({$this->fmt($expected)}).";
        }

        // Rule 5: accepted proposal → order through the existing flow.
        $service = new SalesService($this->db);
        $now = date('Y-m-d H:i:s');
        $ownerId = (new ContactSync($this->db, $this->links))->ownerId($opportunity['owner_email'] ?? null);
        $title = ContactSync::str($opportunity['name'] ?? null, 190) ?? ('Negócio ganho no CRM #' . $opportunityId);
        $proposalId = $this->db->insert('proposals', [
            'number' => 'tmp-' . bin2hex(random_bytes(6)),
            'contact_id' => $contactId,
            'project_id' => null,
            'title' => $title,
            'status' => 'approved',
            'valid_until' => self::date($quote['valid_until'] ?? null),
            'subtotal' => '0',
            'discount' => $totals['discount'],
            'total' => '0',
            'scope' => 'Orçamento ' . (ContactSync::str($quote['number'] ?? null, 30) ?? (string) ($quote['id'] ?? '')) . ' do CRM.',
            'terms' => ContactSync::str($quote['terms'] ?? null, 5000),
            'owner_id' => $ownerId,
            'sent_at' => $now,
            'decided_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $this->db->update('proposals', ['number' => $service->number('PROP', $proposalId)], 'id = ?', [$proposalId]);

        $proposalItems = [];
        foreach ($lines as $position => $line) {
            $proposalItems[] = [
                'product_id' => $line['product_id'],
                'kind' => $line['kind'],
                'description' => $line['description'],
                'quantity' => $line['quantity'],
                'unit_price' => $line['net_unit_price'],
                'total' => $line['total'],
                'position' => $position,
            ];
        }
        // Tax and shipping become lines, so the order total matches the quote total (contract 1.1).
        foreach (['tax' => 'Impostos' . ((float) $totals['tax_rate'] > 0 ? " ({$totals['tax_rate']}%)" : ''), 'shipping' => 'Frete'] as $key => $label) {
            if ((float) $totals[$key] > 0) {
                $proposalItems[] = ['product_id' => null, 'kind' => 'other', 'description' => $label, 'quantity' => '1', 'unit_price' => $totals[$key], 'total' => $totals[$key], 'position' => count($proposalItems)];
            }
        }
        $subtotal = $service->replaceItems('proposal_items', 'proposal_id', $proposalId, $proposalItems);
        $this->db->update('proposals', [
            'subtotal' => $this->fmt($subtotal),
            'total' => $this->fmt($subtotal - (float) $totals['discount']),
        ], 'id = ?', [$proposalId]);
        // Linked before the conversion: the Publisher then leaves the new order to deal.accepted.
        if (isset($quote['id'])) {
            $this->links->link('proposal', $proposalId, 'quote', AccountHandler::accountId($quote['id']));
        }

        $orderId = $service->convertProposal($proposalId);
        $order = $this->db->find('orders', $orderId);

        // Stock leaves through the ERP's own flow; a short balance does not block the sale but flags it.
        foreach ($lines as $line) {
            if (!$line['track_stock']) {
                continue;
            }
            $balance = (float) $this->db->value('SELECT stock_qty FROM products WHERE id = ?', [$line['product_id']]);
            if ($balance + 0.001 < (float) $line['quantity']) {
                $review[] = sprintf('Item %d (%s): estoque insuficiente (%s disponíveis, %s vendidos); saída não registrada.', $line['index'] + 1, $line['sku'], $this->fmt($balance), $line['quantity']);
                continue;
            }
            (new StockService($this->db))->move((int) $line['product_id'], 'out', $line['quantity'], 'Pedido ' . $order['number'] . ' (CRM)', $order['number'], null, date('Y-m-d'));
        }

        $this->db->update('orders', [
            'notes' => "Gerado pelo negócio ganho no CRM (oportunidade #$opportunityId), proposta " . $this->db->value('SELECT number FROM proposals WHERE id = ?', [$proposalId]) . '.',
            'review_required' => $review === [] ? 0 : 1,
            'review_notes' => $review === [] ? null : implode("\n", $review),
            'updated_at' => date('Y-m-d H:i:s'),
        ], 'id = ?', [$orderId]);

        $this->links->link('order', $orderId, 'opportunity', $opportunityId);

        // Rule 7.
        $this->accepted($opportunityId, $contactId, $this->db->find('orders', $orderId));
        return Outcome::processed('Pedido ' . $order['number'] . ($review ? ' (revisar)' : ''));
    }

    /**
     * deal.reopened: no invoice → the order is cancelled (and its stock returned);
     * with invoices → flagged for manual review. Financial data is never deleted.
     *
     * @param array<string, mixed> $data
     */
    public function reopened(array $data, string $entityId): Outcome
    {
        $opportunityId = AccountHandler::accountId($data['opportunity_id'] ?? null);
        if ($opportunityId !== $entityId) {
            throw new InvalidEventData('O opportunity_id não confere com o da entidade do evento.');
        }
        $orderId = $this->links->local('opportunity', $opportunityId, 'order');
        $order = $orderId === null ? null : $this->db->find('orders', $orderId);
        if ($order === null || $order['status'] === 'cancelled') {
            return Outcome::ignored('Sem pedido ativo para esta oportunidade.');
        }
        $reason = ContactSync::str($data['reason'] ?? null, 500) ?? 'sem motivo informado';
        $invoices = (int) $this->db->value("SELECT COUNT(*) FROM invoices WHERE order_id = ? AND status <> 'cancelled'", [$orderId]);
        $cancellable = in_array('cancelled', SalesService::ORDER_TRANSITIONS[$order['status']] ?? [], true);

        if ($invoices === 0 && $cancellable) {
            (new SalesService($this->db))->changeOrderStatus($orderId, 'cancelled');
            $this->returnStock($order);
            $this->appendReview($orderId, "Negócio reaberto no CRM ($reason): pedido cancelado automaticamente.", false);
            return Outcome::processed('Pedido cancelado.');
        }
        $why = $invoices > 0 ? 'já há faturas' : 'o pedido já foi entregue';
        $this->appendReview($orderId, "Negócio reaberto no CRM ($reason), mas $why: revise manualmente.", true);
        return Outcome::processed('Pedido marcado para revisão.');
    }

    // ---- helpers ------------------------------------------------------------

    /** @return Outcome|int the client contact id */
    private function client(array $account, string $occurredAt, int|string|null $force): Outcome|int
    {
        $accountId = AccountHandler::accountId($account['id'] ?? null);
        $handler = new AccountHandler($this->db, $this->links);
        $existing = $this->links->local('account', $accountId, 'contact');
        $last = $this->links->lastOccurred('account', $accountId);
        // A newer account.upserted already applied: keep it, just make sure the contact is a client.
        if ($existing !== null && $last !== null && strcmp($occurredAt, $last) < 0) {
            $this->db->update('contacts', ['type' => 'client', 'updated_at' => date('Y-m-d H:i:s')], 'id = ?', [$existing]);
            return $existing;
        }
        $result = $handler->save(['is_customer' => true] + $account, $force);
        if (is_int($result)) {
            $this->links->touch('account', $accountId, $occurredAt);
        }
        return $result;
    }

    /**
     * Validates one quote item.
     *
     * @return array{0: array<string, mixed>|null, 1: array<string, mixed>|null} [line, error]
     */
    private function checkItem(mixed $item, int $index): array
    {
        $fail = static fn (string $code, string $message) => [null, ['code' => $code, 'message' => $message, 'item_index' => $index]];
        if (!is_array($item)) {
            return $fail('invalid_item', 'Item inválido.');
        }
        $productId = $item['erp_product_id'] ?? null;
        if (!is_int($productId) && !(is_string($productId) && ctype_digit($productId))) {
            return $fail('unknown_product', 'Item sem produto do catálogo do ERP.');
        }
        $product = $this->db->one('SELECT id, sku, name, type, price, track_stock, active FROM products WHERE id = ?', [(int) $productId]);
        if ($product === null) {
            return $fail('unknown_product', "Produto $productId não existe no ERP.");
        }
        if ((int) $product['active'] !== 1) {
            return $fail('inactive_product', "Produto {$product['sku']} está inativo no ERP.");
        }
        $quantity = self::decimal($item['quantity'] ?? null);
        $unit = self::decimal($item['unit_price'] ?? null);
        $total = self::decimal($item['total'] ?? null);
        $pct = self::decimal($item['discount_pct'] ?? '0');
        if ($quantity === null || (float) $quantity <= 0 || $unit === null || (float) $unit < 0 || $total === null || $pct === null || (float) $pct < 0 || (float) $pct > 100) {
            return $fail('invalid_item', 'Quantidade, preço, desconto ou total inválidos.');
        }
        $net = (float) $unit * (1 - (float) $pct / 100);
        $description = ContactSync::str($item['description'] ?? null, 230) ?? (string) $product['name'];
        if ((float) $pct > 0) {
            $description .= ' (desc. ' . rtrim(rtrim($pct, '0'), '.') . '%)';
        }
        return [[
            'index' => $index,
            'product_id' => (int) $product['id'],
            'sku' => (string) $product['sku'],
            'kind' => self::ITEM_KIND[$product['type']] ?? 'other',
            'description' => mb_substr($description, 0, 255),
            'quantity' => $quantity,
            'unit_price' => $unit,
            'catalog_price' => self::decimal($item['catalog_price'] ?? null),
            'current_price' => Representations::money($product['price']),
            'net_unit_price' => $this->fmt($net),
            'total' => $total,
            'track_stock' => (int) $product['track_stock'] === 1,
        ], null];
    }

    /** @return array<string, mixed>|null */
    private function quoteTotals(array $quote): ?array
    {
        $out = [];
        foreach (['subtotal' => null, 'discount' => '0', 'tax_rate' => '0', 'tax' => '0', 'shipping' => '0', 'total' => null] as $key => $default) {
            $value = self::decimal($quote[$key] ?? $default);
            if ($value === null || (float) $value < 0) {
                return null;
            }
            $out[$key] = $value;
        }
        $sum = 0.0;
        foreach ($quote['items'] as $item) {
            $sum += is_array($item) ? (float) (self::decimal($item['total'] ?? null) ?? 0) : 0.0;
        }
        $out['items_sum'] = round($sum, 2);
        return $out;
    }

    private function accepted(string $opportunityId, int $contactId, ?array $order): void
    {
        (new Outbox($this->db))->record('deal.accepted', 'opportunity', $opportunityId, [
            'opportunity_id' => self::idOut($opportunityId),
            'erp_contact_id' => $contactId,
            'order' => $order === null ? null : [
                'id' => (int) $order['id'],
                'number' => (string) $order['number'],
                'status' => (string) $order['status'],
                'total' => Representations::money($order['total']),
                'review_required' => (int) $order['review_required'] === 1,
                'review_notes' => $order['review_notes'] === null ? null : (string) $order['review_notes'],
            ],
        ]);
    }

    /** Gives back what this order took from stock (out movements referencing the order number). */
    private function returnStock(array $order): void
    {
        $moves = $this->db->all(
            "SELECT product_id, SUM(quantity) AS qty FROM stock_movements WHERE reference = ? AND direction = 'out' GROUP BY product_id",
            [$order['number']]
        );
        foreach ($moves as $move) {
            if ((float) $move['qty'] > 0) {
                (new StockService($this->db))->move((int) $move['product_id'], 'in', $this->fmt((float) $move['qty']), 'Estorno do pedido ' . $order['number'] . ' (negócio reaberto no CRM)', $order['number'], null, date('Y-m-d'));
            }
        }
    }

    private function appendReview(int $orderId, string $note, bool $flag): void
    {
        $current = (string) $this->db->value('SELECT review_notes FROM orders WHERE id = ?', [$orderId]);
        $data = ['review_notes' => trim($current . "\n" . $note), 'updated_at' => date('Y-m-d H:i:s')];
        if ($flag) {
            $data['review_required'] = 1;
        }
        $this->db->update('orders', $data, 'id = ?', [$orderId]);
    }

    /** Decimal string with up to 2 places ("12", "12.5", "12.50", 12, 12.5) → "12.50"; else null. */
    private static function decimal(mixed $value): ?string
    {
        if (is_int($value) || is_float($value)) {
            $value = (string) $value;
        }
        if (!is_string($value) || !preg_match('/^-?\d{1,12}(\.\d{1,2})?$/', trim($value))) {
            return null;
        }
        return number_format((float) $value, 2, '.', '');
    }

    private static function date(mixed $value): ?string
    {
        return is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) && strtotime($value) !== false ? $value : null;
    }

    /** CRM ids are numbers in the examples: send them back as numbers when they are. */
    private static function idOut(string $id): int|string
    {
        return ctype_digit($id) ? (int) $id : $id;
    }

    private function fmt(float $value): string
    {
        return number_format(round($value, 2), 2, '.', '');
    }
}
