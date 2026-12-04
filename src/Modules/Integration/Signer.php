<?php

declare(strict_types=1);

namespace App\Modules\Integration;

/**
 * DMR1-HMAC-SHA256 request signing (docs/integracao-crm.md, §5.1).
 * Pure functions: used both to sign outgoing requests and to verify incoming ones.
 */
final class Signer
{
    public const ALGORITHM = 'DMR1-HMAC-SHA256';

    /** Query string canonical form: sorted by name then value, RFC 3986 encoding, joined by "&". */
    public static function canonicalQuery(string $rawQuery): string
    {
        if ($rawQuery === '') {
            return '';
        }
        $pairs = [];
        foreach (explode('&', $rawQuery) as $part) {
            if ($part === '') {
                continue;
            }
            [$name, $value] = array_pad(explode('=', $part, 2), 2, '');
            // Decode what the sender encoded (either form), then re-encode the canonical way.
            $pairs[] = [rawurlencode(urldecode($name)), rawurlencode(urldecode($value))];
        }
        usort($pairs, static fn (array $a, array $b): int => [$a[0], $a[1]] <=> [$b[0], $b[1]]);
        return implode('&', array_map(static fn (array $p): string => $p[0] . '=' . $p[1], $pairs));
    }

    /** Canonical query from a parameter array (for outgoing requests). */
    public static function canonicalQueryFromParams(array $params): string
    {
        $pairs = [];
        foreach ($params as $name => $value) {
            foreach ((array) $value as $v) {
                $pairs[] = [rawurlencode((string) $name), rawurlencode((string) $v)];
            }
        }
        usort($pairs, static fn (array $a, array $b): int => [$a[0], $a[1]] <=> [$b[0], $b[1]]);
        return implode('&', array_map(static fn (array $p): string => $p[0] . '=' . $p[1], $pairs));
    }

    public static function canonicalString(string $timestamp, string $nonce, string $method, string $path, string $canonicalQuery, string $body): string
    {
        return implode("\n", [
            self::ALGORITHM,
            $timestamp,
            $nonce,
            strtoupper($method),
            $path,
            $canonicalQuery,
            hash('sha256', $body),
        ]);
    }

    /** Returns "v1=<hex>". */
    public static function sign(string $secret, string $timestamp, string $nonce, string $method, string $path, string $canonicalQuery, string $body): string
    {
        return 'v1=' . hash_hmac('sha256', self::canonicalString($timestamp, $nonce, $method, $path, $canonicalQuery, $body), $secret);
    }

    public static function newNonce(): string
    {
        return 'n_' . bin2hex(random_bytes(16));
    }

    /**
     * Headers for an outgoing request.
     *
     * @return array<string, string>
     */
    public static function headers(string $keyId, string $secret, string $method, string $path, array $query, string $body, ?int $now = null, ?string $nonce = null): array
    {
        $timestamp = (string) ($now ?? time());
        $nonce ??= self::newNonce();
        $headers = [
            'X-Dmr-Key-Id' => $keyId,
            'X-Dmr-Timestamp' => $timestamp,
            'X-Dmr-Nonce' => $nonce,
            'X-Dmr-Signature' => self::sign($secret, $timestamp, $nonce, $method, $path, self::canonicalQueryFromParams($query), $body),
        ];
        if ($body !== '') {
            $headers['Content-Type'] = 'application/json';
        }
        return $headers;
    }
}
