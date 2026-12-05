<?php

declare(strict_types=1);

namespace App\Modules\Integration;

/** Outcome of Verifier::verify(). $reason is for the internal log only, never for the response. */
final class VerifyResult
{
    /** @param array<string, mixed>|null $credential */
    private function __construct(
        public readonly bool $ok,
        public readonly int $status,
        public readonly string $reason,
        public readonly ?string $keyId,
        public readonly ?array $credential,
        public readonly string $body,
    ) {
    }

    /** @param array<string, mixed> $credential */
    public static function ok(array $credential, string $body): self
    {
        return new self(true, 200, '', (string) $credential['key_id'], $credential, $body);
    }

    public static function fail(int $status, string $reason, ?string $keyId = null): self
    {
        return new self(false, $status, $reason, $keyId, null, '');
    }
}
