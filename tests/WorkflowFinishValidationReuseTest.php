<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use voku\AgentLoop\Execution\ExecutionEvidenceKind;
use voku\AgentLoop\Execution\ExecutionGateway;
use voku\AgentLoop\Execution\ExecutionPlanStore;
use voku\AgentLoop\Execution\ExecutionProfileName;
use voku\AgentLoop\Execution\StageOutcome;
use voku\AgentLoop\ProjectLayout;
use voku\AgentLoop\Run\GovernedRunStore;
use voku\AgentLoop\Tests\Support\VerifyStageRunFixture;
use voku\AgentLoop\Workflow\ImplementationSnapshot;
use voku\AgentLoop\Workflow\TaskContractStore;
use voku\AgentLoop\Workflow\HumanReviewDiff;
use voku\AgentLoop\Workflow\HumanReviewHtmlRenderer;
use voku\AgentLoop\Workflow\WorkflowCloseReadinessInspector;
use voku\AgentLoop\Workflow\WorkflowLearningRecorder;
use voku\AgentLoop\Workflow\WorkflowReportCommand;
use voku\AgentLoop\Workflow\WorkflowValidationRunner;
use voku\AgentSession\Session;
use voku\AgentSession\SessionStore;
use voku\AgentSession\ValidationEvidenceStore;
use voku\AgentSession\ValidationStatus;

/**
 * finish records a declared command as passed without executing it again only after this Run's pipeline completed
 * with a verify PASS on the candidate the owner checkout still holds, through the same identity receipt verify reuses.
 */
final class WorkflowFinishValidationReuseTest extends TestCase
{
    private const string VALID = "<?php\nfinal class Foo { public int \$x = 1; }\n";

    /** @var list<string> */
    private array $counters = [];

    protected function tearDown(): void
    {
        foreach ($this->counters as $counter) {
            if (is_file($counter)) {
                unlink($counter);
            }
        }
    }

    public function testFinishReusesEveryCommandAfterACompletedPipelineOnTheSameCandidate(): void
    {
        $fixture = new VerifyStageRunFixture(inPlace: true);
        try {
            [$first, $second] = [$this->counter(), $this->counter()];
            $commands = [$this->countingCommand($first), $this->countingCommand($second)];
            $this->completePipeline($fixture, $commands);
            self::assertSame(1, $this->executions($first), 'verify reused the pre-review pass');

            $this->runFinishValidation($fixture);

            self::assertSame(1, $this->executions($first), 'finish did not execute the command again');
            self::assertSame(1, $this->executions($second));
            $selection = $this->selection($fixture);
            foreach ($commands as $command) {
                $evidence = $selection->currentFor($command);
                self::assertNotNull($evidence, 'the reused pass is current for the Session');
                self::assertSame(ValidationStatus::PASSED, $evidence->status);
                self::assertSame(0, $evidence->exitCode);
                self::assertIsString($evidence->note);
                self::assertStringStartsWith('reused, not executed: pre-review-validation attempt 1 passed it', $evidence->note);
                self::assertMatchesRegularExpression('/\(execution-evidence:sha256:[a-f0-9]{64}\)$/', $evidence->note);
                $receipt = $this->evidence($fixture, (string) preg_replace('/^.*\((execution-evidence:sha256:[a-f0-9]{64})\)$/', '$1', $evidence->note));
                self::assertSame(ExecutionEvidenceKind::VALIDATION_IDENTITY->value, $receipt['evidence_kind']);
                self::assertSame($command, $receipt['source_reference']);
            }
        } finally {
            $fixture->remove();
        }
    }

    public function testAReusedPassIsShownAsReusedNeverAsExecutedByFinish(): void
    {
        $fixture = new VerifyStageRunFixture(inPlace: true);
        try {
            $command = $this->countingCommand($this->counter());
            $this->completePipeline($fixture, [$command]);
            $this->runFinishValidation($fixture);

            $evidence = $this->selection($fixture)->currentFor($command);
            self::assertNotNull($evidence);
            self::assertSame(WorkflowValidationRunner::RECORDED_BY_REUSED, $evidence->recordedBy);
            self::assertNull($evidence->durationMs, 'no duration is claimed for a command finish did not execute');

            // workflow report, JSON and text
            $report = (new WorkflowReportCommand($fixture->root))->buildReport('VER-1');
            self::assertIsArray($report['validation']);
            $row = $report['validation'][0];
            self::assertIsArray($row);
            self::assertTrue($row['reused']);
            ob_start();
            try {
                (new WorkflowReportCommand($fixture->root))->run(['VER-1']);
            } finally {
                $text = (string) ob_get_clean();
            }
            self::assertStringContainsString('reused, not executed; recorded ', $text);
            self::assertStringNotContainsString(', executed ', $text);

            // human review page
            $html = HumanReviewHtmlRenderer::fromPackageResources()->render(
                $report,
                [],
                new HumanReviewDiff(available: false, baseCommit: null, changedFiles: [], untrackedFiles: [], patch: ''),
            );
            self::assertStringContainsString('session · reused, not executed · recorded ', $html);

            // close readiness
            $contract = (new TaskContractStore($fixture->root))->load('VER-1');
            $run = (new GovernedRunStore($fixture->root))->find('VER-1');
            self::assertNotNull($run);
            $readiness = (new WorkflowCloseReadinessInspector($fixture->root))->inspect($contract, $run, $this->session($fixture));
            $messages = implode("\n", $readiness->passedMessages);
            self::assertStringContainsString('[OK] validation: ' . $command . ' (reused, not executed; exit 0', $messages);
            $obligation = $readiness->validationObligations[0];
            self::assertSame(WorkflowValidationRunner::RECORDED_BY_REUSED, $obligation['recorded_by']);
            self::assertNull($obligation['duration_ms']);
        } finally {
            $fixture->remove();
        }
    }

    /** @return iterable<string, array{\Closure(VerifyStageRunFixture): void}> */
    public static function changesAfterVerify(): iterable
    {
        yield 'the candidate changed' => [static function (VerifyStageRunFixture $fixture): void {
            file_put_contents($fixture->root . '/src/Foo.php', "<?php\nfinal class Foo { public int \$y = 2; }\n");
        }];
        yield 'a foreign file in the checkout' => [static function (VerifyStageRunFixture $fixture): void {
            file_put_contents($fixture->root . '/notes.txt', "not part of the candidate\n");
        }];
        yield 'a commit moved HEAD' => [static function (VerifyStageRunFixture $fixture): void {
            $fixture->git($fixture->root, 'commit', '-q', '--allow-empty', '-m', 'host commits before finish');
        }];
        yield 'the installed dependencies changed' => [static function (VerifyStageRunFixture $fixture): void {
            mkdir($fixture->root . '/vendor/composer', 0o775, true);
            file_put_contents($fixture->root . '/vendor/composer/installed.json', "{\"packages\":[]}\n");
        }];
        yield 'the identity receipt is missing' => [static function (VerifyStageRunFixture $fixture): void {
            foreach (glob($fixture->root . '/.agent-loop/runs/VER-1/execution-evidence/*.json') ?: [] as $path) {
                $data = json_decode((string) file_get_contents($path), true, 64, JSON_THROW_ON_ERROR);
                if (is_array($data) && ($data['evidence_kind'] ?? null) === ExecutionEvidenceKind::VALIDATION_IDENTITY->value) {
                    unlink($path);
                }
            }
        }];
    }

    /** @param \Closure(VerifyStageRunFixture): void $change */
    #[DataProvider('changesAfterVerify')]
    public function testFinishExecutesWhenAnythingDiffersFromTheVerifiedPass(\Closure $change): void
    {
        $fixture = new VerifyStageRunFixture(inPlace: true);
        try {
            $counter = $this->counter();
            $command = $this->countingCommand($counter);
            $this->completePipeline($fixture, [$command]);
            $change($fixture);

            $this->runFinishValidation($fixture);

            self::assertSame(2, $this->executions($counter), 'finish executed the command');
            $evidence = $this->selection($fixture)->currentFor($command);
            if ($evidence !== null) {
                self::assertStringNotContainsString('reused', (string) $evidence->note);
            }
        } finally {
            $fixture->remove();
        }
    }

    public function testFinishExecutesWhileThePipelineIsNotComplete(): void
    {
        $fixture = new VerifyStageRunFixture(inPlace: true);
        try {
            $counter = $this->counter();
            $command = $this->countingCommand($counter);
            $fixture->reachPreReviewWith(self::VALID, [$command]);
            $gateway = new ExecutionGateway($fixture->root);
            self::assertSame('review', $gateway->runDeterministicStage('VER-1', 'pre-review-validation', $fixture->root)->currentStageId);
            self::assertSame('review-ready receipt', $this->receiptState($fixture), 'a receipt exists, but verify has not passed');

            self::assertSame('the execution pipeline of this Run is not complete', $gateway->finishReusableValidation('VER-1', $command));
            $this->runFinishValidation($fixture);

            self::assertSame(2, $this->executions($counter));
            self::assertStringNotContainsString('reused', (string) $this->selection($fixture)->currentFor($command)?->note);
        } finally {
            $fixture->remove();
        }
    }

    public function testUnreadableExecutionStateMakesFinishExecuteInsteadOfFailing(): void
    {
        $fixture = new VerifyStageRunFixture(inPlace: true);
        try {
            $counter = $this->counter();
            $command = $this->countingCommand($counter);
            $this->completePipeline($fixture, [$command]);
            file_put_contents((new \voku\AgentLoop\Execution\ExecutionStateStore($fixture->root))->path('VER-1'), '{ not json');

            $reason = (new ExecutionGateway($fixture->root))->finishReusableValidation('VER-1', $command);
            self::assertIsString($reason);
            self::assertStringStartsWith('the execution state is unavailable', $reason);
            $this->runFinishValidation($fixture);

            self::assertSame(2, $this->executions($counter), 'finish executed the command instead of failing on the state');
        } finally {
            $fixture->remove();
        }
    }

    public function testRevalidateAfterAFinishFailureExecutesInsteadOfReusing(): void
    {
        $fixture = new VerifyStageRunFixture(inPlace: true);
        try {
            [$first, $second] = [$this->counter(), $this->counter()];
            $flag = $this->counter();
            $firstCommand = $this->countingCommand($first);
            // The second command fails while a file outside the checkout (and outside the identity) exists.
            $secondCommand = 'php -r ' . escapeshellarg(
                'file_put_contents(' . var_export($second, true) . ', "x", FILE_APPEND); exit(is_file(' . var_export($flag, true) . ') ? 1 : 0);',
            );
            $this->completePipeline($fixture, [$firstCommand, $secondCommand]);
            // The first command's receipt is gone, so the first finish executes both commands.
            foreach (glob($fixture->root . '/.agent-loop/runs/VER-1/execution-evidence/*.json') ?: [] as $path) {
                $data = json_decode((string) file_get_contents($path), true, 64, JSON_THROW_ON_ERROR);
                if (is_array($data) && ($data['evidence_kind'] ?? null) === ExecutionEvidenceKind::VALIDATION_IDENTITY->value && ($data['source_reference'] ?? null) === $firstCommand) {
                    unlink($path);
                }
            }
            file_put_contents($flag, '1');
            $this->runFinishValidation($fixture);
            self::assertSame(ValidationStatus::FAILED, $this->selection($fixture)->currentFor($secondCommand)?->status);
            self::assertSame(2, $this->executions($second));

            // --revalidate runs finish's validation again; the failure must be re-observed, never replaced by reuse.
            $this->runFinishValidation($fixture);

            self::assertSame(3, $this->executions($second), 'the failing command executed again');
            $current = $this->selection($fixture)->currentFor($secondCommand);
            self::assertSame(ValidationStatus::FAILED, $current?->status);
            self::assertStringNotContainsString('reused', (string) $current->note);
        } finally {
            $fixture->remove();
        }
    }

    /** @return iterable<string, array{string, bool}> */
    public static function earlierFinishPasses(): iterable
    {
        yield 'an interrupted finish executed the first command' => ['agent-loop.finish', false];
        yield 'an earlier finish reused the first command' => [WorkflowValidationRunner::RECORDED_BY_REUSED, true];
        yield 'someone else recorded the first command' => ['voku', true];
    }

    #[DataProvider('earlierFinishPasses')]
    public function testAnEarlierFinishExecutionCarriesTheExecuteTheRestRuleAcrossCalls(string $recordedBy, bool $secondIsReused): void
    {
        $fixture = new VerifyStageRunFixture(inPlace: true);
        try {
            [$first, $second] = [$this->counter(), $this->counter()];
            [$firstCommand, $secondCommand] = [$this->countingCommand($first), $this->countingCommand($second)];
            $this->completePipeline($fixture, [$firstCommand, $secondCommand]);
            // The state an earlier finish left: the first command has a current pass on this snapshot, the second none.
            $contract = (new TaskContractStore($fixture->root))->load('VER-1');
            (new ValidationEvidenceStore())->record(
                $this->session($fixture),
                $contract->revision,
                $firstCommand,
                ValidationStatus::PASSED,
                0,
                5,
                $recordedBy,
                implementationSnapshot: ImplementationSnapshot::capture($fixture->root, $contract)->digest,
            );

            $this->runFinishValidation($fixture);

            self::assertSame(1, $this->executions($first), 'the current pass of the first command is kept');
            self::assertSame($secondIsReused ? 1 : 2, $this->executions($second));
            $evidence = $this->selection($fixture)->currentFor($secondCommand);
            self::assertNotNull($evidence);
            self::assertSame($secondIsReused ? WorkflowValidationRunner::RECORDED_BY_REUSED : 'agent-loop.finish', $evidence->recordedBy);
        } finally {
            $fixture->remove();
        }
    }

    public function testOnceOneCommandExecutesEveryLaterCommandExecutesToo(): void
    {
        $fixture = new VerifyStageRunFixture(inPlace: true);
        try {
            [$first, $second] = [$this->counter(), $this->counter()];
            $firstCommand = $this->countingCommand($first);
            $this->completePipeline($fixture, [$firstCommand, $this->countingCommand($second)]);
            foreach (glob($fixture->root . '/.agent-loop/runs/VER-1/execution-evidence/*.json') ?: [] as $path) {
                $data = json_decode((string) file_get_contents($path), true, 64, JSON_THROW_ON_ERROR);
                if (is_array($data) && ($data['evidence_kind'] ?? null) === ExecutionEvidenceKind::VALIDATION_IDENTITY->value && ($data['source_reference'] ?? null) === $firstCommand) {
                    unlink($path);
                }
            }

            $this->runFinishValidation($fixture);

            self::assertSame(2, $this->executions($first));
            self::assertSame(2, $this->executions($second), 'the second command executes after the first did');
        } finally {
            $fixture->remove();
        }
    }

    public function testALearningTestResultForAReusedPassSaysItWasNotExecuted(): void
    {
        $fixture = new VerifyStageRunFixture(inPlace: true);
        try {
            $command = $this->countingCommand($this->counter());
            $this->completePipeline($fixture, [$command]);
            $this->runFinishValidation($fixture);

            $reused = $this->selection($fixture)->currentFor($command);
            self::assertNotNull($reused);
            self::assertSame(WorkflowValidationRunner::RECORDED_BY_REUSED, $reused->recordedBy);
            $summary = WorkflowLearningRecorder::testResultSummary($reused);
            self::assertStringStartsNotWith('Observed', $summary, 'finish did not observe a pass it reused');
            self::assertStringStartsWith('Reused, not executed: recorded passed with exit code 0 for implementation ' . $reused->implementationSnapshot . ' by ' . WorkflowValidationRunner::RECORDED_BY_REUSED . '. reused, not executed: pre-review-validation attempt 1 passed it', $summary);
        } finally {
            $fixture->remove();
        }
    }

    public function testALearningTestResultForAnExecutedPassIsUnchanged(): void
    {
        $fixture = new VerifyStageRunFixture(inPlace: true);
        try {
            $command = $this->countingCommand($this->counter());
            $fixture->enterWith(ExecutionProfileName::MANUAL, [$command]);
            file_put_contents($fixture->root . '/src/Foo.php', self::VALID);
            $this->runFinishValidation($fixture);

            $executed = $this->selection($fixture)->currentFor($command);
            self::assertNotNull($executed);
            self::assertSame('agent-loop.finish', $executed->recordedBy);
            self::assertSame(
                'Observed passed with exit code 0 for implementation ' . $executed->implementationSnapshot . '.',
                WorkflowLearningRecorder::testResultSummary($executed),
            );
        } finally {
            $fixture->remove();
        }
    }

    public function testAManualProfileRunWithoutVerifyIsNeverReused(): void
    {
        $fixture = new VerifyStageRunFixture(inPlace: true);
        try {
            $counter = $this->counter();
            $command = $this->countingCommand($counter);
            $fixture->enterWith(ExecutionProfileName::MANUAL, [$command]);
            $plan = (new ExecutionPlanStore($fixture->root))->find('VER-1');
            self::assertNotNull($plan);
            self::assertSame([], $plan->stages, 'the manual profile has no pipeline stages, so no verify');

            self::assertSame('verify did not pass on the accepted candidate', (new ExecutionGateway($fixture->root))->finishReusableValidation('VER-1', $command));
            file_put_contents($fixture->root . '/src/Foo.php', self::VALID);
            $this->runFinishValidation($fixture);

            self::assertSame(1, $this->executions($counter), 'finish executed the command');
            self::assertStringNotContainsString('reused', (string) $this->selection($fixture)->currentFor($command)?->note);
        } finally {
            $fixture->remove();
        }
    }

    /** @param list<string> $validation */
    private function completePipeline(VerifyStageRunFixture $fixture, array $validation): void
    {
        $fixture->reachPreReviewWith(self::VALID, $validation);
        $gateway = new ExecutionGateway($fixture->root);
        self::assertSame('review', $gateway->runDeterministicStage('VER-1', 'pre-review-validation', $fixture->root)->currentStageId);
        $candidate = $gateway->projection('VER-1')->candidateRevision;
        $fixture->submit($gateway, $gateway->prepareStage('VER-1', 'review'), StageOutcome::PASS, $candidate, 'ctx:review');
        self::assertTrue($gateway->runDeterministicStage('VER-1', 'verify', $fixture->root)->complete());
    }

    private function receiptState(VerifyStageRunFixture $fixture): string
    {
        foreach (glob($fixture->root . '/.agent-loop/runs/VER-1/execution-evidence/*.json') ?: [] as $path) {
            $data = json_decode((string) file_get_contents($path), true, 64, JSON_THROW_ON_ERROR);
            if (is_array($data) && ($data['evidence_kind'] ?? null) === ExecutionEvidenceKind::VALIDATION_IDENTITY->value) {
                return 'review-ready receipt';
            }
        }

        return 'no receipt';
    }

    private function runFinishValidation(VerifyStageRunFixture $fixture): void
    {
        $contract = (new TaskContractStore($fixture->root))->load('VER-1');
        $run = (new GovernedRunStore($fixture->root))->find('VER-1');
        self::assertNotNull($run);
        (new WorkflowValidationRunner($fixture->root))->run($contract, $run, $this->session($fixture));
    }

    private function selection(VerifyStageRunFixture $fixture): \voku\AgentSession\ValidationEvidenceSelection
    {
        $contract = (new TaskContractStore($fixture->root))->load('VER-1');

        return (new ValidationEvidenceStore())->select(
            $this->session($fixture),
            $contract->revision,
            ImplementationSnapshot::capture($fixture->root, $contract)->digest,
            $contract->validation,
        );
    }

    private function session(VerifyStageRunFixture $fixture): Session
    {
        $run = (new GovernedRunStore($fixture->root))->find('VER-1');
        self::assertNotNull($run);

        return (new SessionStore())->load((new ProjectLayout($fixture->root))->sessionsRoot(), $run->sessionId);
    }

    /** @return array<string, mixed> */
    private function evidence(VerifyStageRunFixture $fixture, string $reference): array
    {
        $path = $fixture->root . '/.agent-loop/runs/VER-1/execution-evidence/' . substr($reference, strlen('execution-evidence:sha256:')) . '.json';
        $data = json_decode((string) file_get_contents($path), true, 64, JSON_THROW_ON_ERROR);
        self::assertIsArray($data);

        /** @var array<string, mixed> $data */
        return $data;
    }

    private function counter(): string
    {
        $counter = sys_get_temp_dir() . '/agent-loop-finish-reuse-counter-' . bin2hex(random_bytes(5));
        $this->counters[] = $counter;

        return $counter;
    }

    private function countingCommand(string $counter): string
    {
        return 'php -r ' . escapeshellarg('file_put_contents(' . var_export($counter, true) . ', "x", FILE_APPEND);');
    }

    private function executions(string $counter): int
    {
        return is_file($counter) ? strlen((string) file_get_contents($counter)) : 0;
    }
}
