<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\TestCase;
use RuntimeException;
use voku\AgentLoop\Execution\AttentionKind;
use voku\AgentLoop\Execution\AttentionResolution;
use voku\AgentLoop\Execution\ExecutionGateway;
use voku\AgentLoop\Execution\ExecutionPlanStore;
use voku\AgentLoop\Execution\ExecutionProfileName;
use voku\AgentLoop\Execution\ExecutionProjection;
use voku\AgentLoop\Execution\ExecutionStateStore;
use voku\AgentLoop\Execution\StageCandidateObservation;
use voku\AgentLoop\Execution\StageOutcome;
use voku\AgentLoop\Execution\ValidationRepairFeedback;
use voku\AgentLoop\ProjectLayout;
use voku\AgentLoop\Tests\Support\VerifyStageRunFixture;
use voku\AgentLoop\Workflow\HostFrontDoorCommand;
use voku\AgentLoop\Workflow\WorkflowApproveCommand;
use voku\AgentLoop\Workflow\WorkflowExecutionProfileCommand;
use voku\AgentLoop\Workflow\WorkflowHumanDecisionService;
use voku\AgentLoop\Workflow\WorkflowPlanCommand;

/**
 * The deterministic verify stage must validate the candidate the Run accepted, not the project checkout.
 * Regression for #799: a candidate that failed its declared validation used to complete the plan with a PASS.
 */
final class ExecutionVerifyCandidateValidationTest extends TestCase
{
    public const string VALID_SOURCE = "<?php\nfinal class Foo { public const int X = 1; }\n";

    /** @var list<string> */
    private static array $modeFiles = [];

    private VerifyStageRunFixture $run;

    protected function setUp(): void
    {
        $this->run = new VerifyStageRunFixture();
    }

    protected function tearDown(): void
    {
        $this->run->remove();
    }

    public function testCandidateThatFailsItsDeclaredValidationDoesNotPassVerify(): void
    {
        $this->run->reachVerifyWith("<?php\nfinal class Foo { this is not php }\n");

        $projection = (new ExecutionGateway($this->run->root))->runDeterministicStage('VER-1', 'verify', $this->run->workspace);

        self::assertFalse($projection->complete());
        self::assertNotNull($projection->attention);
        self::assertStringContainsString('[FAIL] php -l src/Foo.php', $projection->attention->message);
    }

    public function testRepeatedFailedFinalVerifyRemainsResolvableWithoutFailedTransition(): void
    {
        $this->run->reachVerifyWith("<?php\nfinal class Foo { this is not php }\n");
        $gateway = new ExecutionGateway($this->run->root);
        $decisions = new WorkflowHumanDecisionService($this->run->root);

        $firstFailure = $gateway->runDeterministicStage('VER-1', 'verify', $this->run->workspace);
        self::assertNotNull($firstFailure->attention);
        self::assertSame(AttentionKind::RUNNER_FAILED, $firstFailure->attention->kind);
        $firstResume = $decisions->resolveAttention('VER-1', $firstFailure->attention->id, 'reviewer', 'Retry final validation.');
        self::assertNull($firstResume->attention);
        self::assertSame('verify', $firstResume->currentStageId);

        // Final verify has PASS but no FAILED transition. A second failure
        // must open another Attention rather than crash during legacy recovery.
        $secondFailure = $gateway->runDeterministicStage('VER-1', 'verify', $this->run->workspace);
        self::assertNotNull($secondFailure->attention);
        self::assertSame(AttentionKind::RUNNER_FAILED, $secondFailure->attention->kind);
        self::assertNotSame($firstFailure->attention->id, $secondFailure->attention->id);

        $secondResume = $decisions->resolveAttention('VER-1', $secondFailure->attention->id, 'reviewer', 'Investigate the failing validation.');
        self::assertNull($secondResume->attention);
        self::assertSame('verify', $secondResume->currentStageId);
    }

    public function testCandidateThatPassesItsDeclaredValidationCompletesThePlan(): void
    {
        $this->run->reachVerifyWith("<?php\nfinal class Foo { public const int X = 1; }\n");

        $projection = (new ExecutionGateway($this->run->root))->runDeterministicStage('VER-1', 'verify', $this->run->workspace);

        self::assertTrue($projection->complete());
        self::assertNull($projection->attention);

        // The consistency check stays a receipt of its own kind; the Contract command executed on the candidate is the
        // only validation evidence verify claims.
        $state = (new ExecutionStateStore($this->run->root))->find('VER-1');
        self::assertNotNull($state);
        $verify = $state->history[count($state->history) - 1]->result;
        self::assertSame(StageOutcome::PASS, $verify->outcome);
        self::assertCount(1, $verify->consistencyReferences);
        self::assertCount(1, $verify->validationReferences);
    }

    public function testPersistedFinalVerifyRetainsItsExistingPostSequenceCandidateCheck(): void
    {
        $this->run->reachVerifyWith("<?php\nfinal class Foo { public const int X = 1; }\n", [
            'php -r "file_put_contents(\'temporary-validation-output.txt\', \'temporary\');"',
            'php -r "unlink(\'temporary-validation-output.txt\');"',
        ]);

        $projection = (new ExecutionGateway($this->run->root))->runDeterministicStage('VER-1', 'verify', $this->run->workspace);

        self::assertTrue($projection->complete(), 'An existing persisted verify plan checks the final candidate after all declared commands, as before.');
        self::assertFileDoesNotExist($this->run->workspace . '/temporary-validation-output.txt');
    }

    public function testPersistedFinalVerifyKeepsItsEarlierSuccessfulCommandInFailureSummary(): void
    {
        $this->run->reachVerifyWith("<?php\nfinal class Foo { public const int X = 1; }\n", [
            'php -l src/Foo.php',
            'php -r "fwrite(STDERR, \'the second check failed\'); exit(7);"',
        ]);

        $projection = (new ExecutionGateway($this->run->root))->runDeterministicStage('VER-1', 'verify', $this->run->workspace);

        self::assertNotNull($projection->attention);
        $message = $projection->attention->message;
        $successPosition = strpos($message, '[OK] php -l src/Foo.php');
        $failurePosition = strpos($message, '[FAIL] php -r');
        self::assertIsInt($successPosition);
        self::assertIsInt($failurePosition);
        self::assertLessThan($failurePosition, $successPosition);
        self::assertStringContainsString('(exit 7)', $message);
        self::assertStringContainsString('the second check failed', $message);
    }

    public function testUndeclaredDependencyIsMissingInTheFreshWorktreeAndStopsThePlan(): void
    {
        $this->run->reachVerifyWith("<?php\nfinal class Foo { public const int X = 1; }\n", ['vendor/bin/check']);

        $projection = (new ExecutionGateway($this->run->root))->runDeterministicStage('VER-1', 'verify', $this->run->workspace);

        self::assertFalse($projection->complete());
        self::assertNotNull($projection->attention);
        self::assertStringContainsString('[FAIL] vendor/bin/check (exit 127)', $projection->attention->message);
    }

    public function testDeclaredPreparationProvidesDependenciesInsideTheWorktreeOnly(): void
    {
        $this->run->reachVerifyWith("<?php\nfinal class Foo { public const int X = 1; }\n", ['php prepare.php', 'vendor/bin/check']);

        $projection = (new ExecutionGateway($this->run->root))->runDeterministicStage('VER-1', 'verify', $this->run->workspace);

        self::assertTrue($projection->complete());
        self::assertFileExists($this->run->workspace . '/vendor/bin/check', 'Preparation runs in the candidate worktree.');
        self::assertDirectoryDoesNotExist($this->run->root . '/vendor', 'The source checkout is never prepared by verify.');
        $state = (new ExecutionStateStore($this->run->root))->find('VER-1');
        self::assertNotNull($state);
        self::assertCount(2, $state->history[count($state->history) - 1]->result->validationReferences);
    }

    public function testWorkspaceThatDoesNotHoldTheGovernedCandidateIsRefused(): void
    {
        $this->run->reachVerifyWith("<?php\nfinal class Foo { public const int X = 1; }\n");

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('CANDIDATE_MISMATCH');
        // The project checkout still holds the base, not the candidate the build stage produced.
        (new ExecutionGateway($this->run->root))->runDeterministicStage('VER-1', 'verify');
    }

    public function testInheritedGitLocationEnvironmentCannotRedirectCandidateIdentity(): void
    {
        $this->run->reachVerifyWith("<?php\nfinal class Foo { public const int X = 1; }\n");
        $otherRepository = $this->run->root . '/other-repository';
        mkdir($otherRepository);
        $this->run->git($otherRepository, 'init', '-q');

        $inherited = ['GIT_DIR' => getenv('GIT_DIR'), 'GIT_WORK_TREE' => getenv('GIT_WORK_TREE'), 'GIT_INDEX_FILE' => getenv('GIT_INDEX_FILE')];
        putenv('GIT_DIR=' . $otherRepository . '/.git');
        putenv('GIT_WORK_TREE=' . $otherRepository);
        putenv('GIT_INDEX_FILE=' . $otherRepository . '/index');
        try {
            $projection = (new ExecutionGateway($this->run->root))->runDeterministicStage('VER-1', 'verify', $this->run->workspace);
        } finally {
            foreach ($inherited as $name => $value) {
                putenv($value === false ? $name : $name . '=' . $value);
            }
        }

        self::assertTrue($projection->complete());
    }

    public function testFailedValidationSummaryKeepsAValidUtf8Tail(): void
    {
        $this->run->reachVerifyWith("<?php\nfinal class Foo { public const int X = 1; }\n", ['php -r "echo str_repeat(\'a\', 1998) . \'🙂\'; exit(1);"']);

        $projection = (new ExecutionGateway($this->run->root))->runDeterministicStage('VER-1', 'verify', $this->run->workspace);

        self::assertNotNull($projection->attention);
        self::assertStringContainsString('🙂', $projection->attention->message);
        self::assertNotFalse(json_encode($projection->attention->message, JSON_THROW_ON_ERROR));
    }

    public function testValidationThatChangesTheCandidateIsRefused(): void
    {
        $this->run->reachVerifyWith("<?php\nfinal class Foo { public const int X = 1; }\n", ['php -r "file_put_contents(\'side-effect.txt\', \'x\');"']);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('changed the governed candidate');
        (new ExecutionGateway($this->run->root))->runDeterministicStage('VER-1', 'verify', $this->run->workspace);
    }

    public function testOrdinaryAcceptanceFailureInPolicyVerifyRaisesAttentionInsteadOfRepair(): void
    {
        $fixture = new VerifyStageRunFixture(inPlace: true);
        try {
            $mode = self::modeFile(1);
            $base = self::enterPolicyRun($fixture, ['php -l src/Foo.php'], ['php -l src/Foo.php', self::exitFromFile($mode)]);
            self::reachPolicyVerify($fixture, $base, self::VALID_SOURCE);

            $failed = (new ExecutionGateway($fixture->root))->runDeterministicStage('VER-1', 'verify', $fixture->root);

            // #1528: an ordinary exit 1 establishes failure, not its cause; only a human may authorize source repair.
            self::assertFalse($failed->complete(), 'a failed verify never completes the pipeline');
            self::assertNotNull($failed->attention);
            self::assertSame(AttentionKind::RUNNER_FAILED, $failed->attention->kind);
            self::assertSame('verify', $failed->currentStageId);
            $verify = self::lastResult($fixture, 'verify');
            self::assertSame(StageOutcome::BLOCKED, $verify->outcome);
            self::assertCount(1, $verify->consistencyReferences);
            self::assertStringContainsString('(exit 1)', $verify->summary);
        } finally {
            self::removeModeFiles();
            $fixture->remove();
        }
    }

    public function testBuildRepairAfterAnAuthorizedVerifyRepairCarriesTheFailingCommandOutput(): void
    {
        $fixture = new VerifyStageRunFixture(inPlace: true);
        try {
            $base = self::enterPolicyRun($fixture, ['php -l src/Foo.php'], ['php -l src/Foo.php', 'printf %s%s VERIFY- MARKER; exit 3']);
            self::reachPolicyVerify($fixture, $base, self::VALID_SOURCE);
            $gateway = new ExecutionGateway($fixture->root);
            $attention = $gateway->runDeterministicStage('VER-1', 'verify', $fixture->root)->attention;
            self::assertNotNull($attention);
            self::assertSame('build', (new WorkflowHumanDecisionService($fixture->root))->resolveAttention('VER-1', $attention->id, 'reviewer', route: AttentionResolution::ROUTE_REPAIR)->currentStageId);

            $feedback = ValidationRepairFeedback::forRepairStage(
                (new ExecutionPlanStore($fixture->root))->load('VER-1'),
                (new ExecutionStateStore($fixture->root))->find('VER-1'),
                'build',
            );

            self::assertNotNull($feedback);
            self::assertStringContainsString('VERIFY-MARKER', $feedback);
            self::assertStringContainsString('(exit 3)', $feedback);
            self::assertStringContainsString('VERIFY-MARKER', $gateway->prepareStage('VER-1', 'build')->prompt);
        } finally {
            $fixture->remove();
        }
    }

    public function testCommandNotFoundInPolicyVerifyRaisesAttentionInsteadOfRepair(): void
    {
        $fixture = new VerifyStageRunFixture(inPlace: true);
        try {
            $base = self::enterPolicyRun($fixture, ['php -l src/Foo.php'], ['php -l src/Foo.php', 'agent-loop-1518-missing-command']);
            self::reachPolicyVerify($fixture, $base, self::VALID_SOURCE);

            $projection = (new ExecutionGateway($fixture->root))->runDeterministicStage('VER-1', 'verify', $fixture->root);

            self::assertFalse($projection->complete());
            self::assertSame('verify', $projection->currentStageId);
            self::assertNotNull($projection->attention);
            self::assertSame(AttentionKind::RUNNER_FAILED, $projection->attention->kind);
            self::assertStringContainsString('(exit 127)', $projection->attention->message);
            self::assertStringContainsString('No automatic repair', $projection->attention->message);
            self::assertSame(StageOutcome::BLOCKED, self::lastResult($fixture, 'verify')->outcome);
        } finally {
            $fixture->remove();
        }
    }

    public function testSignalledAcceptanceCommandInPolicyVerifyRaisesAttention(): void
    {
        $fixture = new VerifyStageRunFixture(inPlace: true);
        try {
            // 124 is the conventional exit of `timeout`; 128+ means killed by a signal. Neither is a confirmed failure.
            $base = self::enterPolicyRun($fixture, ['php -l src/Foo.php'], ['php -r "exit(124);"']);
            self::reachPolicyVerify($fixture, $base, self::VALID_SOURCE);

            $projection = (new ExecutionGateway($fixture->root))->runDeterministicStage('VER-1', 'verify', $fixture->root);

            self::assertNotNull($projection->attention);
            self::assertSame(AttentionKind::RUNNER_FAILED, $projection->attention->kind);
            self::assertSame('verify', $projection->currentStageId);
        } finally {
            $fixture->remove();
        }
    }

    public function testAcceptanceCommandKilledByASignalInPolicyVerifyRaisesAttentionInsteadOfRepair(): void
    {
        $fixture = new VerifyStageRunFixture(inPlace: true);
        try {
            // A bare signal number (9) would look like a failing exit; the shell must report it as 128 + 9.
            $base = self::enterPolicyRun($fixture, ['php -l src/Foo.php'], ['kill -KILL $$']);
            self::reachPolicyVerify($fixture, $base, self::VALID_SOURCE);

            $projection = (new ExecutionGateway($fixture->root))->runDeterministicStage('VER-1', 'verify', $fixture->root);

            self::assertNotNull($projection->attention);
            self::assertSame(AttentionKind::RUNNER_FAILED, $projection->attention->kind);
            self::assertSame('verify', $projection->currentStageId);
            self::assertStringContainsString('(exit 137)', $projection->attention->message);
            self::assertSame(StageOutcome::BLOCKED, self::lastResult($fixture, 'verify')->outcome);
        } finally {
            $fixture->remove();
        }
    }

    public function testFailedConsistencyCheckInPolicyVerifyRaisesAttentionEvenWhenACommandFails(): void
    {
        $fixture = new VerifyStageRunFixture(inPlace: true);
        try {
            $base = self::enterPolicyRun($fixture, ['php -l src/Foo.php'], ['php -r "exit(1);"']);
            self::reachPolicyVerify($fixture, $base, self::VALID_SOURCE);
            // An unparsable task file of this task makes the owner consistency check fail; it is outside the candidate.
            $tasks = (new ProjectLayout($fixture->root))->tasksRoot();
            if (!is_dir($tasks)) {
                mkdir($tasks, 0o775, true);
            }
            file_put_contents($tasks . '/VER-1.md', '');

            $projection = (new ExecutionGateway($fixture->root))->runDeterministicStage('VER-1', 'verify', $fixture->root);

            self::assertNotNull($projection->attention);
            self::assertSame(AttentionKind::RUNNER_FAILED, $projection->attention->kind);
            self::assertSame('verify', $projection->currentStageId);
            self::assertStringContainsString('[FAIL] Consistency check', $projection->attention->message);
            self::assertSame(StageOutcome::BLOCKED, self::lastResult($fixture, 'verify')->outcome);
        } finally {
            $fixture->remove();
        }
    }

    public function testCandidateDriftInPolicyVerifyIsStillRefusedAndNotRepaired(): void
    {
        $fixture = new VerifyStageRunFixture(inPlace: true);
        try {
            $base = self::enterPolicyRun($fixture, ['php -l src/Foo.php'], ['php -r "file_put_contents(\'src/Foo.php\', \'<?php\');"']);
            self::reachPolicyVerify($fixture, $base, self::VALID_SOURCE);

            try {
                (new ExecutionGateway($fixture->root))->runDeterministicStage('VER-1', 'verify', $fixture->root);
                self::fail('A verify that changed the candidate must be refused.');
            } catch (RuntimeException $exception) {
                self::assertStringContainsString('CANDIDATE_MISMATCH', $exception->getMessage());
            }
            $state = (new ExecutionStateStore($fixture->root))->find('VER-1');
            self::assertNotNull($state);
            self::assertSame('verify', $state->currentStageId, 'candidate drift never routes to build');
            self::assertNull($state->attention);
        } finally {
            $fixture->remove();
        }
    }

    /**
     * Plans, approves and enters VER-1 in the fixture's own checkout with an explicit pre-review list (#1518), the way
     * VerifyStageRunFixture enters its Contracts. Returns the base commit.
     *
     * @param list<string> $preReview
     * @param list<string> $acceptance
     */
    public static function enterPolicyRun(VerifyStageRunFixture $fixture, array $preReview, array $acceptance, ExecutionProfileName $profile = ExecutionProfileName::SURGICAL): string
    {
        self::assertSame($fixture->root, $fixture->workspace, 'the policy fixture holds its candidate in place');
        mkdir($fixture->root . '/.agent-loop/learning', 0o775, true);
        mkdir($fixture->root . '/src', 0o775, true);
        file_put_contents($fixture->root . '/src/Foo.php', "<?php\nfinal class Foo {}\n");
        file_put_contents($fixture->root . '/.gitignore', "/.agent-loop/\n/vendor/\n");
        $fixture->git($fixture->root, 'init', '-q');
        $fixture->git($fixture->root, 'config', 'user.email', 'x@y.test');
        $fixture->git($fixture->root, 'config', 'user.name', 'X');
        $fixture->git($fixture->root, 'add', '.');
        $fixture->git($fixture->root, 'commit', '-qm', 'base');
        $base = $fixture->git($fixture->root, 'rev-parse', 'HEAD');

        ob_start();
        try {
            $exits = [
                (new WorkflowPlanCommand($fixture->root))->run([
                    'VER-1', '--by', 'planner', '--file', 'src/Foo.php', '--goal', 'Change Foo.',
                    ...array_merge(...array_map(static fn (string $command): array => ['--validation', $command], $acceptance)),
                    ...array_merge(...array_map(static fn (string $command): array => ['--pre-review-validation', $command], $preReview)),
                    '--base-commit', $base,
                ]),
                (new WorkflowApproveCommand($fixture->root))->run(['VER-1', '--revision', '1', '--by', 'approver']),
                (new WorkflowExecutionProfileCommand($fixture->root))->run(['VER-1', '--profile', $profile->value, '--by', 'approver']),
                (new HostFrontDoorCommand($fixture->root))->run('enter', ['VER-1', '--format=json']),
            ];
        } finally {
            $output = (string) ob_get_clean();
        }
        self::assertSame([0, 0, 0, 0], $exits, $output);

        return $base;
    }

    /** Submits investigate and a build of `$source`, leaving the Run at pre-review validation. */
    public static function reachPolicyPreReview(VerifyStageRunFixture $fixture, string $base, string $source): void
    {
        $gateway = new ExecutionGateway($fixture->root);
        $investigate = $gateway->prepareStage('VER-1', 'investigate');
        $fixture->submit($gateway, $investigate, StageOutcome::COMPLETED, $investigate->candidateRevision);
        self::buildPolicyCandidate($fixture, $base, 'build', $source, 'ctx:build-1');
    }

    /** Runs pre-review validation and a passing surgical review, leaving the Run at verify. */
    public static function reachPolicyVerify(VerifyStageRunFixture $fixture, string $base, string $source): void
    {
        self::reachPolicyPreReview($fixture, $base, $source);
        self::assertSame('review', self::validate($fixture, 'pre-review-validation')->currentStageId);
        self::passPolicyReview($fixture, 'ctx:review-1');
    }

    public static function passPolicyReview(VerifyStageRunFixture $fixture, string $context, string $stageId = 'review'): void
    {
        $gateway = new ExecutionGateway($fixture->root);
        $fixture->submit($gateway, $gateway->prepareStage('VER-1', $stageId), StageOutcome::PASS, $gateway->projection('VER-1')->candidateRevision, $context);
    }

    public static function validate(VerifyStageRunFixture $fixture, string $stageId): ExecutionProjection
    {
        return (new ExecutionGateway($fixture->root))->runDeterministicStage('VER-1', $stageId, $fixture->root);
    }

    /** Writes `$source` as the candidate of mutating stage `$stageId` and completes it. */
    public static function buildPolicyCandidate(VerifyStageRunFixture $fixture, string $base, string $stageId, string $source, string $context): string
    {
        $gateway = new ExecutionGateway($fixture->root);
        // A host receives its stage before it changes source, as the repair-start check of #1528 requires.
        $stage = $gateway->prepareStage('VER-1', $stageId);
        file_put_contents($fixture->root . '/src/Foo.php', $source);
        $index = sys_get_temp_dir() . '/agent-loop-1518-index-' . bin2hex(random_bytes(4));
        $env = 'GIT_INDEX_FILE=' . escapeshellarg($index) . ' ';
        exec('cd ' . escapeshellarg($fixture->root) . ' && ' . $env . 'git read-tree ' . escapeshellarg($base) . ' && ' . $env . 'git add -A -- . && ' . $env . 'git write-tree', $output, $exit);
        if (is_file($index)) {
            unlink($index);
        }
        self::assertSame(0, $exit, implode("\n", $output));
        $candidate = 'git-tree-v1:' . $base . ':' . trim((string) end($output));
        if ($candidate !== $stage->candidateRevision) {
            $gateway->recordStageCandidate(new StageCandidateObservation(
                $stage->taskId,
                $stage->runId,
                $stage->contractRevision,
                $stage->executionPlanDigest,
                $stage->stageId,
                $stage->attempt,
                $stage->candidateRevision,
                $candidate,
            ));
        }
        $fixture->submit($gateway, $stage, StageOutcome::COMPLETED, $candidate, $context);

        return $candidate;
    }

    public static function lastResult(VerifyStageRunFixture $fixture, string $stageId): \voku\AgentLoop\Execution\StageResult
    {
        $state = (new ExecutionStateStore($fixture->root))->find('VER-1');
        self::assertNotNull($state);
        foreach (array_reverse($state->history) as $accepted) {
            if ($accepted->result->stageId === $stageId) {
                return $accepted->result;
            }
        }
        self::fail('No accepted ' . $stageId . ' result.');
    }

    /** A scratch file outside the candidate holding the exit code of exitFromFile(). */
    public static function modeFile(int $exitCode): string
    {
        $file = sys_get_temp_dir() . '/agent-loop-1518-mode-' . bin2hex(random_bytes(5));
        file_put_contents($file, (string) $exitCode);
        self::$modeFiles[] = $file;

        return $file;
    }

    public static function exitFromFile(string $file): string
    {
        return 'php -r ' . escapeshellarg('exit((int) file_get_contents(' . var_export($file, true) . '));');
    }

    public static function removeModeFiles(): void
    {
        foreach (self::$modeFiles as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
        self::$modeFiles = [];
    }
}
