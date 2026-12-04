<?php

declare(strict_types=1);

namespace App\Core;

final class Response
{
    /** @param array<string, string> $headers */
    public function __construct(
        public string $body = '',
        public int $status = 200,
        public array $headers = [],
    ) {
    }

    public static function html(string $body, int $status = 200): self
    {
        return new self($body, $status, ['Content-Type' => 'text/html; charset=UTF-8']);
    }

    public static function redirect(string $to, int $status = 303): self
    {
        // Only same-site paths are allowed, which blocks open redirects.
        if (!str_starts_with($to, '/') || str_starts_with($to, '//')) {
            $to = '/';
        }
        return new self('', $status, ['Location' => $to]);
    }

    /** Redirect to another site. Only for URLs validated by the caller (OAuth redirect_uri registered by the client). */
    public static function redirectExternal(string $url): self
    {
        return new self('', 302, ['Location' => $url]);
    }

    public static function json(mixed $data, int $status = 200): self
    {
        return new self((string) json_encode($data, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), $status, ['Content-Type' => 'application/json']);
    }

    public static function file(string $path, string $mime, string $downloadName): self
    {
        return new self((string) file_get_contents($path), 200, [
            'Content-Type' => $mime,
            'Content-Disposition' => 'inline; filename="' . preg_replace('/[^A-Za-z0-9._-]/', '_', $downloadName) . '"',
            'Cache-Control' => 'private, max-age=0',
        ]);
    }

    public function send(): void
    {
        http_response_code($this->status);
        foreach ($this->headers as $name => $value) {
            header("$name: $value");
        }
        echo $this->body;
    }
}
