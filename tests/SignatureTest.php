<?php

declare(strict_types=1);

namespace Tests;

use App\Core\Crypto;
use App\Modules\Integration\Credentials;
use App\Modules\Integration\Signer;
use App\Modules\Integration\Verifier;

/** Contract §5.3 test vectors, canonical query rules and encryption at rest. */
final class SignatureTest extends TestCase
{
    private const SECRET = 'dmr_sk_test_9f8e7d6c5b4a39281706f5e4d3c2b1a0';
    private const TIMESTAMP = '1764876060';
    private const NONCE = 'n_5d41402abc4b2a76b9719d911017c592';
    private const BODY_A = '{"id":"evt_3f1c2a9e-1b7d-4c55-9a51-0d2b6e7f8a90","type":"deal.won","version":1}';

    public function testVectorA(): void
    {
        $this->assertSame('f81219022d8d729c51aaa2ecd2cfb1c9ec9511597f62493cd118cf031ad709fb', hash('sha256', self::BODY_A));
        $this->assertSame(
            'v1=dda7c319c3764d3ceaa803b166e3ffb34b804ac2c2c07620dbf00cfd6fec826b',
            Signer::sign(self::SECRET, self::TIMESTAMP, self::NONCE, 'POST', '/api/integration/v1/events', '', self::BODY_A)
        );
    }

    public function testVectorB(): void
    {
        $query = Signer::canonicalQuery('updated_since=2026-12-01T00:00:00Z&limit=100');
        $this->assertSame('limit=100&updated_since=2026-12-01T00%3A00%3A00Z', $query);
        $this->assertSame($query, Signer::canonicalQueryFromParams(['updated_since' => '2026-12-01T00:00:00Z', 'limit' => 100]));
        $this->assertSame(
            'v1=b248c71722148fac85baf22a9cf8606cc50a1e047bf421c8db276dd81dc991d0',
            Signer::sign(self::SECRET, self::TIMESTAMP, self::NONCE, 'GET', '/api/integration/v1/products', $query, '')
        );
    }

    /** The Verifier accepts both vectors exactly as written in the contract (clock fixed at their timestamp). */
    public function testVerifierAcceptsBothVectors(): void
    {
        $this->addInboundKey('dmr_erp_a1b2c3d4e5f60718', self::SECRET);
        $verifier = new Verifier($this->db, new Credentials($this->db, $this->crypto()), 'production');

        $a = $this->request('POST', '/api/integration/v1/events', self::BODY_A, [
            'Content-Type' => 'application/json',
            'X-Dmr-Key-Id' => 'dmr_erp_a1b2c3d4e5f60718',
            'X-Dmr-Timestamp' => self::TIMESTAMP,
            'X-Dmr-Nonce' => self::NONCE,
            'X-Dmr-Signature' => 'v1=dda7c319c3764d3ceaa803b166e3ffb34b804ac2c2c07620dbf00cfd6fec826b',
        ]);
        $result = $verifier->verify($a, 'events:write', (int) self::TIMESTAMP);
        $this->assertTrue($result->ok, 'Vector A rejected: ' . $result->reason);

        // Same nonce, other request: the nonce is single use per key, so use a fresh key for vector B.
        $this->addInboundKey('dmr_erp_0000000000000002', self::SECRET);
        $b = $this->request('GET', '/api/integration/v1/products?updated_since=2026-12-01T00:00:00Z&limit=100', '', [
            'X-Dmr-Key-Id' => 'dmr_erp_0000000000000002',
            'X-Dmr-Timestamp' => self::TIMESTAMP,
            'X-Dmr-Nonce' => self::NONCE,
            'X-Dmr-Signature' => 'v1=b248c71722148fac85baf22a9cf8606cc50a1e047bf421c8db276dd81dc991d0',
        ]);
        $result = $verifier->verify($b, 'catalog:read', (int) self::TIMESTAMP);
        $this->assertTrue($result->ok, 'Vector B rejected: ' . $result->reason);
    }

    public function testCanonicalQuerySortsByNameThenValueAndUsesRfc3986(): void
    {
        $this->assertSame('', Signer::canonicalQuery(''));
        $this->assertSame('a=1&a=2&b=x%20y&c=', Signer::canonicalQuery('b=x+y&a=2&c=&a=1'));
        $this->assertSame('a=1&a=2&b=x%20y&c=', Signer::canonicalQuery('c=&b=x%20y&a=1&a=2'));
        $this->assertSame('name=Jos%C3%A9%2A', Signer::canonicalQuery('name=Jos%C3%A9*'));
    }

    public function testCryptoRoundTripAndTamperDetection(): void
    {
        $crypto = Crypto::fromKey(Crypto::generateKey());
        $cipher = $crypto->encrypt('dmr_sk_secret', 'dmr_erp_0000000000000001');
        $this->assertSame('dmr_sk_secret', $crypto->decrypt($cipher, 'dmr_erp_0000000000000001'));
        $this->assertStringNotContains('dmr_sk_secret', $cipher);
        // Bound to its context: the same ciphertext cannot be reused for another key.
        $this->assertThrows(fn () => $crypto->decrypt($cipher, 'dmr_erp_0000000000000002'));
        // Any change to the ciphertext is detected.
        $raw = base64_decode(substr($cipher, 3));
        $raw[strlen($raw) - 1] = chr(ord($raw[strlen($raw) - 1]) ^ 1);
        $this->assertThrows(fn () => $crypto->decrypt('v1:' . base64_encode($raw), 'dmr_erp_0000000000000001'));
        // Another APP_KEY cannot read it.
        $this->assertThrows(fn () => Crypto::fromKey(Crypto::generateKey())->decrypt($cipher, 'dmr_erp_0000000000000001'));
        $this->assertThrows(fn () => Crypto::fromKey(''));
        $this->assertThrows(fn () => Crypto::fromKey('base64:' . base64_encode('short')));
    }

    public function testGeneratedKeysFollowTheContractFormatAndAreStoredEncrypted(): void
    {
        $credentials = new Credentials($this->db, $this->crypto());
        $key = $credentials->generateInbound(null);
        $this->assertSame(1, preg_match('/^dmr_erp_[0-9a-f]{16}$/', $key['key_id']));
        $this->assertSame(1, preg_match(Credentials::SECRET_PATTERN, $key['secret']));
        $stored = (string) $this->db->value('SELECT secret_enc FROM integration_credentials WHERE key_id = ?', [$key['key_id']]);
        $this->assertStringNotContains($key['secret'], $stored);
        $this->assertSame($key['secret'], $credentials->findActive($key['key_id'], Credentials::INBOUND)['secret']);

        // Rotation: at most two active keys per direction.
        $credentials->generateInbound(null);
        $this->assertThrows(fn () => $credentials->generateInbound(null));
        $credentials->revoke((int) $this->db->value('SELECT id FROM integration_credentials WHERE key_id = ?', [$key['key_id']]));
        $credentials->generateInbound(null);
        $this->assertSame(null, $credentials->findActive($key['key_id'], Credentials::INBOUND));
    }

    public function testOutboundKeyMustLookLikeACrmKey(): void
    {
        $credentials = new Credentials($this->db, $this->crypto());
        $secret = 'dmr_sk_' . str_repeat('ab', 32);
        $this->assertThrows(fn () => $credentials->addOutbound('dmr_erp_0123456789abcdef', $secret, null));
        $this->assertThrows(fn () => $credentials->addOutbound('dmr_crm_0123456789abcdef', 'secret', null));
        $credentials->addOutbound('dmr_crm_0123456789abcdef', $secret, null);
        $this->assertSame($secret, $credentials->currentOutbound()['secret']);
        $this->assertSame(null, $credentials->findActive('dmr_crm_0123456789abcdef', Credentials::INBOUND));
    }
}
