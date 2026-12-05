<?php

declare(strict_types=1);

namespace App\Modules\Integration;

use App\Core\Database;
use Throwable;

/** Request/delivery log of the integration. Never receives secrets, signatures or full bodies. */
final class IntegrationLog
{
    public static function write(
        Database $db,
        string $direction,
        string $route,
        ?int $httpStatus,
        ?int $latencyMs = null,
        ?string $error = null,
        ?string $keyId = null,
        ?string $eventType = null,
    ): void {
        try {
            $db->insert('integration_log', [
                'direction' => $direction,
                'route' => mb_substr($route, 0, 120),
                'event_type' => $eventType === null ? null : mb_substr($eventType, 0, 40),
                'key_id' => $keyId === null ? null : mb_substr($keyId, 0, 40),
                'http_status' => $httpStatus,
                'latency_ms' => $latencyMs,
                'error' => $error === null ? null : mb_substr($error, 0, 255),
                'created_at' => date('Y-m-d H:i:s'),
            ]);
        } catch (Throwable $e) {
            // Logging must never break the request it describes.
            error_log('integration_log: ' . $e->getMessage());
        }
    }
}
