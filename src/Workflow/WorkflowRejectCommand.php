<?php

declare(strict_types=1);

namespace voku\AgentLoop\Workflow;

use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * `workflow reject` and `workflow request-changes`: both end the current
 * candidate revision without approval, and the recorded rejection_kind keeps
 * them apart. After a change request the next revision may be planned; after a
 * rejection the task stays blocked until a named human decides to re-plan it
 * (`workflow plan --supersede --replan-rejected <revision>`) (GH-1241).
 */
final readonly class WorkflowRejectCommand
{
    public function __construct(private string $rootPath, private string $kind = TaskContract::REJECTION)
    {
    }

    /** @param list<string> $args */
    public function run(array $args): int
    {
        try {
            $taskId = (new WorkflowTaskId($args[0] ?? ''))->value;
            $options = [];
            for ($i = 1, $count = count($args); $i < $count; ++$i) {
                [$option, $inline] = array_pad(explode('=', $args[$i], 2), 2, null);
                if (!in_array($option, ['--revision', '--by', '--reason', '--head', '--recorded-by', '--explanation'], true) || isset($options[$option])) {
                    throw new InvalidArgumentException('Unknown or duplicate option: ' . $option);
                }
                $value = $inline ?? ($args[++$i] ?? '');
                if ($value === '' || str_starts_with($value, '--')) {
                    throw new InvalidArgumentException($option . ' requires a value.');
                }
                $options[$option] = $value;
            }
            $revision = filter_var($options['--revision'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if (!is_int($revision) || !isset($options['--by'], $options['--reason'])) {
                throw new InvalidArgumentException('Usage: workflow ' . $this->command() . ' <task-id> --revision <revision> --by <actor> --reason <reason> [--head <commit>] [--recorded-by <actor>].');
            }
            $decisions = new WorkflowHumanDecisionService($this->rootPath);
            $record = $this->kind === TaskContract::CHANGE_REQUEST
                ? $decisions->requestContractChanges(...)
                : $decisions->rejectContract(...);
            $record($taskId, $options['--by'], $revision, $options['--reason'], $options['--head'] ?? null, $options['--recorded-by'] ?? null, $options['--explanation'] ?? null);
            $catalog = WorkflowPresentationLanguage::resolve($this->rootPath)->catalog();
            if ($this->kind === TaskContract::REJECTION) {
                echo '[OK] workflow reject: ' . sprintf($catalog->text('Contract revision %1$d rejected for %2$s; the task stays blocked until a named human decides to re-plan it (workflow plan %2$s --supersede --replan-rejected %1$d --by <named-human> ...).'), $revision, $taskId) . "\n";

                return 0;
            }
            echo '[OK] workflow request-changes: ' . sprintf($catalog->text('changes requested for %s Contract revision %d; it stays unapproved until a revised revision is approved.'), $taskId, $revision) . "\n";

            return 0;
        } catch (Throwable $exception) {
            fwrite(STDERR, '[FAIL] workflow ' . $this->command() . ': ' . $exception->getMessage() . "\n");

            return 1;
        }
    }

    private function command(): string
    {
        return $this->kind === TaskContract::CHANGE_REQUEST ? 'request-changes' : 'reject';
    }
}
