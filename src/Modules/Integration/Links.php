<?php

declare(strict_types=1);

namespace App\Modules\Integration;

use App\Core\Database;

/**
 * Links between ERP records and CRM records (table crm_links, docs/integracao-crm.md §3 and §8).
 *   local_type:  contact | order | proposal
 *   remote_type: account | lead | opportunity | quote
 * remote_occurred_at keeps the occurred_at of the last event applied to the remote entity (ordering, §7.1).
 */
final class Links
{
    public function __construct(private readonly Database $db)
    {
    }

    /** Local id linked to a remote record, or null. */
    public function local(string $remoteType, string|int $remoteId, string $localType): ?int
    {
        $id = $this->db->value(
            'SELECT local_id FROM crm_links WHERE remote_type = ? AND remote_id = ? AND local_type = ?',
            [$remoteType, (string) $remoteId, $localType]
        );
        return $id === null ? null : (int) $id;
    }

    /** Remote id linked to a local record, or null. */
    public function remote(string $localType, int $localId, string $remoteType): ?string
    {
        $id = $this->db->value(
            'SELECT remote_id FROM crm_links WHERE local_type = ? AND local_id = ? AND remote_type = ? ORDER BY id DESC LIMIT 1',
            [$localType, $localId, $remoteType]
        );
        return $id === null ? null : (string) $id;
    }

    public function isLinked(string $localType, int $localId): bool
    {
        return (bool) $this->db->value('SELECT COUNT(*) FROM crm_links WHERE local_type = ? AND local_id = ?', [$localType, $localId]);
    }

    /** Creates the link, or points an existing one for the same remote record to $localId. */
    public function link(string $localType, int $localId, string $remoteType, string|int $remoteId): void
    {
        $now = date('Y-m-d H:i:s');
        $existing = $this->db->value(
            'SELECT id FROM crm_links WHERE remote_type = ? AND remote_id = ? AND local_type = ?',
            [$remoteType, (string) $remoteId, $localType]
        );
        if ($existing !== null) {
            $this->db->update('crm_links', ['local_id' => $localId, 'synced_at' => $now], 'id = ?', [(int) $existing]);
            return;
        }
        $this->db->insert('crm_links', [
            'local_type' => $localType,
            'local_id' => $localId,
            'remote_type' => $remoteType,
            'remote_id' => (string) $remoteId,
            'remote_occurred_at' => null,
            'synced_at' => $now,
        ]);
    }

    /** occurred_at of the last event applied to this remote entity, or null. */
    public function lastOccurred(string $remoteType, string|int $remoteId): ?string
    {
        $value = $this->db->value(
            'SELECT MAX(remote_occurred_at) FROM crm_links WHERE remote_type = ? AND remote_id = ?',
            [$remoteType, (string) $remoteId]
        );
        return $value === null ? null : (string) $value;
    }

    /** Records that an event of $occurredAt was applied to the remote entity. */
    public function touch(string $remoteType, string|int $remoteId, string $occurredAt): void
    {
        $this->db->update(
            'crm_links',
            ['remote_occurred_at' => $occurredAt, 'synced_at' => date('Y-m-d H:i:s')],
            'remote_type = ? AND remote_id = ?',
            [$remoteType, (string) $remoteId]
        );
    }
}
