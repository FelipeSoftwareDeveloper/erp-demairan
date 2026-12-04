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

    /** Raw request body (JSON APIs). Read once from php://input when not given. */
    public function rawBody(): string
    {
        return $this->raw ??= (string) file_get_contents('php://input');
    }

    public function withRawBody(string $raw): self
    {
        $clone = clone $this;
        $clone->raw = $raw;
        return $clone;
    }

    private ?string $raw = null;
}
