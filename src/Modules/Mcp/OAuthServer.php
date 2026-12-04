<?php

declare(strict_types=1);

namespace App\Modules\Mcp;

use App\Core\Database;

/**
 * OAuth 2.1 rules used by the MCP connection: public clients with PKCE (S256),
 * Dynamic Client Registration, opaque tokens stored as hashes, refresh token rotation.
 */
final class OAuthServer
{
    public const SCOPE = 'erp';
    public const ACCESS_TTL = 3600;              // 1 hour
    public const REFRESH_TTL = 60 * 60 * 24 * 30; // 30 days
    public const CODE_TTL = 300;                 // 5 minutes

    public function __construct(private readonly Database $db)
    {
    }

    public static function hash(string $token): string
    {
        return hash('sha256', $token);
    }

    private static function random(int $bytes = 32): string
    {
        return rtrim(strtr(base64_encode(random_bytes($bytes)), '+/', '-_'), '=');
    }

    private static function at(int $seconds): string
    {
        return date('Y-m-d H:i:s', time() + $seconds);
    }

    /**
     * Allowed redirect URIs: HTTPS anywhere, or HTTP on loopback (desktop and CLI clients).
     * Fragments are forbidden by OAuth.
     */
    public static function validRedirectUri(mixed $uri): bool
    {
        if (!is_string($uri) || strlen($uri) > 500 || str_contains($uri, '#')) {
            return false;
        }
        $parts = parse_url($uri);
        if (!$parts || empty($parts['scheme']) || empty($parts['host'])) {
            return false;
        }
        $scheme = strtolower($parts['scheme']);
        $host = strtolower(trim($parts['host'], '[]'));
        if (!preg_match('/^[a-z0-9.:-]+$/', $host)) {
            return false; // the origin goes into a CSP header on the consent screen
        }
        return $scheme === 'https'
            || ($scheme === 'http' && in_array($host, ['localhost', '127.0.0.1', '::1'], true));
    }

    /**
     * Dynamic Client Registration (RFC 7591).
     *
     * @param array<string, mixed> $meta
     * @return array{0: array<string, mixed>|null, 1: string|null} [response, error description]
     */
    public function register(array $meta): array
    {
        $uris = $meta['redirect_uris'] ?? null;
        if (!is_array($uris) || !$uris || count($uris) > 10) {
            return [null, 'redirect_uris é obrigatório (lista com até 10 URLs).'];
        }
        foreach ($uris as $uri) {
            if (!self::validRedirectUri($uri)) {
                return [null, 'redirect_uri inválido: use https:// ou http://localhost.'];
            }
        }
        $method = (string) ($meta['token_endpoint_auth_method'] ?? 'none');
        if (!in_array($method, ['none', 'client_secret_post', 'client_secret_basic'], true)) {
            return [null, 'token_endpoint_auth_method não suportado.'];
        }
        $grants = $meta['grant_types'] ?? ['authorization_code', 'refresh_token'];
        if (!is_array($grants) || array_diff($grants, ['authorization_code', 'refresh_token'])) {
            return [null, 'Só authorization_code e refresh_token são suportados.'];
        }

        $name = is_string($meta['client_name'] ?? null) ? trim($meta['client_name']) : '';
        $name = mb_substr($name !== '' ? $name : 'Cliente MCP', 0, 150);
        $clientId = 'mcp_' . self::random(18);
        $secret = $method === 'none' ? null : self::random(32);
        $now = date('Y-m-d H:i:s');

        $this->db->insert('oauth_clients', [
            'client_id' => $clientId,
            'secret_hash' => $secret ? self::hash($secret) : null,
            'name' => $name,
            'redirect_uris' => json_encode(array_values($uris), JSON_UNESCAPED_SLASHES),
            'auth_method' => $method,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $response = [
            'client_id' => $clientId,
            'client_id_issued_at' => time(),
            'client_name' => $name,
            'redirect_uris' => array_values($uris),
            'grant_types' => ['authorization_code', 'refresh_token'],
            'response_types' => ['code'],
            'token_endpoint_auth_method' => $method,
            'scope' => self::SCOPE,
        ];
        if ($secret !== null) {
            $response['client_secret'] = $secret;
            $response['client_secret_expires_at'] = 0;
        }
        return [$response, null];
    }

    /** @return array<string, mixed>|null */
    public function client(string $clientId): ?array
    {
        $client = $this->db->one('SELECT * FROM oauth_clients WHERE client_id = ?', [$clientId]);
        if ($client) {
            $client['redirect_uris'] = json_decode((string) $client['redirect_uris'], true) ?: [];
        }
        return $client;
    }

    /** Confidential clients must present their secret; public clients rely on PKCE. */
    public function authenticateClient(array $client, ?string $secret): bool
    {
        if ($client['secret_hash'] === null) {
            return true;
        }
        return $secret !== null && hash_equals((string) $client['secret_hash'], self::hash($secret));
    }

    public function issueCode(array $client, int $userId, string $redirectUri, string $challenge, string $scope, ?string $resource): string
    {
        $code = self::random(32);
        $this->db->insert('oauth_codes', [
            'code_hash' => self::hash($code),
            'client_id' => $client['id'],
            'user_id' => $userId,
            'redirect_uri' => $redirectUri,
            'code_challenge' => $challenge,
            'scope' => $scope,
            'resource' => $resource,
            'expires_at' => self::at(self::CODE_TTL),
            'created_at' => date('Y-m-d H:i:s'),
        ]);
        return $code;
    }

    /**
     * Exchanges a code (single use) for tokens.
     *
     * @return array{0: array<string, mixed>|null, 1: string|null} [token response, OAuth error code]
     */
    public function exchangeCode(array $client, string $code, string $redirectUri, string $verifier, ?string $resource): array
    {
        return $this->db->transaction(function (Database $db) use ($client, $code, $redirectUri, $verifier, $resource): array {
            $row = $db->one('SELECT * FROM oauth_codes WHERE code_hash = ?', [self::hash($code)]);
            if ($row) {
                $db->delete('oauth_codes', 'id = ?', [$row['id']]); // single use, even when the checks below fail
            }
            if (!$row || (int) $row['client_id'] !== (int) $client['id'] || $row['expires_at'] < date('Y-m-d H:i:s')) {
                return [null, 'invalid_grant'];
            }
            if (!hash_equals((string) $row['redirect_uri'], $redirectUri)) {
                return [null, 'invalid_grant'];
            }
            $expected = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
            if (strlen($verifier) < 43 || strlen($verifier) > 128 || !hash_equals((string) $row['code_challenge'], $expected)) {
                return [null, 'invalid_grant'];
            }
            if ($resource !== null && $row['resource'] !== null && $resource !== $row['resource']) {
                return [null, 'invalid_target'];
            }
            if (!$db->value('SELECT id FROM users WHERE id = ? AND active = 1', [$row['user_id']])) {
                return [null, 'invalid_grant'];
            }

            $access = self::random(32);
            $refresh = self::random(32);
            $now = date('Y-m-d H:i:s');
            $db->insert('oauth_tokens', [
                'client_id' => $client['id'],
                'user_id' => $row['user_id'],
                'access_hash' => self::hash($access),
                'access_expires_at' => self::at(self::ACCESS_TTL),
                'refresh_hash' => self::hash($refresh),
                'refresh_expires_at' => self::at(self::REFRESH_TTL),
                'scope' => $row['scope'],
                'resource' => $row['resource'],
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            return [self::tokenResponse($access, $refresh, (string) $row['scope']), null];
        });
    }

    /**
     * Rotates the refresh token: the old one stops working at once.
     *
     * @return array{0: array<string, mixed>|null, 1: string|null}
     */
    public function refresh(array $client, string $refreshToken): array
    {
        $row = $this->db->one(
            'SELECT t.* FROM oauth_tokens t JOIN users u ON u.id = t.user_id
             WHERE t.refresh_hash = ? AND t.revoked_at IS NULL AND u.active = 1',
            [self::hash($refreshToken)]
        );
        if (!$row || (int) $row['client_id'] !== (int) $client['id'] || $row['refresh_expires_at'] < date('Y-m-d H:i:s')) {
            return [null, 'invalid_grant'];
        }
        $access = self::random(32);
        $refresh = self::random(32);
        $this->db->update('oauth_tokens', [
            'access_hash' => self::hash($access),
            'access_expires_at' => self::at(self::ACCESS_TTL),
            'refresh_hash' => self::hash($refresh),
            'refresh_expires_at' => self::at(self::REFRESH_TTL),
            'updated_at' => date('Y-m-d H:i:s'),
        ], 'id = ?', [$row['id']]);
        return [self::tokenResponse($access, $refresh, (string) $row['scope']), null];
    }

    /**
     * Resolves a bearer token to its active user. The user row is read fresh, so a role change
     * or deactivation takes effect on the next request.
     *
     * @return array{token: array<string, mixed>, user: array<string, mixed>}|null
     */
    public function validateAccessToken(string $token, string $resource): ?array
    {
        $row = $this->db->one(
            'SELECT * FROM oauth_tokens WHERE access_hash = ? AND revoked_at IS NULL',
            [self::hash($token)]
        );
        if (!$row || $row['access_expires_at'] < date('Y-m-d H:i:s')) {
            return null;
        }
        if ($row['resource'] !== null && rtrim((string) $row['resource'], '/') !== rtrim($resource, '/')) {
            return null; // token issued for another resource (audience check, RFC 8707)
        }
        $user = $this->db->one('SELECT * FROM users WHERE id = ? AND active = 1', [$row['user_id']]);
        if (!$user) {
            return null;
        }
        // Touch at most once a minute to avoid a write per call.
        if ($row['last_used_at'] === null || $row['last_used_at'] < date('Y-m-d H:i:s', time() - 60)) {
            $this->db->update('oauth_tokens', ['last_used_at' => date('Y-m-d H:i:s')], 'id = ?', [$row['id']]);
        }
        return ['token' => $row, 'user' => $user];
    }

    /** RFC 7009: revoke by access or refresh token. Unknown tokens are ignored. */
    public function revokeToken(array $client, string $token): void
    {
        $hash = self::hash($token);
        $this->db->update(
            'oauth_tokens',
            ['revoked_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s')],
            '(access_hash = ? OR refresh_hash = ?) AND client_id = ? AND revoked_at IS NULL',
            [$hash, $hash, $client['id']]
        );
    }

    /** Revokes one connection of a user (from the Conexões screen). */
    public function revokeForUser(int $tokenId, int $userId): bool
    {
        return $this->db->update(
            'oauth_tokens',
            ['revoked_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s')],
            'id = ? AND user_id = ? AND revoked_at IS NULL',
            [$tokenId, $userId]
        ) > 0;
    }

    /** @return array<string, mixed> */
    private static function tokenResponse(string $access, string $refresh, string $scope): array
    {
        return [
            'access_token' => $access,
            'token_type' => 'Bearer',
            'expires_in' => self::ACCESS_TTL,
            'refresh_token' => $refresh,
            'scope' => $scope,
        ];
    }
}
