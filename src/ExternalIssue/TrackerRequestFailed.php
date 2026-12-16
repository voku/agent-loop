<?php

declare(strict_types=1);

namespace voku\AgentLoop\ExternalIssue;

use RuntimeException;
use Throwable;

/** A tracker did not answer a read. `$httpStatus` is null when no HTTP answer is known. */
final class TrackerRequestFailed extends RuntimeException
{
    public function __construct(string $message, public readonly ?int $httpStatus = null, ?Throwable $previous = null)
    {
        parent::__construct($message, previous: $previous);
    }

    /** Trackers answer alike for a missing issue and for one the caller may not read. */
    public function isNotFoundOrNotReadable(): bool
    {
        return $this->httpStatus === 404 || $this->httpStatus === 410;
    }
}
