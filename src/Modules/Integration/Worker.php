<?php

declare(strict_types=1);

namespace App\Modules\Integration;

use App\Core\Database;
use App\Modules\Sales\SalesService;
use Throwable;

/**
 * One run of `php erp integration:work` (docs/integracao-crm.md, §7.5 and §10), meant for the cPanel cron
 * every minute. The command holds a flock so two runs never overlap. Steps:
 *  1. overdue invoices (each becomes invoice.upserted even when nobody opens a screen);
 *  2. inbox events that failed with an exception, again (up to MAX_INBOX_ATTEMPTS);
 *  3. outbox delivery, with the contract backoff; 400/401/403/404/422 are permanent ("failed");
 *  4. account (and lead) reconciliation: hourly with updated_since, full sweep once a night;
 *  5. cleanup: expired nonces, log and delivered events older than 30 days.
 * With the integration off only step 5 runs (§10: stop queueing and sending).
 */
final class Worker
{
    /** Wait before retry n (1-based), from §7.5. After the last one the event is "dead". */
    public const BACKOFF = [60, 300, 900, 3600, 10800, 21600, 43200, 86400];
    public const PERMANENT = [400, 401, 403, 404, 422];
    public const MAX_INBOX_ATTEMPTS = 8;
    public const BATCH = 100;
    public const KEEP_DAYS = 30;

    /** @var callable(): CrmTransport */
    private $transport;

    /**
     * @param callable(): CrmTransport $transport builds the client; may throw RuntimeException when not configured
     * @param float $budget seconds this run may spend sending, so the next cron run does not pile up
     */
    public function __construct(private readonly Database $db, callable $transport, private readonly float $budget = 45.0)
    {
        $this->transport = $transport;
    }

    /** @return array<string, int|string> what happened, for the command output */
    public function run(): array
    {
        $started = microtime(true);
        $summary = [];
        $settings = new Settings($this->db);
        if ($settings->enabled()) {
            (new SalesService($this->db))->refreshOverdue();
            $summary['inbox'] = $this->retryInbox();
            try {
                $client = ($this->transport)();
            } catch (Throwable $e) {
                $client = null;
                $summary['skipped'] = $e->getMessage();
            }
            if ($client !== null) {
                $summary += $this->deliver($client, $started);
                $summary['reconcile'] = (new Reconciler($this->db, $client))->runIfDue($started + $this->budget);
            }
        } else {
            $summary['skipped'] = 'integração desligada';
        }
        $summary['cleaned'] = $this->cleanup();
        $settings->set('worker_last_run', date('Y-m-d H:i:s'));
        return $summary;
    }

    /** Inbox rows left "pending" or "failed" by an exception are applied again. */
    public function retryInbox(): int
    {
        $rows = $this->db->all(
            "SELECT id FROM integration_inbox WHERE (status = 'failed' AND attempts < ?) OR (status = 'pending' AND received_at < ?)
             ORDER BY id LIMIT " . self::BATCH,
            [self::MAX_INBOX_ATTEMPTS, date('Y-m-d H:i:s', time() - 60)]
        );
        $inbox = new Inbox($this->db);
        foreach ($rows as $row) {
            $inbox->process((int) $row['id']);
        }
        return count($rows);
    }

    /**
     * Sends due events, oldest first, one per request. Each event is a full snapshot and the CRM drops
     * older ones per entity, so a retry never needs to hold back newer events.
     *
     * @return array{sent: int, retry: int, failed: int, dead: int}
     */
    public function deliver(CrmTransport $client, float $started): array
    {
        $count = ['sent' => 0, 'retry' => 0, 'failed' => 0, 'dead' => 0];
        $rows = $this->db->all(
            "SELECT id, event_id, type, payload, attempts FROM integration_outbox
             WHERE status = 'pending' AND (next_attempt_at IS NULL OR next_attempt_at <= ?) ORDER BY id LIMIT " . self::BATCH,
            [date('Y-m-d H:i:s')]
        );
        foreach ($rows as $row) {
            if (microtime(true) - $started > $this->budget) {
                break;
            }
            $result = $client->request('POST', '/events', [], null, (string) $row['payload']);
            $count[$this->record($row, $result)]++;
        }
        return $count;
    }

    /**
     * Stores the outcome of one delivery.
     *
     * @param array<string, mixed> $row
     * @param array{status: int, error: ?string, latency_ms: int} $result
     * @return string sent | retry | failed | dead
     */
    private function record(array $row, array $result): string
    {
        $status = $result['status'];
        $attempts = (int) $row['attempts'] + 1;
        $now = date('Y-m-d H:i:s');
        $error = $result['error'] ?? ($status >= 200 && $status < 300 ? null : "HTTP $status");
        IntegrationLog::write($this->db, 'out', 'POST /events', $status ?: null, $result['latency_ms'], $error, null, (string) $row['type']);

        if ($status >= 200 && $status < 300) {
            $this->db->update('integration_outbox', ['status' => 'sent', 'attempts' => $attempts, 'sent_at' => $now, 'last_error' => null, 'next_attempt_at' => null], 'id = ?', [$row['id']]);
            return 'sent';
        }
        if (in_array($status, self::PERMANENT, true)) {
            $this->db->update('integration_outbox', ['status' => 'failed', 'attempts' => $attempts, 'last_error' => mb_substr((string) $error, 0, 255), 'next_attempt_at' => null], 'id = ?', [$row['id']]);
            return 'failed';
        }
        // 408/409/425/429/5xx, other codes and network errors: try again later.
        if ($attempts > count(self::BACKOFF)) {
            $this->db->update('integration_outbox', ['status' => 'dead', 'attempts' => $attempts, 'last_error' => mb_substr((string) $error, 0, 255), 'next_attempt_at' => null], 'id = ?', [$row['id']]);
            return 'dead';
        }
        $this->db->update('integration_outbox', [
            'attempts' => $attempts,
            'last_error' => mb_substr((string) $error, 0, 255),
            'next_attempt_at' => date('Y-m-d H:i:s', time() + self::BACKOFF[$attempts - 1]),
        ], 'id = ?', [$row['id']]);
        return 'retry';
    }

    /** Puts a failed or dead event back in the queue ("Reenviar"). */
    public static function resend(Database $db, int $outboxId): void
    {
        $db->update('integration_outbox', ['status' => 'pending', 'attempts' => 0, 'next_attempt_at' => date('Y-m-d H:i:s'), 'last_error' => null], "id = ? AND status IN ('failed', 'dead')", [$outboxId]);
    }

    private function cleanup(): int
    {
        $now = date('Y-m-d H:i:s');
        $old = date('Y-m-d H:i:s', time() - self::KEEP_DAYS * 86400);
        $removed = 0;
        $removed += $this->db->run('DELETE FROM integration_nonces WHERE expires_at < ?', [$now])->rowCount();
        $removed += $this->db->run('DELETE FROM integration_log WHERE created_at < ?', [$old])->rowCount();
        $removed += $this->db->run("DELETE FROM integration_outbox WHERE status = 'sent' AND sent_at < ?", [$old])->rowCount();
        return $removed;
    }
}
