<?php

declare(strict_types=1);

namespace Tests;

use App\Core\Response;
use App\Modules\Integration\Credentials;
use App\Modules\Integration\Signer;
use App\Modules\Integration\Verifier;

/** /ping, /events and every rejection case of contract §11.2, through the whole app. */
final class IntegrationApiTest extends TestCase
{
    private const KEY = 'dmr_erp_00112233445566aa';
    private string $secret;

    public function setUp(): void
    {
        parent::setUp();
        $this->secret = 'dmr_sk_' . bin2hex(random_bytes(32));
        $this->addInboundKey(self::KEY, $this->secret);
        $this->enableIntegration();
    }

    private function event(string $id = 'evt_3f1c2a9e-1b7d-4c55-9a51-0d2b6e7f8a90'): string
    {
        return (string) json_encode([
            'id' => $id,
            'type' => 'account.upserted',
            'version' => 1,
            'source' => 'crm',
            'occurred_at' => '2026-12-04T19:21:00.123456Z',
            'entity' => ['type' => 'account', 'id' => '981'],
            'data' => ['id' => 981, 'name' => 'ACME'],
        ]);
    }

    private function assertUnauthorized(Response $response, int $status = 401, string $message = ''): void
    {
        $this->assertSame($status, $response->status, $message);
        $this->assertSame(['error' => ['code' => 'unauthorized']], $this->json($response), $message);
    }

    public function testPing(): void
    {
        $response = $this->signedCall('GET', '/api/integration/v1/ping', '', self::KEY, $this->secret);
        $this->assertSame(200, $response->status);
        $data = $this->json($response);
        $this->assertSame(true, $data['ok']);
        $this->assertSame('erp', $data['system']);
        $this->assertSame('erp.test', $data['instance']);
        $this->assertSame('BRL', $data['currency']);
        $this->assertSame(1, $data['contract_version']);
        $this->assertSame(1, preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', $data['server_time']));
        $this->assertSame(false, isset($response->headers['Access-Control-Allow-Origin']), 'No CORS on the integration API');
        $this->assertTrue($this->db->value('SELECT last_used_at FROM integration_credentials WHERE key_id = ?', [self::KEY]) !== null, 'last_used_at updated');
    }

    public function testEventIsStoredOnceAndRepeatIsADuplicate(): void
    {
        $first = $this->signedCall('POST', '/api/integration/v1/events', $this->event(), self::KEY, $this->secret);
        $this->assertSame(202, $first->status);
        $this->assertSame(['received' => true, 'id' => 'evt_3f1c2a9e-1b7d-4c55-9a51-0d2b6e7f8a90'], $this->json($first));

        $again = $this->signedCall('POST', '/api/integration/v1/events', $this->event(), self::KEY, $this->secret);
        $this->assertSame(200, $again->status);
        $this->assertSame(['duplicate' => true], $this->json($again));
        $this->assertSame(1, (int) $this->db->value('SELECT COUNT(*) FROM integration_inbox'));
        $this->assertSame('2026-12-04T19:21:00.123456Z', $this->db->value('SELECT occurred_at FROM integration_inbox'));
    }

    public function testMalformedEventIs422(): void
    {
        // Contract vector A body: valid signature, but not a full envelope.
        $body = '{"id":"evt_3f1c2a9e-1b7d-4c55-9a51-0d2b6e7f8a90","type":"deal.won","version":1}';
        $response = $this->signedCall('POST', '/api/integration/v1/events', $body, self::KEY, $this->secret);
        $this->assertSame(422, $response->status);
        $this->assertSame(0, (int) $this->db->value('SELECT COUNT(*) FROM integration_inbox'));

        $response = $this->signedCall('POST', '/api/integration/v1/events', 'not json', self::KEY, $this->secret);
        $this->assertSame(422, $response->status);
    }

    public function testWrongSignature(): void
    {
        $this->assertUnauthorized($this->signedCall('GET', '/api/integration/v1/ping', '', self::KEY, 'dmr_sk_' . str_repeat('0', 64)));
    }

    public function testAlteredBody(): void
    {
        $response = $this->signedCall('POST', '/api/integration/v1/events', $this->event(), self::KEY, $this->secret, [
            'signed_body' => $this->event('evt_00000000-0000-4000-8000-000000000000'),
        ]);
        $this->assertUnauthorized($response);
        $this->assertSame(0, (int) $this->db->value('SELECT COUNT(*) FROM integration_inbox'));
    }

    public function testAlteredQuery(): void
    {
        $headers = $this->signedHeaders('GET', '/api/integration/v1/ping?limit=100', '', self::KEY, $this->secret);
        $response = $this->app->respond($this->request('GET', '/api/integration/v1/ping?limit=200', '', $headers));
        $this->assertUnauthorized($response);
    }

    public function testRevokedKey(): void
    {
        $this->db->update('integration_credentials', ['status' => 'revoked', 'revoked_at' => date('Y-m-d H:i:s')], 'key_id = ?', [self::KEY]);
        $this->assertUnauthorized($this->signedCall('GET', '/api/integration/v1/ping', '', self::KEY, $this->secret));
    }

    public function testUnknownKeyAndOutboundKeyAreRejected(): void
    {
        $this->assertUnauthorized($this->signedCall('GET', '/api/integration/v1/ping', '', 'dmr_erp_ffffffffffffffff', $this->secret));
        // A key meant to sign ERP → CRM calls cannot authenticate calls into the ERP.
        $secret = 'dmr_sk_' . str_repeat('cd', 32);
        (new Credentials($this->db, $this->crypto()))->addOutbound('dmr_crm_0123456789abcdef', $secret, null);
        $this->assertUnauthorized($this->signedCall('GET', '/api/integration/v1/ping', '', 'dmr_crm_0123456789abcdef', $secret));
    }

    public function testTimestampOutsideWindow(): void
    {
        $this->assertUnauthorized($this->signedCall('GET', '/api/integration/v1/ping', '', self::KEY, $this->secret, ['timestamp' => time() - 301]));
        $this->assertUnauthorized($this->signedCall('GET', '/api/integration/v1/ping', '', self::KEY, $this->secret, ['timestamp' => time() + 301]));
        $this->assertSame(200, $this->signedCall('GET', '/api/integration/v1/ping', '', self::KEY, $this->secret, ['timestamp' => time() - 290])->status);
    }

    public function testRepeatedNonce(): void
    {
        $nonce = Signer::newNonce();
        $this->assertSame(200, $this->signedCall('GET', '/api/integration/v1/ping', '', self::KEY, $this->secret, ['nonce' => $nonce])->status);
        $this->assertUnauthorized($this->signedCall('GET', '/api/integration/v1/ping', '', self::KEY, $this->secret, ['nonce' => $nonce]));
    }

    public function testNonceIsNotBurnedByAnInvalidSignature(): void
    {
        $nonce = Signer::newNonce();
        $this->assertUnauthorized($this->signedCall('GET', '/api/integration/v1/ping', '', self::KEY, 'dmr_sk_' . str_repeat('0', 64), ['nonce' => $nonce]));
        $this->assertSame(200, $this->signedCall('GET', '/api/integration/v1/ping', '', self::KEY, $this->secret, ['nonce' => $nonce])->status);
    }

    public function testWrongScopeIs403(): void
    {
        $this->addInboundKey('dmr_erp_00112233445566bb', $this->secret, 'catalog:read');
        $response = $this->signedCall('POST', '/api/integration/v1/events', $this->event(), 'dmr_erp_00112233445566bb', $this->secret);
        $this->assertUnauthorized($response, 403);
        $this->assertSame(0, (int) $this->db->value('SELECT COUNT(*) FROM integration_inbox'));
    }

    public function testHttpRejectedOutsideLocal(): void
    {
        // testing/production: plain http is refused, even for localhost.
        $this->assertUnauthorized($this->signedCall('GET', '/api/integration/v1/ping', '', self::KEY, $this->secret, [], false, 'localhost'));

        $credentials = new Credentials($this->db, $this->crypto());
        $production = new Verifier($this->db, $credentials, 'production');
        $local = new Verifier($this->db, $credentials, 'local');
        $call = fn (string $host) => $this->request('GET', '/api/integration/v1/ping', '', $this->signedHeaders('GET', '/api/integration/v1/ping', '', self::KEY, $this->secret), false, $host);

        $this->assertSame('plain http', $production->verify($call('localhost'), null)->reason);
        $this->assertTrue($local->verify($call('localhost'), null)->ok);
        $this->assertTrue($local->verify($call('127.0.0.1'), null)->ok);
        $this->assertTrue($local->verify($call('host.docker.internal'), null)->ok);
        $this->assertSame('plain http', $local->verify($call('erp.example.com'), null)->reason);
    }

    public function testForwardedProtoCountsOnlyWithTrustProxy(): void
    {
        $credentials = new Credentials($this->db, $this->crypto());
        $headers = fn () => $this->signedHeaders('GET', '/api/integration/v1/ping', '', self::KEY, $this->secret, ['headers' => ['X-Forwarded-Proto' => 'https']]);
        $this->assertSame('plain http', (new Verifier($this->db, $credentials, 'production'))->verify($this->request('GET', '/api/integration/v1/ping', '', $headers(), false), null)->reason);
        $this->assertTrue((new Verifier($this->db, $credentials, 'production', true))->verify($this->request('GET', '/api/integration/v1/ping', '', $headers(), false), null)->ok);
    }

    public function testBodyOverOneMegabyte(): void
    {
        $body = '{"pad":"' . str_repeat('a', Verifier::MAX_BODY) . '"}';
        $this->assertUnauthorized($this->signedCall('POST', '/api/integration/v1/events', $body, self::KEY, $this->secret));
    }

    public function testBodyMustBeJson(): void
    {
        $response = $this->signedCall('POST', '/api/integration/v1/events', $this->event(), self::KEY, $this->secret, [
            'headers' => ['Content-Type' => 'text/plain'],
        ]);
        $this->assertUnauthorized($response);
    }

    public function testMissingOrMalformedHeaders(): void
    {
        $this->assertUnauthorized($this->app->respond($this->request('GET', '/api/integration/v1/ping')));
        $this->assertUnauthorized($this->signedCall('GET', '/api/integration/v1/ping', '', self::KEY, $this->secret, ['headers' => ['X-Dmr-Signature' => 'v2=abc']]));
        $this->assertUnauthorized($this->signedCall('GET', '/api/integration/v1/ping', '', self::KEY, $this->secret, ['nonce' => 'short']));
    }

    public function testRateLimit(): void
    {
        $now = date('Y-m-d H:i:s');
        $expires = date('Y-m-d H:i:s', time() + 600);
        $this->db->transaction(function () use ($now, $expires): void {
            for ($i = 0; $i < Verifier::RATE_LIMIT; $i++) {
                $this->db->insert('integration_nonces', ['key_id' => self::KEY, 'nonce' => 'n_' . str_pad((string) $i, 32, '0', STR_PAD_LEFT), 'created_at' => $now, 'expires_at' => $expires]);
            }
        });
        $response = $this->signedCall('GET', '/api/integration/v1/ping', '', self::KEY, $this->secret);
        $this->assertUnauthorized($response, 429);
        $this->assertSame('60', $response->headers['Retry-After'] ?? null);
    }

    public function testDisabledIntegrationAnswers503(): void
    {
        (new \App\Modules\Integration\Settings($this->db))->set('enabled', '0');
        $response = $this->signedCall('GET', '/api/integration/v1/ping', '', self::KEY, $this->secret);
        $this->assertSame(503, $response->status);

        $this->enableIntegration();
        $this->app->modules->setEnabled('integration', false);
        try {
            $this->assertSame(503, $this->signedCall('GET', '/api/integration/v1/ping', '', self::KEY, $this->secret)->status);
        } finally {
            $this->app->modules->setEnabled('integration', true);
        }
    }

    public function testFailuresAreLoggedWithoutSecretsOrSignatures(): void
    {
        $headers = $this->signedHeaders('POST', '/api/integration/v1/events', $this->event(), self::KEY, 'dmr_sk_' . str_repeat('1', 64));
        $this->app->respond($this->request('POST', '/api/integration/v1/events', $this->event(), $headers));

        $row = $this->db->one('SELECT * FROM integration_log ORDER BY id DESC LIMIT 1');
        $this->assertSame('bad signature', $row['error']);
        $this->assertSame(401, (int) $row['http_status']);
        $this->assertSame(self::KEY, $row['key_id']);
        $dump = json_encode($this->db->all('SELECT * FROM integration_log'));
        $this->assertStringNotContains(substr($headers['X-Dmr-Signature'], 3), $dump);
        $this->assertStringNotContains($this->secret, $dump);
        $this->assertStringNotContains('ACME', $dump);
    }

    public function testUnknownMethodAnswersJson(): void
    {
        $response = $this->app->respond($this->request('DELETE', '/api/integration/v1/ping'));
        $this->assertSame(405, $response->status);
        $this->assertSame(['error' => ['code' => 'method_not_allowed']], $this->json($response));
    }
}
