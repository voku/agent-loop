<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\TestCase;
use voku\AgentLoop\Run\RunPolicyEvaluator;

/**
 * Census for `constraint.workflow.recovery.next-action-must-advance` over the central lifecycle decision (#1868):
 * every reference state the evaluator branches on, varied one at a time from a healthy governed Run, with and without
 * an open Learning decision, in each mode. `workflow status` and `workflow manifest` print this same evaluation, so
 * naming either for the task itself as the next action can never advance the Run.
 */
final class RunPolicyNextActionCensusTest extends TestCase
{
    private const array BASE = [
        'session' => ['owner' => 'agent-session', 'state' => 'active', 'session_id' => 'S-1'],
        'contract' => ['owner' => 'agent-loop', 'state' => 'approved'],
        'approval' => ['owner' => 'agent-loop', 'state' => 'current'],
        'recall' => ['owner' => 'agent-recall-compiler', 'state' => 'compiled'],
        'execution_contract' => ['owner' => 'agent-loop', 'state' => 'ready'],
        'verification' => ['owner' => 'agent-loop', 'state' => 'ready'],
        'review' => ['owner' => 'agent-recall-compiler', 'state' => 'ok'],
        'learning' => ['owner' => 'agent-learning', 'state' => 'decided'],
    ];

    private const array STATES = [
        'session' => ['active', 'missing', 'done', 'dropped', 'invalid'],
        'contract' => ['approved', 'missing', 'candidate', 'rejected', 'invalid'],
        'approval' => ['current', 'missing', 'invalid', 'unavailable'],
        'recall' => ['compiled', 'missing', 'stale', 'invalid'],
        'execution_contract' => ['ready', 'not_required', 'missing', 'pending_recall', 'invalid', 'stale', 'blocked', 'rejected'],
        'verification' => ['ready', 'passed', 'accepted_risk', 'blocked', 'failed', 'pending_close', 'stale', 'invalid'],
        'review' => ['ok', 'warn', 'missing', 'invalid', 'stale', 'unacknowledged', 'fail'],
        'learning' => ['decided', 'missing', 'pending'],
    ];

    private const array VERIFICATION_GATES = [null, 'execution_review', 'recall_outcomes', 'artifact_integrity', 'validation'];

    public function testNoReferenceStateNamesTheTasksOwnStatusAsItsNextAction(): void
    {
        $evaluator = new RunPolicyEvaluator();
        $violations = [];
        $evaluations = 0;
        foreach (['governed', 'ephemeral', 'experiment', 'planned'] as $mode) {
            foreach (self::STATES as $name => $states) {
                foreach ($states as $state) {
                    foreach ($name === 'verification' ? self::VERIFICATION_GATES : [null] as $gate) {
                        foreach ([false, true] as $learningOpen) {
                            $references = self::BASE;
                            $references[$name]['state'] = $state;
                            if ($gate !== null) {
                                $references[$name]['gate'] = $gate;
                            }
                            if ($learningOpen && $name !== 'learning') {
                                $references['learning']['state'] = 'missing';
                            }
                            $policy = $evaluator->evaluate('CENSUS-1', $mode, $references, []);
                            ++$evaluations;
                            if (preg_match('/^agent-loop workflow (status|manifest) CENSUS-1 /', $policy->nextAction) === 1) {
                                $violations[] = $mode . ' ' . $name . '=' . $state . ($gate !== null ? ' gate=' . $gate : '')
                                    . ($learningOpen ? ' learning=missing' : '') . ' -> ' . $policy->nextAction;
                            }
                        }
                    }
                }
            }
        }

        self::assertGreaterThan(500, $evaluations);
        self::assertSame([], array_values(array_unique($violations)));
    }
}
