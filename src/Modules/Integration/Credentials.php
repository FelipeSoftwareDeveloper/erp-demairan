<?php

declare(strict_types=1);

namespace App\Modules\Integration;

use App\Core\Crypto;
use App\Core\Database;
use RuntimeException;

/**
 * Integration credentials (docs/integracao-crm.md, §4).
 *  - inbound:  CRM → ERP. Generated here (key_id dmr_erp_…); the CRM signs with it and the ERP verifies.
 *  - outbound: ERP → CRM. Generated in the CRM (key_id dmr_crm_…) and pasted here; the ERP signs with it.
 * Secrets are stored encrypted (AES-256-GCM, bound to the key_id). At most two active keys per direction,
 * so a key can be rotated: create the new one, configure the other side, test, revoke the old one.
 */
final class Credentials
{
    public const INBOUND = 'inbound';
    public const OUTBOUND = 'outbound';
    public const MAX_ACTIVE = 2;

    /** Scopes granted to each direction. */
    public const SCOPES = [
        self::INBOUND => ['catalog:read', 'sales:read', 'events:write'],
        self::OUTBOUND => ['accounts:read', 'events:write'],
    ];

    public const KEY_ID_PATTERN = '/^dmr_(crm|erp)_[0-9a-f]{16}$/';
    public const SECRET_PATTERN = '/^dmr_sk_[0-9a-f]{64}$/';

    public function __construct(private readonly Database $db, private readonly Crypto $crypto)
    {
    }

    /**
     * Creates a CRM → ERP key. The secret is returned only here: show it once and never store it in clear.
     *
     * @return array{key_id: string, secret: string}
     */
    public function generateInbound(?int $userId): array
    {
        $this->assertRoom(self::INBOUND);
        $keyId = 'dmr_erp_' . bin2hex(random_bytes(8));
        $secret = 'dmr_sk_' . bin2hex(random_bytes(32));
        $this->store($keyId, $secret, self::INBOUND, $userId);
        return ['key_id' => $keyId, 'secret' => $secret];
    }

    /** Saves an ERP → CRM key generated in the CRM. */
    public function addOutbound(string $keyId, string $secret, ?int $userId): void
    {
        $keyId = trim($keyId);
        $secret = trim($secret);
        if (!preg_match('/^dmr_crm_[0-9a-f]{16}$/', $keyId)) {
            throw new RuntimeException('O key_id do CRM tem o formato dmr_crm_ seguido de 16 caracteres hexadecimais.');
        }
        if (!preg_match(self::SECRET_PATTERN, $secret)) {
            throw new RuntimeException('O segredo tem o formato dmr_sk_ seguido de 64 caracteres hexadecimais.');
        }
        if ($this->db->value('SELECT id FROM integration_credentials WHERE key_id = ?', [$keyId])) {
            throw new RuntimeException('Esta chave já está cadastrada.');
        }
        $this->assertRoom(self::OUTBOUND);
        $this->store($keyId, $secret, self::OUTBOUND, $userId);
    }

    public function revoke(int $id): void
    {
        $now = date('Y-m-d H:i:s');
        $this->db->update('integration_credentials', ['status' => 'revoked', 'revoked_at' => $now, 'updated_at' => $now], "id = ? AND status = 'active'", [$id]);
    }

    /** Active key with this id and direction, with its secret decrypted, or null. */
    public function findActive(string $keyId, string $direction): ?array
    {
        $row = $this->db->one(
            "SELECT * FROM integration_credentials WHERE key_id = ? AND direction = ? AND status = 'active' AND revoked_at IS NULL",
            [$keyId, $direction]
        );
        if ($row === null) {
            return null;
        }
        $row['secret'] = $this->crypto->decrypt((string) $row['secret_enc'], $row['key_id']);
        $row['scope_list'] = array_values(array_filter(explode(' ', (string) $row['scopes'])));
        return $row;
    }

    /** Newest active outbound key (used to sign requests to the CRM), or null. */
    public function currentOutbound(): ?array
    {
        $keyId = $this->db->value(
            "SELECT key_id FROM integration_credentials WHERE direction = ? AND status = 'active' ORDER BY id DESC LIMIT 1",
            [self::OUTBOUND]
        );
        return $keyId === null ? null : $this->findActive((string) $keyId, self::OUTBOUND);
    }

    /** @return list<array<string, mixed>> keys without secrets, newest first */
    public function list(): array
    {
        return $this->db->all(
            'SELECT id, key_id, direction, scopes, status, last_used_at, revoked_at, created_at FROM integration_credentials ORDER BY id DESC'
        );
    }

    public function touch(int $id): void
    {
        $this->db->update('integration_credentials', ['last_used_at' => date('Y-m-d H:i:s')], 'id = ?', [$id]);
    }

    private function assertRoom(string $direction): void
    {
        $active = (int) $this->db->value(
            "SELECT COUNT(*) FROM integration_credentials WHERE direction = ? AND status = 'active'",
            [$direction]
        );
        if ($active >= self::MAX_ACTIVE) {
            throw new RuntimeException('Já há duas chaves ativas nesta direção. Revogue a mais antiga antes de criar outra.');
        }
    }

    private function store(string $keyId, string $secret, string $direction, ?int $userId): void
    {
        $now = date('Y-m-d H:i:s');
        $this->db->insert('integration_credentials', [
            'key_id' => $keyId,
            'secret_enc' => $this->crypto->encrypt($secret, $keyId),
            'direction' => $direction,
            'scopes' => implode(' ', self::SCOPES[$direction]),
            'status' => 'active',
            'created_by' => $userId,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }
}
