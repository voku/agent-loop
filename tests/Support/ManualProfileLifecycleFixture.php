<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests\Support;

use RuntimeException;
use voku\AgentLoop\Execution\ExecutionPlanStore;
use voku\AgentLoop\Execution\ExecutionProfileName;
use voku\AgentLoop\Execution\ExecutionProfileSelectionStore;
use voku\AgentLoop\Execution\ExecutionStateStore;
use voku\AgentLoop\Run\GovernedRun;
use voku\AgentLoop\Run\GovernedRunStore;
use voku\AgentLoop\Workflow\TaskContract;
use voku\AgentLoop\Workflow\TaskContractStore;
use voku\AgentSession\Session;

final class ManualProfileLifecycleFixture
{
    public static function beforeEnter(string $root, string $taskId): void
    {
        if (is_file($root . '/.git') || is_dir($root . '/.git')) {
            return;
        }

        $contract = (new TaskContractStore($root))->find($taskId);
        if (!$contract instanceof TaskContract || $contract->status !== TaskContract::APPROVED) {
            return;
        }
        if ((new GovernedRunStore($root))->findForContract($contract) !== null) {
            return;
        }

        try {
            $plan = (new ExecutionPlanStore($root))->find($taskId);
        } catch (RuntimeException) {
            return;
        }
        if ($plan !== null && $plan->contractRevision === $contract->revision) {
            return;
        }

        $selections = new ExecutionProfileSelectionStore($root);
        try {
            $selection = $selections->find($taskId);
        } catch (RuntimeException) {
            return;
        }
        if ($selection !== null && $selection->contractRevision === $contract->revision) {
            return;
        }

        $selections->select($taskId, ExecutionProfileName::MANUAL, 'phpunit-fixture');
    }

    /**
     * A Run built from its owners' artifacts instead of `enter`, with the execution plan `enter` always writes: the
     * manual profile, unless the test selected another one, so the test needs no pipeline stages.
     */
    public static function run(string $root, TaskContract $contract, Session $session, string $learningRoot): GovernedRun
    {
        $runs = new GovernedRunStore($root);
        $selections = new ExecutionProfileSelectionStore($root);
        if ($runs->findForContract($contract) === null && $selections->find($contract->taskId)?->contractRevision !== $contract->revision) {
            $selections->select($contract->taskId, ExecutionProfileName::MANUAL, 'phpunit-fixture');
        }
        $run = $runs->prepare($contract, $session, $learningRoot);
        (new ExecutionStateStore($root))->prepare((new ExecutionPlanStore($root))->prepare($run, $contract));

        return $run;
    }
}
