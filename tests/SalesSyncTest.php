<?php

declare(strict_types=1);

namespace Tests;

use App\Modules\Integration\Links;
use App\Modules\Integration\Outbox;
use App\Modules\Integration\Settings;
use App\Modules\Sales\SalesService;

/** Phase 5: order.updated, invoice.upserted, payment.received (§7.3) and GET /customers/{id}/orders|invoices (§6.2). */
final class SalesSyncTest extends TestCase
{
    private const KEY = 'dmr_erp_0011223344556677';
    private string $secret;
    private SalesService $sales;

    public function setUp(): void
    {
        parent::setUp();
        $this->secret = 'dmr_sk_' . bin2hex(random_bytes(32));
        $this->addInboundKey(self::KEY, $this->secret);
        $this->enableIntegration();
        $this->sales = new SalesService($this->db);
    }

    /** A client, linked to CRM account $account when given. */
    private function client(?string $account = '501', string $name = 'ACME Ltda'): int
    {
        $now = date('Y-m-d H:i:s');
        $id = $this->db->insert('contacts', ['type' => 'client', 'name' => $name, 'source' => $account === null ? null : 'crm', 'created_at' => $now, 'updated_at' => $now]);
        if ($account !== null) {
            (new Links($this->db))->link('contact', $id, 'account', $account);
        }
        return $id;
    }

    /** An order of $total for the contact, through an approved proposal (the usual flow). */
    private function order(int $contactId, string $total = '1000.00'): int
    {
        $now = date('Y-m-d H:i:s');
        $proposalId = $this->db->insert('proposals', [
            'number' => 'tmp-' . bin2hex(random_bytes(6)), 'contact_id' => $contactId, 'title' => 'Implantação',
            'status' => 'approved', 'subtotal' => $total, 'discount' => '0', 'total' => $total, 'created_at' => $now, 'updated_at' => $now,
        ]);
        $this->sales->replaceItems('proposal_items', 'proposal_id', $proposalId, [
            ['product_id' => null, 'kind' => 'service', 'description' => 'Serviço', 'quantity' => '1', 'unit_price' => $total, 'total' => $total, 'position' => 0],
        ]);
        return $this->sales->convertProposal($proposalId);
    }

    private function invoice(int $orderId, string $amount = '400.00', string $due = '+10 days'): int
    {
        return $this->sales->createInvoice($this->db->find('orders', $orderId), [
            'amount' => $amount, 'issue_date' => date('Y-m-d'), 'due_date' => date('Y-m-d', strtotime($due)), 'description' => null, 'notes' => null,
        ]);
    }

    private function pay(int $invoiceId, string $amount): int
    {
        return $this->sales->addPayment($invoiceId, ['amount' => $amount, 'paid_at' => date('Y-m-d'), 'method' => 'pix'], null);
    }

    /** @return list<array{0: string, 1: array<string, mixed>}> [type, data] of the sales events, oldest first */
    private function salesEvents(): array
    {
        $events = array_filter($this->outbox(), static fn (array $e) => in_array($e['type'], ['order.updated', 'invoice.upserted', 'payment.received'], true));
        return array_values(array_map(static fn (array $e) => [$e['type'], $e['data']], $events));
    }

    private function get(string $uri): array
    {
        $response = $this->signedCall('GET', $uri, '', self::KEY, $this->secret);
        return [$response->status, $this->json($response)];
    }

    // ---- events ---------------------------------------------------------------

    public function testOrderInvoiceAndPaymentsOfACrmClientAreEmitted(): void
    {
        $orderId = $this->order($this->client());
        $invoiceId = $this->invoice($orderId);
        $paymentId = $this->pay($invoiceId, '100.00');

        $order = $this->db->find('orders', $orderId);
        $invoice = $this->db->find('invoices', $invoiceId);
        $this->assertSame([
            ['order.updated', ['id' => $orderId, 'number' => $order['number'], 'crm_opportunity_id' => null, 'crm_account_id' => 501,
                'status' => 'open', 'total' => '1000.00', 'order_date' => date('Y-m-d')]],
            ['invoice.upserted', ['id' => $invoiceId, 'number' => $invoice['number'], 'order_id' => $orderId, 'crm_account_id' => 501,
                'issue_date' => date('Y-m-d'), 'due_date' => date('Y-m-d', strtotime('+10 days')), 'amount' => '400.00', 'paid_amount' => '0.00', 'status' => 'pending']],
            ['payment.received', ['id' => $paymentId, 'invoice_id' => $invoiceId, 'amount' => '100.00', 'paid_at' => date('Y-m-d'), 'method' => 'pix', 'reversed' => false]],
            ['invoice.upserted', ['id' => $invoiceId, 'number' => $invoice['number'], 'order_id' => $orderId, 'crm_account_id' => 501,
                'issue_date' => date('Y-m-d'), 'due_date' => date('Y-m-d', strtotime('+10 days')), 'amount' => '400.00', 'paid_amount' => '100.00', 'status' => 'partial']],
        ], $this->salesEvents());

        $envelope = $this->outbox()[0];
        $this->assertSame(['erp', 1, ['type' => 'order', 'id' => (string) $orderId]], [$envelope['source'], $envelope['version'], $envelope['entity']]);
    }

    public function testReversalIsAPaymentWithReversedTrue(): void
    {
        $invoiceId = $this->invoice($this->order($this->client()));
        $paymentId = $this->pay($invoiceId, '400.00');
        $this->db->run('DELETE FROM integration_outbox');

        $this->sales->deletePayment($paymentId);
        $events = $this->salesEvents();
        $this->assertSame(['payment.received', true, $paymentId], [$events[0][0], $events[0][1]['reversed'], $events[0][1]['id']]);
        $this->assertSame(['invoice.upserted', 'pending', '0.00'], [$events[1][0], $events[1][1]['status'], $events[1][1]['paid_amount']]);
        $this->assertSame(0, (int) $this->db->value('SELECT COUNT(*) FROM payments'));
    }

    public function testClientsNotLinkedToTheCrmEmitNothing(): void
    {
        $orderId = $this->order($this->client(null, 'Cliente só do ERP'));
        $paymentId = $this->pay($this->invoice($orderId), '50.00');
        $this->sales->deletePayment($paymentId);
        $this->sales->changeOrderStatus($orderId, 'cancelled');
        $this->assertSame([], $this->salesEvents());

        // A contact linked only as a CRM lead is not an account either.
        $leadId = $this->client(null, 'Lead');
        (new Links($this->db))->link('contact', $leadId, 'lead', '77');
        $this->order($leadId);
        $this->assertSame([], $this->salesEvents());
    }

    public function testIntegrationOffEmitsNothing(): void
    {
        (new Settings($this->db))->set('enabled', '0');
        $this->pay($this->invoice($this->order($this->client())), '10.00');
        $this->assertSame([], $this->outbox());
    }

    public function testOverdueEmitsOnceAndViewingAnInvoiceEmitsNothing(): void
    {
        $orderId = $this->order($this->client());
        $late = $this->invoice($orderId, '400.00', '+10 days');
        $this->db->update('invoices', ['due_date' => date('Y-m-d', strtotime('-1 day'))], 'id = ?', [$late]); // time passed
        $this->db->run('DELETE FROM integration_outbox');

        $this->sales->refreshOverdue();
        $this->sales->refreshOverdue();
        $this->sales->refreshInvoice($late);
        $events = $this->salesEvents();
        $this->assertSame(1, count($events));
        $this->assertSame(['invoice.upserted', 'overdue'], [$events[0][0], $events[0][1]['status']]);
        $this->assertTrue($this->db->value('SELECT updated_at FROM invoices WHERE id = ?', [$late]) !== null, 'updated_at set for updated_since');
    }

    public function testCancellingTheOrderCancelsOpenInvoicesWithEvents(): void
    {
        $orderId = $this->order($this->client());
        $invoiceId = $this->invoice($orderId);
        $this->db->run('DELETE FROM integration_outbox');

        $this->sales->changeOrderStatus($orderId, 'cancelled');
        $this->assertSame(
            [['invoice.upserted', $invoiceId, 'cancelled'], ['order.updated', $orderId, 'cancelled']],
            array_map(static fn (array $e) => [$e[0], $e[1]['id'], $e[1]['status']], $this->salesEvents())
        );
    }

    public function testInvoiceCancelRefusedWithPayments(): void
    {
        $invoiceId = $this->invoice($this->order($this->client()));
        $paymentId = $this->pay($invoiceId, '10.00');
        $this->assertThrows(fn () => $this->sales->cancelInvoice($invoiceId));
        $this->sales->deletePayment($paymentId);
        $this->sales->cancelInvoice($invoiceId);
        $this->assertSame('cancelled', $this->db->value('SELECT status FROM invoices WHERE id = ?', [$invoiceId]));
        $last = $this->salesEvents()[count($this->salesEvents()) - 1];
        $this->assertSame(['invoice.upserted', 'cancelled'], [$last[0], $last[1]['status']]);
    }

    public function testPaymentRulesStayInTheService(): void
    {
        $invoiceId = $this->invoice($this->order($this->client()));
        $this->assertThrows(fn () => $this->pay($invoiceId, '400.01'), 'more than the open balance');
        $this->pay($invoiceId, '400.00');
        $this->assertSame('paid', $this->db->value('SELECT status FROM invoices WHERE id = ?', [$invoiceId]));
        $this->assertThrows(fn () => $this->pay($invoiceId, '1.00'), 'paid invoice takes no payment');
    }

    /** The screens go through the service too: a payment typed by a person reaches the CRM. */
    public function testScreensUseTheService(): void
    {
        $invoiceId = $this->invoice($this->order($this->client()));
        $this->actAs('manager');
        $this->db->run('DELETE FROM integration_outbox');

        $this->screen('POST', "/sales/invoices/$invoiceId/payments", ['amount' => '150,00', 'paid_at' => date('Y-m-d'), 'method' => 'pix']);
        $paymentId = (int) $this->db->value('SELECT id FROM payments');
        $this->screen('POST', "/sales/payments/$paymentId/delete");
        $this->screen('POST', "/sales/invoices/$invoiceId/cancel");
        $this->assertSame(
            ['payment.received', 'invoice.upserted', 'payment.received', 'invoice.upserted', 'invoice.upserted'],
            array_column($this->salesEvents(), 0)
        );
        $this->assertSame('cancelled', $this->db->value('SELECT status FROM invoices'));
    }

    /** An order born from deal.won is announced by deal.accepted; later changes go out as order.updated with the opportunity. */
    public function testDealOrderUsesDealAcceptedThenOrderUpdated(): void
    {
        $product = $this->createProduct(['sku' => 'SAAS-PRO-M', 'price' => '490.00']);
        $send = function (string $type, array $data, string $at): void {
            $body = (string) json_encode(['id' => 'evt_' . Outbox::uuid4(), 'type' => $type, 'version' => 1, 'source' => 'crm',
                'occurred_at' => $at, 'entity' => ['type' => 'opportunity', 'id' => '981'], 'data' => $data]);
            $this->signedCall('POST', '/api/integration/v1/events', $body, self::KEY, $this->secret);
        };
        $send('deal.won', [
            'opportunity' => ['id' => 981, 'name' => 'Plano ACME', 'amount' => '490.00', 'currency' => 'BRL'],
            'account' => ['id' => 501, 'name' => 'ACME Ltda', 'document' => '11.222.333/0001-44'],
            'quote' => ['id' => 77, 'subtotal' => '490.00', 'discount' => '0.00', 'tax' => '0.00', 'shipping' => '0.00', 'total' => '490.00',
                'items' => [['erp_product_id' => $product, 'quantity' => '1', 'unit_price' => '490.00', 'discount_pct' => '0', 'total' => '490.00']]],
        ], '2026-12-04T10:00:00.000000Z');
        $this->assertSame([], $this->salesEvents());
        $this->assertSame('deal.accepted', $this->outbox()[count($this->outbox()) - 1]['type']);

        $send('deal.reopened', ['opportunity_id' => 981, 'reason' => 'Desistiu'], '2026-12-04T11:00:00.000000Z');
        $events = $this->salesEvents();
        $this->assertSame(1, count($events));
        $this->assertSame(['order.updated', 'cancelled', 981, 501], [$events[0][0], $events[0][1]['status'], $events[0][1]['crm_opportunity_id'], $events[0][1]['crm_account_id']]);
    }

    // ---- GET /customers/{crm_account_id}/... ----------------------------------

    public function testCustomerOrdersAndInvoices(): void
    {
        $contactId = $this->client();
        $first = $this->order($contactId, '1000.00');
        $second = $this->order($contactId, '250.00');
        $this->order($this->client('502', 'Outra'), '999.00'); // another account: never listed
        $invoiceId = $this->invoice($first);
        $this->pay($invoiceId, '100.00');

        [$status, $body] = $this->get('/api/integration/v1/customers/501/orders');
        $this->assertSame(200, $status);
        $this->assertSame([$first, $second], array_column($body['data'], 'id'));
        $this->assertSame(null, $body['next_cursor']);
        $this->assertSame(['open', '1000.00', 501, null], [$body['data'][0]['status'], $body['data'][0]['total'], $body['data'][0]['crm_account_id'], $body['data'][0]['crm_opportunity_id']]);
        $this->assertTrue((bool) preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', $body['data'][0]['updated_at']), 'updated_at in UTC');

        [$status, $body] = $this->get('/api/integration/v1/customers/501/invoices');
        $this->assertSame(200, $status);
        $this->assertSame([[$invoiceId, '400.00', '100.00', 'partial']], array_map(static fn (array $i) => [$i['id'], $i['amount'], $i['paid_amount'], $i['status']], $body['data']));
    }

    public function testCustomerListsPaginate(): void
    {
        $contactId = $this->client();
        $ids = [$this->order($contactId), $this->order($contactId), $this->order($contactId)];
        $seen = [];
        $uri = '/api/integration/v1/customers/501/orders?limit=2';
        for ($page = 0; $page < 3; $page++) {
            [$status, $body] = $this->get($uri);
            $this->assertSame(200, $status);
            $seen = array_merge($seen, array_column($body['data'], 'id'));
            if ($body['next_cursor'] === null) {
                break;
            }
            $uri = '/api/integration/v1/customers/501/orders?limit=2&cursor=' . $body['next_cursor'];
        }
        $this->assertSame($ids, $seen);
        $this->assertSame(1, $page);
    }

    public function testCustomerErrors(): void
    {
        $this->client();
        $this->assertSame([404, ['error' => ['code' => 'not_found']]], $this->get('/api/integration/v1/customers/999/orders'));
        $this->assertSame([404, ['error' => ['code' => 'not_found']]], $this->get('/api/integration/v1/customers/999/invoices'));
        $this->assertSame([422, ['error' => ['code' => 'invalid_parameter']]], $this->get('/api/integration/v1/customers/501/orders?limit=abc'));
        $this->assertSame([422, ['error' => ['code' => 'invalid_parameter']]], $this->get('/api/integration/v1/customers/501/invoices?cursor=nao-e-nosso'));

        // sales:read is required.
        $this->addInboundKey('dmr_erp_aabbccddeeff0011', $secret = 'dmr_sk_' . bin2hex(random_bytes(32)), 'catalog:read events:write');
        $response = $this->signedCall('GET', '/api/integration/v1/customers/501/orders', '', 'dmr_erp_aabbccddeeff0011', $secret);
        $this->assertSame(403, $response->status);
    }
}
