<?php

declare(strict_types=1);

namespace voku\AgentLoop\Init;

use InvalidArgumentException;
use Throwable;

/**
 * An answer the setup wizard refuses. The message is the English template filled with its values, byte for byte
 * what a plain InvalidArgumentException carried, and the interactive wizard translates the template on display.
 * Values (question IDs, options, owner details) are inserted as given.
 */
final class WizardAnswerRejected extends InvalidArgumentException
{
    /** @var list<int|string> */
    public readonly array $values;

    /** @param list<int|string> $values */
    public function __construct(public readonly string $template, array $values = [], ?Throwable $previous = null)
    {
        $this->values = $values;
        parent::__construct(vsprintf($template, $values), 0, $previous);
    }
}
