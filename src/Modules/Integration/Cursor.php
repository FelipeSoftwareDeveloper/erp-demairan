<?php

declare(strict_types=1);

namespace App\Modules\Integration;

/**
 * Keyset pagination cursor for the integration lists (docs/integracao-crm.md, §6.4).
 * Opaque for the client: base64url of [sort datetime, id] of the last row returned.
 */
final class Cursor
{
    public static function encode(string $sortAt, int $id): string
    {
        return rtrim(strtr(base64_encode((string) json_encode([$sortAt, $id])), '+/', '-_'), '=');
    }

    /** @return array{0: string, 1: int}|null null when the cursor is not one we issued */
    public static function decode(string $cursor): ?array
    {
        if ($cursor === '' || strlen($cursor) > 200 || !preg_match('/^[A-Za-z0-9_-]+$/', $cursor)) {
            return null;
        }
        $json = base64_decode(strtr($cursor, '-_', '+/'), true);
        $data = $json === false ? null : json_decode($json, true);
        if (!is_array($data) || count($data) !== 2 || !is_string($data[0]) || !is_int($data[1])
            || !preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $data[0]) || $data[1] < 0) {
            return null;
        }
        return [$data[0], $data[1]];
    }
}
