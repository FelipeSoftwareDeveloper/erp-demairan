<?php

declare(strict_types=1);

namespace Tests;

use App\Modules\Integration\CrmTransport;
use App\Modules\Integration\Links;
use App\Modules\Integration\Outbox;
use App\Modules\Integration\Reconciler;
use App\Modules\Integration\Settings;
use App\Modules\Integration\Worker;
use RuntimeException;

/** Records the calls; answers with $respond(method, path, query, body). */
final class FakeCrm implements CrmTransport
{
    /** @var list<array{method: string, path: string, query: array, body: ?string}> */
    public array $calls = [];

    /** @param callable(string, string, array, ?string): array{0: int, 1: mixed} $respond */
    public function __construct(private $respond)
    {
    }

    public function request(string $method, string $path, array $query = [], ?array $json = null, ?string $rawBody = null): array
    {
        $body = $rawBody ?? ($json === null ? null : (string) json_encode($json));
        $this->calls[] = ['method' => $method, 'path' => $path, 'query' => $query, 'body' => $body];
        [$status, $payload] = ($this->respond)($method, $path, $query, $body);
        return ['status' => $status, 'body' => (string) json_encode($payload), 'json' => $payload, 'error' => $status === 0 ? 'network: timeout' : null, 'latency_ms' => 5];
    }
}

/** Phase 6: worker delivery and backoff, inbox retry, cleanup, reconciliation (§7.5, §9, §10). */
final class WorkerTest extends TestCase
{
    public function setUp(): void
    {
        parent::setUp();
        $this->enableIntegration();
        // Reconciliation already up to date unless a test says otherwise.
        (new Settings($this->db))->set('reconcile_since', date('Y-m-d H:i:s'));
        (new Settings($this->db))->set('reconcile_full_on', date('Y-m-d'));
    }

    private function worker(FakeCrm $crm): Worker
    {
        return new Worker($this->db, static fn () => $crm);
    }

    private function crm(int $status = 202): FakeCrm
    {
        return new FakeCrm(static fn () => [$status, ['received' => true]]);
    }

    private function event(): int
    {
        (new Outbox($this->db))->record('product.upserted', 'product', 42, ['id' => 42, 'price' => '490.00']);
        return (int) $this->db->value('SELECT MAX(id) FROM integration_outbox');
    }

    private function outboxRow(int $id): array
    {
        return $this->db->find('integration_outbox', $id);
    }

    // ---- delivery ---------------------------------------------------------------

    public function testDeliversTheStoredBytes(): void
    {
        $id = $this->event();
        $crm = $this->crm(202);
        $summary = $this->worker($crm)->run();

        $this->assertSame(1, $summary['sent']);
        $this->assertSame([['POST', '/events', $this->outboxRow($id)['payload']]], array_map(static fn ($c) => [$c['method'], $c['path'], $c['body']], $crm->calls));
        $row = $this->outboxRow($id);
        $this->assertSame(['sent', 1], [$row['status'], (int) $row['attempts']]);
        $log = $this->db->one("SELECT * FROM integration_log WHERE direction = 'out'");
        $this->assertSame(['POST /events', 202, 'product.upserted'], [$log['route'], (int) $log['http_status'], $log['event_type']]);

        $this->worker($crm)->run();
        $this->assertSame(1, count($crm->calls), 'sent events are not sent again');
    }

    public function testTemporaryErrorsBackOffThenDie(): void
    {
        $id = $this->event();
        $crm = $this->crm(503);
        $this->worker($crm)->run();
        $row = $this->outboxRow($id);
        $this->assertSame(['pending', 1, 'HTTP 503'], [$row['status'], (int) $row['attempts'], $row['last_error']]);
        $wait = strtotime((string) $row['next_attempt_at']) - time();
        $this->assertTrue($wait >= 58 && $wait <= 61, 'first retry after 1 min');

        $this->worker($crm)->run();
        $this->assertSame(1, count($crm->calls), 'not before next_attempt_at');

        // Each later attempt waits longer; after the 8 retries of §7.5 the event is dead.
        $waits = [];
        for ($i = 2; $i <= 9; $i++) {
            $this->db->update('integration_outbox', ['next_attempt_at' => date('Y-m-d H:i:s', time() - 1)], 'id = ?', [$id]);
            $this->worker($crm)->run();
            $row = $this->outboxRow($id);
            if ($row['next_attempt_at'] !== null) {
                $waits[] = (int) round((strtotime((string) $row['next_attempt_at']) - time()) / 60);
            }
        }
        $this->assertSame([5, 15, 60, 180, 360, 720, 1440], $waits);
        $this->assertSame(['dead', 9], [$row['status'], (int) $row['attempts']]);

        Worker::resend($this->db, $id);
        $this->assertSame(['pending', 0], [$this->outboxRow($id)['status'], (int) $this->outboxRow($id)['attempts']]);
    }

    public function testNetworkErrorIsRetried(): void
    {
        $id = $this->event();
        $this->worker($this->crm(0))->run();
        $this->assertSame(['pending', 'network: timeout'], [$this->outboxRow($id)['status'], $this->outboxRow($id)['last_error']]);
    }

    public function testPermanentErrorsGoToTheFailureQueue(): void
    {
        foreach ([400, 401, 403, 404, 422] as $status) {
            $id = $this->event();
            $this->worker($this->crm($status))->run();
            $this->assertSame(['failed', null], [$this->outboxRow($id)['status'], $this->outboxRow($id)['next_attempt_at']], "HTTP $status");
        }
        foreach ([408, 409, 425, 429, 500] as $status) {
            $id = $this->event();
            $this->worker($this->crm($status))->run();
            $this->assertSame('pending', $this->outboxRow($id)['status'], "HTTP $status is retried");
        }
    }

    public function testIntegrationOffSendsNothingButCleansUp(): void
    {
        $this->event();
        (new Settings($this->db))->set('enabled', '0');
        $this->db->insert('integration_nonces', ['key_id' => 'k', 'nonce' => 'n', 'created_at' => date('Y-m-d H:i:s', time() - 900), 'expires_at' => date('Y-m-d H:i:s', time() - 300)]);
        $this->db->insert('integration_log', ['direction' => 'in', 'route' => 'GET /ping', 'created_at' => date('Y-m-d H:i:s', time() - 31 * 86400)]);
        $this->db->insert('integration_log', ['direction' => 'in', 'route' => 'GET /ping', 'created_at' => date('Y-m-d H:i:s')]);
        $crm = $this->crm();

        $summary = $this->worker($crm)->run();
        $this->assertSame([], $crm->calls);
        $this->assertSame(2, $summary['cleaned']);
        $this->assertSame(1, (int) $this->db->value('SELECT COUNT(*) FROM integration_log'));
        $this->assertSame('pending', $this->db->value('SELECT status FROM integration_outbox'));
    }

    public function testMissingConfigurationIsReportedNotFatal(): void
    {
        $this->event();
        $summary = (new Worker($this->db, static fn () => throw new RuntimeException('Informe a URL do CRM.')))->run();
        $this->assertSame('Informe a URL do CRM.', $summary['skipped']);
        $this->assertTrue((new Settings($this->db))->get('worker_last_run') !== null, 'last run recorded');
    }

    public function testFailedInboxEventsAreRetried(): void
    {
        $now = date('Y-m-d H:i:s');
        $payload = (string) json_encode(['id' => 'evt_' . Outbox::uuid4(), 'type' => 'account.upserted', 'version' => 1, 'source' => 'crm',
            'occurred_at' => '2026-12-04T10:00:00Z', 'entity' => ['type' => 'account', 'id' => '501'], 'data' => ['id' => 501, 'name' => 'ACME Ltda']]);
        $id = $this->db->insert('integration_inbox', ['event_id' => json_decode($payload, true)['id'], 'type' => 'account.upserted', 'entity_type' => 'account', 'entity_id' => '501',
            'occurred_at' => '2026-12-04T10:00:00.000000Z', 'payload' => $payload, 'status' => 'failed', 'attempts' => 1, 'received_at' => $now]);
        $this->worker($this->crm())->run();
        $this->assertSame('processed', $this->db->value('SELECT status FROM integration_inbox WHERE id = ?', [$id]));
        $this->assertSame('ACME Ltda', $this->db->value("SELECT name FROM contacts WHERE source = 'crm'"));
    }

    public function testOverdueInvoicesAreFlaggedByTheWorker(): void
    {
        $now = date('Y-m-d H:i:s');
        $contact = $this->db->insert('contacts', ['type' => 'client', 'name' => 'X', 'created_at' => $now, 'updated_at' => $now]);
        $order = $this->db->insert('orders', ['number' => 'PED-1', 'contact_id' => $contact, 'title' => 'X', 'status' => 'open', 'order_date' => date('Y-m-d'), 'total' => '10', 'created_at' => $now, 'updated_at' => $now]);
        $this->db->insert('invoices', ['number' => 'FAT-1', 'order_id' => $order, 'contact_id' => $contact, 'issue_date' => date('Y-m-d', strtotime('-20 days')),
            'due_date' => date('Y-m-d', strtotime('-1 day')), 'amount' => '10', 'paid_amount' => '0', 'status' => 'pending', 'created_at' => $now, 'updated_at' => $now]);
        $this->worker($this->crm())->run();
        $this->assertSame('overdue', $this->db->value('SELECT status FROM invoices'));
    }

    // ---- reconciliation -----------------------------------------------------------

    private function accountsCrm(array $pages, ?array $leads = null): FakeCrm
    {
        return new FakeCrm(static function (string $method, string $path, array $query) use ($pages, $leads): array {
            if ($path === '/leads') {
                return $leads ?? [403, ['error' => ['code' => 'leads_sync_disabled']]];
            }
            if ($path !== '/accounts') {
                return [202, ['received' => true]];
            }
            $index = isset($query['cursor']) ? (int) substr($query['cursor'], 1) : 0;
            return [200, ['data' => $pages[$index], 'next_cursor' => isset($pages[$index + 1]) ? 'p' . ($index + 1) : null]];
        });
    }

    private function account(int $id, string $name, string $updatedAt = '2026-12-04T10:00:00Z', array $extra = []): array
    {
        return $extra + ['id' => $id, 'name' => $name, 'document' => null, 'email' => null, 'is_customer' => true, 'updated_at' => $updatedAt];
    }

    public function testFirstReconciliationIsAFullSweepThroughTheInbox(): void
    {
        (new Settings($this->db))->set('reconcile_since', null);
        $crm = $this->accountsCrm([[$this->account(501, 'ACME Ltda')], [$this->account(502, 'Beta SA')]]);
        $summary = $this->worker($crm)->run();

        $this->assertSame('contas: 2 lidas, 2 aplicadas', $summary['reconcile']);
        $gets = array_values(array_filter($crm->calls, static fn ($c) => $c['path'] === '/accounts'));
        $this->assertSame([['limit' => '200'], ['limit' => '200', 'cursor' => 'p1']], array_column($gets, 'query'));
        $this->assertSame(['ACME Ltda', 'Beta SA'], array_column($this->db->all("SELECT name FROM contacts WHERE source = 'crm' ORDER BY name"), 'name'));
        $this->assertSame(2, (int) $this->db->value("SELECT COUNT(*) FROM integration_inbox WHERE status = 'processed'"));
        $this->assertSame(date('Y-m-d'), (new Settings($this->db))->get('reconcile_full_on'));

        // Not due again within the hour.
        $crm->calls = [];
        $this->worker($crm)->run();
        $this->assertSame([], array_filter($crm->calls, static fn ($c) => $c['path'] === '/accounts'));
    }

    public function testHourlyPassAsksForUpdatedSinceAndAppliesChangesAndDeletions(): void
    {
        $contactId = $this->db->insert('contacts', ['type' => 'client', 'name' => 'ACME', 'source' => 'crm', 'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s')]);
        (new Links($this->db))->link('contact', $contactId, 'account', '501');
        $gone = $this->db->insert('contacts', ['type' => 'client', 'name' => 'Some', 'source' => 'crm', 'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s')]);
        (new Links($this->db))->link('contact', $gone, 'account', '503');
        $last = date('Y-m-d H:i:s', time() - 4000);
        (new Settings($this->db))->set('reconcile_since', $last);

        $crm = $this->accountsCrm([[$this->account(501, 'ACME Ltda (novo nome)'), ['id' => 503, 'deleted' => true, 'updated_at' => '2026-12-04T11:00:00Z']]]);
        $this->worker($crm)->run();

        $get = array_values(array_filter($crm->calls, static fn ($c) => $c['path'] === '/accounts'))[0];
        $expected = gmdate('Y-m-d\TH:i:s\Z', strtotime($last) - Reconciler::MARGIN);
        $this->assertSame($expected, $get['query']['updated_since']);
        $this->assertSame('ACME Ltda (novo nome)', $this->db->value('SELECT name FROM contacts WHERE id = ?', [$contactId]));
        $this->assertTrue($this->db->value('SELECT archived_at FROM contacts WHERE id = ?', [$gone]) !== null, 'deleted account archived');
    }

    public function testReconciliationNeverOverwritesANewerWebhook(): void
    {
        $contactId = $this->db->insert('contacts', ['type' => 'client', 'name' => 'Nome do webhook', 'source' => 'crm', 'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s')]);
        $links = new Links($this->db);
        $links->link('contact', $contactId, 'account', '501');
        $links->touch('account', '501', '2026-12-04T12:00:00.000000Z');

        (new Reconciler($this->db, $this->accountsCrm([[$this->account(501, 'Nome antigo', '2026-12-04T11:00:00Z')]])))->run(null, microtime(true) + 30);
        $this->assertSame('Nome do webhook', $this->db->value('SELECT name FROM contacts WHERE id = ?', [$contactId]));
        $this->assertSame('stale', $this->db->value('SELECT status FROM integration_inbox'));

        // The same version again is a duplicate, not a second inbox row.
        (new Reconciler($this->db, $this->accountsCrm([[$this->account(501, 'Nome antigo', '2026-12-04T11:00:00Z')]])))->run(null, microtime(true) + 30);
        $this->assertSame(1, (int) $this->db->value('SELECT COUNT(*) FROM integration_inbox'));
    }

    public function testAmbiguousMatchGoesToReview(): void
    {
        $now = date('Y-m-d H:i:s');
        foreach (['A', 'B'] as $name) {
            $this->db->insert('contacts', ['type' => 'client', 'name' => $name, 'document' => '11.222.333/0001-44', 'created_at' => $now, 'updated_at' => $now]);
        }
        (new Reconciler($this->db, $this->accountsCrm([[$this->account(501, 'ACME', '2026-12-04T10:00:00Z', ['document' => '11222333000144'])]])))->run(null, microtime(true) + 30);
        $this->assertSame('review', $this->db->value('SELECT status FROM integration_inbox'));
    }

    public function testFailedListDoesNotAdvanceAndLeadsAreOptional(): void
    {
        $settings = new Settings($this->db);
        $settings->set('reconcile_since', null);
        $settings->set('sync_leads', '1');
        $failing = new FakeCrm(static fn (string $m, string $path) => $path === '/accounts' ? [500, null] : [202, []]);
        $summary = $this->worker($failing)->run();
        $this->assertSame('contas: falha (HTTP 500)', $summary['reconcile']);
        $this->assertSame(null, $settings->get('reconcile_since'));

        $summary = $this->worker($this->accountsCrm([[]]))->run();
        $this->assertSame('contas: 0 lidas, 0 aplicadas; leads: sincronização de leads desligada no CRM', $summary['reconcile']);
    }

    public function testDeletedLeadIsArchivedWhileStillALead(): void
    {
        $settings = new Settings($this->db);
        $settings->set('sync_leads', '1');
        $now = date('Y-m-d H:i:s');
        $lead = $this->db->insert('contacts', ['type' => 'lead', 'name' => 'Lead', 'source' => 'crm', 'created_at' => $now, 'updated_at' => $now]);
        (new Links($this->db))->link('contact', $lead, 'lead', '77');
        $crm = $this->accountsCrm([[]], [200, ['data' => [['id' => 77, 'deleted' => true, 'updated_at' => '2026-12-04T10:00:00Z']], 'next_cursor' => null]]);
        $summary = (new Reconciler($this->db, $crm))->run(null, microtime(true) + 30);
        $this->assertSame('contas: 0 lidas, 0 aplicadas; leads: 1 lidos, 1 aplicados', $summary);
        $this->assertTrue($this->db->value('SELECT archived_at FROM contacts WHERE id = ?', [$lead]) !== null, 'lead archived');
    }

    public function testEventIdsLookLikeTheContract(): void
    {
        $id = Reconciler::eventId('account.upserted', '501', '2026-12-04T10:00:00.000000Z');
        $this->assertTrue((bool) preg_match('/^evt_[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $id), $id);
        $this->assertSame($id, Reconciler::eventId('account.upserted', '501', '2026-12-04T10:00:00.000000Z'));
    }
}
