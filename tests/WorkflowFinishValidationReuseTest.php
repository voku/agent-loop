<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use voku\AgentLoop\Execution\ExecutionEvidenceKind;
use voku\AgentLoop\Execution\ExecutionGateway;
use voku\AgentLoop\Execution\ExecutionPlanStore;
use voku\AgentLoop\Execution\ExecutionProfileName;
use voku\AgentLoop\Execution\StageArtifactObservation;
use voku\AgentLoop\Execution\StageOutcome;
use voku\AgentLoop\Execution\StageResult;
use voku\AgentLoop\ProjectLayout;
use voku\AgentLoop\Run\GovernedRunStore;
use voku\AgentLoop\Tests\Support\VerifyStageRunFixture;
use voku\AgentLoop\Workflow\ImplementationSnapshot;
use voku\AgentLoop\Workflow\ObservedWorkspace;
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
 * After the candidate is committed, only a command declared Git-metadata-independent at the Contract base can be
 * reused, through its Git-independent receipt.
 */
final class WorkflowFinishValidationReuseTest extends TestCase
{
    private const string VALID = "<?php\nfinal class Foo { public int \$x = 1; }\n";

    /** @var list<string> */
    private array $counters = [];

    /** @var list<string> */
    private array $worktrees = [];

    protected function tearDown(): void
    {
        foreach ($this->counters as $counter) {
            if (is_file($counter)) {
                unlink($counter);
            }
        }
        foreach ($this->worktrees as $worktree) {
            exec('rm -rf ' . escapeshellarg($worktree));
        }
    }

    /**
     * #1724: verify executed the command in a registered worktree and recorded its receipt there (in the owner
     * checkout's evidence store); a finish bound to that same worktree reuses it instead of executing it again.
     */
    public function testAFinishBoundToTheVerifyWorktreeReusesTheReceiptVerifyRecordedThere(): void
    {
        $fixture = new VerifyStageRunFixture(inPlace: true);
        try {
            $counter = $this->counter();
            $command = $this->countingCommand($counter);
            $worktree = $this->verifyInWorktree($fixture, [$command]);
            self::assertSame(1, $this->executions($counter), 'verify executed the command in the worktree');
            self::assertContains($command, $this->identitySources($fixture, 'verify'), 'the receipt is stored in the owner checkout');

            $this->runBoundFinishValidation($fixture, $worktree);

            self::assertSame(1, $this->executions($counter), 'the bound finish executed nothing');
            $evidence = $this->selection($fixture)->currentFor($command);
            self::assertNotNull($evidence);
            self::assertSame(ValidationStatus::PASSED, $evidence->status);
            self::assertSame(WorkflowValidationRunner::RECORDED_BY_REUSED, $evidence->recordedBy);
            self::assertStringStartsWith('reused, not executed: verify attempt 1 passed it on the accepted candidate and the identity is unchanged (execution-evidence:sha256:', (string) $evidence->note);
        } finally {
            $fixture->remove();
        }
    }

    /** #1724: pre-review in a worktree records no receipt; only verify there does, and a bound finish reuses that one. */
    public function testPreReviewInAWorktreeRecordsNoReceipt(): void
    {
        $fixture = new VerifyStageRunFixture(inPlace: true);
        try {
            $counter = $this->counter();
            $command = $this->countingCommand($counter);
            $base = ExecutionVerifyCandidateValidationTest::enterPolicyRun($fixture, [$command], [$command]);
            ExecutionVerifyCandidateValidationTest::reachPolicyPreReview($fixture, $base, ExecutionVerifyCandidateValidationTest::VALID_SOURCE);
            $worktree = $this->worktreeWithCandidate($fixture, $base);
            $gateway = new ExecutionGateway($fixture->root);

            self::assertSame('review', $gateway->runDeterministicStage('VER-1', 'pre-review-validation', $worktree)->currentStageId);
            self::assertSame([], $this->identitySources($fixture), 'pre-review in a worktree records no identity receipt');
            ExecutionVerifyCandidateValidationTest::passPolicyReview($fixture, 'ctx:review-1');
            self::assertTrue($gateway->runDeterministicStage('VER-1', 'verify', $worktree)->complete());
            self::assertSame(2, $this->executions($counter), 'verify executed the command: pre-review left nothing to reuse');
            self::assertSame([$command], $this->identitySources($fixture), 'only verify recorded a receipt');

            $this->runBoundFinishValidation($fixture, $worktree);

            self::assertSame(2, $this->executions($counter), 'the bound finish reused the verify receipt');
        } finally {
            $fixture->remove();
        }
    }

    /** #1724: a receipt from the owner checkout never stands for a worktree, even with the same content. */
    public function testAFinishBoundToAWorktreeExecutesWhenVerifyRanInTheOwnerCheckout(): void
    {
        $fixture = new VerifyStageRunFixture(inPlace: true);
        try {
            $counter = $this->counter();
            $command = $this->countingCommand($counter);
            $base = ExecutionVerifyCandidateValidationTest::enterPolicyRun($fixture, ['php -l src/Foo.php'], [$command]);
            ExecutionVerifyCandidateValidationTest::reachPolicyVerify($fixture, $base, ExecutionVerifyCandidateValidationTest::VALID_SOURCE);
            self::assertTrue(ExecutionVerifyCandidateValidationTest::validate($fixture, 'verify')->complete());
            self::assertContains($command, $this->identitySources($fixture, 'verify'), 'verify recorded its receipt in the owner checkout');
            $worktree = $this->worktreeWithCandidate($fixture, $base);

            $this->assertBoundFinishExecutes($fixture, $worktree, $counter, $command, 'no matching identity receipt (MISSING_EVIDENCE)');
        } finally {
            $fixture->remove();
        }
    }

    /** @return iterable<string, array{\Closure(VerifyStageRunFixture, string, \Closure(): string): string, non-empty-string}> */
    public static function boundFinishChanges(): iterable
    {
        yield 'another worktree with identical content' => [
            static fn (VerifyStageRunFixture $fixture, string $worktree, \Closure $another): string => $another(),
            'no matching identity receipt (MISSING_EVIDENCE)',
        ];
        yield 'changed dependency state in the worktree' => [
            static function (VerifyStageRunFixture $fixture, string $worktree): string {
                mkdir($worktree . '/vendor/composer', 0o775, true);
                file_put_contents($worktree . '/vendor/composer/installed.json', '{}');

                return $worktree;
            },
            'no matching identity receipt (MISSING_EVIDENCE)',
        ];
        yield 'a missing receipt (a pre-v4 receipt has another content address)' => [
            static function (VerifyStageRunFixture $fixture, string $worktree): string {
                foreach (glob($fixture->root . '/.agent-loop/runs/VER-1/execution-evidence/*.json') ?: [] as $path) {
                    $data = json_decode((string) file_get_contents($path), true, 64, JSON_THROW_ON_ERROR);
                    if (is_array($data) && ($data['evidence_kind'] ?? null) === ExecutionEvidenceKind::VALIDATION_IDENTITY->value) {
                        unlink($path);
                    }
                }

                return $worktree;
            },
            'no matching identity receipt (MISSING_EVIDENCE)',
        ];
        yield 'the worktree no longer holds the accepted candidate' => [
            static function (VerifyStageRunFixture $fixture, string $worktree): string {
                file_put_contents($worktree . '/src/Foo.php', "<?php\nfinal class Foo { public const int X = 2; }\n");

                return $worktree;
            },
            'the checkout does not hold the accepted candidate (CANDIDATE_MISMATCH)',
        ];
    }

    /**
     * @param \Closure(VerifyStageRunFixture, string, \Closure(): string): string $change returns the worktree finish is bound to
     * @param non-empty-string $reason
     */
    #[DataProvider('boundFinishChanges')]
    public function testABoundFinishExecutesWhenAnythingDiffersFromTheVerifyWorktree(\Closure $change, string $reason): void
    {
        $fixture = new VerifyStageRunFixture(inPlace: true);
        try {
            $counter = $this->counter();
            $command = $this->countingCommand($counter);
            $worktree = $this->verifyInWorktree($fixture, [$command]);
            $base = $fixture->git($fixture->root, 'rev-parse', 'HEAD');
            $bound = $change($fixture, $worktree, fn (): string => $this->worktreeWithCandidate($fixture, $base));

            $this->assertBoundFinishExecutes($fixture, $bound, $counter, $command, $reason);
        } finally {
            $fixture->remove();
        }
    }

    /** #1724: another task edits a tracked state-root file in the verify worktree; its index and HEAD stay the same. */
    public function testABoundFinishExecutesWhenATrackedStateRootFileChanged(): void
    {
        $fixture = new VerifyStageRunFixture(inPlace: true);
        try {
            $counter = $this->counter();
            $command = $this->countingCommand($counter);
            $worktree = $this->verifyInWorktree($fixture, [$command], static function (string $worktree) use ($fixture): void {
                mkdir($worktree . '/.agent-loop/learning', 0o775, true);
                file_put_contents($worktree . '/.agent-loop/learning/note.md', "old\n");
                $fixture->git($worktree, 'add', '-f', '.agent-loop/learning/note.md');
            });
            $unchanged = (new ExecutionGateway($fixture->root))->finishReusableValidation('VER-1', $command, $worktree);
            self::assertIsArray($unchanged, 'before the edit the staged state file matches the receipt');
            file_put_contents($worktree . '/.agent-loop/learning/note.md', "new\n");

            $this->assertBoundFinishExecutes($fixture, $worktree, $counter, $command, 'no matching identity receipt (MISSING_EVIDENCE)');
        } finally {
            $fixture->remove();
        }
    }

    /**
     * #1724: on the bound path, an earlier finish failure and a later re-run (--revalidate) execute again, and once
     * one command executes every later command executes too.
     */
    public function testABoundFinishKeepsTheFailureAndExecuteTheRestRules(): void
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
            $worktree = $this->verifyInWorktree($fixture, [$firstCommand, $secondCommand]);
            self::assertSame([1, 1], [$this->executions($first), $this->executions($second)]);
            foreach (glob($fixture->root . '/.agent-loop/runs/VER-1/execution-evidence/*.json') ?: [] as $path) {
                $data = json_decode((string) file_get_contents($path), true, 64, JSON_THROW_ON_ERROR);
                if (is_array($data) && ($data['evidence_kind'] ?? null) === ExecutionEvidenceKind::VALIDATION_IDENTITY->value && ($data['source_reference'] ?? null) === $firstCommand) {
                    unlink($path);
                }
            }
            file_put_contents($flag, '1');

            $this->runBoundFinishValidation($fixture, $worktree);

            self::assertSame([2, 2], [$this->executions($first), $this->executions($second)], 'the first command executed, so the second did too');
            self::assertSame(ValidationStatus::FAILED, $this->selection($fixture)->currentFor($secondCommand)?->status);

            $this->runBoundFinishValidation($fixture, $worktree);

            self::assertSame(3, $this->executions($second), 'the observed failure executes again, never reused');
            $current = $this->selection($fixture)->currentFor($secondCommand);
            self::assertSame(ValidationStatus::FAILED, $current?->status);
            self::assertStringNotContainsString('reused', (string) $current->note);
        } finally {
            $fixture->remove();
        }
    }

    /** #1724: a plan without a frozen validation policy has no verify receipt, so a bound finish executes. */
    public function testABoundFinishOfAPlanWithoutValidationPolicyExecutes(): void
    {
        $fixture = new VerifyStageRunFixture(inPlace: true);
        try {
            $counter = $this->counter();
            $command = $this->countingCommand($counter);
            $this->completePipeline($fixture, [$command]);
            self::assertSame(
                'verify of this plan records no identity receipt',
                (new ExecutionGateway($fixture->root))->finishReusableValidation('VER-1', $command, $fixture->root),
                'the pre-review receipt plain finish would reuse is not used on the bound path',
            );
        } finally {
            $fixture->remove();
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

    public function testAFinishedReviewStaysValidWhenAnotherCommitMakesFinishRunTheCommandAgain(): void
    {
        $fixture = new VerifyStageRunFixture(inPlace: true);
        try {
            $this->completePipeline($fixture, [$this->countingCommand($counter = $this->counter())]);
            $this->runFinishValidation($fixture);
            $failures = function () use ($fixture): array {
                $run = (new GovernedRunStore($fixture->root))->find('VER-1');
                self::assertNotNull($run);
                $readiness = (new WorkflowCloseReadinessInspector($fixture->root))->inspect((new TaskContractStore($fixture->root))->load('VER-1'), $run, $this->session($fixture));

                return array_column($readiness->nonWaivableFailures, 'detail');
            };
            $before = $failures();

            file_put_contents($fixture->root . '/other.php', "<?php\n");
            $fixture->git($fixture->root, 'add', 'other.php');
            $fixture->git($fixture->root, 'commit', '-q', '-m', 'other', '--', 'other.php');
            self::assertStringContainsString('commits after its pass changed 1 file outside the approved scope: other.php', implode("\n", array_diff($failures(), $before)));

            $this->runFinishValidation($fixture);

            self::assertSame(2, $this->executions($counter));
            self::assertSame($before, $failures(), 'the pipeline and its reviews are not asked for again');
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

    public function testFinishReusesTheFullVerifyPassOfAPlanWithAValidationPolicy(): void
    {
        $fixture = new VerifyStageRunFixture(inPlace: true);
        try {
            [$fast, $full] = [$this->counter(), $this->counter()];
            [$fastCommand, $fullCommand] = [$this->countingCommand($fast), $this->countingCommand($full)];
            $this->completePolicyPipeline($fixture, [$fastCommand], [$fastCommand, $fullCommand]);
            self::assertSame([1, 1], [$this->executions($fast), $this->executions($full)], 'verify reused the fast command and executed the full one');
            self::assertContains($fullCommand, $this->identitySources($fixture, 'verify'), 'verify recorded a receipt for the command it executed');

            $this->runFinishValidation($fixture);

            self::assertSame([1, 1], [$this->executions($fast), $this->executions($full)], 'finish executed nothing');
            foreach ([$fastCommand => 'pre-review-validation', $fullCommand => 'verify'] as $command => $stage) {
                $evidence = $this->selection($fixture)->currentFor($command);
                self::assertNotNull($evidence);
                self::assertSame(ValidationStatus::PASSED, $evidence->status);
                self::assertSame(WorkflowValidationRunner::RECORDED_BY_REUSED, $evidence->recordedBy);
                self::assertStringStartsWith('reused, not executed: ' . $stage . ' attempt 1 passed it on the accepted candidate and the identity is unchanged (', (string) $evidence->note);
            }
        } finally {
            $fixture->remove();
        }
    }

    public function testAfterACommitOnlyADeclaredCommandIsReusedFromAPolicyVerifyPass(): void
    {
        $fixture = new VerifyStageRunFixture(inPlace: true);
        try {
            [$fast, $full] = [$this->counter(), $this->counter()];
            [$fastCommand, $fullCommand] = [$this->countingCommand($fast), $this->countingCommand($full)];
            $this->declareGitIndependent($fixture, $this->declaration([$fullCommand]), committed: true);
            // The full command comes first, so the undeclared fast command executing in finish cannot stop its reuse.
            $this->completePolicyPipeline($fixture, [$fastCommand], [$fullCommand, $fastCommand]);
            self::assertContains('git-independent:' . $fullCommand, $this->identitySources($fixture, 'verify'));
            self::assertNotContains('git-independent:' . $fastCommand, $this->identitySources($fixture, 'verify'), 'an undeclared command gets no Git-independent receipt');
            $this->commitCandidate($fixture);

            $this->runFinishValidation($fixture);

            self::assertSame(1, $this->executions($full), 'the declared command was reused from verify after the commit');
            $evidence = $this->selection($fixture)->currentFor($fullCommand);
            self::assertNotNull($evidence);
            self::assertSame(WorkflowValidationRunner::RECORDED_BY_REUSED, $evidence->recordedBy);
            self::assertStringStartsWith('reused, not executed: verify attempt 1 passed it on the accepted candidate and the identity is unchanged apart from HEAD, the index and the refs, because ', (string) $evidence->note);
            self::assertSame(3, $this->executions($fast), 'the undeclared command executed in pre-review, verify and finish');
            self::assertNotSame(WorkflowValidationRunner::RECORDED_BY_REUSED, $this->selection($fixture)->currentFor($fastCommand)?->recordedBy);
        } finally {
            $fixture->remove();
        }
    }

    public function testVerifyOfAPlanWithoutValidationPolicyRecordsNoReceiptAndFinishStillExecutes(): void
    {
        $fixture = new VerifyStageRunFixture(inPlace: true);
        try {
            $counter = $this->counter();
            $command = $this->countingCommand($counter);
            $fixture->reachPreReviewWith(self::VALID, [$command]);
            $gateway = new ExecutionGateway($fixture->root);
            self::assertSame('review', $gateway->runDeterministicStage('VER-1', 'pre-review-validation', $fixture->root)->currentStageId);
            // Without the pre-review receipt verify executes the command, which is what a policy plan's verify records.
            foreach (glob($fixture->root . '/.agent-loop/runs/VER-1/execution-evidence/*.json') ?: [] as $path) {
                $data = json_decode((string) file_get_contents($path), true, 64, JSON_THROW_ON_ERROR);
                if (is_array($data) && ($data['evidence_kind'] ?? null) === ExecutionEvidenceKind::VALIDATION_IDENTITY->value) {
                    unlink($path);
                }
            }
            $fixture->submit($gateway, $gateway->prepareStage('VER-1', 'review'), StageOutcome::PASS, $gateway->projection('VER-1')->candidateRevision, 'ctx:review');
            self::assertTrue($gateway->runDeterministicStage('VER-1', 'verify', $fixture->root)->complete());
            self::assertSame(2, $this->executions($counter), 'verify executed the command');
            self::assertSame([], $this->identitySources($fixture), 'verify of a plan without a validation policy records no receipt');

            $this->assertFinishExecutes($fixture, $counter, $command, 'no matching identity receipt (MISSING_EVIDENCE)', 3);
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

    public function testAfterACommitOnlyACommandDeclaredGitIndependentAtTheBaseIsReused(): void
    {
        $fixture = new VerifyStageRunFixture(inPlace: true);
        try {
            [$listed, $unlisted] = [$this->counter(), $this->counter()];
            $listedCommand = $this->countingCommand($listed);
            $unlistedCommand = $this->countingCommand($unlisted);
            $this->declareGitIndependent($fixture, $this->declaration([$listedCommand]), committed: true);
            $this->completePipeline($fixture, [$listedCommand, $unlistedCommand]);
            $this->commitCandidate($fixture);

            $this->runFinishValidation($fixture);

            self::assertSame(1, $this->executions($listed), 'the declared command was reused after the commit');
            $evidence = $this->selection($fixture)->currentFor($listedCommand);
            self::assertNotNull($evidence);
            self::assertSame(ValidationStatus::PASSED, $evidence->status);
            self::assertSame(0, $evidence->exitCode);
            self::assertSame(WorkflowValidationRunner::RECORDED_BY_REUSED, $evidence->recordedBy);
            self::assertNull($evidence->durationMs);
            self::assertIsString($evidence->note);
            self::assertStringStartsWith('reused, not executed: pre-review-validation attempt 1 passed it on the accepted candidate and the identity is unchanged apart from HEAD, the index and the refs, because validation.reuse.git_independent_commands in .agent-loop/init.json as committed at the Contract base commit declares this command Git-metadata-independent (', $evidence->note);
            self::assertMatchesRegularExpression('/\(execution-evidence:sha256:[a-f0-9]{64}\)$/', $evidence->note);
            $receipt = $this->evidence($fixture, (string) preg_replace('/^.*\((execution-evidence:sha256:[a-f0-9]{64})\)$/', '$1', $evidence->note));
            self::assertSame(ExecutionEvidenceKind::VALIDATION_IDENTITY->value, $receipt['evidence_kind']);
            self::assertSame('git-independent:' . $listedCommand, $receipt['source_reference']);

            // Reported exactly like any other reuse.
            $report = (new WorkflowReportCommand($fixture->root))->buildReport('VER-1');
            self::assertIsArray($report['validation']);
            $row = $report['validation'][0];
            self::assertIsArray($row);
            self::assertTrue($row['reused']);

            self::assertSame(2, $this->executions($unlisted), 'the undeclared command executed');
            self::assertNotSame(WorkflowValidationRunner::RECORDED_BY_REUSED, $this->selection($fixture)->currentFor($unlistedCommand)?->recordedBy);
            self::assertNotContains('git-independent:' . $unlistedCommand, $this->identitySources($fixture), 'an undeclared command gets no Git-independent receipt');
        } finally {
            $fixture->remove();
        }
    }

    /**
     * Each case prepares the declaration and returns the candidate's extra scope paths besides src/Foo.php.
     *
     * @return iterable<string, array{\Closure(VerifyStageRunFixture, string): list<string>, string}>
     */
    public static function declarationsThatDoNotApply(): iterable
    {
        $miss = 'no matching identity receipt (MISSING_EVIDENCE)';
        $declare = static fn (array $commands): string => json_encode(['validation' => ['reuse' => ['git_independent_commands' => $commands]]], JSON_THROW_ON_ERROR);
        yield 'no declaration' => [static fn (VerifyStageRunFixture $fixture, string $command): array => [], $miss];
        yield 'another command is declared' => [static function (VerifyStageRunFixture $fixture, string $command) use ($declare): array {
            self::declare($fixture, $declare(['composer ci']), true);

            return [];
        }, $miss];
        yield 'declared only in the working tree' => [static function (VerifyStageRunFixture $fixture, string $command) use ($declare): array {
            self::declare($fixture, $declare([$command]), false);

            return [];
        }, $miss];
        yield 'an invalid declaration' => [static function (VerifyStageRunFixture $fixture, string $command): array {
            self::declare($fixture, json_encode(['validation' => ['reuse' => ['git_independent_commands' => $command]]], JSON_THROW_ON_ERROR), true);

            return [];
        }, $miss . '; init config: validation.reuse.git_independent_commands must be a list of commands; no command is declared Git-independent'];
        // init.json is repository configuration a Contract may legitimately change: the candidate lists the command,
        // is reviewed and committed, yet the declaration at the base still decides.
        yield 'declared only by the candidate, which changes init.json in scope' => [static function (VerifyStageRunFixture $fixture, string $command) use ($declare): array {
            self::declare($fixture, $declare(['composer ci']), true);
            file_put_contents($fixture->root . '/.agent-loop/init.json', $declare(['composer ci', $command]) . "\n");
            // Keep the candidate's edit out of the fixture's base commit; the candidate observation still sees it.
            $fixture->git($fixture->root, 'update-index', '--skip-worktree', '.agent-loop/init.json');

            return ['.agent-loop/init.json'];
        }, $miss];
    }

    /** @param \Closure(VerifyStageRunFixture, string): list<string> $declare */
    #[DataProvider('declarationsThatDoNotApply')]
    public function testACommandNotDeclaredAtTheBaseExecutesAfterACommit(\Closure $declare, string $reason): void
    {
        $fixture = new VerifyStageRunFixture(inPlace: true);
        try {
            $counter = $this->counter();
            $command = $this->countingCommand($counter);
            $extraScope = $declare($fixture, $command);
            if ($extraScope === []) {
                $this->completePipeline($fixture, [$command]);
                $this->commitCandidate($fixture);
            } else {
                $this->completePipelineChanging($fixture, [$command], $extraScope);
                $fixture->git($fixture->root, 'update-index', '--no-skip-worktree', ...$extraScope);
                $fixture->git($fixture->root, 'add', '-f', 'src/Foo.php', ...$extraScope);
                $fixture->git($fixture->root, 'commit', '-qm', 'candidate with its configuration change');
                $committed = json_decode($fixture->git($fixture->root, 'show', 'HEAD:.agent-loop/init.json'), true, 16, JSON_THROW_ON_ERROR);
                self::assertIsArray($committed);
                self::assertSame(['composer ci', $command], $committed['validation']['reuse']['git_independent_commands'] ?? null, 'HEAD lists the command');
            }

            $this->assertFinishExecutes($fixture, $counter, $command, $reason);
        } finally {
            $fixture->remove();
        }
    }

    /** @return iterable<string, array{\Closure(VerifyStageRunFixture): void, string}> */
    public static function committedCheckoutsADeclarationDoesNotCover(): iterable
    {
        $miss = 'no matching identity receipt (MISSING_EVIDENCE); ';
        yield 'changed local Git configuration' => [static function (VerifyStageRunFixture $fixture): void {
            $fixture->git($fixture->root, 'add', 'src/Foo.php');
            $fixture->git($fixture->root, 'commit', '-qm', 'candidate');
            $fixture->git($fixture->root, 'config', '--local', 'demo.changed', 'yes');
        }, $miss . 'Git-independent receipt: no matching identity receipt (MISSING_EVIDENCE)'];
        yield 'the commit also includes another file' => [static function (VerifyStageRunFixture $fixture): void {
            file_put_contents($fixture->root . '/notes.txt', "committed, then removed from the checkout\n");
            $fixture->git($fixture->root, 'add', 'src/Foo.php', 'notes.txt');
            $fixture->git($fixture->root, 'commit', '-qm', 'candidate and notes');
            unlink($fixture->root . '/notes.txt');
        }, $miss . "the Git-independence declaration does not apply: HEAD's tree is not the reviewed candidate"];
        yield 'the commit holds other content than the candidate' => [static function (VerifyStageRunFixture $fixture): void {
            $candidate = (string) file_get_contents($fixture->root . '/src/Foo.php');
            file_put_contents($fixture->root . '/src/Foo.php', "<?php\nfinal class Foo { public int \$x = 2; }\n");
            $fixture->git($fixture->root, 'add', 'src/Foo.php');
            $fixture->git($fixture->root, 'commit', '-qm', 'not the candidate');
            file_put_contents($fixture->root . '/src/Foo.php', $candidate);
        }, $miss . "the Git-independence declaration does not apply: HEAD's tree is not the reviewed candidate"];
        yield 'the index differs from HEAD' => [static function (VerifyStageRunFixture $fixture): void {
            $fixture->git($fixture->root, 'add', 'src/Foo.php');
            $fixture->git($fixture->root, 'commit', '-qm', 'candidate');
            $fixture->git($fixture->root, 'update-index', '--chmod=+x', 'prepare.php');
        }, $miss . 'the Git-independence declaration does not apply: the index differs from HEAD'];
    }

    /** @param \Closure(VerifyStageRunFixture): void $change */
    #[DataProvider('committedCheckoutsADeclarationDoesNotCover')]
    public function testADeclaredCommandExecutesWhenTheCommittedCheckoutIsNotTheReviewedCandidate(\Closure $change, string $reason): void
    {
        $fixture = new VerifyStageRunFixture(inPlace: true);
        try {
            $counter = $this->counter();
            $command = $this->countingCommand($counter);
            $this->declareGitIndependent($fixture, $this->declaration([$command]), committed: true);
            $this->completePipeline($fixture, [$command]);
            $change($fixture);

            $this->assertFinishExecutes($fixture, $counter, $command, $reason);
        } finally {
            $fixture->remove();
        }
    }

    public function testADeclaredCommandThatChangesItsGitIndependentIdentityRecordsNoReceipt(): void
    {
        $fixture = new VerifyStageRunFixture(inPlace: true);
        try {
            $counter = $this->counter();
            // The command changes the local Git configuration while it runs, so the identity it started from is gone.
            $command = 'git config --local demo.ran "$(date +%s%N)" && ' . $this->countingCommand($counter);
            $this->declareGitIndependent($fixture, $this->declaration([$command]), committed: true);
            $this->completePipeline($fixture, [$command]);
            self::assertSame(2, $this->executions($counter), 'verify found no receipt either');
            self::assertSame('no receipt', $this->receiptState($fixture));
            $this->commitCandidate($fixture);

            $this->assertFinishExecutes(
                $fixture,
                $counter,
                $command,
                'no matching identity receipt (MISSING_EVIDENCE); Git-independent receipt: no matching identity receipt (MISSING_EVIDENCE)',
                3,
            );
        } finally {
            $fixture->remove();
        }
    }

    /** @return iterable<string, array{\Closure(VerifyStageRunFixture, string): void, string}> */
    public static function fallbacksADeclarationDoesNotBypass(): iterable
    {
        $bothMiss = 'no matching identity receipt (MISSING_EVIDENCE); Git-independent receipt: no matching identity receipt (MISSING_EVIDENCE)';
        yield 'the candidate changed' => [static function (VerifyStageRunFixture $fixture, string $command): void {
            file_put_contents($fixture->root . '/src/Foo.php', "<?php\nfinal class Foo { public int \$y = 2; }\n");
        }, 'the checkout does not hold the accepted candidate (CANDIDATE_MISMATCH)'];
        yield 'a foreign file in the checkout' => [static function (VerifyStageRunFixture $fixture, string $command): void {
            file_put_contents($fixture->root . '/notes.txt', "not part of the candidate\n");
        }, 'the checkout holds changes outside the approved scope'];
        yield 'the installed dependencies changed' => [static function (VerifyStageRunFixture $fixture, string $command): void {
            mkdir($fixture->root . '/vendor/composer', 0o775, true);
            file_put_contents($fixture->root . '/vendor/composer/installed.json', "{\"packages\":[]}\n");
        }, $bothMiss];
        yield 'the identity receipts are missing' => [static function (VerifyStageRunFixture $fixture, string $command): void {
            foreach (glob($fixture->root . '/.agent-loop/runs/VER-1/execution-evidence/*.json') ?: [] as $path) {
                $data = json_decode((string) file_get_contents($path), true, 64, JSON_THROW_ON_ERROR);
                if (is_array($data) && ($data['evidence_kind'] ?? null) === ExecutionEvidenceKind::VALIDATION_IDENTITY->value) {
                    unlink($path);
                }
            }
        }, $bothMiss];
    }

    /** @param \Closure(VerifyStageRunFixture, string): void $change */
    #[DataProvider('fallbacksADeclarationDoesNotBypass')]
    public function testADeclaredCommandStillExecutesOnEveryEarlierFallback(\Closure $change, string $reason): void
    {
        $fixture = new VerifyStageRunFixture(inPlace: true);
        try {
            $counter = $this->counter();
            $command = $this->countingCommand($counter);
            $this->declareGitIndependent($fixture, $this->declaration([$command]), committed: true);
            $this->completePipeline($fixture, [$command]);
            $this->commitCandidate($fixture);
            $change($fixture, $command);

            $this->assertFinishExecutes($fixture, $counter, $command, $reason);
        } finally {
            $fixture->remove();
        }
    }

    public function testADeclaredCommandIsNotReusedAfterFinishObservedAFailure(): void
    {
        $fixture = new VerifyStageRunFixture(inPlace: true);
        try {
            $counter = $this->counter();
            $command = $this->countingCommand($counter);
            $this->declareGitIndependent($fixture, $this->declaration([$command]), committed: true);
            $this->completePipeline($fixture, [$command]);
            $this->commitCandidate($fixture);
            self::assertIsArray((new ExecutionGateway($fixture->root))->finishReusableValidation('VER-1', $command), 'the declaration would apply');
            $contract = (new TaskContractStore($fixture->root))->load('VER-1');
            (new ValidationEvidenceStore())->record(
                $this->session($fixture),
                $contract->revision,
                $command,
                ValidationStatus::FAILED,
                1,
                10,
                'agent-loop.finish',
                implementationSnapshot: ImplementationSnapshot::capture($fixture->root, $contract)->digest,
            );

            $this->runFinishValidation($fixture);

            self::assertSame(2, $this->executions($counter), 'the command executed again instead of being reused');
            $current = $this->selection($fixture)->currentFor($command);
            self::assertSame(ValidationStatus::PASSED, $current?->status);
            self::assertNotSame(WorkflowValidationRunner::RECORDED_BY_REUSED, $current->recordedBy);
            self::assertStringNotContainsString('reused', (string) $current->note);
        } finally {
            $fixture->remove();
        }
    }

    /**
     * Like completePipeline(), for a candidate that also changes `$extraScope` (already written to the checkout):
     * the Contract scope includes those paths and the review cites every changed file.
     *
     * @param list<string> $validation
     * @param list<string> $extraScope
     */
    private function completePipelineChanging(VerifyStageRunFixture $fixture, array $validation, array $extraScope): void
    {
        $fixture->reachPreReviewWith(self::VALID, $validation, additionalScope: ['src/Foo.php', ...$extraScope]);
        $gateway = new ExecutionGateway($fixture->root);
        self::assertSame('review', $gateway->runDeterministicStage('VER-1', 'pre-review-validation', $fixture->root)->currentStageId);
        $candidate = $gateway->projection('VER-1')->candidateRevision;
        $review = $gateway->prepareStage('VER-1', 'review');
        $artifacts = [];
        foreach (['src/Foo.php', ...$extraScope] as $path) {
            $artifacts[] = $gateway->recordStageArtifact(new StageArtifactObservation(
                $review->taskId,
                $review->runId,
                $review->contractRevision,
                $review->executionPlanDigest,
                $review->stageId,
                $review->attempt,
                $candidate,
                'workspace-file:' . $path,
                'sha256:' . hash('sha256', (string) file_get_contents($fixture->root . '/' . $path)),
            ));
        }
        $gateway->submitStageResult(new StageResult(
            'submission:review:' . $review->attempt,
            $review->taskId,
            $review->runId,
            $review->contractRevision,
            $review->executionPlanDigest,
            $review->stageId,
            $review->attempt,
            StageOutcome::PASS,
            $candidate,
            $artifacts,
            [],
            'review cites every changed file',
            'ctx:review',
        ));
        self::assertTrue($gateway->runDeterministicStage('VER-1', 'verify', $fixture->root)->complete());
    }

    private function assertFinishExecutes(VerifyStageRunFixture $fixture, string $counter, string $command, string $reason, int $executions = 2): void
    {
        self::assertSame($reason, (new ExecutionGateway($fixture->root))->finishReusableValidation('VER-1', $command));

        $this->runFinishValidation($fixture);

        self::assertSame($executions, $this->executions($counter), 'finish executed the command');
        $evidence = $this->selection($fixture)->currentFor($command);
        self::assertNotNull($evidence);
        self::assertNotSame(WorkflowValidationRunner::RECORDED_BY_REUSED, $evidence->recordedBy);
        self::assertStringNotContainsString('reused', (string) $evidence->note);
    }

    /**
     * Completes a surgical policy pipeline in place up to verify, then runs verify in a new registered worktree that
     * holds the same candidate, and returns that worktree.
     *
     * @param non-empty-list<string>          $acceptance
     * @param (\Closure(string): void)|null $prepare runs in the new worktree before verify
     */
    private function verifyInWorktree(VerifyStageRunFixture $fixture, array $acceptance, ?\Closure $prepare = null): string
    {
        $base = ExecutionVerifyCandidateValidationTest::enterPolicyRun($fixture, ['php -l src/Foo.php'], $acceptance);
        ExecutionVerifyCandidateValidationTest::reachPolicyVerify($fixture, $base, ExecutionVerifyCandidateValidationTest::VALID_SOURCE);
        $worktree = $this->worktreeWithCandidate($fixture, $base);
        if ($prepare !== null) {
            $prepare($worktree);
        }
        self::assertTrue((new ExecutionGateway($fixture->root))->runDeterministicStage('VER-1', 'verify', $worktree)->complete());

        return $worktree;
    }

    /** A new registered worktree at `$base` holding the owner checkout's candidate. */
    private function worktreeWithCandidate(VerifyStageRunFixture $fixture, string $base): string
    {
        $worktree = sys_get_temp_dir() . '/agent-loop-finish-reuse-wt-' . bin2hex(random_bytes(5));
        $this->worktrees[] = $worktree;
        $fixture->git($fixture->root, 'worktree', 'add', '-q', '--detach', $worktree, $base);
        copy($fixture->root . '/src/Foo.php', $worktree . '/src/Foo.php');

        return $worktree;
    }

    private function runBoundFinishValidation(VerifyStageRunFixture $fixture, string $worktree): void
    {
        ObservedWorkspace::during($fixture->root, $worktree, function () use ($fixture): int {
            $this->runFinishValidation($fixture);

            return 0;
        });
    }

    /** @param non-empty-string $reason */
    private function assertBoundFinishExecutes(VerifyStageRunFixture $fixture, string $worktree, string $counter, string $command, string $reason): void
    {
        $reuse = (new ExecutionGateway($fixture->root))->finishReusableValidation('VER-1', $command, $worktree);
        self::assertIsString($reuse, 'the bound finish finds nothing to reuse');
        self::assertStringStartsWith($reason, $reuse);
        $before = $this->executions($counter);

        $this->runBoundFinishValidation($fixture, $worktree);

        self::assertSame($before + 1, $this->executions($counter), 'the bound finish executed the command');
        $evidence = ObservedWorkspace::during($fixture->root, $worktree, function () use ($fixture, $command): int {
            $current = $this->selection($fixture)->currentFor($command);
            self::assertNotNull($current);
            self::assertNotSame(WorkflowValidationRunner::RECORDED_BY_REUSED, $current->recordedBy);
            self::assertStringNotContainsString('reused', (string) $current->note);

            return 0;
        });
        self::assertSame(0, $evidence);
    }

    /** @param list<string> $commands */
    private function declaration(array $commands): string
    {
        return json_encode(['validation' => ['reuse' => ['git_independent_commands' => $commands]]], JSON_THROW_ON_ERROR);
    }

    private function declareGitIndependent(VerifyStageRunFixture $fixture, string $config, bool $committed): void
    {
        self::declare($fixture, $config, $committed);
    }

    /**
     * Writes `.agent-loop/init.json` before the fixture's base commit. Committed, it is force-added (the fixture ignores
     * `/.agent-loop/`) in a seed commit, so the governed base commit still tracks it; otherwise it stays untracked.
     */
    private static function declare(VerifyStageRunFixture $fixture, string $config, bool $committed): void
    {
        mkdir($fixture->root . '/.agent-loop', 0o775, true);
        file_put_contents($fixture->root . '/.agent-loop/init.json', $config . "\n");
        if (!$committed) {
            return;
        }
        $fixture->git($fixture->root, 'init', '-q');
        $fixture->git($fixture->root, 'config', 'user.email', 'x@y.test');
        $fixture->git($fixture->root, 'config', 'user.name', 'X');
        $fixture->git($fixture->root, 'add', '-f', '.agent-loop/init.json');
        $fixture->git($fixture->root, 'commit', '-qm', 'declare Git-independent validation');
    }

    private function commitCandidate(VerifyStageRunFixture $fixture): void
    {
        $fixture->git($fixture->root, 'add', 'src/Foo.php');
        $fixture->git($fixture->root, 'commit', '-qm', 'candidate');
    }

    /** @return list<mixed> */
    private function identitySources(VerifyStageRunFixture $fixture, ?string $stageId = null): array
    {
        $sources = [];
        foreach (glob($fixture->root . '/.agent-loop/runs/VER-1/execution-evidence/*.json') ?: [] as $path) {
            $data = json_decode((string) file_get_contents($path), true, 64, JSON_THROW_ON_ERROR);
            if (is_array($data) && ($data['evidence_kind'] ?? null) === ExecutionEvidenceKind::VALIDATION_IDENTITY->value
                && ($stageId === null || ($data['stage_id'] ?? null) === $stageId)) {
                $sources[] = $data['source_reference'] ?? null;
            }
        }

        return $sources;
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

    /**
     * Completes a surgical pipeline of a plan that froze a validation policy (#1518) on the in-place candidate.
     *
     * @param non-empty-list<string> $preReview
     * @param non-empty-list<string> $acceptance
     */
    private function completePolicyPipeline(VerifyStageRunFixture $fixture, array $preReview, array $acceptance): void
    {
        $base = ExecutionVerifyCandidateValidationTest::enterPolicyRun($fixture, $preReview, $acceptance);
        ExecutionVerifyCandidateValidationTest::reachPolicyVerify($fixture, $base, ExecutionVerifyCandidateValidationTest::VALID_SOURCE);
        self::assertTrue(ExecutionVerifyCandidateValidationTest::validate($fixture, 'verify')->complete());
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
