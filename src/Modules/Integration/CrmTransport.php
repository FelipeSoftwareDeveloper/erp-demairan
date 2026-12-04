<?php

declare(strict_types=1);

namespace App\Modules\Integration;

/** Signed calls to the CRM. HttpClient in production; a fake in the tests. */
interface CrmTransport
{
    /**
     * @param string $path path under /api/integration/v1, e.g. "/ping"
     * @param array<string, scalar> $query
     * @param array<mixed>|null $json body to encode, or null
     * @param string|null $rawBody exact JSON bytes to send (an outbox payload), instead of $json
     * @return array{status: int, body: string, json: mixed, error: ?string, latency_ms: int}
     */
    public function request(string $method, string $path, array $query = [], ?array $json = null, ?string $rawBody = null): array;
}
