<?php

declare(strict_types=1);

namespace voku\AgentLoop\Workflow\Explanation;

use RuntimeException;
use Throwable;

/** A decision explanation document that cannot be presented; every reason is listed. */
final class DecisionExplanationInvalid extends RuntimeException
{
    /** @param list<string> $errors */
    public function __construct(public readonly array $errors, ?Throwable $previous = null)
    {
        parent::__construct('The explanation document is invalid: ' . implode('; ', $errors), 0, $previous);
    }
}
