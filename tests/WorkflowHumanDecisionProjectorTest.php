<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use voku\AgentLoop\Run\RunManifest;
use voku\AgentLoop\Run\RunPolicyEvaluation;
use voku\AgentLoop\Workflow\TaskContractStore;
use voku\AgentLoop\Workflow\WorkflowHumanDecisionProjector;

final class WorkflowHumanDecisionProjectorTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/agent-loop-human-decision-projector-' . bin2hex(random_bytes(4));
        if (!mkdir($this->root, 0o775, true) && !is_dir($this->root)) {
            throw new RuntimeException('Unable to create test root.');
        }

        $store = new TaskContractStore($this->root);
        $store->create(
            'DECISION-3',
            'Keep human authority explicit.',
            ['src/Workflow'],
            [],
            ['composer ci'],
            'codex',
        );
        $store->approve('DECISION-3', 'lars', $store->load('DECISION-3')->revision);
    }

    protected function tearDown(): void
    {
        $this->removeTree($this->root);
    }

    public function testApprovedContractCannotProjectAsPendingContractApproval(): void
    {
        $action = 'agent-loop workflow approve DECISION-3 --revision 1 --by <named-actor>';
        $decision = (new WorkflowHumanDecisionProjector($this->root))->project(
            'DECISION-3',
            $action,
            RunPolicyEvaluation::KIND_DECISION_REQUIRED,
        );

        self::assertNotNull($decision);
        self::assertSame('human_authority', $decision['type']);
        self::assertArrayNotHasKey('contract_revision', $decision['subject']);
        self::assertSame($action, $decision['action']);
    }

    public function testAcceptedRiskProjectsTheExactBlockingEvidence(): void
    {
        $blockers = [[
            'code' => 'verification.validation',
            'owner' => 'agent-loop',
            'message' => 'A required validation remains failed.',
        ]];

        $decision = (new WorkflowHumanDecisionProjector($this->root))->project(
            'DECISION-3',
            'agent-loop workflow close DECISION-3 --status done --accept-risk validation --accept-risk-by <actor>',
            RunPolicyEvaluation::KIND_DECISION_REQUIRED,
            $blockers,
        );

        self::assertNotNull($decision);
        self::assertSame('risk_acceptance', $decision['type']);
        self::assertSame(1, $decision['subject']['contract_revision'] ?? null);
        self::assertSame($blockers, $decision['subject']['blockers'] ?? null);
    }

    public function testSupersessionProjectsCurrentIntentInsteadOfAConfirmationLabel(): void
    {
        $blockers = [[
            'code' => 'execution_contract.blocked',
            'owner' => 'agent-loop',
            'message' => 'The approved scope cannot satisfy the execution contract.',
        ]];

        $decision = (new WorkflowHumanDecisionProjector($this->root))->project(
            'DECISION-3',
            'revise the approved Contract for DECISION-3; persist the complete revised intent with workflow plan --supersede; explicit approval remains required',
            RunPolicyEvaluation::KIND_DECISION_REQUIRED,
            $blockers,
        );

        self::assertNotNull($decision);
        self::assertSame('contract_supersession', $decision['type']);
        self::assertSame(1, $decision['subject']['current_contract_revision'] ?? null);
        self::assertSame(['src/Workflow'], $decision['subject']['scope'] ?? null);
        self::assertSame($blockers, $decision['subject']['blockers'] ?? null);
    }

    public function testManifestProjectionReevaluatesPolicyAndCarriesItsExactBlockers(): void
    {
        $manifest = new RunManifest(
            taskId: 'DECISION-3',
            runId: 'run-decision-3',
            mode: 'governed',
            state: 'complete',
            references: [
                'contract' => [
                    'state' => 'approved',
                    'revision' => 1,
                    'run_revision' => 1,
                ],
                'approval' => ['state' => 'current'],
                'session' => ['state' => 'active'],
                'recall' => ['state' => 'compiled'],
                'execution_contract' => [
                    'state' => 'blocked',
                    'owner' => 'agent-loop',
                    'reason' => 'The approved scope cannot satisfy the execution contract.',
                    'minimum_contract_change' => 'Add src/Execution.php.',
                ],
                'review' => ['state' => 'missing'],
                'learning' => ['state' => 'missing'],
                'verification' => ['state' => 'pending_close'],
            ],
            disagreements: [],
            nextAction: 'none',
            nextActionKind: RunPolicyEvaluation::KIND_NONE,
        );

        $decision = (new WorkflowHumanDecisionProjector($this->root))->projectManifest($manifest);

        self::assertNotNull($decision);
        self::assertSame('contract_supersession', $decision['type']);
        self::assertStringContainsString('workflow plan --supersede', (string) ($decision['action'] ?? ''));
        self::assertSame(
            [[
                'code' => 'execution_contract.blocked',
                'owner' => 'agent-loop',
                'message' => 'The approved scope cannot satisfy the execution contract.',
            ]],
            $decision['subject']['blockers'] ?? null,
        );
    }

    /**
     * GH-1241: the rejection card offers retiring the exact rejected revision until it is
     * retired, whether or not an older Run is still open; once retired, the task is terminal
     * and no decision is projected at all.
     */
    public function testARejectionOffersRetiringTheExactRevisionUntilItIsRetired(): void
    {
        $store = new TaskContractStore($this->root);
        $sessions = new \voku\AgentSession\SessionStore();
        $session = $sessions->create($this->root . '/.agent-loop/sessions', 'DECISION-3', by: 'lars');
        $run = (new \voku\AgentLoop\Run\GovernedRunStore($this->root))->prepare($store->load('DECISION-3'), $session, $this->root . '/.agent-loop/learning');
        $sessions->setStatus($session, \voku\AgentSession\SessionStatus::DROPPED);
        $store->revise('DECISION-3', 'Keep it explicit, v2.', ['src/Workflow'], [], ['composer ci'], 'codex');
        $store->reject('DECISION-3', 'Lars', 2, 'Not this way.');

        $retire = 'agent-loop workflow retire DECISION-3 --revision 2 --status abandoned --reason <reason> --by <named-human>';
        $choices = $this->rejectionChoices();
        self::assertSame($retire, $choices['retire'] ?? null, 'The open Run is retired with the revision.');

        // A plain Run retirement leaves the rejected revision itself still retirable.
        (new \voku\AgentLoop\Run\RunRetirementStore($this->root))->record($run, 'abandoned', 'Human stopped it.', 'lars');
        $choices = $this->rejectionChoices();
        self::assertSame($retire, $choices['retire'] ?? null);
        self::assertArrayHasKey('replan', $choices);
        self::assertArrayHasKey('keep_blocked', $choices);

        $store->retireRejected('DECISION-3', 2, 'abandoned', 'Ends here.', 'Lars');
        $manifest = (new \voku\AgentLoop\Run\RunManifestProjector($this->root))->project('DECISION-3');
        self::assertSame('retired', $manifest->state);
        self::assertNull((new WorkflowHumanDecisionProjector($this->root))->projectManifest($manifest));
    }

    /** @return array<string, string|null> */
    private function rejectionChoices(): array
    {
        $decision = (new WorkflowHumanDecisionProjector($this->root))->projectManifest(
            (new \voku\AgentLoop\Run\RunManifestProjector($this->root))->project('DECISION-3'),
        );
        self::assertIsArray($decision);
        self::assertSame('contract_rejection', $decision['type']);
        self::assertSame(2, $decision['subject']['rejected_revision']);

        return array_column($decision['card']['choices'], 'command', 'id');
    }

    public function testNonHumanActionHasNoHumanDecisionProjection(): void
    {
        $decision = (new WorkflowHumanDecisionProjector($this->root))->project(
            'DECISION-3',
            'agent-loop workflow contract DECISION-3 --status ready --from <l1.md> --by <actor>',
            RunPolicyEvaluation::KIND_COMMAND_TEMPLATE,
        );

        self::assertNull($decision);
    }

    private function removeTree(string $directory): void
    {
        if (!is_dir($directory)) {
            return;
        }
        foreach (new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($directory, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        ) as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($directory);
    }
}
