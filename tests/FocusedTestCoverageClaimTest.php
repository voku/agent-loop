<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use voku\AgentLoop\Dispatcher;
use voku\AgentLoop\Execution\ExecutionGateway;
use voku\AgentLoop\Execution\StageArtifactObservation;
use voku\AgentLoop\Execution\StageCandidateObservation;
use voku\AgentLoop\Execution\StageExecutionBundle;
use voku\AgentLoop\Execution\StageOutcome;
use voku\AgentLoop\Execution\StageResult;
use voku\AgentLoop\ProjectLayout;
use voku\AgentLoop\Workflow\FocusedTestCoverageClaims;
use voku\AgentLoop\Workflow\HostFrontDoorCommand;
use voku\AgentLoop\Workflow\TaskContractStore;
use voku\AgentLoop\Workflow\WorkflowApproveCommand;
use voku\AgentLoop\Workflow\WorkflowPlanCommand;
use voku\AgentLoop\Workflow\WorkflowReviewPreparer;

/**
 * #1263: a carried focused-test addition can claim which acceptance criterion it covers. The claim is stored by
 * digest, refused when it names nothing real, and reaches the reviewers as unverified data.
 */
final class FocusedTestCoverageClaimTest extends TestCase
{
    private const string TASK = 'COVER-1';
    private const string FIRST = 'Foo returns the configured value.';
    private const string SECOND = 'Foo rejects an empty value.';

    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/agent-loop-coverage-claims-' . bin2hex(random_bytes(5));
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    public function testACarriedFocusedTestRecordsItsCoverageClaimByDigest(): void
    {
        $this->approved();

        [$exit, $result] = $this->plan('--add-scope', 'tests/FooTest.php', '--add-scope-covers', 'tests/FooTest.php=1');

        self::assertSame(0, $exit, json_encode($result, JSON_THROW_ON_ERROR));
        self::assertSame('carried', $result['approval']['state']);
        $expected = [['path' => 'tests/FooTest.php', 'criterion_sha256' => 'sha256:' . hash('sha256', self::FIRST)]];
        self::assertSame($expected, $result['approval']['scope_extension']['coverage_claims']);
        $contract = (new TaskContractStore($this->root))->load(self::TASK);
        self::assertSame(2, $contract->revision);
        self::assertSame($expected, $contract->coverageClaims());
        $stored = json_decode((string) file_get_contents($contract->path), true, 512, JSON_THROW_ON_ERROR);
        // The Contract file is canonical JSON, so its keys are stored sorted.
        self::assertEquals($expected, $stored['scope_extension']['coverage_claims']);
    }

    public function testADigestReferenceWorksAndAChainedCarryKeepsEarlierClaims(): void
    {
        $this->approved();
        $this->plan('--add-scope', 'tests/FooTest.php', '--add-scope-covers', 'tests/FooTest.php=1');

        [$exit, $result] = $this->plan(
            '--add-scope',
            'tests/BarTest.php',
            '--add-scope-covers',
            'tests/BarTest.php=' . FocusedTestCoverageClaims::criterionDigest(self::SECOND),
        );

        self::assertSame(0, $exit, json_encode($result, JSON_THROW_ON_ERROR));
        self::assertSame([
            ['path' => 'tests/FooTest.php', 'criterion_sha256' => FocusedTestCoverageClaims::criterionDigest(self::FIRST)],
            ['path' => 'tests/BarTest.php', 'criterion_sha256' => FocusedTestCoverageClaims::criterionDigest(self::SECOND)],
        ], (new TaskContractStore($this->root))->load(self::TASK)->coverageClaims());
    }

    public function testAPlainCarryWithoutClaimsKeepsTheExtensionShape(): void
    {
        $this->approved();

        [, $result] = $this->plan('--add-scope', 'tests/FooTest.php');

        self::assertArrayNotHasKey('coverage_claims', $result['approval']['scope_extension']);
        self::assertSame([], (new TaskContractStore($this->root))->load(self::TASK)->coverageClaims());
    }

    /** @return iterable<string, array{0: string, 1: string}> */
    public static function invalidClaims(): iterable
    {
        yield 'path that is not a focused test' => ['src/Foo.php=1', 'is not a carried focused test file'];
        yield 'criterion number out of range' => ['tests/FooTest.php=3', 'names acceptance criterion 3, but the Contract has 2'];
        yield 'malformed value' => ['tests/FooTest.php', 'expects <test-path>=<criterion number or sha256:digest>'];
        yield 'malformed reference' => ['tests/FooTest.php=first', 'needs a criterion number or a sha256:<64 lowercase hex> digest'];
        yield 'digest of no criterion' => ['tests/FooTest.php=sha256:' . str_repeat('a', 64), 'matches no acceptance criterion'];
    }

    #[DataProvider('invalidClaims')]
    public function testAnInvalidClaimFailsThePlanWithoutWritingARevision(string $claim, string $reason): void
    {
        $this->approved();

        [$exit, $result] = $this->plan('--add-scope', 'tests/FooTest.php', '--add-scope-covers', $claim);

        self::assertSame(1, $exit);
        self::assertStringContainsString($reason, $result['error']);
        self::assertSame(1, (new TaskContractStore($this->root))->load(self::TASK)->revision);
    }

    public function testTheSameClaimTwiceFailsThePlan(): void
    {
        $this->approved();

        [$exit, $result] = $this->plan(
            '--add-scope',
            'tests/FooTest.php',
            '--add-scope-covers',
            'tests/FooTest.php=1',
            '--add-scope-covers',
            'tests/FooTest.php=' . FocusedTestCoverageClaims::criterionDigest(self::FIRST),
        );

        self::assertSame(1, $exit);
        self::assertStringContainsString('names the same acceptance criterion twice', $result['error']);
        self::assertSame(1, (new TaskContractStore($this->root))->load(self::TASK)->revision);
    }

    /** One review accepts at most 256 claims; a revision that would hold more is refused, earlier claims included. */
    public function testMoreClaimsThanOneReviewAcceptsFailThePlan(): void
    {
        $this->approved();
        $this->plan('--add-scope', 'tests/FooTest.php', '--add-scope-covers', 'tests/FooTest.php=1');
        $arguments = [];
        for ($i = 0; $i < 128; ++$i) {
            array_push($arguments, '--add-scope', 'tests/T' . $i . 'Test.php', '--add-scope-covers', 'tests/T' . $i . 'Test.php=1', '--add-scope-covers', 'tests/T' . $i . 'Test.php=2');
        }

        [$exit, $result] = $this->plan(...$arguments);

        self::assertSame(1, $exit);
        self::assertStringContainsString('at most 256 coverage claims, the most one review accepts; this one would hold 257', $result['error']);
        self::assertSame(2, (new TaskContractStore($this->root))->load(self::TASK)->revision);
    }

    public function testCoverageClaimsNeedAScopeAddition(): void
    {
        $this->approved();

        [$exit, $result] = $this->plan('--add-scope-covers', 'tests/FooTest.php=1');

        self::assertSame(1, $exit);
        self::assertStringContainsString('--add-scope-covers requires --add-scope', $result['error']);
    }

    public function testWithoutACarryTheClaimsAreNotRecordedAndThePlannerIsWarned(): void
    {
        $this->approved(focusedTestPaths: false);

        [$exit, $result] = $this->plan('--add-scope', 'tests/FooTest.php', '--add-scope-covers', 'tests/FooTest.php=1');

        self::assertSame(0, $exit, json_encode($result, JSON_THROW_ON_ERROR));
        self::assertSame('decision_required', $result['next_action_kind']);
        $candidate = (new TaskContractStore($this->root))->load(self::TASK);
        self::assertSame(2, $candidate->revision);
        self::assertNull($candidate->scopeExtension);
        self::assertContains(
            'the --add-scope-covers coverage claims were not recorded: they are recorded only with a revision that carries a focused-test approval',
            $result['warnings'],
        );
    }

    /** #1383: a refused carry writes a plain candidate, which records no claims; the planner learns that earlier ones are gone. */
    public function testARefusedCarryWarnsThatItDropsTheEarlierClaims(): void
    {
        $this->approved();
        $this->plan('--add-scope', 'tests/FooTest.php', '--add-scope-covers', 'tests/FooTest.php=1');

        [$exit, $result] = $this->plan('--add-scope', 'src/Bar.php');

        self::assertSame(0, $exit, json_encode($result, JSON_THROW_ON_ERROR));
        self::assertSame('decision_required', $result['next_action_kind']);
        $candidate = (new TaskContractStore($this->root))->load(self::TASK);
        self::assertSame(3, $candidate->revision);
        self::assertSame([], $candidate->coverageClaims());
        self::assertContains(
            'the 1 coverage claim(s) of revision 2 are not on the new revision: only a revision that carries a focused-test approval records coverage claims',
            $result['warnings'],
        );
    }

    /** #1383: a plain --supersede writes a revision without the carried approval, so it drops the claims too. */
    public function testAPlainSupersedeWarnsThatItDropsTheEarlierClaims(): void
    {
        $this->approved();
        $this->plan('--add-scope', 'tests/FooTest.php', '--add-scope-covers', 'tests/FooTest.php=1');

        [$exit, $result] = $this->plan('--file', 'src/Foo.php', '--goal', 'Change Foo again.', '--validation', 'php -l src/Foo.php');

        self::assertSame(0, $exit, json_encode($result, JSON_THROW_ON_ERROR));
        self::assertSame('decision_required', $result['next_action_kind']);
        $candidate = (new TaskContractStore($this->root))->load(self::TASK);
        self::assertSame(3, $candidate->revision);
        self::assertSame([], $candidate->coverageClaims());
        self::assertContains(
            'the 1 coverage claim(s) of revision 2 are not on the new revision: only a revision that carries a focused-test approval records coverage claims',
            $result['warnings'],
        );
    }

    /** GH-1546: the typed revision API names the claims it drops, as `workflow plan --supersede` does. */
    public function testReviseKeepingWarnsThatItDropsTheEarlierClaims(): void
    {
        $this->approved();
        $this->plan('--add-scope', 'tests/FooTest.php', '--add-scope-covers', 'tests/FooTest.php=1');
        $contracts = new TaskContractStore($this->root);
        $warnings = [];

        $revised = $contracts->reviseKeeping(self::TASK, 'Change Foo again.', ['src/Foo.php'], ['php -l src/Foo.php'], 'lars', expectedRevision: 2, warnings: $warnings);

        self::assertSame(3, $revised->revision);
        self::assertSame([], $revised->coverageClaims());
        self::assertSame(['the 1 coverage claim(s) of revision 2 are not on the new revision: only a revision that carries a focused-test approval records coverage claims'], $warnings);
    }

    public function testAPlainSupersedeOfARevisionWithoutClaimsDoesNotWarnAboutClaims(): void
    {
        $this->approved();

        [$exit, $result] = $this->plan('--file', 'src/Foo.php', '--goal', 'Change Foo again.', '--validation', 'php -l src/Foo.php');

        self::assertSame(0, $exit, json_encode($result, JSON_THROW_ON_ERROR));
        foreach ($result['warnings'] ?? [] as $warning) {
            self::assertStringNotContainsString('coverage claim', (string) $warning);
        }
    }

    public function testACarryThatKeepsTheClaimsDoesNotWarnAboutDroppingThem(): void
    {
        $this->approved();
        $this->plan('--add-scope', 'tests/FooTest.php', '--add-scope-covers', 'tests/FooTest.php=1');

        [$exit, $result] = $this->plan('--add-scope', 'tests/BarTest.php');

        self::assertSame(0, $exit, json_encode($result, JSON_THROW_ON_ERROR));
        self::assertSame('carried', $result['approval']['state']);
        self::assertCount(1, (new TaskContractStore($this->root))->load(self::TASK)->coverageClaims());
        foreach ($result['warnings'] ?? [] as $warning) {
            self::assertStringNotContainsString('coverage claim', (string) $warning);
        }
    }

    /**
     * #1383: the governed review commands now read the Contract for the claims too, so an undecodable Contract must
     * end them with a named failure rather than an uncaught exception; checked through the real CLI for STDERR.
     */
    public function testTheGovernedReviewCommandsFailCleanlyOnAnUndecodableContract(): void
    {
        $this->approved();
        file_put_contents((new TaskContractStore($this->root))->load(self::TASK)->path, '{not json');

        foreach (['blindspots', 'code'] as $command) {
            [$exit, $stdout, $stderr] = $this->runBinary(['review', $command, self::TASK]);

            self::assertSame(1, $exit, $stdout . $stderr);
            self::assertStringStartsWith('[FAIL] review ' . $command . ': Invalid Contract JSON in ', $stderr);
            self::assertStringNotContainsString('Uncaught', $stdout . $stderr);
            self::assertFileDoesNotExist(dirname($this->blindSpotPromptPath()) . '/' . self::TASK . '.' . $command . '.prompt.md');
        }
    }

    /** #1383: binding a governed blind-spot review captures the implementation snapshot, which refuses unsafe scope. */
    public function testTheGovernedBlindSpotReviewFailsCleanlyWhenTheSnapshotIsRefused(): void
    {
        $this->approved();
        unlink($this->root . '/src/Foo.php');
        symlink('/etc/hostname', $this->root . '/src/Foo.php');

        [$exit, $stdout, $stderr] = $this->runBinary(['review', 'blindspots', self::TASK]);

        self::assertSame(1, $exit, $stdout . $stderr);
        self::assertStringStartsWith('[FAIL] review blindspots: Implementation snapshot refuses symlinked scope: src/Foo.php', $stderr);
        self::assertStringNotContainsString('Uncaught', $stdout . $stderr);
        self::assertFileDoesNotExist($this->blindSpotPromptPath());
    }

    public function testAHandEditedClaimThatNamesNoCriterionFailsToDecode(): void
    {
        $this->approved();
        $this->plan('--add-scope', 'tests/FooTest.php', '--add-scope-covers', 'tests/FooTest.php=1');
        $path = (new TaskContractStore($this->root))->load(self::TASK)->path;
        $data = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        $data['scope_extension']['coverage_claims'][0]['criterion_sha256'] = 'sha256:' . str_repeat('b', 64);
        file_put_contents($path, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('scope_extension.coverage_claims: Coverage claim digest');
        (new TaskContractStore($this->root))->load(self::TASK);
    }

    /** A hand-edited digest is untrusted text: it cannot put a control character or a forged line into the error. */
    public function testAHandEditedClaimDigestIsEscapedInTheDecodeError(): void
    {
        $this->approved();
        $this->plan('--add-scope', 'tests/FooTest.php', '--add-scope-covers', 'tests/FooTest.php=1');
        $path = (new TaskContractStore($this->root))->load(self::TASK)->path;
        $data = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        $data['scope_extension']['coverage_claims'][0]['criterion_sha256'] = "sha256:x\n[OK] forged\e[2J";
        file_put_contents($path, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

        try {
            (new TaskContractStore($this->root))->load(self::TASK);
            self::fail('A digest that names no criterion must fail to decode.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('Coverage claim digest', $exception->getMessage());
            self::assertStringNotContainsString("\n[OK] forged", $exception->getMessage());
            self::assertStringNotContainsString("\e", $exception->getMessage());
            self::assertStringContainsString('\\n[OK] forged', $exception->getMessage());
        }
    }

    public function testTheBlindSpotReviewPromptListsTheClaims(): void
    {
        $this->approved();
        $this->enter();
        $this->plan('--add-scope', 'tests/FooTest.php', '--add-scope-covers', 'tests/FooTest.php=2');
        $this->enter();
        mkdir($this->root . '/tests', 0o775, true);
        file_put_contents($this->root . '/tests/FooTest.php', "<?php\n");

        (new WorkflowReviewPreparer($this->root))->prepare((new TaskContractStore($this->root))->load(self::TASK));

        $prompt = (string) file_get_contents($this->blindSpotPromptPath());
        self::assertStringContainsString('Focused-test coverage claims (unverified)', $prompt);
        self::assertStringContainsString('- test: "tests/FooTest.php"; criterion: "' . self::SECOND . '"; criterion_sha256: ' . FocusedTestCoverageClaims::criterionDigest(self::SECOND), $prompt);
    }

    /**
     * The governed `agent-loop review blindspots`, which the review-close skill runs before finish, writes the same
     * prompt; it lists the claims too, and finish's preparation, which reuses that report, keeps them.
     */
    public function testTheGovernedReviewCommandsListTheClaims(): void
    {
        $this->approved();
        $this->enter();
        $this->plan('--add-scope', 'tests/FooTest.php', '--add-scope-covers', 'tests/FooTest.php=2');
        $this->enter();
        mkdir($this->root . '/tests', 0o775, true);
        file_put_contents($this->root . '/tests/FooTest.php', "<?php\n");
        $line = '- test: "tests/FooTest.php"; criterion: "' . self::SECOND . '"; criterion_sha256: ' . FocusedTestCoverageClaims::criterionDigest(self::SECOND);

        $this->review('blindspots');
        self::assertStringContainsString($line, (string) file_get_contents($this->blindSpotPromptPath()));
        (new WorkflowReviewPreparer($this->root))->prepare((new TaskContractStore($this->root))->load(self::TASK));
        self::assertStringContainsString($line, (string) file_get_contents($this->blindSpotPromptPath()));

        $this->review('code');
        self::assertStringContainsString($line, (string) file_get_contents(dirname($this->blindSpotPromptPath()) . '/' . self::TASK . '.code.prompt.md'));
    }

    public function testTheBlindSpotReviewPromptHasNoClaimSectionWithoutClaims(): void
    {
        $this->approved();
        $this->enter();

        (new WorkflowReviewPreparer($this->root))->prepare((new TaskContractStore($this->root))->load(self::TASK));

        self::assertStringNotContainsString('coverage claims', (string) file_get_contents($this->blindSpotPromptPath()));
    }

    public function testTheCorrectnessReviewStagePromptListsTheClaimsAndOtherStagesDoNot(): void
    {
        [$gateway] = $this->runToPreReviewValidationWithAClaim(assertEarlierStagesHaveNoClaims: true);

        self::assertSame('correctness-review', $gateway->projection(self::TASK)->currentStageId);
        $this->assertListsTheClaim($gateway->prepareStage(self::TASK, 'correctness-review')->prompt);
    }

    /** The blind-spot review stage reads the same claims through the same capability branch. */
    public function testTheBlindSpotReviewStagePromptListsTheClaims(): void
    {
        [$gateway, $candidate] = $this->runToPreReviewValidationWithAClaim(assertEarlierStagesHaveNoClaims: false);
        $correctness = $gateway->prepareStage(self::TASK, 'correctness-review');
        // A passing review must cite every changed candidate file through owner evidence.
        $evidence = [];
        foreach (['src/Foo.php', 'tests/FooTest.php'] as $path) {
            $evidence[] = $gateway->recordStageArtifact(new StageArtifactObservation(
                $correctness->taskId,
                $correctness->runId,
                $correctness->contractRevision,
                $correctness->executionPlanDigest,
                $correctness->stageId,
                $correctness->attempt,
                $candidate,
                'workspace-file:' . $path,
                'sha256:' . hash_file('sha256', $this->root . '/' . $path),
            ));
        }
        $gateway->submitStageResult(new StageResult(
            'submission:' . $correctness->stageId . ':' . $correctness->attempt,
            $correctness->taskId,
            $correctness->runId,
            $correctness->contractRevision,
            $correctness->executionPlanDigest,
            $correctness->stageId,
            $correctness->attempt,
            StageOutcome::PASS,
            $candidate,
            $evidence,
            [],
            'fixture correctness review',
            'ctx:' . $correctness->stageId,
        ));

        self::assertSame('blindspot-review', $gateway->projection(self::TASK)->currentStageId);
        $this->assertListsTheClaim($gateway->prepareStage(self::TASK, 'blindspot-review')->prompt);
    }

    /** @return array{ExecutionGateway, string} the gateway and the candidate, with pre-review validation passed */
    private function runToPreReviewValidationWithAClaim(bool $assertEarlierStagesHaveNoClaims): array
    {
        $this->approved();
        $this->enter();
        $this->plan('--add-scope', 'tests/FooTest.php', '--add-scope-covers', 'tests/FooTest.php=1');
        $this->enter();
        mkdir($this->root . '/tests', 0o775, true);
        file_put_contents($this->root . '/tests/FooTest.php', "<?php\n");
        file_put_contents($this->root . '/src/Foo.php', "<?php\nreturn 'configured';\n");

        $gateway = new ExecutionGateway($this->root);
        $investigate = $gateway->prepareStage(self::TASK, 'investigate');
        if ($assertEarlierStagesHaveNoClaims) {
            self::assertStringNotContainsString('coverage claims', $investigate->prompt);
        }
        $this->submit($gateway, $investigate, $investigate->candidateRevision);
        $build = $gateway->prepareStage(self::TASK, 'build');
        if ($assertEarlierStagesHaveNoClaims) {
            self::assertStringNotContainsString('coverage claims', $build->prompt);
        }
        $candidate = $this->candidate();
        $gateway->recordStageCandidate(new StageCandidateObservation(
            $build->taskId,
            $build->runId,
            $build->contractRevision,
            $build->executionPlanDigest,
            $build->stageId,
            $build->attempt,
            $build->candidateRevision,
            $candidate,
        ));
        $this->submit($gateway, $build, $candidate);
        $gateway->runDeterministicStage(self::TASK, 'pre-review-validation', $this->root);

        return [$gateway, $candidate];
    }

    private function assertListsTheClaim(string $prompt): void
    {
        self::assertStringContainsString("# Focused-test coverage claims (unverified)\n", $prompt);
        self::assertStringContainsString(json_encode([
            'test' => 'tests/FooTest.php',
            'criterion' => self::FIRST,
            'criterion_sha256' => FocusedTestCoverageClaims::criterionDigest(self::FIRST),
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), $prompt);
    }

    private function approved(bool $focusedTestPaths = true): void
    {
        mkdir($this->root . '/src', 0o775, true);
        mkdir($this->root . '/.agent-loop/learning', 0o775, true);
        file_put_contents($this->root . '/src/Foo.php', "<?php\n");
        file_put_contents($this->root . '/.gitignore', "/.agent-loop/*\n!/.agent-loop/init.json\n");
        file_put_contents(
            $this->root . '/' . ProjectLayout::CONFIG_RELATIVE,
            json_encode(['contract' => $focusedTestPaths ? ['focused_test_paths' => ['tests/**/*Test.php']] : []], JSON_THROW_ON_ERROR),
        );
        $this->git('init', '-q');
        $this->git('config', 'user.email', 'fixture@example.invalid');
        $this->git('config', 'user.name', 'fixture');
        $this->git('add', '-A');
        $this->git('commit', '-qm', 'base');

        ob_start();
        try {
            $exits = [
                (new WorkflowPlanCommand($this->root))->run([
                    self::TASK, '--by', 'planner', '--file', 'src/Foo.php', '--goal', 'Change Foo.',
                    '--acceptance', self::FIRST, '--acceptance', self::SECOND,
                    '--validation', 'php -l src/Foo.php', '--base-commit', $this->git('rev-parse', 'HEAD'),
                ]),
                (new WorkflowApproveCommand($this->root))->run([self::TASK, '--revision', '1', '--by', 'lars']),
            ];
        } finally {
            $output = (string) ob_get_clean();
        }
        self::assertSame([0, 0], $exits, $output);
    }

    /** @return array{0: int, 1: array<string, mixed>} */
    private function plan(string ...$arguments): array
    {
        return $this->json(fn (): int => (new WorkflowPlanCommand($this->root))->run([
            self::TASK, '--by', 'claude', '--supersede', ...array_values($arguments), '--format=json',
        ]));
    }

    private function review(string $command): void
    {
        ob_start();
        try {
            (new Dispatcher($this->root))->run(['agent-loop', 'review', $command, self::TASK]);
        } finally {
            ob_end_clean();
        }
    }

    /**
     * @param list<string> $arguments
     *
     * @return array{0: int, 1: string, 2: string}
     */
    private function runBinary(array $arguments): array
    {
        $pipes = [];
        $process = proc_open(
            [PHP_BINARY, dirname(__DIR__) . '/bin/agent-loop', ...$arguments],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $this->root,
        );
        self::assertIsResource($process);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return [proc_close($process), $stdout, $stderr];
    }

    private function enter(): void
    {
        [$exit, $result] = $this->json(fn (): int => (new HostFrontDoorCommand($this->root))->run('enter', [self::TASK, '--format=json']));
        self::assertSame(0, $exit, json_encode($result, JSON_THROW_ON_ERROR));
    }

    private function submit(ExecutionGateway $gateway, StageExecutionBundle $bundle, string $candidate): void
    {
        $gateway->submitStageResult(new StageResult(
            'submission:' . $bundle->stageId . ':' . $bundle->attempt,
            $bundle->taskId,
            $bundle->runId,
            $bundle->contractRevision,
            $bundle->executionPlanDigest,
            $bundle->stageId,
            $bundle->attempt,
            StageOutcome::COMPLETED,
            $candidate,
            [],
            [],
            'fixture ' . $bundle->stageId,
            'ctx:' . $bundle->stageId,
        ));
    }

    private function candidate(): string
    {
        $base = $this->git('rev-parse', 'HEAD');
        $index = sys_get_temp_dir() . '/agent-loop-coverage-index-' . bin2hex(random_bytes(4));
        $env = 'GIT_INDEX_FILE=' . escapeshellarg($index) . ' ';
        exec('cd ' . escapeshellarg($this->root) . ' && ' . $env . 'git read-tree ' . escapeshellarg($base) . ' && ' . $env . 'git add -A -- . && ' . $env . 'git write-tree', $output, $exit);
        if (is_file($index)) {
            unlink($index);
        }
        self::assertSame(0, $exit);

        return 'git-tree-v1:' . $base . ':' . trim((string) end($output));
    }

    private function blindSpotPromptPath(): string
    {
        return (new ProjectLayout($this->root))->recallTaskDirectory(self::TASK) . '/reviews/' . self::TASK . '.blindspots.prompt.md';
    }

    /**
     * @param callable(): int $command
     *
     * @return array{0: int, 1: array<string, mixed>}
     */
    private function json(callable $command): array
    {
        ob_start();
        try {
            $exit = $command();
            $output = (string) ob_get_contents();
        } finally {
            ob_end_clean();
        }
        $decoded = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        return [$exit, $decoded];
    }

    private function git(string ...$arguments): string
    {
        exec('git -C ' . escapeshellarg($this->root) . ' ' . implode(' ', array_map('escapeshellarg', $arguments)) . ' 2>&1', $output, $exit);
        if ($exit !== 0) {
            throw new RuntimeException('git ' . implode(' ', $arguments) . ' failed: ' . implode("\n", $output));
        }

        return trim(implode("\n", $output));
    }
}
