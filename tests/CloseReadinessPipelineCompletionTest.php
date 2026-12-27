<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\TestCase;
use voku\AgentLoop\Execution\ExecutionGateway;
use voku\AgentLoop\Execution\ExecutionStateStore;
use voku\AgentLoop\ProjectLayout;
use voku\AgentLoop\Run\GovernedRunStore;
use voku\AgentLoop\Run\RunManifestProjector;
use voku\AgentLoop\Run\RunPolicyEvaluation;
use voku\AgentLoop\Run\RunPolicyEvaluator;
use voku\AgentLoop\Tests\Support\VerifyStageRunFixture;
use voku\AgentLoop\Workflow\HostFrontDoorApplication;
use voku\AgentLoop\Workflow\ImplementationSnapshot;
use voku\AgentLoop\Workflow\PostExecutionEvidenceBoundary;
use voku\AgentLoop\Workflow\TaskContractStore;
use voku\AgentLoop\Workflow\WorkflowCloseReadinessInspector;
use voku\AgentLoop\Workflow\WorkflowReviewPreparer;
use voku\AgentLoop\Workflow\WorkflowReviewReportReader;
use voku\AgentLoop\Workflow\WorkflowStatusCommand;
use voku\AgentSession\Session;
use voku\AgentSession\SessionStore;
use voku\AgentSession\ValidationEvidenceStore;
use voku\AgentSession\ValidationStatus;

/**
 * GH-1252: end-to-end close readiness across a real pipeline. While a stage
 * is pending, finish routes to pipeline stage and records no validation even
 * though the session validation is already stale for the workspace; once the
 * pipeline completes, finish reconciles that stale validation against the
 * adopted candidate.
 */
final class CloseReadinessPipelineCompletionTest extends TestCase
{
    private const string CANDIDATE = "<?php\nfinal class Foo { public const int VALUE = 1; }\n";

    private VerifyStageRunFixture $run;

    protected function setUp(): void
    {
        $this->run = new VerifyStageRunFixture();
        $this->run->reachVerifyWith(self::CANDIDATE);
    }

    protected function tearDown(): void
    {
        $this->run->remove();
    }

    public function testFinishRoutesAPendingStageToItsStageCommandThenRecordsFreshValidationAfterCompletion(): void
    {
        self::assertSame('verify', (new ExecutionStateStore($this->run->root))->find('VER-1')?->currentStageId);

        // Session validation observed on the base, before the candidate is adopted.
        $baseSnapshot = ImplementationSnapshot::capture($this->run->root, $this->contract());
        (new ValidationEvidenceStore())->record(
            $this->session(),
            1,
            'php -l src/Foo.php',
            ValidationStatus::PASSED,
            0,
            10,
            'fixture',
            implementationSnapshot: $baseSnapshot->digest,
        );
        self::assertCount(1, $this->validationEvidence());

        // Adopt the candidate while the verify stage is still pending, so the
        // base validation is already stale for the workspace.
        $this->adoptCandidate();
        $current = ImplementationSnapshot::capture($this->run->root, $this->contract());
        self::assertNotSame($baseSnapshot->digest, $current->digest);
        self::assertSame(['php -l src/Foo.php'], $this->boundary()->staleValidationCommands);
        // A blind-spot report for the adopted snapshot ends the implementation
        // phase (mutation is no longer allowed), so finish would re-run the stale
        // validation only through validation reconciliation.
        (new WorkflowReviewPreparer($this->run->root))->prepare($this->contract());
        self::assertSame('unacknowledged', (new WorkflowReviewReportReader($this->run->root))->detail('VER-1')->lifecycleStatus);
        self::assertSame(
            ['gate' => 'execution_review', 'detail' => 'independent review pipeline is incomplete at stage verify'],
            $this->readinessFirstFailure(),
        );
        // Only validation reconciliation could re-run it now; the pending stage
        // keeps it from doing so.
        self::assertFalse($this->policy()->mutationAllowed);

        [, $pending] = $this->finish();
        self::assertSame('agent-loop pipeline stage VER-1', $pending['next_action'] ?? null, (string) json_encode($pending));
        self::assertSame('command', $pending['next_action_kind'] ?? null);
        self::assertCount(1, $this->validationEvidence(), 'finish records no validation while a stage is pending.');
        self::assertSame('verify', (new ExecutionStateStore($this->run->root))->find('VER-1')?->currentStageId);

        self::assertSame(['php -l src/Foo.php'], $this->boundary()->staleValidationCommands);

        self::assertTrue((new ExecutionGateway($this->run->root))->runDeterministicStage('VER-1', 'verify', $this->run->workspace)->complete());
        self::assertSame($current->digest, ImplementationSnapshot::capture($this->run->root, $this->contract())->digest);

        $before = $this->boundary();
        self::assertSame(['php -l src/Foo.php'], $before->staleValidationCommands);
        $first = $this->readinessFirstFailure();
        self::assertNotNull($first);
        self::assertSame('integrity', $first['gate']);
        self::assertStringStartsWith("stale validation evidence for 'php -l src/Foo.php'", $first['detail']);
        // The re-run below is validation reconciliation, not an implementation-phase finish.
        self::assertFalse($this->policy()->mutationAllowed);

        [, $reconciled] = $this->finish();
        // With validation reconciled, finish moves on to the review acknowledgement.
        self::assertStringStartsWith('agent-loop finish VER-1 --reviewed-report-sha256 sha256:', (string) ($reconciled['next_action'] ?? ''));
        self::assertSame('command_template', $reconciled['next_action_kind'] ?? null);

        $after = $this->boundary();
        self::assertSame([], $after->staleValidationCommands);
        $evidence = $after->validationEvidence[0] ?? null;
        self::assertNotNull($evidence);
        self::assertSame(ValidationStatus::PASSED, $evidence->status);
        self::assertSame($current->digest, $evidence->implementationSnapshot);
        self::assertSame($current->digest, $after->implementation->digest);
        self::assertNotNull($after->validationEvidenceSha256());
        self::assertCount(2, $this->validationEvidence());
    }

    /**
     * Once the pipeline is complete, nothing is left to implement: every front door names finish, as pipeline status
     * does, whether the validation evidence is missing or stale. While a stage is pending, the manifest projects that
     * stage from the bound execution state (GH-1142 item 3).
     */
    public function testACompletedPipelineIsFinishedInsteadOfImplementedAgain(): void
    {
        $pending = (new RunManifestProjector($this->run->root))->project('VER-1')->references['execution_plan'] ?? null;
        self::assertIsArray($pending);
        self::assertSame('prepared', $pending['state'] ?? null);
        self::assertSame(['state' => 'in_progress', 'current_stage' => 'verify'], $pending['pipeline'] ?? null);

        $base = ImplementationSnapshot::capture($this->run->root, $this->contract());
        self::assertTrue((new ExecutionGateway($this->run->root))->runDeterministicStage('VER-1', 'verify', $this->run->workspace)->complete());
        $this->adoptCandidate();

        self::assertSame(['state' => 'complete'], (new RunManifestProjector($this->run->root))->project('VER-1')->references['execution_plan']['pipeline'] ?? null);
        self::assertSame('validation', $this->readinessFirstFailure()['gate'] ?? null);
        $this->assertEveryFrontDoorNamesFinish();

        (new ValidationEvidenceStore())->record($this->session(), 1, 'php -l src/Foo.php', ValidationStatus::PASSED, 0, 10, 'fixture', implementationSnapshot: $base->digest);
        self::assertSame('integrity', $this->readinessFirstFailure()['gate'] ?? null);
        $this->assertEveryFrontDoorNamesFinish();

        [, $finished] = $this->finish();
        self::assertStringStartsWith('agent-loop finish VER-1 --reviewed-report-sha256 sha256:', (string) ($finished['next_action'] ?? ''));
    }

    public function testAFinishThatCannotValidateNamesTheReasonAndNotItself(): void
    {
        $this->run->remove();
        $this->run = new VerifyStageRunFixture(inPlace: true);
        // Changes the scope only once the ignored file vendor/broken exists, so verify passes and finish cannot validate.
        $this->run->reachVerifyWith(self::CANDIDATE, [
            'php -l src/Foo.php',
            "php -r \"is_file('vendor/broken') && file_put_contents('src/Foo.php', PHP_EOL, FILE_APPEND);\"",
        ]);
        self::assertTrue((new ExecutionGateway($this->run->root))->runDeterministicStage('VER-1', 'verify', $this->run->root)->complete());
        self::assertSame('agent-loop finish VER-1', $this->policy()->nextAction);
        mkdir($this->run->root . '/vendor');
        self::assertTrue(touch($this->run->root . '/vendor/broken'));

        [$exit, $payload] = $this->finish();

        self::assertSame(1, $exit);
        self::assertSame('host_work', $payload['next_action_kind'] ?? null);
        self::assertNull($payload['next_action_invocation'] ?? null);
        self::assertStringStartsWith("resolve why finish stopped: Validation command 'php -r ", (string) ($payload['next_action'] ?? ''));
        self::assertStringEndsWith('refusing stale validation evidence; then repeat finish', (string) ($payload['next_action'] ?? ''));
    }

    private function assertEveryFrontDoorNamesFinish(): void
    {
        self::assertStringContainsString("\nNext: agent-loop finish VER-1\n", $this->captured(fn (): int => (new HostFrontDoorApplication($this->run->root))->run('enter', ['VER-1'])));
        $enter = json_decode($this->captured(fn (): int => (new HostFrontDoorApplication($this->run->root))->run('enter', ['VER-1', '--format=json'])), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($enter);
        self::assertSame(['agent-loop finish VER-1', 'command'], [$enter['next_action'] ?? null, $enter['next_action_kind'] ?? null]);
        self::assertStringContainsString("\nNext:\n  agent-loop finish VER-1\n", $this->captured(fn (): int => (new WorkflowStatusCommand($this->run->root))->run(['VER-1'])));
        self::assertStringContainsString("next [command]: agent-loop finish VER-1\n", $this->captured(fn (): int => (new WorkflowStatusCommand($this->run->root))->run(['--all'])));
    }

    /** @param \Closure(): int $command */
    private function captured(\Closure $command): string
    {
        ob_start();
        try {
            $command();
        } finally {
            $output = (string) ob_get_clean();
        }

        return $output;
    }

    private function policy(): RunPolicyEvaluation
    {
        return (new RunPolicyEvaluator())->evaluateManifest((new RunManifestProjector($this->run->root))->project('VER-1'));
    }

    private function adoptCandidate(): void
    {
        $source = file_get_contents($this->run->workspace . '/src/Foo.php');
        self::assertSame(self::CANDIDATE, $source);
        self::assertNotFalse(file_put_contents($this->run->root . '/src/Foo.php', $source));
    }

    /** @return array{0: int, 1: array<string, mixed>} */
    private function finish(): array
    {
        $level = ob_get_level();
        ob_start();
        try {
            $exit = (new HostFrontDoorApplication($this->run->root))->run('finish', ['VER-1', '--format=json']);
            $output = (string) ob_get_clean();
        } finally {
            while (ob_get_level() > $level) {
                ob_end_clean();
            }
        }
        $payload = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($payload);

        /** @var array<string, mixed> $payload */
        return [$exit, $payload];
    }

    private function contract(): \voku\AgentLoop\Workflow\TaskContract
    {
        return (new TaskContractStore($this->run->root))->load('VER-1');
    }

    private function session(): Session
    {
        $session = (new SessionStore())->activeForTask((new ProjectLayout($this->run->root))->sessionsRoot(), 'VER-1');
        self::assertNotNull($session);

        return $session;
    }

    /** @return list<\voku\AgentSession\ValidationEvidence> */
    private function validationEvidence(): array
    {
        return array_values(array_filter(
            (new ValidationEvidenceStore())->all($this->session()),
            static fn (\voku\AgentSession\ValidationEvidence $item): bool => $item->command === 'php -l src/Foo.php',
        ));
    }

    private function boundary(): PostExecutionEvidenceBoundary
    {
        return PostExecutionEvidenceBoundary::inspect($this->run->root, $this->contract(), $this->session());
    }

    /** @return array{gate: string, detail: string}|null */
    private function readinessFirstFailure(): ?array
    {
        $contract = $this->contract();
        $run = (new GovernedRunStore($this->run->root))->findForContract($contract);
        self::assertNotNull($run);

        return (new WorkflowCloseReadinessInspector($this->run->root))->inspect($contract, $run, $this->session())->firstFailure();
    }
}
