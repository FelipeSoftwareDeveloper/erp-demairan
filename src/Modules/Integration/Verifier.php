<?php

declare(strict_types=1);

namespace App\Modules\Integration;

use App\Core\Database;
use App\Core\Request;
use PDOException;
use Throwable;

/**
 * Checks an incoming integration request in the exact order of docs/integracao-crm.md §5.2:
 * HTTPS, size and content type, headers and key, clock window, HMAC over the raw body,
 * single-use nonce, scope, rate limit. The reason of a failure is only for the internal log.
 */
final class Verifier
{
    public const MAX_BODY = 1048576;          // 1 MB
    public const CLOCK_SKEW = 300;            // seconds
    public const NONCE_TTL = 600;             // seconds
    public const RATE_LIMIT = 600;            // requests per minute per key_id
    public const LOCAL_HTTP_HOSTS = ['localhost', '127.0.0.1', 'host.docker.internal'];

    public function __construct(
        private readonly Database $db,
        private readonly Credentials $credentials,
        private readonly string $env,
        private readonly bool $trustProxy = false,
    ) {
    }

    /** @param string|null $scope scope the route needs (null: any valid key, e.g. /ping) */
    public function verify(Request $request, ?string $scope, ?int $now = null): VerifyResult
    {
        $now ??= time();

        // 1. HTTPS only (http accepted on local development hosts when APP_ENV=local).
        if (!$request->isHttps($this->trustProxy) && !($this->env === 'local' && in_array($request->host(), self::LOCAL_HTTP_HOSTS, true))) {
            return VerifyResult::fail(401, 'plain http');
        }

        // 2. Body up to 1 MB, JSON when there is a body.
        $declared = $request->server['CONTENT_LENGTH'] ?? $request->header('Content-Length');
        if ($declared !== null && $declared !== '' && (int) $declared > self::MAX_BODY) {
            return VerifyResult::fail(401, 'body too large (declared)');
        }
        $body = $request->rawBody(self::MAX_BODY);
        if (strlen($body) > self::MAX_BODY) {
            return VerifyResult::fail(401, 'body too large');
        }
        if ($body !== '') {
            $type = strtolower(trim(explode(';', (string) $request->header('Content-Type'))[0]));
            if ($type !== 'application/json') {
                return VerifyResult::fail(401, 'content type is not application/json');
            }
        }

        // 3. Headers present and well formed; key exists, is active and not revoked.
        $keyId = (string) $request->header('X-Dmr-Key-Id');
        $timestamp = (string) $request->header('X-Dmr-Timestamp');
        $nonce = (string) $request->header('X-Dmr-Nonce');
        $signature = (string) $request->header('X-Dmr-Signature');
        if (!preg_match(Credentials::KEY_ID_PATTERN, $keyId)
            || !preg_match('/^\d{1,12}$/', $timestamp)
            || !preg_match('/^n_[0-9a-f]{32}$/', $nonce)
            || !preg_match('/^v1=[0-9a-f]{64}$/', $signature)) {
            return VerifyResult::fail(401, 'missing or malformed headers', preg_match(Credentials::KEY_ID_PATTERN, $keyId) ? $keyId : null);
        }
        try {
            $credential = $this->credentials->findActive($keyId, Credentials::INBOUND);
        } catch (Throwable $e) {
            return VerifyResult::fail(401, 'key cannot be decrypted: ' . $e->getMessage(), $keyId);
        }
        if ($credential === null) {
            return VerifyResult::fail(401, 'unknown or revoked key', $keyId);
        }

        // 4. Clock window.
        if (abs($now - (int) $timestamp) > self::CLOCK_SKEW) {
            return VerifyResult::fail(401, 'timestamp outside the 300 s window', $keyId);
        }

        // 5. Signature over the raw body, constant-time compare.
        $expected = Signer::sign(
            (string) $credential['secret'],
            $timestamp,
            $nonce,
            $request->method,
            $request->rawPath(),
            Signer::canonicalQuery($request->rawQuery()),
            $body
        );
        if (!hash_equals($expected, $signature)) {
            return VerifyResult::fail(401, 'bad signature', $keyId);
        }

        // 6. Nonce never used by this key. Recorded only now, after a valid signature.
        try {
            $this->db->insert('integration_nonces', [
                'key_id' => $keyId,
                'nonce' => $nonce,
                'created_at' => date('Y-m-d H:i:s', $now),
                'expires_at' => date('Y-m-d H:i:s', $now + self::NONCE_TTL),
            ]);
        } catch (PDOException) {
            return VerifyResult::fail(401, 'nonce already used', $keyId);
        }

        // 7. Scope.
        if ($scope !== null && !in_array($scope, $credential['scope_list'], true)) {
            return VerifyResult::fail(403, "scope $scope not granted", $keyId);
        }

        // 8. Rate limit: nonces recorded by this key in the last minute (this request included).
        $recent = (int) $this->db->value(
            'SELECT COUNT(*) FROM integration_nonces WHERE key_id = ? AND created_at > ?',
            [$keyId, date('Y-m-d H:i:s', $now - 60)]
        );
        if ($recent > self::RATE_LIMIT) {
            return VerifyResult::fail(429, 'rate limit', $keyId);
        }

        $this->credentials->touch((int) $credential['id']);
        return VerifyResult::ok($credential, $body);
    }
}
