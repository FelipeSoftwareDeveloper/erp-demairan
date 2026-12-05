<?php

declare(strict_types=1);

namespace Tests;

use App\Core\App;
use App\Core\Crypto;
use App\Core\Database;
use App\Core\Request;
use App\Core\Response;
use App\Modules\Integration\Settings;
use App\Modules\Integration\Signer;
use RuntimeException;

final class AssertionFailed extends RuntimeException
{
}

/** Base class: assertions, a clean database per test and helpers to call the app over "HTTP". */
abstract class TestCase
{
    protected Database $db;

    public function __construct(protected App $app)
    {
        $this->db = $app->db;
    }

    /** Empties every table (the schema stays), so each test starts from zero. */
    public function setUp(): void
    {
        $this->db->exec('PRAGMA foreign_keys = OFF');
        $tables = $this->db->all("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT IN ('migrations', 'sqlite_sequence')");
        foreach ($tables as $table) {
            $this->db->exec('DELETE FROM ' . $table['name']);
        }
        $this->db->exec('PRAGMA foreign_keys = ON');
        $_SESSION = [];
        $this->app->auth->actAs(null);
    }

    /** Signs in (for this process only) as a new user with the given role. */
    protected function actAs(string $role = 'admin'): int
    {
        $now = date('Y-m-d H:i:s');
        $id = $this->db->insert('users', [
            'name' => ucfirst($role), 'email' => $role . bin2hex(random_bytes(3)) . '@erp.test',
            'password_hash' => 'x', 'role' => $role, 'active' => 1, 'created_at' => $now, 'updated_at' => $now,
        ]);
        $this->app->auth->actAs($this->db->find('users', $id));
        return $id;
    }

    /**
     * Calls a screen route as the signed-in user, the same way the MCP bridge does
     * (module switch and abilities apply; no CSRF). Returns the response; a flash message, if any, in $flash.
     *
     * @param array<string, mixed> $body
     */
    protected function screen(string $method, string $path, array $body = [], ?array &$flash = null): Response
    {
        $route = $this->app->router->match($method, $path) ?? throw new AssertionFailed("No route $method $path");
        $_SESSION['_flash_next'] = [];
        $body = array_map(static fn ($v) => is_bool($v) ? ($v ? '1' : '0') : (is_scalar($v) ? (string) $v : $v), $body);
        $response = $this->app->invoke($route, new Request($method, $path, [], $body, [], ['REQUEST_METHOD' => $method]));
        $flash = $_SESSION['_flash_next']['message'] ?? null;
        return $response;
    }

    /** @param array<string, mixed> $overrides */
    protected function createProduct(array $overrides = []): int
    {
        $now = date('Y-m-d H:i:s');
        return $this->db->insert('products', $overrides + [
            'sku' => 'SKU-' . strtoupper(bin2hex(random_bytes(3))), 'name' => 'Plano Pro', 'type' => 'saas_plan',
            'description' => null, 'unit' => 'month', 'billing_cycle' => 'monthly', 'price' => '490.00', 'unit_cost' => '123.45',
            'track_stock' => 0, 'stock_qty' => '0', 'min_stock' => '0', 'active' => 1, 'created_at' => $now, 'updated_at' => $now,
        ]);
    }

    /** @return list<array<string, mixed>> outbox envelopes, oldest first */
    protected function outbox(): array
    {
        return array_map(
            static fn (array $row): array => json_decode((string) $row['payload'], true),
            $this->db->all('SELECT payload FROM integration_outbox ORDER BY id')
        );
    }

    // ---- assertions ------------------------------------------------------

    protected function assertTrue(mixed $value, string $message = 'Expected true'): void
    {
        if ($value !== true) {
            throw new AssertionFailed($message . ' (got ' . var_export($value, true) . ')');
        }
    }

    protected function assertFalse(mixed $value, string $message = 'Expected false'): void
    {
        if ($value !== false) {
            throw new AssertionFailed($message . ' (got ' . var_export($value, true) . ')');
        }
    }

    protected function assertSame(mixed $expected, mixed $actual, string $message = ''): void
    {
        if ($expected !== $actual) {
            throw new AssertionFailed(trim($message . ' Expected ' . var_export($expected, true) . ', got ' . var_export($actual, true)));
        }
    }

    protected function assertStringNotContains(string $needle, string $haystack, string $message = ''): void
    {
        if ($needle !== '' && str_contains($haystack, $needle)) {
            throw new AssertionFailed(trim($message . " Did not expect to find '$needle'."));
        }
    }

    /** @param callable(): void $fn */
    protected function assertThrows(callable $fn, string $message = 'Expected an exception'): void
    {
        try {
            $fn();
        } catch (\Throwable) {
            return;
        }
        throw new AssertionFailed($message);
    }

    // ---- integration helpers ----------------------------------------------

    protected function crypto(): Crypto
    {
        return Crypto::fromKey((string) $this->app->config['app_key']);
    }

    protected function enableIntegration(): void
    {
        (new Settings($this->db))->set('enabled', '1');
    }

    /** Stores an inbound (CRM → ERP) key with a known secret. */
    protected function addInboundKey(string $keyId, string $secret, string $scopes = 'catalog:read sales:read events:write', string $status = 'active'): int
    {
        $now = date('Y-m-d H:i:s');
        return $this->db->insert('integration_credentials', [
            'key_id' => $keyId,
            'secret_enc' => $this->crypto()->encrypt($secret, $keyId),
            'direction' => 'inbound',
            'scopes' => $scopes,
            'status' => $status,
            'revoked_at' => $status === 'revoked' ? $now : null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    /**
     * Builds the server array of a request, as PHP would see it.
     *
     * @param array<string, string> $headers
     * @return array<string, string>
     */
    protected function server(string $method, string $uri, string $body, array $headers, bool $https = true, string $host = 'erp.test'): array
    {
        $server = [
            'REQUEST_METHOD' => $method,
            'REQUEST_URI' => $uri,
            'QUERY_STRING' => str_contains($uri, '?') ? explode('?', $uri, 2)[1] : '',
            'HTTP_HOST' => $host,
            'SERVER_PORT' => $https ? '443' : '80',
        ];
        if ($https) {
            $server['HTTPS'] = 'on';
        }
        if ($body !== '') {
            $server['CONTENT_LENGTH'] = (string) strlen($body);
        }
        foreach ($headers as $name => $value) {
            $key = strtoupper(str_replace('-', '_', $name));
            $server[$key === 'CONTENT_TYPE' ? 'CONTENT_TYPE' : 'HTTP_' . $key] = $value;
        }
        return $server;
    }

    /** @param array<string, string> $headers */
    protected function request(string $method, string $uri, string $body = '', array $headers = [], bool $https = true, string $host = 'erp.test'): Request
    {
        $path = '/' . trim(rawurldecode((string) parse_url($uri, PHP_URL_PATH)), '/');
        parse_str((string) parse_url($uri, PHP_URL_QUERY), $query);
        return (new Request($method, $path, $query, [], [], $this->server($method, $uri, $body, $headers, $https, $host)))->withRawBody($body);
    }

    /** Signs and sends a request through the whole app (router, App::respond, controller). */
    protected function signedCall(string $method, string $uri, string $body, string $keyId, string $secret, array $override = [], bool $https = true, string $host = 'erp.test'): Response
    {
        return $this->app->respond($this->request($method, $uri, $body, $this->signedHeaders($method, $uri, $body, $keyId, $secret, $override), $https, $host));
    }

    /** @return array<string, string> */
    protected function signedHeaders(string $method, string $uri, string $body, string $keyId, string $secret, array $override = []): array
    {
        $timestamp = (string) ($override['timestamp'] ?? time());
        $nonce = $override['nonce'] ?? Signer::newNonce();
        $path = (string) parse_url($uri, PHP_URL_PATH);
        $query = Signer::canonicalQuery((string) parse_url($uri, PHP_URL_QUERY));
        $headers = [
            'X-Dmr-Key-Id' => $keyId,
            'X-Dmr-Timestamp' => $timestamp,
            'X-Dmr-Nonce' => $nonce,
            'X-Dmr-Signature' => Signer::sign($secret, $timestamp, $nonce, $method, $path, $query, $override['signed_body'] ?? $body),
        ];
        if ($body !== '') {
            $headers['Content-Type'] = 'application/json';
        }
        return array_merge($headers, $override['headers'] ?? []);
    }

    /** @return array<mixed> */
    protected function json(Response $response): array
    {
        $data = json_decode($response->body, true);
        if (!is_array($data)) {
            throw new AssertionFailed('Response is not JSON: ' . substr($response->body, 0, 200));
        }
        return $data;
    }
}
