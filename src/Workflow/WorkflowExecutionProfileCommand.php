<?php

declare(strict_types=1);

namespace voku\AgentLoop\Workflow;

use InvalidArgumentException;
use Throwable;
use voku\AgentLoop\Execution\EffectiveReviewPolicy;
use voku\AgentLoop\Execution\ExecutionPlanStore;
use voku\AgentLoop\Execution\ExecutionStateStore;
use voku\AgentLoop\Run\GovernedRunStore;
use voku\AgentLoop\Execution\ExecutionProfileName;
use voku\AgentLoop\Execution\ExecutionProfileSelectionStore;

final readonly class WorkflowExecutionProfileCommand
{
    public function __construct(private string $rootPath)
    {
    }

    /** @param list<string> $args */
    public function run(array $args): int
    {
        try {
            $taskId = (new WorkflowTaskId($args[0] ?? ''))->value;
            $tokens = array_slice($args, 1);
            if ($tokens === []) {
                $contract = (new TaskContractStore($this->rootPath))->load($taskId);
                // Only a Run of this revision (a continued one included) has fixed what runs; an older Run's plan
                // is replaced by the next enter, so the current selection is reported instead.
                $run = (new GovernedRunStore($this->rootPath))->findForContract($contract);
                $plan = (new ExecutionPlanStore($this->rootPath))->find($taskId);
                if ($run !== null && $plan !== null && $plan->isBoundToRun($run)) {
                    // The Run has fixed its plan: report what runs, not what a fresh selection would compile.
                    echo $plan->profile->value . "\n";
                    if ($plan->reviewers !== null || $plan->requiredReviewers !== null || $plan->reviewAttentionInterval !== null) {
                        $this->printReview(
                            EffectiveReviewPolicy::reviewStages($plan->roles, $plan->stages),
                            'the execution plan of ' . $run->runId,
                            $plan->requiredReviewers,
                            $plan->reviewAttentionInterval,
                        );
                    }

                    return 0;
                }
                $policy = EffectiveReviewPolicy::resolve($this->rootPath, $contract);
                echo $policy->profile->name->value . "\n";
                // A project on the presets keeps the bare profile name; a configured policy shows what will run.
                if ($policy->configured) {
                    $this->printEffectiveReview($policy);
                }

                return 0;
            }

            $profile = null;
            $actor = null;
            $reviewers = null;
            for ($i = 0, $count = count($tokens); $i < $count; ++$i) {
                $token = $tokens[$i];
                if (!in_array($token, ['--profile', '--by', '--reviewers'], true)) {
                    throw new InvalidArgumentException('Unknown option: ' . $token);
                }
                if (!isset($tokens[$i + 1]) || str_starts_with($tokens[$i + 1], '--')) {
                    throw new InvalidArgumentException($token . ' requires a value.');
                }
                $value = trim($tokens[++$i]);
                if ($value === '') {
                    throw new InvalidArgumentException($token . ' requires a non-empty value.');
                }
                if ($token === '--profile') {
                    $profile = ExecutionProfileName::tryFrom($value)
                        ?? throw new InvalidArgumentException('Unknown execution profile: ' . $value);
                } elseif ($token === '--reviewers') {
                    $reviewers = array_map(trim(...), explode(',', $value));
                } else {
                    $actor = $value;
                }
            }
            if (!$profile instanceof ExecutionProfileName || $actor === null) {
                throw new InvalidArgumentException('Usage: workflow execution-profile <task-id> --profile manual|surgical|standard|hardened [--reviewers <id,...>] --by <actor>.');
            }

            $selection = (new ExecutionProfileSelectionStore($this->rootPath))->select($taskId, $profile, $actor, $reviewers);
            echo sprintf(
                "[OK] workflow execution-profile: %s selected for %s Contract revision %d\n",
                $selection->profile->value,
                $selection->taskId,
                $selection->contractRevision,
            );
            $this->printEffectiveReview(EffectiveReviewPolicy::resolve($this->rootPath, (new TaskContractStore($this->rootPath))->load($taskId)));

            return 0;
        } catch (Throwable $exception) {
            fwrite(STDERR, '[FAIL] workflow execution-profile: ' . $exception->getMessage() . "\n");

            return 1;
        }
    }

    /** What the execution plan will freeze, so the selection is checked before the Run exists. */
    private function printEffectiveReview(EffectiveReviewPolicy $policy): void
    {
        $this->printReview($policy->reviewStageIds(), 'reviewers from ' . $policy->reviewersSource, $policy->requiredReviewers, $policy->reviewAttentionInterval);
    }

    /**
     * @param list<string>      $stages
     * @param list<string>|null $required
     */
    private function printReview(array $stages, string $source, ?array $required, ?int $interval): void
    {
        echo sprintf(
            "Review stages: %s (%s)\nRequired reviewers: %s\nReview budget: %s\n",
            $stages === [] ? 'none' : implode(' -> ', $stages),
            $source,
            $required === null ? 'none' : implode(', ', $required),
            // A plan without a frozen budget runs the default one.
            $interval === null
                ? 'default (' . ExecutionStateStore::MAX_REVIEW_ROUNDS . ')'
                : 'human Attention after every ' . $interval . ' CHANGES_REQUIRED',
        );
    }
}
