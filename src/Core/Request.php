<?php

declare(strict_types=1);

namespace App\Core;

final class Request
{
    /**
     * @param array<string, mixed> $query
     * @param array<string, mixed> $body
     * @param array<string, mixed> $files
     * @param array<string, mixed> $server
     */
    public function __construct(
        public readonly string $method,
        public readonly string $path,
        public readonly array $query = [],
        public readonly array $body = [],
        public readonly array $files = [],
        public readonly array $server = [],
    ) {
    }

    public static function fromGlobals(): self
    {
        $path = rawurldecode((string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH));
        $path = '/' . trim($path, '/');

        return new self(
            strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET'),
            $path,
            $_GET,
            $_POST,
            $_FILES,
            $_SERVER,
        );
    }

    public function isPost(): bool
    {
        return $this->method === 'POST';
    }

    public function input(string $key, mixed $default = null): mixed
    {
        return $this->body[$key] ?? $this->query[$key] ?? $default;
    }

    /** Trimmed scalar string input (arrays are rejected). */
    public function str(string $key, string $default = ''): string
    {
        $value = $this->input($key, $default);
        return is_scalar($value) ? trim((string) $value) : $default;
    }

    public function int(string $key, int $default = 0): int
    {
        $value = $this->input($key);
        return is_scalar($value) && preg_match('/^-?\d+$/', (string) $value) ? (int) $value : $default;
    }

    /** @return array<mixed> */
    public function array(string $key): array
    {
        $value = $this->input($key, []);
        return is_array($value) ? $value : [];
    }

    public function referer(): ?string
    {
        return $this->server['HTTP_REFERER'] ?? null;
    }

    public function header(string $name): ?string
    {
        $key = strtoupper(str_replace('-', '_', $name));
        $value = $this->server['HTTP_' . $key]
            ?? ($key === 'CONTENT_TYPE' ? ($this->server['CONTENT_TYPE'] ?? null) : null)
            // Apache passes the Authorization header through a rewrite rule (see public/.htaccess).
            ?? ($key === 'AUTHORIZATION' ? ($this->server['REDIRECT_HTTP_AUTHORIZATION'] ?? null) : null);
        return is_string($value) ? $value : null;
    }

    /** Path plus query string, for sending the user back after login. */
    public function fullPath(): string
    {
        return $this->path . ($this->query ? '?' . http_build_query($this->query) : '');
    }

    /**
     * Raw request body (JSON APIs). Read once from php://input when not given.
     * With $maxBytes, reads at most $maxBytes + 1 bytes, so callers can reject oversized bodies without buffering them.
     */
    public function rawBody(?int $maxBytes = null): string
    {
        if ($this->raw === null) {
            $this->raw = $maxBytes === null
                ? (string) file_get_contents('php://input')
                : (string) file_get_contents('php://input', false, null, 0, $maxBytes + 1);
        }
        return $this->raw;
    }

    /** URL path exactly as sent (still percent-encoded), without the query. Used for request signatures. */
    public function rawPath(): string
    {
        $uri = (string) ($this->server['REQUEST_URI'] ?? $this->path);
        $path = explode('?', $uri, 2)[0];
        return $path === '' ? '/' : $path;
    }

    /** Query string exactly as sent. */
    public function rawQuery(): string
    {
        if (isset($this->server['QUERY_STRING']) && is_string($this->server['QUERY_STRING'])) {
            return $this->server['QUERY_STRING'];
        }
        $uri = (string) ($this->server['REQUEST_URI'] ?? '');
        return str_contains($uri, '?') ? explode('?', $uri, 2)[1] : '';
    }

    /** Whether the request reached PHP over HTTPS. X-Forwarded-Proto counts only when $trustProxy. */
    public function isHttps(bool $trustProxy = false): bool
    {
        $https = strtolower((string) ($this->server['HTTPS'] ?? ''));
        if ($https !== '' && $https !== 'off') {
            return true;
        }
        if ((string) ($this->server['SERVER_PORT'] ?? '') === '443') {
            return true;
        }
        return $trustProxy && strtolower((string) $this->header('X-Forwarded-Proto')) === 'https';
    }

    /** Host name the client asked for (Host header), lowercase and without the port. */
    public function host(): string
    {
        $host = strtolower((string) ($this->server['HTTP_HOST'] ?? $this->server['SERVER_NAME'] ?? ''));
        if (str_starts_with($host, '[')) {
            return substr($host, 0, (int) strpos($host, ']') + 1);
        }
        return explode(':', $host, 2)[0];
    }

    public function withRawBody(string $raw): self
    {
        $clone = clone $this;
        $clone->raw = $raw;
        return $clone;
    }

    private ?string $raw = null;
}
