<?php

declare(strict_types=1);

namespace App\Modules\Integration;

use App\Core\Database;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Reconciliation of CRM accounts and leads (docs/integracao-crm.md, §9): fixes what a lost webhook left behind.
 *  - hourly: GET /accounts?updated_since=<last run − 5 min> (and /leads when lead sync is on);
 *  - nightly (from 02:00, once a day): full sweep without updated_since.
 * Each item goes through the inbox as a synthetic account.upserted / account.deleted / lead.upserted event
 * whose occurred_at is the item's updated_at, so ordering, idempotency and the review list work as for
 * webhooks: an item older than the last event applied is "stale"; the same version twice is a duplicate.
 * A deleted lead archives its ERP contact while it is still a lead.
 */
final class Reconciler
{
    public const MARGIN = 300;
    public const NIGHT_HOUR = 2;
    public const PAGE = 200;

    public function __construct(private readonly Database $db, private readonly CrmTransport $client)
    {
    }

    /** Runs the hourly or the nightly pass when due. Returns a short summary for the command output. */
    public function runIfDue(float $deadline): string
    {
        $settings = new Settings($this->db);
        $last = $settings->get('reconcile_since');
        $fullOn = $settings->get('reconcile_full_on');
        $full = $last === null || ($fullOn !== date('Y-m-d') && (int) date('G') >= self::NIGHT_HOUR);
        if (!$full && strtotime((string) $last) > time() - 3600) {
            return 'em dia';
        }
        return $this->run($full ? null : (string) $last, $deadline);
    }

    /**
     * @param string|null $sinceLocal local datetime of the previous run start, or null for a full sweep
     */
    public function run(?string $sinceLocal, float $deadline): string
    {
        $startedLocal = date('Y-m-d H:i:s');
        $query = [];
        if ($sinceLocal !== null) {
            $query['updated_since'] = (new DateTimeImmutable($sinceLocal, new DateTimeZone(date_default_timezone_get())))
                ->modify('-' . self::MARGIN . ' seconds')->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
        }
        $settings = new Settings($this->db);

        $accounts = $this->pass('/accounts', 'account', $query, $deadline);
        if (is_string($accounts)) {
            return 'contas: ' . $accounts;
        }
        $summary = sprintf('contas: %d lidas, %d aplicadas', $accounts[0], $accounts[1]);
        if ($settings->bool('sync_leads')) {
            $leads = $this->pass('/leads', 'lead', $query, $deadline);
            if (is_string($leads)) {
                return $summary . '; leads: ' . $leads;
            }
            $summary .= sprintf('; leads: %d lidos, %d aplicados', $leads[0], $leads[1]);
        }

        $settings->set('reconcile_since', $startedLocal);
        if ($sinceLocal === null) {
            $settings->set('reconcile_full_on', date('Y-m-d'));
        }
        return $summary;
    }

    /**
     * Reads every page of one list and applies each item.
     *
     * @param array<string, string> $query
     * @return array{0: int, 1: int}|string [read, applied], or an error (nothing is marked done)
     */
    private function pass(string $path, string $kind, array $query, float $deadline): array|string
    {
        $read = 0;
        $applied = 0;
        $cursor = null;
        do {
            if (microtime(true) > $deadline) {
                return 'tempo esgotado, continua na próxima execução';
            }
            $params = $query + ['limit' => (string) self::PAGE] + ($cursor === null ? [] : ['cursor' => $cursor]);
            $result = $this->client->request('GET', $path, $params);
            $status = $result['status'];
            $ok = $status === 200 && is_array($result['json']) && is_array($result['json']['data'] ?? null);
            IntegrationLog::write($this->db, 'out', "GET $path", $status ?: null, $result['latency_ms'], $ok ? null : ($result['error'] ?? "HTTP $status"));
            if ($kind === 'lead' && $status === 403 && (($result['json']['error']['code'] ?? null) === 'leads_sync_disabled')) {
                return 'sincronização de leads desligada no CRM';
            }
            if (!$ok) {
                return 'falha (' . ($result['error'] ?? "HTTP $status") . ')';
            }
            foreach ($result['json']['data'] as $item) {
                $read++;
                if (is_array($item) && $this->apply($kind, $item)) {
                    $applied++;
                }
            }
            $next = $result['json']['next_cursor'] ?? null;
            $cursor = is_string($next) && $next !== '' ? $next : null;
        } while ($cursor !== null);
        return [$read, $applied];
    }

    /** @param array<string, mixed> $item */
    private function apply(string $kind, array $item): bool
    {
        $id = $item['id'] ?? null;
        $updatedAt = Inbox::normalizeTime($item['updated_at'] ?? null);
        if ($updatedAt === null || !((is_int($id) && $id > 0) || (is_string($id) && preg_match('/^[A-Za-z0-9_-]{1,40}$/', $id)))) {
            return false;
        }
        $deleted = ($item['deleted'] ?? false) === true;
        if ($kind === 'lead' && $deleted) {
            return $this->archiveLead((string) $id);
        }
        $data = $item;
        unset($data['updated_at'], $data['deleted']);
        $type = $kind === 'account' ? ($deleted ? 'account.deleted' : 'account.upserted') : 'lead.upserted';
        $raw = (string) json_encode([
            'id' => self::eventId($type, (string) $id, $updatedAt),
            'type' => $type,
            'version' => 1,
            'source' => 'crm',
            'occurred_at' => $updatedAt,
            'entity' => ['type' => $kind, 'id' => (string) $id],
            'data' => $deleted ? ['id' => $id] : $data,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $event = Inbox::parseEnvelope(json_decode($raw, true));
        if ($event === null) {
            return false;
        }
        $inbox = new Inbox($this->db);
        $inboxId = $inbox->receive($event, $raw);
        return $inboxId !== null && $inbox->process($inboxId) === 'processed';
    }

    private function archiveLead(string $leadId): bool
    {
        $contactId = (new Links($this->db))->local('lead', $leadId, 'contact');
        if ($contactId === null) {
            return false;
        }
        $now = date('Y-m-d H:i:s');
        return $this->db->update('contacts', ['archived_at' => $now, 'updated_at' => $now], "id = ? AND type = 'lead' AND archived_at IS NULL", [$contactId]) > 0;
    }

    /** Stable id per item version: the nightly sweep of an unchanged account is a cheap duplicate. */
    public static function eventId(string $type, string $id, string $updatedAt): string
    {
        $h = sha1("reconcile|$type|$id|$updatedAt");
        $variant = dechex(8 + (hexdec($h[16]) & 3));
        return sprintf('evt_%s-%s-4%s-%s%s-%s', substr($h, 0, 8), substr($h, 8, 4), substr($h, 13, 3), $variant, substr($h, 17, 3), substr($h, 20, 12));
    }
}
