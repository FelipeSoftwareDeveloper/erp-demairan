<?php

declare(strict_types=1);

namespace Tests;

use App\Core\HttpException;
use App\Modules\Integration\Credentials;
use App\Modules\Integration\Outbox;
use App\Modules\Integration\Settings;

/** Phase 6: Administração → Integração com o CRM, and the archived contacts toggle. */
final class IntegrationAdminTest extends TestCase
{
    public function setUp(): void
    {
        parent::setUp();
        $this->actAs('admin');
    }

    public function testOnlyAdminsGetIn(): void
    {
        $this->actAs('manager');
        $this->assertThrows(fn () => $this->screen('GET', '/admin/integration'));
        try {
            $this->screen('GET', '/admin/integration');
        } catch (HttpException $e) {
            $this->assertSame(403, $e->status);
        }
    }

    public function testPageRenders(): void
    {
        $body = $this->screen('GET', '/admin/integration')->body;
        foreach (['Integração com o CRM', 'Testar conexão', 'Revisão de vínculos', 'Gerar chave', 'Últimas requisições'] as $text) {
            $this->assertTrue(str_contains($body, $text), "shows $text");
        }
    }

    public function testGeneratedSecretIsShownOnceAndStoredEncrypted(): void
    {
        $response = $this->screen('POST', '/admin/integration/keys/inbound');
        preg_match('/(dmr_erp_[0-9a-f]{16}).*?(dmr_sk_[0-9a-f]{64})/s', $response->body, $m);
        $this->assertSame(3, count($m), 'key_id and secret on the page');
        $this->assertSame('no-store', $response->headers['Cache-Control'] ?? null);

        $row = $this->db->one('SELECT * FROM integration_credentials');
        $this->assertSame([$m[1], 'inbound'], [$row['key_id'], $row['direction']]);
        $this->assertStringNotContains($m[2], (string) $row['secret_enc'], 'secret not in clear');
        $this->assertSame($m[2], (new Credentials($this->db, $this->crypto()))->findActive($m[1], 'inbound')['secret']);

        $again = $this->screen('GET', '/admin/integration')->body;
        $this->assertTrue(str_contains($again, $m[1]), 'key_id listed');
        $this->assertStringNotContains($m[2], $again, 'secret never shown again');
    }

    public function testOutboundKeyAndRevoke(): void
    {
        $secret = 'dmr_sk_' . str_repeat('ab', 32);
        $this->screen('POST', '/admin/integration/keys/outbound', ['key_id' => 'dmr_crm_00112233aabbccdd', 'secret' => $secret]);
        $this->assertStringNotContains($secret, $this->screen('GET', '/admin/integration')->body);
        $id = (int) $this->db->value('SELECT id FROM integration_credentials');
        $this->screen('POST', "/admin/integration/keys/$id/revoke");
        $this->assertSame('revoked', $this->db->value('SELECT status FROM integration_credentials'));

        $this->screen('POST', '/admin/integration/keys/outbound', ['key_id' => 'nao-e-chave', 'secret' => $secret], $flash);
        $this->assertSame('danger', $flash['type']);
    }

    public function testSettingsRequireHttpsAndKeepTheCookieWriteOnly(): void
    {
        $this->screen('POST', '/admin/integration/settings', ['crm_base_url' => 'http://crm.example.com', 'enabled' => '1'], $flash);
        $this->assertSame('danger', $flash['type']);
        $this->assertFalse((new Settings($this->db))->enabled());

        $this->screen('POST', '/admin/integration/settings', ['crm_base_url' => 'https://crm.example.com/', 'enabled' => '1', 'antibot_cookie' => 'humans_21909=1']);
        $settings = new Settings($this->db);
        $this->assertSame(['https://crm.example.com', true], [$settings->crmBaseUrl(), $settings->enabled()]);
        $this->assertSame('humans_21909=1', $settings->antibotCookie($this->crypto()));
        $this->assertStringNotContains('humans_21909', $this->screen('GET', '/admin/integration')->body);

        // Saving again with the field empty keeps the cookie; the checkbox removes it.
        $this->screen('POST', '/admin/integration/settings', ['crm_base_url' => 'https://crm.example.com', 'enabled' => '1']);
        $this->assertSame('humans_21909=1', (new Settings($this->db))->antibotCookie($this->crypto()));
        $this->screen('POST', '/admin/integration/settings', ['crm_base_url' => 'https://crm.example.com', 'enabled' => '1', 'clear_cookie' => '1']);
        $this->assertSame('', (new Settings($this->db))->antibotCookie($this->crypto()));
    }

    public function testTestConnectionExplainsWhatIsMissing(): void
    {
        $this->screen('POST', '/admin/integration/test', [], $flash);
        $this->assertSame(['danger', 'Informe a URL do CRM.'], [$flash['type'], $flash['text']]);
        (new Settings($this->db))->set('crm_base_url', 'https://crm.example.com');
        $this->screen('POST', '/admin/integration/test', [], $flash);
        $this->assertSame('Cadastre a chave ERP → CRM (gerada no CRM).', $flash['text']);
    }

    public function testResendAndSyncCatalog(): void
    {
        $this->enableIntegration();
        (new Outbox($this->db))->record('product.upserted', 'product', 1, ['id' => 1]);
        $this->db->update('integration_outbox', ['status' => 'dead', 'attempts' => 9, 'last_error' => 'HTTP 503'], '1 = 1');
        $body = $this->screen('GET', '/admin/integration')->body;
        $this->assertTrue(str_contains($body, 'HTTP 503') && str_contains($body, 'Desistiu'), 'dead event listed');

        $id = (int) $this->db->value('SELECT id FROM integration_outbox');
        $this->screen('POST', "/admin/integration/outbox/$id/resend");
        $this->assertSame('pending', $this->db->value('SELECT status FROM integration_outbox'));

        $this->db->run('DELETE FROM integration_outbox');
        $active = $this->createProduct();
        $this->createProduct(['active' => 0]);
        $this->screen('POST', '/admin/integration/sync/catalog');
        $this->assertSame([(string) $active], array_column($this->db->all("SELECT entity_id FROM integration_outbox WHERE type = 'product.upserted'"), 'entity_id'));
    }

    public function testReviewIsResolvedByChoosingAContact(): void
    {
        $this->enableIntegration();
        $now = date('Y-m-d H:i:s');
        $ids = [];
        foreach (['ACME Matriz', 'ACME Filial'] as $name) {
            $ids[] = $this->db->insert('contacts', ['type' => 'client', 'name' => $name, 'document' => '11.222.333/0001-44', 'created_at' => $now, 'updated_at' => $now]);
        }
        $outsider = $this->db->insert('contacts', ['type' => 'client', 'name' => 'Outro', 'created_at' => $now, 'updated_at' => $now]);
        $body = (string) json_encode(['id' => 'evt_' . Outbox::uuid4(), 'type' => 'account.upserted', 'version' => 1, 'source' => 'crm', 'occurred_at' => '2026-12-04T10:00:00Z',
            'entity' => ['type' => 'account', 'id' => '501'], 'data' => ['id' => 501, 'name' => 'ACME Ltda', 'document' => '11222333000144']]);
        $this->addInboundKey('dmr_erp_0011223344556677', $secret = 'dmr_sk_' . bin2hex(random_bytes(32)));
        $this->signedCall('POST', '/api/integration/v1/events', $body, 'dmr_erp_0011223344556677', $secret);
        $inboxId = (int) $this->db->value("SELECT id FROM integration_inbox WHERE status = 'review'");

        $page = $this->screen('GET', '/admin/integration')->body;
        $this->assertTrue(str_contains($page, 'ACME Matriz') && str_contains($page, 'ACME Filial'), 'both candidates offered');

        $this->screen('POST', "/admin/integration/inbox/$inboxId/resolve", ['contact' => (string) $outsider], $flash);
        $this->assertSame('danger', $flash['type'], 'only a suggested contact can be chosen');

        $this->screen('POST', "/admin/integration/inbox/$inboxId/resolve", ['contact' => (string) $ids[1]]);
        $this->assertSame('processed', $this->db->value('SELECT status FROM integration_inbox WHERE id = ?', [$inboxId]));
        $this->assertSame(['ACME Ltda', 'crm'], array_values($this->db->one('SELECT name, source FROM contacts WHERE id = ?', [$ids[1]])));
    }

    public function testArchivedContactsToggle(): void
    {
        $now = date('Y-m-d H:i:s');
        $this->db->insert('contacts', ['type' => 'client', 'name' => 'Ativo', 'created_at' => $now, 'updated_at' => $now]);
        $this->db->insert('contacts', ['type' => 'client', 'name' => 'Arquivado', 'archived_at' => $now, 'created_at' => $now, 'updated_at' => $now]);
        $list = $this->screen('GET', '/crm/contacts')->body;
        $this->assertTrue(str_contains($list, 'Ver arquivados') && str_contains($list, 'Ativo'), 'toggle shown');
        $this->assertStringNotContains('Arquivado<', $list);
    }
}
