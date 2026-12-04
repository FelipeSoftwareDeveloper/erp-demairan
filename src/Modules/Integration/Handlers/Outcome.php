<?php

declare(strict_types=1);

namespace App\Modules\Integration\Handlers;

/** Result of applying one event. The status is stored in integration_inbox.status. */
final class Outcome
{
    public const PROCESSED = 'processed';
    public const IGNORED = 'ignored';      // valid but nothing to do (e.g. lead sync off)
    public const REVIEW = 'review';        // needs a person (ambiguous match); see the integration screen

    private function __construct(public readonly string $status, public readonly ?string $note = null)
    {
    }

    public static function processed(?string $note = null): self
    {
        return new self(self::PROCESSED, $note);
    }

    public static function ignored(string $note): self
    {
        return new self(self::IGNORED, $note);
    }

    public static function review(string $note): self
    {
        return new self(self::REVIEW, $note);
    }
}
