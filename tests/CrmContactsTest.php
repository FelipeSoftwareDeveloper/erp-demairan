<?php

declare(strict_types=1);

namespace Tests;

use App\Core\Response;
use App\Modules\Integration\Outbox;
use App\Modules\Integration\Settings;

/** Phase 3: accounts and leads from the CRM, ordering, idempotency and the read-only rules in the ERP. */
final class CrmContactsTest extends TestCase
{
    private const KEY = 'dmr_erp_00112233445566ee';
    private string $secret;

    public function setUp(): void
    {
        parent::setUp();
        $this->secret = 'dmr_sk_' . bin2hex(random_bytes(32));
        $this->addInboundKey(self::KEY, $this->secret);
        $this->enableIntegration();
    }

    private function send(string $type, string $entityType, string|int $entityId, array $data, ?string $occurredAt = null, ?string $id = null): Response
    {
        $body = (string) json_encode([
            'id' => $id ?? 'evt_' . Outbox::uuid4(),
            'type' => $type,
            'version' => 1,
            'source' => 'crm',
            'occurred_at' => $occurredAt ?? Outbox::nowUtc(),
            'entity' => ['type' => $entityType, 'id' => (string) $entityId],
            'data' => $data,
        ]);
        return $this->signedCall('POST', '/api/integration/v1/events', $body, self::KEY, $this->secret);
    }

    private function account(int $id, array $overrides = []): array
    {
        return $overrides + [
            'id' => $id, 'name' => 'ACME Ltda', 'document' => '12.345.678/0001-90', 'email' => 'contato@acme.com',
            'phone' => '11 4000-0000', 'website' => 'https://acme.com', 'billing_street' => 'Rua A, 10',
            'billing_city' => 'São Paulo', 'billing_state' => 'São Paulo', 'billing_postal_code' => '01000-000',
            'billing_country' => 'Brasil', 'primary_contact' => ['name' => 'Ana', 'email' => 'ana@acme.com', 'phone' => '11 9'],
            'owner_email' => 'VENDAS@erp.test', 'funnel_stage' => 'negotiation', 'is_customer' => false,
        ];
    }

    private function contactOf(string $remoteType, string|int $remoteId): ?array
    {
        $id = $this->db->value("SELECT local_id FROM crm_links WHERE remote_type = ? AND remote_id = ? AND local_type = 'contact'", [$remoteType, (string) $remoteId]);
        return $id === null ? null : $this->db->find('contacts', (int) $id);
    }

    private function contact(array $overrides = []): int
    {
        $now = date('Y-m-d H:i:s');
        return $this->db->insert('contacts', $overrides + ['type' => 'client', 'name' => 'Cliente ERP', 'created_at' => $now, 'updated_at' => $now]);
    }

    // ---- accounts -------------------------------------------------------------

    public function testAccountUpsertedCreatesAManagedContact(): void
    {
        $owner = $this->db->insert('users', ['name' => 'Vendas', 'email' => 'vendas@erp.test', 'password_hash' => 'x', 'role' => 'employee', 'active' => 1]);
        $response = $this->send('account.upserted', 'account', 981, $this->account(981));
        $this->assertSame(202, $response->status);

        $c = $this->contactOf('account', 981);
        $this->assertSame('crm', $c['source']);
        $this->assertSame('lead', $c['type']);
        $this->assertSame('ACME Ltda', $c['name']);
        $this->assertSame('SP', $c['state']);
        $this->assertSame('Rua A, 10', $c['address']);
        $this->assertSame('01000-000', $c['postal_code']);
        $this->assertSame('Ana', $c['contact_person']);
        $this->assertSame('negotiation', $c['funnel_stage']);
        $this->assertSame($owner, (int) $c['owner_id']);
        $this->assertSame('processed', $this->db->value('SELECT status FROM integration_inbox'));

        // Becomes a customer: type client; unknown stage falls back to the type default.
        $this->send('account.upserted', 'account', 981, $this->account(981, ['is_customer' => true, 'funnel_stage' => 'whatever', 'owner_email' => 'nobody@x.com']));
        $c = $this->contactOf('account', 981);
        $this->assertSame('client', $c['type']);
        $this->assertSame('won', $c['funnel_stage']);
        $this->assertSame(null, $c['owner_id']);
        $this->assertSame(1, (int) $this->db->value('SELECT COUNT(*) FROM contacts'));
    }

    /** §11.3: the same event twice is applied once. */
    public function testSameEventTwiceAppliesOnce(): void
    {
        $id = 'evt_' . Outbox::uuid4();
        $this->send('account.upserted', 'account', 5, $this->account(5), null, $id);
        $this->db->update('contacts', ['notes' => 'nota local'], '1 = 1');
        $again = $this->send('account.upserted', 'account', 5, $this->account(5, ['name' => 'Outro nome']), null, $id);
        $this->assertSame(['duplicate' => true], $this->json($again));
        $this->assertSame('ACME Ltda', $this->contactOf('account', 5)['name']);
    }

    /** §11.4: an older event after a newer one does not overwrite. */
    public function testOlderEventDoesNotOverwrite(): void
    {
        $this->send('account.upserted', 'account', 7, $this->account(7, ['name' => 'Novo']), '2026-12-04T19:00:00.500000Z');
        $old = $this->send('account.upserted', 'account', 7, $this->account(7, ['name' => 'Antigo']), '2026-12-04T19:00:00.400000Z');
        $this->assertSame(200, $old->status);
        $this->assertSame(['received' => true, 'stale' => true], $this->json($old));
        $this->assertSame('Novo', $this->contactOf('account', 7)['name']);
        $this->assertSame('stale', $this->db->value("SELECT status FROM integration_inbox ORDER BY id DESC LIMIT 1"));

        // Other time zone, same instant ordering: 16:00:01-03:00 is newer than 19:00:00.5Z.
        $this->send('account.upserted', 'account', 7, $this->account(7, ['name' => 'Mais novo']), '2026-12-04T16:00:01-03:00');
        $this->assertSame('Mais novo', $this->contactOf('account', 7)['name']);
    }

    public function testFirstSyncMatchesByDocumentThenEmail(): void
    {
        $byDoc = $this->contact(['document' => '12345678000190', 'email' => 'old@acme.com']);
        $this->send('account.upserted', 'account', 1, $this->account(1));
        $this->assertSame($byDoc, (int) $this->contactOf('account', 1)['id']);

        $byEmail = $this->contact(['type' => 'lead', 'email' => 'Compras@Beta.com']);
        $this->send('account.upserted', 'account', 2, $this->account(2, ['document' => null, 'email' => 'compras@beta.com', 'name' => 'Beta']));
        $this->assertSame($byEmail, (int) $this->contactOf('account', 2)['id']);

        // Suppliers are never matched; no match creates a new contact.
        $supplier = $this->contact(['type' => 'supplier', 'email' => 'gama@gama.com']);
        $this->send('account.upserted', 'account', 3, $this->account(3, ['document' => null, 'email' => 'gama@gama.com', 'name' => 'Gama']));
        $this->assertSame('supplier', $this->db->find('contacts', $supplier)['type']);
        $this->assertSame(null, $this->db->find('contacts', $supplier)['source']);
        $this->assertTrue((int) $this->contactOf('account', 3)['id'] !== $supplier, 'new contact, not the supplier');
        $this->assertSame(4, (int) $this->db->value('SELECT COUNT(*) FROM contacts'));
    }

    public function testAmbiguousMatchGoesToReviewAndCanBeResolved(): void
    {
        $a = $this->contact(['email' => 'dup@x.com']);
        $this->contact(['email' => 'dup@x.com']);
        $response = $this->send('account.upserted', 'account', 9, $this->account(9, ['document' => null, 'email' => 'dup@x.com']));
        $this->assertSame(202, $response->status);
        $row = $this->db->one('SELECT id, status, error FROM integration_inbox');
        $this->assertSame('review', $row['status']);
        $this->assertSame(null, $this->contactOf('account', 9));
        $this->assertTrue(str_contains((string) $row['error'], "#$a"));

        // Decision from the review list: link to contact $a.
        $status = (new \App\Modules\Integration\Inbox($this->db))->process((int) $row['id'], $a);
        $this->assertSame('processed', $status);
        $this->assertSame($a, (int) $this->contactOf('account', 9)['id']);
    }

    public function testAccountDeletedArchivesAndKeepsOrders(): void
    {
        $this->send('account.upserted', 'account', 11, $this->account(11));
        $contactId = (int) $this->contactOf('account', 11)['id'];
        $now = date('Y-m-d H:i:s');
        $this->db->insert('orders', ['number' => 'PED-1', 'contact_id' => $contactId, 'title' => 'x', 'status' => 'open', 'order_date' => date('Y-m-d'), 'total' => '10', 'created_at' => $now, 'updated_at' => $now]);

        $this->send('account.deleted', 'account', 11, ['id' => 11]);
        $c = $this->db->find('contacts', $contactId);
        $this->assertTrue($c['archived_at'] !== null, 'archived');
        $this->assertSame(1, (int) $this->db->value('SELECT COUNT(*) FROM orders WHERE contact_id = ?', [$contactId]));

        // Hidden from lists and pickers.
        $this->actAs('admin');
        $this->assertStringNotContains('ACME Ltda', $this->screen('GET', '/crm/contacts')->body);
        $this->assertTrue(str_contains($this->screen('GET', '/crm/contacts', ['archived' => '1'])->body, 'ACME Ltda'), 'listed with ?archived=1');
        $this->assertTrue(str_contains($this->screen('GET', "/crm/contacts/$contactId")->body, 'arquivado'), 'notice on the contact page');
    }

    public function testMismatchedIdsAreInvalidAndNotRetried(): void
    {
        $this->send('account.upserted', 'account', 12, $this->account(13));
        $this->assertSame('invalid', $this->db->value('SELECT status FROM integration_inbox'));
        $this->send('account.upserted', 'account', 14, $this->account(14, ['name' => '  ']));
        $this->assertSame('invalid', $this->db->value('SELECT status FROM integration_inbox ORDER BY id DESC LIMIT 1'));
        $this->assertSame(0, (int) $this->db->value('SELECT COUNT(*) FROM contacts'));
    }

    // ---- leads ----------------------------------------------------------------

    public function testLeadsAreIgnoredWhileLeadSyncIsOff(): void
    {
        $this->send('lead.upserted', 'lead', 50, ['id' => 50, 'name' => 'João', 'company' => 'Delta', 'email' => 'j@delta.com']);
        $this->assertSame('ignored', $this->db->value('SELECT status FROM integration_inbox'));
        $this->assertSame(0, (int) $this->db->value('SELECT COUNT(*) FROM contacts'));
    }

    public function testLeadUpsertedAndConvertedIntoAnAccount(): void
    {
        (new Settings($this->db))->set('sync_leads', '1');
        $this->send('lead.upserted', 'lead', 50, ['id' => 50, 'name' => 'João', 'company' => 'Delta', 'email' => 'j@delta.com', 'lead_source' => 'referral', 'status' => 'qualified', 'owner_email' => null]);
        $lead = $this->contactOf('lead', 50);
        $this->assertSame(['lead', 'Delta', 'João', 'referral', 'qualified'], [$lead['type'], $lead['name'], $lead['contact_person'], $lead['lead_source'], $lead['funnel_stage']]);

        $now = date('Y-m-d H:i:s');
        $this->db->insert('interactions', ['contact_id' => $lead['id'], 'kind' => 'call', 'subject' => 'Ligação', 'occurred_at' => $now, 'created_at' => $now]);
        $this->send('account.upserted', 'account', 60, $this->account(60, ['name' => 'Delta SA', 'document' => null, 'email' => 'fin@delta.com']));
        $account = $this->contactOf('account', 60);

        $this->send('lead.converted', 'lead', 50, ['lead_id' => 50, 'account_id' => 60]);
        $this->assertSame(1, (int) $this->db->value('SELECT COUNT(*) FROM interactions WHERE contact_id = ?', [$account['id']]));
        $this->assertTrue($this->db->find('contacts', (int) $lead['id'])['archived_at'] !== null, 'lead archived');

        // Later updates of the converted lead are ignored.
        $this->send('lead.upserted', 'lead', 50, ['id' => 50, 'name' => 'João', 'company' => 'Delta']);
        $this->assertSame('ignored', $this->db->value('SELECT status FROM integration_inbox ORDER BY id DESC LIMIT 1'));
    }

    public function testLeadConvertedBeforeTheAccountArrivesBecomesTheAccount(): void
    {
        (new Settings($this->db))->set('sync_leads', '1');
        $this->send('lead.upserted', 'lead', 70, ['id' => 70, 'name' => 'Eva', 'email' => 'eva@x.com']);
        $leadId = (int) $this->contactOf('lead', 70)['id'];
        $this->send('lead.converted', 'lead', 70, ['lead_id' => 70, 'account_id' => 80]);
        $this->assertSame($leadId, (int) $this->contactOf('account', 80)['id']);
        $this->send('account.upserted', 'account', 80, $this->account(80, ['name' => 'Eva ME', 'is_customer' => true]));
        $this->assertSame('Eva ME', $this->db->find('contacts', $leadId)['name']);
        $this->assertSame(1, (int) $this->db->value('SELECT COUNT(*) FROM contacts'));
    }

    public function testLeadConvertedWithoutAccountBecomesClient(): void
    {
        (new Settings($this->db))->set('sync_leads', '1');
        $this->send('lead.upserted', 'lead', 90, ['id' => 90, 'name' => 'Zé']);
        $this->send('lead.converted', 'lead', 90, ['lead_id' => 90, 'account_id' => null]);
        $c = $this->contactOf('lead', 90);
        $this->assertSame(['client', 'won'], [$c['type'], $c['funnel_stage']]);
    }

    // ---- read-only rules in the ERP --------------------------------------------

    public function testSyncedFieldsAreLockedOnTheScreenAndThroughMcp(): void
    {
        $this->send('account.upserted', 'account', 21, $this->account(21));
        $c = $this->contactOf('account', 21);
        $this->actAs('admin');

        $form = $this->screen('GET', "/crm/contacts/{$c['id']}/edit")->body;
        $this->assertTrue(str_contains($form, 'Gerenciado no CRM'), 'badge/help on the form');
        $this->assertStringNotContains('name="name"', $form);
        $this->assertTrue(str_contains($form, 'name="notes"'), 'free fields stay editable');

        // Form post (locked fields not sent): free fields change, synced ones stay.
        $this->screen('POST', "/crm/contacts/{$c['id']}", ['trade_name' => 'ACME', 'notes' => 'VIP', 'expected_value' => '1000']);
        $after = $this->db->find('contacts', (int) $c['id']);
        $this->assertSame(['ACME', 'VIP', 'ACME Ltda', 'lead'], [$after['trade_name'], $after['notes'], $after['name'], $after['type']]);

        // MCP-style update that changes a synced field: refused with a clear message.
        $this->assertThrows(fn () => $this->screen('POST', "/crm/contacts/{$c['id']}", ['name' => 'Hack', 'type' => 'lead']));
        $this->assertSame('ACME Ltda', $this->db->find('contacts', (int) $c['id'])['name']);

        // Delete and stage move are blocked.
        $this->screen('POST', "/crm/contacts/{$c['id']}/delete", [], $flash);
        $this->assertSame('danger', $flash['type'] ?? null);
        $this->screen('POST', "/crm/contacts/{$c['id']}/stage", ['stage' => 'won'], $flash);
        $this->assertSame('danger', $flash['type'] ?? null);
        $this->assertSame('negotiation', $this->db->find('contacts', (int) $c['id'])['funnel_stage']);
    }

    public function testCreatingLeadsAndClientsIsBlockedWhileTheIntegrationIsOn(): void
    {
        $this->actAs('admin');
        $this->assertThrows(fn () => $this->screen('POST', '/crm/contacts', ['type' => 'client', 'name' => 'Novo']));
        $this->assertThrows(fn () => $this->screen('POST', '/crm/contacts', ['type' => 'lead', 'name' => 'Novo']));
        $this->screen('POST', '/crm/contacts', ['type' => 'supplier', 'name' => 'AWS']);
        $supplier = (int) $this->db->value("SELECT id FROM contacts WHERE name = 'AWS'");
        $this->assertTrue($supplier > 0, 'suppliers stay free');
        // Turning a supplier into a client is creating a client: blocked too.
        $this->assertThrows(fn () => $this->screen('POST', "/crm/contacts/$supplier", ['type' => 'client', 'name' => 'AWS']));

        // Integration off: allowed again.
        (new Settings($this->db))->set('enabled', '0');
        $this->screen('POST', '/crm/contacts', ['type' => 'client', 'name' => 'Novo']);
        $this->assertSame(1, (int) $this->db->value("SELECT COUNT(*) FROM contacts WHERE name = 'Novo'"));
    }
}
