<?php

declare(strict_types=1);

namespace Tests;

use App\Core\Response;
use App\Modules\Integration\Outbox;

/** Phase 4: deal.won → client, accepted proposal and order (contract §7.4); deal.reopened. */
final class DealWonTest extends TestCase
{
    private const KEY = 'dmr_erp_00112233445566ff';
    private string $secret;
    private int $plan;
    private int $device;

    public function setUp(): void
    {
        parent::setUp();
        $this->secret = 'dmr_sk_' . bin2hex(random_bytes(32));
        $this->addInboundKey(self::KEY, $this->secret);
        $this->enableIntegration();
        $this->plan = $this->createProduct(['sku' => 'SAAS-PRO-M', 'name' => 'Plano Pro (mensal)', 'price' => '490.00', 'type' => 'saas_plan']);
        $this->device = $this->createProduct(['sku' => 'TOKEN-HW', 'name' => 'Token físico', 'price' => '100.00', 'type' => 'item', 'track_stock' => 1, 'stock_qty' => '10']);
    }

    private function send(string $type, string|int $entityId, array $data, ?string $occurredAt = null, ?string $id = null): Response
    {
        $body = (string) json_encode([
            'id' => $id ?? 'evt_' . Outbox::uuid4(),
            'type' => $type, 'version' => 1, 'source' => 'crm',
            'occurred_at' => $occurredAt ?? Outbox::nowUtc(),
            'entity' => ['type' => 'opportunity', 'id' => (string) $entityId],
            'data' => $data,
        ]);
        return $this->signedCall('POST', '/api/integration/v1/events', $body, self::KEY, $this->secret);
    }

    private function deal(int $opportunityId = 981, array $quote = [], array $items = null): array
    {
        $items ??= [
            ['erp_product_id' => $this->plan, 'sku' => 'SAAS-PRO-M', 'description' => 'Plano Pro (mensal)', 'quantity' => '12.00',
                'catalog_price' => '490.00', 'unit_price' => '490.00', 'discount_pct' => '0.00', 'total' => '5880.00'],
            ['erp_product_id' => $this->device, 'sku' => 'TOKEN-HW', 'description' => 'Token físico', 'quantity' => '2.00',
                'catalog_price' => '100.00', 'unit_price' => '100.00', 'discount_pct' => '10.00', 'total' => '180.00'],
        ];
        return [
            'opportunity' => ['id' => $opportunityId, 'name' => 'Implantação ACME', 'amount' => '5560.00', 'currency' => 'BRL', 'date_closed' => '2026-12-04', 'owner_email' => null],
            'account' => ['id' => 501, 'name' => 'ACME Ltda', 'document' => '11.222.333/0001-44', 'email' => 'fin@acme.com', 'is_customer' => false],
            'quote' => $quote + [
                'id' => 77, 'number' => 1042, 'valid_until' => '2026-12-31', 'terms' => '30 dias',
                'subtotal' => '6060.00', 'discount' => '500.00', 'tax_rate' => '0.00', 'tax' => '0.00', 'shipping' => '0.00', 'total' => '5560.00',
                'items' => $items,
            ],
        ];
    }

    private function lastEvent(): array
    {
        $events = $this->outbox();
        return $events[count($events) - 1];
    }

    private function deals(): array
    {
        return array_values(array_filter($this->outbox(), static fn (array $e) => str_starts_with($e['type'], 'deal.')));
    }

    public function testWonCreatesClientProposalOrderAndStockExit(): void
    {
        $this->assertSame(202, $this->send('deal.won', 981, $this->deal())->status);

        $order = $this->db->one('SELECT * FROM orders');
        $this->assertSame('5560.00', number_format((float) $order['total'], 2, '.', ''));
        $this->assertSame(0, (int) $order['review_required']);
        $contact = $this->db->find('contacts', (int) $order['contact_id']);
        $this->assertSame(['client', 'crm', 'ACME Ltda'], [$contact['type'], $contact['source'], $contact['name']]);

        $proposal = $this->db->find('proposals', (int) $order['proposal_id']);
        $this->assertSame('converted', $proposal['status']);
        $items = $this->db->all('SELECT description, quantity, unit_price, total, product_id FROM order_items WHERE order_id = ? ORDER BY position', [$order['id']]);
        $this->assertSame(3, count($items)); // 2 products + discount line
        $this->assertSame('Token físico (desc. 10%)', $items[1]['description']);
        $this->assertSame('90.00', number_format((float) $items[1]['unit_price'], 2, '.', ''));
        $this->assertSame('-500.00', number_format((float) $items[2]['total'], 2, '.', ''));

        // Stock left through StockService, referencing the order.
        $this->assertSame('8.00', number_format((float) $this->db->value('SELECT stock_qty FROM products WHERE id = ?', [$this->device]), 2, '.', ''));
        $this->assertSame($order['number'], $this->db->value('SELECT reference FROM stock_movements'));

        $accepted = $this->deals();
        $this->assertSame(1, count($accepted));
        $this->assertSame('deal.accepted', $accepted[0]['type']);
        $this->assertSame([
            'opportunity_id' => 981,
            'erp_contact_id' => (int) $contact['id'],
            'order' => ['id' => (int) $order['id'], 'number' => $order['number'], 'status' => 'open', 'total' => '5560.00', 'review_required' => false, 'review_notes' => null],
        ], $accepted[0]['data']);
        // The stock exit also told the CRM about the new balance.
        $this->assertTrue(in_array('product.upserted', array_column($this->outbox(), 'type'), true), 'product.upserted for the stock change');
    }

    /** Rule 6: a second deal.won for the same opportunity does not create another order. */
    public function testSecondWonDoesNotCreateAnotherOrder(): void
    {
        $this->send('deal.won', 981, $this->deal());
        $this->send('deal.won', 981, $this->deal());
        $this->assertSame(1, (int) $this->db->value('SELECT COUNT(*) FROM orders'));
        $this->assertSame(['deal.accepted', 'deal.accepted'], array_column($this->deals(), 'type'));
        $this->assertSame('8.00', number_format((float) $this->db->value('SELECT stock_qty FROM products WHERE id = ?', [$this->device]), 2, '.', ''));
    }

    public function testWithoutQuoteOnlyUpdatesTheClient(): void
    {
        $deal = $this->deal(982);
        unset($deal['quote']);
        $this->send('deal.won', 982, $deal);
        $this->assertSame(0, (int) $this->db->value('SELECT COUNT(*) FROM orders'));
        $this->assertSame('Negócio ganho no CRM', $this->db->value('SELECT subject FROM interactions'));
        $event = $this->lastEvent();
        $this->assertSame('deal.accepted', $event['type']);
        $this->assertSame(null, $event['data']['order']);
        $this->assertSame('client', $this->db->value("SELECT type FROM contacts WHERE source = 'crm'"));
    }

    public function testUnknownInactiveOrFreeItemsRejectWithoutCreatingAnything(): void
    {
        $inactive = $this->createProduct(['sku' => 'OLD', 'active' => 0]);
        $items = $this->deal()['quote']['items'];
        $items[] = ['erp_product_id' => null, 'sku' => null, 'description' => 'Linha livre', 'quantity' => '1', 'unit_price' => '10.00', 'total' => '10.00'];
        $items[] = ['erp_product_id' => 999999, 'quantity' => '1', 'unit_price' => '10.00', 'total' => '10.00'];
        $items[] = ['erp_product_id' => $inactive, 'quantity' => '1', 'unit_price' => '10.00', 'total' => '10.00'];
        $this->send('deal.won', 983, $this->deal(983, [], $items));

        $this->assertSame(0, (int) $this->db->value('SELECT COUNT(*) FROM orders'));
        $this->assertSame(0, (int) $this->db->value('SELECT COUNT(*) FROM proposals'));
        $this->assertSame(0, (int) $this->db->value('SELECT COUNT(*) FROM contacts'));
        $this->assertSame('10.00', number_format((float) $this->db->value('SELECT stock_qty FROM products WHERE id = ?', [$this->device]), 2, '.', ''));
        $event = $this->lastEvent();
        $this->assertSame('deal.rejected', $event['type']);
        $this->assertSame(983, $event['data']['opportunity_id']);
        $this->assertSame(
            [['unknown_product', 2], ['unknown_product', 3], ['inactive_product', 4]],
            array_map(static fn (array $e) => [$e['code'], $e['item_index']], $event['data']['errors'])
        );
    }

    public function testPriceDifferenceCreatesOrderForReview(): void
    {
        $this->db->update('products', ['price' => '520.00'], 'id = ?', [$this->plan]); // catalog changed after the quote
        $this->send('deal.won', 984, $this->deal(984));
        $order = $this->db->one('SELECT * FROM orders');
        $this->assertSame(1, (int) $order['review_required']);
        $this->assertTrue(str_contains((string) $order['review_notes'], 'SAAS-PRO-M'), 'note names the item');
        $this->assertSame('5560.00', number_format((float) $order['total'], 2, '.', ''), 'closed price wins');
        $this->assertSame(true, $this->lastEvent()['data']['order']['review_required']);
    }

    public function testShortStockStillSellsButFlagsReview(): void
    {
        $this->db->update('products', ['stock_qty' => '1'], 'id = ?', [$this->device]);
        $this->send('deal.won', 985, $this->deal(985));
        $order = $this->db->one('SELECT * FROM orders');
        $this->assertSame(1, (int) $order['review_required']);
        $this->assertTrue(str_contains((string) $order['review_notes'], 'estoque insuficiente'), 'stock note');
        $this->assertSame('1.00', number_format((float) $this->db->value('SELECT stock_qty FROM products WHERE id = ?', [$this->device]), 2, '.', ''));
    }

    public function testTaxAndShippingKeepTheOrderTotal(): void
    {
        $this->send('deal.won', 986, $this->deal(986, ['tax_rate' => '10.00', 'tax' => '556.00', 'shipping' => '44.00', 'total' => '6160.00']));
        $order = $this->db->one('SELECT * FROM orders');
        $this->assertSame('6160.00', number_format((float) $order['total'], 2, '.', ''));
        $this->assertSame(0, (int) $order['review_required']);
        $this->assertSame(['Impostos (10.00%)', 'Frete'], array_column($this->db->all("SELECT description FROM order_items WHERE order_id = ? AND product_id IS NULL AND total > 0 ORDER BY position", [$order['id']]), 'description'));
    }

    public function testInconsistentTotalsAreFlagged(): void
    {
        $this->send('deal.won', 987, $this->deal(987, ['total' => '9999.00']));
        $order = $this->db->one('SELECT * FROM orders');
        $this->assertSame(1, (int) $order['review_required']);
        $this->assertTrue(str_contains((string) $order['review_notes'], 'não confere'), 'totals note');
    }

    public function testReopenedWithoutInvoiceCancelsAndReturnsStock(): void
    {
        $this->send('deal.won', 988, $this->deal(988), '2026-12-04T10:00:00.000000Z');
        $this->send('deal.reopened', 988, ['opportunity_id' => 988, 'reason' => 'Cliente desistiu'], '2026-12-04T11:00:00.000000Z');
        $order = $this->db->one('SELECT * FROM orders');
        $this->assertSame('cancelled', $order['status']);
        $this->assertTrue(str_contains((string) $order['review_notes'], 'Cliente desistiu'), 'reason noted');
        $this->assertSame('10.00', number_format((float) $this->db->value('SELECT stock_qty FROM products WHERE id = ?', [$this->device]), 2, '.', ''));

        // Won again later: a new order is created (the previous one was cancelled).
        $this->send('deal.won', 988, $this->deal(988), '2026-12-04T12:00:00.000000Z');
        $this->assertSame(1, (int) $this->db->value("SELECT COUNT(*) FROM orders WHERE status = 'open'"));
    }

    public function testReopenedWithInvoiceOnlyFlagsAndKeepsFinancialData(): void
    {
        $this->send('deal.won', 989, $this->deal(989), '2026-12-04T10:00:00.000000Z');
        $order = $this->db->one('SELECT * FROM orders');
        (new \App\Modules\Sales\SalesService($this->db))->createInvoice($order, ['amount' => '1000.00', 'issue_date' => date('Y-m-d'), 'due_date' => date('Y-m-d', strtotime('+10 days')), 'description' => null, 'notes' => null]);

        $this->send('deal.reopened', 989, ['opportunity_id' => 989, 'reason' => 'Renegociação'], '2026-12-04T11:00:00.000000Z');
        $order = $this->db->find('orders', (int) $order['id']);
        $this->assertSame('open', $order['status']);
        $this->assertSame(1, (int) $order['review_required']);
        $this->assertSame(1, (int) $this->db->value("SELECT COUNT(*) FROM invoices WHERE status <> 'cancelled'"));
    }

    public function testOlderReopenAfterNewerWonIsStale(): void
    {
        $this->send('deal.won', 990, $this->deal(990), '2026-12-04T12:00:00.000000Z');
        $response = $this->send('deal.reopened', 990, ['opportunity_id' => 990, 'reason' => 'x'], '2026-12-04T11:00:00.000000Z');
        $this->assertSame(['received' => true, 'stale' => true], $this->json($response));
        $this->assertSame('open', $this->db->value('SELECT status FROM orders'));
    }

    public function testReviewFlagCanBeCleared(): void
    {
        $this->db->update('products', ['price' => '520.00'], 'id = ?', [$this->plan]);
        $this->send('deal.won', 991, $this->deal(991));
        $id = (int) $this->db->value('SELECT id FROM orders');
        $this->actAs('manager');
        $this->assertTrue(str_contains($this->screen('GET', '/sales/orders', ['review' => '1'])->body, 'Revisar'), 'listed under review');
        $this->screen('POST', "/sales/orders/$id/reviewed");
        $this->assertSame(0, (int) $this->db->value('SELECT review_required FROM orders'));
        $this->assertTrue(str_contains((string) $this->db->value('SELECT review_notes FROM orders'), 'Revisado por'), 'audit note kept');
    }
}
