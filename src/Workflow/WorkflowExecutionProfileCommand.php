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
use voku\AgentLoop\Execution\ExecutionStage;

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
            $contract = (new TaskContractStore($this->rootPath))->load($taskId);
            $policy = EffectiveReviewPolicy::resolve($this->rootPath, $contract);
            $this->printEffectiveReview($policy);
            $this->warnAboutAKeptPlan($contract, $policy);

            return 0;
        } catch (Throwable $exception) {
            fwrite(STDERR, '[FAIL] workflow execution-profile: ' . $exception->getMessage() . "\n");

            return 1;
        }
    }

    /**
     * A revision that only carries an earlier approval continues the open Run with that Run's plan, and enter refuses the
     * continuation when the selection would run other stages (#1531). Say so here, instead of printing stages as if
     * they will run.
     */
    private function warnAboutAKeptPlan(TaskContract $contract, EffectiveReviewPolicy $policy): void
    {
        if (!$contract->hasCarriedApproval()) {
            return;
        }
        $run = (new GovernedRunStore($this->rootPath))->find($contract->taskId);
        $plan = (new ExecutionPlanStore($this->rootPath))->find($contract->taskId);
        if ($run === null || $plan === null || !$plan->isBoundToRun($run)) {
            return;
        }
        $kept = array_map(static fn (ExecutionStage $stage): string => $stage->id, $plan->stages);
        $wanted = array_map(static fn (ExecutionStage $stage): string => $stage->id, $policy->profile->stages);
        if ($plan->profile === $policy->profile->name && $kept === $wanted) {
            return;
        }
        echo sprintf(
            "[WARN] workflow execution-profile: revision %d only carries an earlier approval, and governed Run %s keeps its execution plan (%s); enter refuses to continue that Run with this selection, so these stages run only under a new, human-approved revision.\n",
            $contract->revision,
            $run->runId,
            $plan->profile->value,
        );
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
