<?php

declare(strict_types=1);

namespace App\Modules\Integration;

use App\Core\Database;

/**
 * Transactional outbox (docs/integracao-crm.md, §1.5 and §7.1). Events are written with the same
 * Database, inside the caller's transaction, so an event exists if and only if its change committed.
 * The worker (php erp integration:work) delivers them later.
 */
final class Outbox
{
    public function __construct(private readonly Database $db)
    {
    }

    /**
     * Records one event with the full snapshot of the entity in $data.
     *
     * @param array<string, mixed> $data
     * @return string the event id
     */
    public function record(string $type, string $entityType, int|string $entityId, array $data): string
    {
        $id = 'evt_' . self::uuid4();
        $now = date('Y-m-d H:i:s');
        $envelope = [
            'id' => $id,
            'type' => $type,
            'version' => 1,
            'source' => 'erp',
            'occurred_at' => self::nowUtc(),
            'entity' => ['type' => $entityType, 'id' => (string) $entityId],
            'data' => $data,
        ];
        $this->db->insert('integration_outbox', [
            'event_id' => $id,
            'type' => $type,
            'entity_type' => $entityType,
            'entity_id' => (string) $entityId,
            'payload' => json_encode($envelope, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            'status' => 'pending',
            'attempts' => 0,
            'next_attempt_at' => $now,
            'created_at' => $now,
        ]);
        return $id;
    }

    public static function uuid4(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        $hex = bin2hex($bytes);
        return sprintf('%s-%s-%s-%s-%s', substr($hex, 0, 8), substr($hex, 8, 4), substr($hex, 12, 4), substr($hex, 16, 4), substr($hex, 20));
    }

    /** Current time in UTC with microseconds, e.g. 2026-12-04T19:21:00.123456Z. */
    public static function nowUtc(): string
    {
        return (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d\TH:i:s.u\Z');
    }
}
