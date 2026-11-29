<?php

declare(strict_types=1);

namespace voku\AgentLoop\Run;

/**
 * The `finish --learning` command template that records a Run's Learning
 * decision. The policy next action and the verification reference both name
 * it, so one definition keeps them from drifting apart (#1252).
 */
final class RunLearningDispositionTemplate
{
    /**
     * Recorded review observations make no_durable_learning a refused choice,
     * so the template does not offer it then.
     */
    public static function invocation(string $taskId, bool $reviewObservationsRecorded): RunCommandInvocation
    {
        return new RunCommandInvocation(
            'agent-loop',
            [
                'finish',
                $taskId,
                '--learning',
                $reviewObservationsRecorded
                    ? '<findings_recorded|follow_up_required>'
                    : '<no_durable_learning|findings_recorded|follow_up_required>',
                '--by',
                '<actor>',
                '[--finding',
                '<finding-id>',
                '...]',
                '[--follow-up-ref',
                '<follow-up-ref>]',
            ],
            true,
        );
    }

    public static function action(RunCommandInvocation $invocation): string
    {
        return implode(' ', [$invocation->executable, ...$invocation->arguments]);
    }
}
