<?php

declare(strict_types=1);

namespace voku\AgentLoop\Workflow;

use InvalidArgumentException;
use Throwable;
use voku\AgentLoop\Run\RunRetirementStore;

/**
 * `workflow retire`: give a governed Run up on the record, instead of faking a successful close.
 * Without --revision it only writes the Run retirement through WorkflowHumanDecisionService::retireRun()
 * and never touches the Contract; --run <run-id> binds it to the Run a human was shown (#1483).
 * With --revision it retires that rejected (or, rejecting it first, candidate) Contract revision through
 * WorkflowHumanDecisionService::retireRejectedContract() (TaskContractStore::retireRejected()),
 * with or without a Run, and also retires a Run still open for an older revision.
 * It never touches the code or the board.
 */
final readonly class WorkflowRetireCommand
{
    public function __construct(private string $rootPath)
    {
    }

    /** @param list<string> $args */
    public function run(array $args): int
    {
        try {
            $taskId = new WorkflowTaskId($args[0] ?? '');
            $options = $this->parse(array_slice($args, 1));
            if ($options['revision'] !== null) {
                $result = (new WorkflowHumanDecisionService($this->rootPath))->retireRejectedContract(
                    $taskId->value,
                    $options['revision'],
                    $options['status'],
                    $options['reason'],
                    $options['by'],
                    $options['recorded_by'],
                );
                $contract = $result['contract'];
                echo sprintf(
                    "[OK] workflow retire: Contract revision %d of %s %sretired as abandoned by %s%s; the task ends here and cannot be re-planned.\n",
                    $contract->revision,
                    $taskId->value,
                    $result['rejected'] ? 'rejected and ' : '',
                    (string) $contract->retiredBy,
                    $result['run_retirement'] === null ? '' : ', with its open Run ' . $result['run_retirement']->runId,
                );

                return 0;
            }
            $retirement = (new WorkflowHumanDecisionService($this->rootPath))->retireRun(
                $taskId->value,
                $options['status'],
                $options['reason'],
                $options['by'],
                $options['run'],
            );
            echo "[OK] workflow retire: Run {$retirement->runId} of {$taskId->value} retired as {$retirement->status} by {$retirement->retiredBy}\n";

            return 0;
        } catch (Throwable $exception) {
            fwrite(STDERR, '[FAIL] workflow retire: ' . $exception->getMessage() . "\n");

            return 1;
        }
    }

    /**
     * @param list<string> $tokens
     * @return array{status: string, reason: string, by: string, revision: ?int, recorded_by: ?string, run: ?string}
     */
    private function parse(array $tokens): array
    {
        $values = ['--status' => null, '--reason' => null, '--by' => null];
        $optional = ['--revision' => null, '--recorded-by' => null, '--run' => null];
        for ($i = 0, $count = count($tokens); $i < $count; ++$i) {
            $token = $tokens[$i];
            if (!array_key_exists($token, $values) && !array_key_exists($token, $optional)) {
                throw new InvalidArgumentException('Unknown option: ' . $token);
            }
            if (!isset($tokens[$i + 1]) || str_starts_with($tokens[$i + 1], '--') || trim($tokens[$i + 1]) === '') {
                throw new InvalidArgumentException($token . ' requires a value.');
            }
            if (array_key_exists($token, $optional)) {
                $optional[$token] = trim($tokens[++$i]);
            } else {
                $values[$token] = trim($tokens[++$i]);
            }
        }
        foreach ($values as $option => $value) {
            if ($value === null) {
                throw new InvalidArgumentException($option . ' is required.');
            }
        }
        if (!in_array($values['--status'], RunRetirementStore::STATUSES, true)) {
            throw new InvalidArgumentException('--status must be superseded, abandoned or board_completed.');
        }
        $revision = null;
        if ($optional['--revision'] !== null) {
            $revision = filter_var($optional['--revision'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if (!is_int($revision)) {
                throw new InvalidArgumentException('--revision must be a positive Contract revision.');
            }
            if ($optional['--run'] !== null) {
                throw new InvalidArgumentException('--run applies only to a Run retirement, not to a Contract retirement (--revision).');
            }
        } elseif ($optional['--recorded-by'] !== null) {
            throw new InvalidArgumentException('--recorded-by applies only to a Contract retirement (--revision <revision>).');
        }

        return [
            'status' => $values['--status'],
            'reason' => (string) $values['--reason'],
            'by' => (string) $values['--by'],
            'revision' => $revision,
            'recorded_by' => $optional['--recorded-by'],
            'run' => $optional['--run'],
        ];
    }
}
