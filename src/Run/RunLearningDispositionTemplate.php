<?php

declare(strict_types=1);

namespace voku\AgentLoop\Run;

/**
 * The `finish --learning` command template that records a Run's Learning
 * decision. The policy next action and the verification reference both name
 * it, so one definition keeps them from drifting apart (#1252). While the
 * review report still waits for its acknowledgement, the same call takes both.
 */
final class RunLearningDispositionTemplate
{
    /**
     * Recorded review observations keep no_durable_learning available, but only
     * with a reason that assesses them (D2, #1484), so the template then names
     * the reason flag.
     */
    public static function invocation(string $taskId, bool $reviewObservationsRecorded, ?string $unacknowledgedReviewSha256 = null): RunCommandInvocation
    {
        return new RunCommandInvocation(
            'agent-loop',
            [
                'finish',
                $taskId,
                ...($unacknowledgedReviewSha256 === null ? [] : ['--reviewed-report-sha256', $unacknowledgedReviewSha256]),
                '--learning',
                '<no_durable_learning|findings_recorded|follow_up_required>',
                '--by',
                '<actor>',
                '[--finding',
                '<finding-id>',
                '...]',
                '[--follow-up-ref',
                '<follow-up-ref>]',
                ...($reviewObservationsRecorded
                    ? ['[--learning-reason', '<required-for-no_durable_learning:why-the-review-observations-need-no-durable-learning>]']
                    : []),
            ],
            true,
        );
    }

    public static function action(RunCommandInvocation $invocation): string
    {
        return implode(' ', [$invocation->executable, ...$invocation->arguments]);
    }
}
