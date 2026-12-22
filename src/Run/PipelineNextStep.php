<?php

declare(strict_types=1);

namespace voku\AgentLoop\Run;

/**
 * The pipeline command a pending independent review leads to. A Run whose next stage is known goes straight to
 * `pipeline stage`, the command `pipeline status` would name; `pipeline status` stays the step where something else
 * comes first: a pending Attention, or a candidate that no longer matches the reviewed one.
 */
final class PipelineNextStep
{
    private const string RECOVERED = 'recovered execution pipeline: ';

    /**
     * @param mixed $reason the detail of the execution_review gate
     * @return list<string>
     */
    public static function arguments(string $taskId, mixed $reason): array
    {
        return self::stageIsNext($reason)
            ? ['pipeline', 'stage', $taskId]
            : ['pipeline', 'status', $taskId, '--format=json'];
    }

    public static function action(string $taskId, mixed $reason): string
    {
        return implode(' ', ['agent-loop', ...self::arguments($taskId, $reason)]);
    }

    private static function stageIsNext(mixed $reason): bool
    {
        if (!is_string($reason)) {
            return false;
        }
        if (str_starts_with($reason, self::RECOVERED)) {
            $reason = substr($reason, strlen(self::RECOVERED));
        }

        return $reason === 'independent review pipeline has not started'
            || str_starts_with($reason, 'independent review pipeline is incomplete at stage ');
    }
}
