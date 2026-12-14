<?php

declare(strict_types=1);

namespace voku\AgentLoop\Workflow\Explanation;

/** Optional context only. A reference never grants authority. */
final readonly class ExplanationReference
{
    private function __construct(public ?string $digest, public string $status)
    {
    }

    public static function archived(?string $digest): self
    {
        return $digest === null ? self::unavailable() : new self($digest, 'archived');
    }

    public static function unavailable(): self
    {
        return new self(null, 'unavailable');
    }

    public static function unverified(): self
    {
        return new self(null, 'unverified');
    }
}
