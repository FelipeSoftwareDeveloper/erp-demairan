<?php

declare(strict_types=1);

namespace App\Modules\Integration;

use App\Core\Database;
use App\Modules\Integration\Handlers\AccountHandler;
use App\Modules\Integration\Handlers\DealHandler;
use App\Modules\Integration\Handlers\InvalidEventData;
use App\Modules\Integration\Handlers\LeadHandler;
use App\Modules\Integration\Handlers\Outcome;
use DateTimeImmutable;
use DateTimeZone;
use PDOException;
use Throwable;

/**
 * Idempotent inbox of events received from the CRM (docs/integracao-crm.md, §7.1).
 * Each event id is stored once (unique index); a repeated id is reported as a duplicate and not reprocessed.
 */
final class Inbox
{
    /** Event types the CRM sends to the ERP (§7.2). */
    public const TYPES = ['account.upserted', 'account.deleted', 'lead.upserted', 'lead.converted', 'deal.won', 'deal.reopened'];

    public function __construct(private readonly Database $db)
    {
    }

    /**
     * Validates the envelope. Returns the normalized event, or null when it is malformed.
     *
     * @return array{id: string, type: string, occurred_at: string, entity_type: string, entity_id: string, data: array<mixed>}|null
     */
    public static function parseEnvelope(mixed $event): ?array
    {
        if (!is_array($event)) {
            return null;
        }
        $id = $event['id'] ?? null;
        $type = $event['type'] ?? null;
        $entity = $event['entity'] ?? null;
        if (!is_string($id) || !preg_match('/^evt_[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $id)
            || !is_string($type) || !in_array($type, self::TYPES, true)
            || ($event['version'] ?? null) !== 1
            || ($event['source'] ?? null) !== 'crm'
            || !is_array($entity) || !is_string($entity['type'] ?? null) || !preg_match('/^[a-z_]{1,30}$/', $entity['type'])
            || !(is_string($entity['id'] ?? null) || is_int($entity['id'] ?? null)) || !preg_match('/^[A-Za-z0-9_-]{1,40}$/', (string) $entity['id'])
            || !is_array($event['data'] ?? null)) {
            return null;
        }
        $occurredAt = self::normalizeTime($event['occurred_at'] ?? null);
        if ($occurredAt === null) {
            return null;
        }
        return [
            'id' => $id,
            'type' => $type,
            'occurred_at' => $occurredAt,
            'entity_type' => $entity['type'],
            'entity_id' => (string) $entity['id'],
            'data' => $event['data'],
        ];
    }

    /**
     * ISO-8601 with an explicit zone → "YYYY-MM-DDTHH:MM:SS.uuuuuuZ" in UTC, so stored values compare as strings.
     */
    public static function normalizeTime(mixed $value): ?string
    {
        if (!is_string($value) || !preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d{1,6})?(Z|[+-]\d{2}:\d{2})$/', $value)) {
            return null;
        }
        try {
            return (new DateTimeImmutable($value))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z');
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Stores the event once.
     *
     * @param array{id: string, type: string, occurred_at: string, entity_type: string, entity_id: string, data: array<mixed>} $event
     * @return int|null inbox row id when new, null when the id was already received
     */
    public function receive(array $event, string $rawBody): ?int
    {
        if ($this->db->value('SELECT id FROM integration_inbox WHERE event_id = ?', [$event['id']])) {
            return null;
        }
        try {
            return $this->db->insert('integration_inbox', [
                'event_id' => $event['id'],
                'type' => $event['type'],
                'entity_type' => $event['entity_type'],
                'entity_id' => $event['entity_id'],
                'occurred_at' => $event['occurred_at'],
                'payload' => $rawBody,
                'status' => 'pending',
                'attempts' => 0,
                'received_at' => date('Y-m-d H:i:s'),
            ]);
        } catch (PDOException) {
            // Same id inserted concurrently: the unique index decides.
            if ($this->db->value('SELECT id FROM integration_inbox WHERE event_id = ?', [$event['id']])) {
                return null;
            }
            throw new \RuntimeException('Falha ao gravar o evento na inbox.');
        }
    }

    /**
     * Applies a stored event, in one transaction: ordering check, handler, link time, inbox status.
     * Events older than the last one applied to the same entity are marked "stale" and not applied.
     * A handler exception rolls everything back and marks the event "failed" (the worker retries it);
     * InvalidEventData marks it "invalid" (not retried).
     *
     * @param int|string|null $force review decision: existing contact id, or "new"
     * @return string the resulting status
     */
    public function process(int $inboxId, int|string|null $force = null): string
    {
        $row = $this->db->find('integration_inbox', $inboxId);
        if ($row === null || in_array($row['status'], ['processed', 'stale', 'ignored', 'invalid'], true)) {
            return (string) ($row['status'] ?? 'missing');
        }
        $event = self::parseEnvelope(json_decode((string) $row['payload'], true));
        $now = date('Y-m-d H:i:s');
        if ($event === null) {
            $this->finish($inboxId, 'invalid', 'Envelope inválido.');
            return 'invalid';
        }

        try {
            $outcome = $this->db->transaction(function () use ($event, $force, $inboxId, $now): ?Outcome {
                $links = new Links($this->db);
                $last = $links->lastOccurred($event['entity_type'], $event['entity_id']);
                if ($last !== null && strcmp($event['occurred_at'], $last) < 0) {
                    $this->db->update('integration_inbox', ['status' => 'stale', 'error' => null, 'processed_at' => $now], 'id = ?', [$inboxId]);
                    return null;
                }
                $outcome = $this->dispatch($event, $links, $force);
                if ($outcome === null) {
                    return null; // not handled yet: stays pending
                }
                if ($outcome->status === Outcome::PROCESSED) {
                    $links->touch($event['entity_type'], $event['entity_id'], $event['occurred_at']);
                }
                $this->db->update('integration_inbox', [
                    'status' => $outcome->status,
                    'error' => $outcome->note === null ? null : mb_substr($outcome->note, 0, 255),
                    'processed_at' => $outcome->status === Outcome::REVIEW ? null : $now,
                ], 'id = ?', [$inboxId]);
                return $outcome;
            });
        } catch (InvalidEventData $e) {
            $this->finish($inboxId, 'invalid', $e->getMessage());
            return 'invalid';
        } catch (Throwable $e) {
            error_log('integration inbox: ' . $e);
            $this->db->run(
                "UPDATE integration_inbox SET status = 'failed', attempts = attempts + 1, error = ? WHERE id = ?",
                [mb_substr(get_class($e) . ': ' . $e->getMessage(), 0, 255), $inboxId]
            );
            return 'failed';
        }
        return (string) $this->db->value('SELECT status FROM integration_inbox WHERE id = ?', [$inboxId]);
    }

    /** @param array{type: string, entity_id: string, data: array<mixed>} $event */
    private function dispatch(array $event, Links $links, int|string|null $force): ?Outcome
    {
        $data = $event['data'];
        return match ($event['type']) {
            'account.upserted' => (new AccountHandler($this->db, $links))->upserted($data, $event['entity_id'], $force),
            'account.deleted' => (new AccountHandler($this->db, $links))->deleted($data, $event['entity_id']),
            'lead.upserted' => (new LeadHandler($this->db, $links))->upserted($data, $event['entity_id'], $force),
            'lead.converted' => (new LeadHandler($this->db, $links))->converted($data, $event['entity_id']),
            'deal.won' => (new DealHandler($this->db, $links))->won($data, $event['entity_id'], $event['occurred_at'], $force),
            'deal.reopened' => (new DealHandler($this->db, $links))->reopened($data, $event['entity_id']),
            default => null,
        };
    }

    private function finish(int $inboxId, string $status, string $error): void
    {
        $this->db->update('integration_inbox', [
            'status' => $status,
            'error' => mb_substr($error, 0, 255),
            'processed_at' => date('Y-m-d H:i:s'),
        ], 'id = ?', [$inboxId]);
    }
}
