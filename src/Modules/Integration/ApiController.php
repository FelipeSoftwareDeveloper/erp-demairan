<?php

declare(strict_types=1);

namespace App\Modules\Integration;

use App\Core\Controller;
use App\Core\Crypto;
use App\Core\Request;
use App\Core\Response;
use Throwable;

/**
 * /api/integration/v1 endpoints called by the CRM (docs/integracao-crm.md, §6).
 * Every action starts with guard(): integration on, then the full signature check of §5.2.
 * Failures answer a generic body; the reason goes to integration_log only.
 */
final class ApiController extends Controller
{
    public const CONTRACT_VERSION = 1;

    /** GET /ping: tests credential and clock. Any valid key, no scope needed. */
    public function ping(Request $request): Response
    {
        return $this->guarded($request, null, function (): Response {
            $host = (string) parse_url($this->app->url(), PHP_URL_HOST);
            return Response::json([
                'ok' => true,
                'system' => 'erp',
                'instance' => $host !== '' ? $host : (string) $this->app->config['name'],
                'currency' => 'BRL',
                'server_time' => gmdate('Y-m-d\TH:i:s\Z'),
                'contract_version' => self::CONTRACT_VERSION,
            ]);
        });
    }

    /** POST /events: stores one event in the idempotent inbox. */
    public function events(Request $request): Response
    {
        return $this->guarded($request, 'events:write', function (VerifyResult $auth) use ($request): Response {
            try {
                $decoded = json_decode($auth->body, true, 64, JSON_THROW_ON_ERROR);
            } catch (Throwable) {
                $decoded = null;
            }
            $event = Inbox::parseEnvelope($decoded);
            if ($event === null) {
                $this->log($request, 422, 'invalid event envelope', $auth->keyId, is_array($decoded) && is_string($decoded['type'] ?? null) ? $decoded['type'] : null);
                return self::error('invalid_event', 422);
            }
            $inbox = new Inbox($this->db);
            $inboxId = $inbox->receive($event, $auth->body);
            if ($inboxId === null) {
                $this->log($request, 200, 'duplicate', $auth->keyId, $event['type']);
                return Response::json(['duplicate' => true], 200);
            }
            // Applied right away; a failure stays in the inbox for the worker to retry (§7.5).
            $status = $inbox->process($inboxId);
            if ($status === 'stale') {
                $this->log($request, 200, 'stale', $auth->keyId, $event['type']);
                return Response::json(['received' => true, 'stale' => true], 200);
            }
            $this->log($request, 202, in_array($status, ['processed', 'pending'], true) ? null : $status, $auth->keyId, $event['type']);
            return Response::json(['received' => true, 'id' => $event['id']], 202);
        });
    }

    /**
     * GET /products?updated_since=&cursor=&limit= (catalog:read). Paginated as in §6.4:
     * without updated_since only active products; with it, inactive ones too, so the copy can switch them off.
     */
    public function products(Request $request): Response
    {
        return $this->guarded($request, 'catalog:read', function () use ($request): Response {
            $params = self::listParams($request);
            if ($params === null) {
                return self::error('invalid_parameter', 422);
            }
            return $this->page(
                'SELECT ' . Representations::PRODUCT_COLUMNS,
                'products',
                $params[0] === null ? ['active = 1'] : [],
                [],
                $params,
                static fn (array $row): array => Representations::product($row),
            );
        });
    }

    /**
     * GET /customers/{crm_account_id}/orders (sales:read): orders of the ERP client linked to the CRM account,
     * cancelled ones included, paginated as in §6.4. Each item is the order.updated data plus updated_at.
     * Unknown account → 404 not_found.
     */
    public function customerOrders(Request $request, int|string $account): Response
    {
        $account = (string) $account; // the router hands numeric segments over as int
        return $this->guarded($request, 'sales:read', function () use ($request, $account): Response {
            $params = self::listParams($request);
            if ($params === null) {
                return self::error('invalid_parameter', 422);
            }
            $contactId = $this->customer($account);
            if ($contactId === null) {
                return self::error('not_found', 404);
            }
            $links = new Links($this->db);
            return $this->page(
                'SELECT id, number, status, total, order_date, created_at, updated_at',
                'orders',
                ['contact_id = ?'],
                [$contactId],
                $params,
                static fn (array $row): array => Representations::order($row, $account, $links->remote('order', (int) $row['id'], 'opportunity'))
                    + ['updated_at' => Representations::utc($row['updated_at'], $row['created_at'])],
            );
        });
    }

    /**
     * GET /customers/{crm_account_id}/invoices (sales:read): invoices of the linked client with
     * amount, paid amount and status (pending, partial, paid, overdue, cancelled), paginated as in §6.4.
     * Each item is the invoice.upserted data plus updated_at.
     */
    public function customerInvoices(Request $request, int|string $account): Response
    {
        $account = (string) $account;
        return $this->guarded($request, 'sales:read', function () use ($request, $account): Response {
            $params = self::listParams($request);
            if ($params === null) {
                return self::error('invalid_parameter', 422);
            }
            $contactId = $this->customer($account);
            if ($contactId === null) {
                return self::error('not_found', 404);
            }
            (new \App\Modules\Sales\SalesService($this->db))->refreshOverdue();
            return $this->page(
                'SELECT id, number, order_id, issue_date, due_date, amount, paid_amount, status, created_at, updated_at',
                'invoices',
                ['contact_id = ?'],
                [$contactId],
                $params,
                static fn (array $row): array => Representations::invoice($row, $account)
                    + ['updated_at' => Representations::utc($row['updated_at'], $row['created_at'])],
            );
        });
    }

    /** ERP contact linked to a CRM account id, or null (also for an id that is not a valid CRM id). */
    private function customer(string $account): ?int
    {
        if (!preg_match('/^[A-Za-z0-9_-]{1,40}$/', $account)) {
            return null;
        }
        return (new Links($this->db))->local('account', $account, 'contact');
    }

    /**
     * Keyset page over (updated_at, id) as in §6.4: {"data": [...], "next_cursor": "..."|null}.
     *
     * @param list<string> $where extra conditions
     * @param list<mixed> $bind their values
     * @param array{0: ?string, 1: ?array{0: string, 1: int}, 2: int} $params from listParams()
     * @param callable(array<string, mixed>): array<string, mixed> $map row → representation
     */
    private function page(string $select, string $table, array $where, array $bind, array $params, callable $map): Response
    {
        [$since, $cursor, $limit] = $params;
        $sortAt = "COALESCE(updated_at, created_at, '1970-01-01 00:00:00')";
        if ($since !== null) {
            $where[] = "$sortAt >= ?";
            $bind[] = $since;
        }
        if ($cursor !== null) {
            $where[] = "($sortAt > ? OR ($sortAt = ? AND id > ?))";
            array_push($bind, $cursor[0], $cursor[0], $cursor[1]);
        }
        $rows = $this->db->all(
            "$select, $sortAt AS sort_at FROM $table" . ($where ? ' WHERE ' . implode(' AND ', $where) : '')
            . " ORDER BY $sortAt, id LIMIT " . ($limit + 1),
            $bind
        );
        $next = null;
        if (count($rows) > $limit) {
            $rows = array_slice($rows, 0, $limit);
            $last = $rows[$limit - 1];
            $next = Cursor::encode((string) $last['sort_at'], (int) $last['id']);
        }
        return Response::json(['data' => array_map($map, $rows), 'next_cursor' => $next]);
    }

    /** GET /products/{id} (catalog:read). Inactive products are returned too, with "active": false. */
    public function product(Request $request, int $id): Response
    {
        return $this->guarded($request, 'catalog:read', function () use ($id): Response {
            $row = $this->db->one('SELECT ' . Representations::PRODUCT_COLUMNS . ' FROM products WHERE id = ?', [$id]);
            return $row === null ? self::error('not_found', 404) : Response::json(Representations::product($row));
        });
    }

    /**
     * updated_since (ISO-8601 → local datetime), cursor and limit (default 100, capped at 200).
     *
     * @return array{0: ?string, 1: ?array{0: string, 1: int}, 2: int}|null null when a parameter is invalid
     */
    private static function listParams(Request $request): ?array
    {
        $since = null;
        $rawSince = $request->query['updated_since'] ?? null;
        if ($rawSince !== null && $rawSince !== '') {
            $since = is_string($rawSince) ? Representations::localFromIso($rawSince) : null;
            if ($since === null) {
                return null;
            }
        }
        $cursor = null;
        $rawCursor = $request->query['cursor'] ?? null;
        if ($rawCursor !== null && $rawCursor !== '') {
            $cursor = is_string($rawCursor) ? Cursor::decode($rawCursor) : null;
            if ($cursor === null) {
                return null;
            }
        }
        $limit = 100;
        $rawLimit = $request->query['limit'] ?? null;
        if ($rawLimit !== null && $rawLimit !== '') {
            if (!is_string($rawLimit) || !ctype_digit($rawLimit) || (int) $rawLimit < 1) {
                return null;
            }
            $limit = min(200, (int) $rawLimit);
        }
        return [$since, $cursor, $limit];
    }

    /**
     * Runs $action only for an enabled integration and a request that passes the Verifier.
     *
     * @param callable(VerifyResult): Response $action
     */
    private function guarded(Request $request, ?string $scope, callable $action): Response
    {
        $started = microtime(true);
        try {
            if (!$this->app->modules->enabled('integration') || !(new Settings($this->db))->enabled()) {
                $this->log($request, 503, 'integration disabled', null, null, $started);
                return self::error('unavailable', 503);
            }
            $verifier = new Verifier(
                $this->db,
                new Credentials($this->db, Crypto::fromKey((string) $this->app->config['app_key'])),
                (string) $this->app->config['env'],
                (bool) $this->app->config['trust_proxy'],
            );
            $result = $verifier->verify($request, $scope);
            if (!$result->ok) {
                $this->log($request, $result->status, $result->reason, $result->keyId, null, $started);
                $response = self::error('unauthorized', $result->status);
                if ($result->status === 429) {
                    $response->headers['Retry-After'] = '60';
                }
                return $response;
            }
            $response = $action($result);
            if ($request->method === 'GET') {
                $this->log($request, $response->status, null, $result->keyId, null, $started);
            }
            return $response;
        } catch (Throwable $e) {
            error_log('integration api: ' . $e);
            $this->log($request, 500, get_class($e) . ': ' . $e->getMessage(), null, null, $started);
            return self::error('server_error', 500);
        }
    }

    public static function error(string $code, int $status): Response
    {
        $response = Response::json(['error' => ['code' => $code]], $status);
        $response->headers['Cache-Control'] = 'no-store';
        return $response;
    }

    private function log(Request $request, int $status, ?string $error, ?string $keyId, ?string $eventType = null, ?float $started = null): void
    {
        IntegrationLog::write(
            $this->db,
            'in',
            $request->method . ' ' . $request->path,
            $status,
            $started === null ? null : (int) round((microtime(true) - $started) * 1000),
            $error,
            $keyId,
            $eventType,
        );
    }
}
