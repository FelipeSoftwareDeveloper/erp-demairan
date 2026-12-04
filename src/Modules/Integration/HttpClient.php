<?php

declare(strict_types=1);

namespace App\Modules\Integration;

use RuntimeException;

/**
 * Signed HTTP client for calls to the CRM (docs/integracao-crm.md, §5.4).
 * Only talks to the base URL the administrator configured (SSRF protection): callers pass a path
 * under /api/integration/v1, never a full URL. No redirects, TLS verified, 10 s to connect, 30 s in total.
 */
final class HttpClient implements CrmTransport
{
    public const USER_AGENT = 'demairan-erp/1.0';
    public const API_PREFIX = '/api/integration/v1';

    private string $scheme;
    private string $origin;
    private string $basePath;

    /** @param string $cookie optional HostGator anti-bot cookie ("name=value") */
    public function __construct(
        string $baseUrl,
        private readonly string $keyId,
        private readonly string $secret,
        private readonly string $env,
        private readonly string $cookie = '',
    ) {
        $parts = parse_url(trim($baseUrl));
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));
        if ($host === '' || !in_array($scheme, ['http', 'https'], true) || isset($parts['user']) || isset($parts['query']) || isset($parts['fragment'])) {
            throw new RuntimeException('URL do CRM inválida. Use algo como https://crm.suaempresa.com.br');
        }
        if ($scheme === 'http' && !($env === 'local' && in_array($host, Verifier::LOCAL_HTTP_HOSTS, true))) {
            throw new RuntimeException('A URL do CRM precisa usar https:// (http só em APP_ENV=local para localhost, 127.0.0.1 ou host.docker.internal).');
        }
        $this->scheme = $scheme;
        $this->origin = $scheme . '://' . $host . (isset($parts['port']) ? ':' . (int) $parts['port'] : '');
        $this->basePath = rtrim((string) ($parts['path'] ?? ''), '/');
    }

    /**
     * @param string $path path under /api/integration/v1, e.g. "/ping"
     * @param array<string, scalar> $query
     * @param array<mixed>|null $json body, encoded once; the exact bytes are signed and sent
     * @param string|null $rawBody JSON already encoded (an outbox payload), sent as is
     * @return array{status: int, body: string, json: mixed, error: ?string, latency_ms: int}
     */
    public function request(string $method, string $path, array $query = [], ?array $json = null, ?string $rawBody = null): array
    {
        if (!str_starts_with($path, '/') || str_contains($path, '..') || preg_match('/[?#\s]/', $path)) {
            throw new RuntimeException('Caminho inválido.');
        }
        $method = strtoupper($method);
        $fullPath = $this->basePath . self::API_PREFIX . $path;
        $body = $rawBody ?? ($json === null ? '' : (string) json_encode($json, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        $canonicalQuery = Signer::canonicalQueryFromParams($query);
        $url = $this->origin . $fullPath . ($canonicalQuery === '' ? '' : '?' . $canonicalQuery);

        $headers = ['Accept: application/json', 'User-Agent: ' . self::USER_AGENT];
        foreach (Signer::headers($this->keyId, $this->secret, $method, $fullPath, $query, $body) as $name => $value) {
            $headers[] = "$name: $value";
        }
        if ($this->cookie !== '') {
            $headers[] = 'Cookie: ' . preg_replace('/[\r\n]/', '', $this->cookie);
        }

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => $this->scheme === 'https' ? CURLPROTO_HTTPS : CURLPROTO_HTTP,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_HTTPHEADER => $headers,
        ]);
        if ($body !== '') {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }
        if (defined('CURLSSLOPT_NATIVE_CA') && !ini_get('curl.cainfo')) {
            curl_setopt($ch, CURLOPT_SSL_OPTIONS, CURLSSLOPT_NATIVE_CA);
        }

        $started = microtime(true);
        $raw = curl_exec($ch);
        $latency = (int) round((microtime(true) - $started) * 1000);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $error = $raw === false ? 'network: ' . curl_error($ch) : null;
        curl_close($ch);

        $raw = $raw === false ? '' : (string) $raw;
        if ($status === 409 && str_contains($raw, 'document.cookie')) {
            $error = 'A proteção anti-bot da hospedagem bloqueou a requisição (HTTP 409). Configure o cookie anti-bot na tela de integração.';
        }
        return [
            'status' => $status,
            'body' => $raw,
            'json' => json_decode($raw, true),
            'error' => $error,
            'latency_ms' => $latency,
        ];
    }
}
