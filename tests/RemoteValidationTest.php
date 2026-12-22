<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use voku\AgentLoop\Workflow\WorkflowReportCommand;
use RuntimeException;
use voku\AgentLoop\Execution\ExecutionGateway;
use voku\AgentLoop\Execution\ExecutionPlanStore;
use voku\AgentLoop\Execution\GitHubActionsRunSource;
use voku\AgentLoop\Execution\RemoteValidationRun;
use voku\AgentLoop\Execution\RemoteValidationRunSource;
use voku\AgentLoop\Execution\StageOutcome;
use voku\AgentLoop\ProjectLayout;
use voku\AgentLoop\Run\GovernedRunStore;
use voku\AgentLoop\Tests\Support\LifecycleCellFixture;
use voku\AgentLoop\Tests\Support\VerifyStageRunFixture;
use voku\AgentLoop\Workflow\HostFrontDoorCommand;
use voku\AgentLoop\Workflow\ImplementationSnapshot;
use voku\AgentLoop\Workflow\TaskContractStore;
use voku\AgentLoop\Workflow\WorkflowApproveCommand;
use voku\AgentLoop\Workflow\WorkflowExecutionProfileCommand;
use voku\AgentLoop\Workflow\WorkflowHumanReviewCommand;
use voku\AgentLoop\Workflow\WorkflowPipelineCommand;
use voku\AgentLoop\Workflow\WorkflowPlanCommand;
use voku\AgentLoop\Workflow\WorkflowValidationRunner;
use voku\AgentSession\SessionStore;
use voku\AgentSession\ValidationEvidenceStore;
use voku\AgentSession\ValidationStatus;

/**
 * #1602: a host that cannot run the approved checks accepts a passed remote CI run instead of retiring the Run. Loop
 * binds the run to the exact candidate (passed, same repository, commit tree is the candidate); a named human attests
 * that the run covers the commands.
 *
 * #1724: a project that declares `contract.validation.remote_acceptance` has verify take a trusted CI run of the exact
 * candidate on the Contract-approved coverage instead, without a human attestation and without running the acceptance
 * list locally.
 */
#[Group('slow')]
final class RemoteValidationTest extends TestCase
{
    private const string VALID = "<?php\nfinal class Foo { public function value(): int { return 1; } }\n";

    private const string RUN_URL = 'https://github.com/acme/widget/actions/runs/123';

    private const string WORKFLOW = "name: ci\non: [pull_request, push]\njobs:\n  tests:\n    runs-on: ubuntu-latest\n    steps:\n      - name: Run tests\n        run: composer ci\n";

    private VerifyStageRunFixture $fixture;

    private string $command;

    protected function setUp(): void
    {
        $this->fixture = new VerifyStageRunFixture(inPlace: true);
        // The declared command would leave a marker if this host ran it: a remote pass must not run it locally.
        $this->command = 'php -r ' . escapeshellarg("file_put_contents('ran-locally.txt', 'x');");
    }

    /** A Run without remote acceptance (#1602): a named human attests a run's coverage. */
    private function reachAttestedPreReview(): void
    {
        $this->fixture->reachPreReviewWith(self::VALID, [$this->command]);
        $this->fixture->git($this->fixture->root, 'remote', 'add', 'origin', 'https://github.com/acme/widget.git');
        self::assertSame('pre-review-validation', $this->gateway()->projection('VER-1')->currentStageId);
    }

    protected function tearDown(): void
    {
        $this->fixture->remove();
    }

    public function testAPassedRemoteRunOnTheExactCandidateCarriesPreReviewVerifyAndFinish(): void
    {
        $this->reachAttestedPreReview();
        $run = $this->remoteRun($this->candidateCommit());

        self::assertSame('review', $this->gateway()->acceptRemoteValidation('VER-1', 'pre-review-validation', $run, 'lars')->currentStageId);
        $this->passReview();
        self::assertTrue($this->gateway()->acceptRemoteValidation('VER-1', 'verify', $run, 'lars')->complete());

        self::assertFileDoesNotExist($this->fixture->root . '/ran-locally.txt', 'the declared command never ran on this host');
        $reused = $this->gateway()->finishReusableValidation('VER-1', $this->command);
        self::assertIsArray($reused, is_string($reused) ? $reused : '');
        self::assertSame(['url' => self::RUN_URL, 'attested_by' => 'lars'], $reused['remote'] ?? null);
        self::assertSame('verify', $reused['stage_id']);

        $attestations = glob($this->fixture->root . '/.agent-loop/runs/VER-1/remote-validation/*.json') ?: [];
        self::assertCount(2, $attestations, 'one attestation per stage');
        $rows = (new WorkflowReportCommand($this->fixture->root))->buildReport('VER-1')['remote_verification'];
        self::assertCount(1, $rows);
        self::assertSame('human_attested', $rows[0]['coverage']);
        self::assertSame('lars', $rows[0]['attested_by']);
        self::assertArrayNotHasKey('observed_jobs_and_steps', $rows[0]);
        $record = json_decode((string) file_get_contents($attestations[0]), true, 64, JSON_THROW_ON_ERROR);
        self::assertIsArray($record);
        self::assertSame([$this->command], $record['commands']);
        self::assertSame('lars', $record['attested_by']);
        self::assertStringContainsString('did not observe which commands ran', $record['statement']);

        $path = $this->fixture->root . '/.agent-loop/runs/VER-1/execution-state.json';
        $state = json_decode((string) file_get_contents($path), true, 64, JSON_THROW_ON_ERROR);
        $state['run_id'] = 'another-run';
        file_put_contents($path, json_encode($state, JSON_THROW_ON_ERROR));
        $report = (new WorkflowReportCommand($this->fixture->root))->buildReport('VER-1');
        self::assertNull($report['remote_verification']);
        self::assertSame('inconsistent', $report['remote_verification_error']);
    }

    public function testATamperedAttestationNoLongerCarriesFinish(): void
    {
        $this->reachAttestedPreReview();
        $run = $this->remoteRun($this->candidateCommit());
        $this->gateway()->acceptRemoteValidation('VER-1', 'pre-review-validation', $run, 'lars');
        $this->passReview();
        $this->gateway()->acceptRemoteValidation('VER-1', 'verify', $run, 'lars');
        foreach (glob($this->fixture->root . '/.agent-loop/runs/VER-1/remote-validation/*.json') ?: [] as $path) {
            file_put_contents($path, str_replace('"lars"', '"mallory"', (string) file_get_contents($path)));
        }

        $report = (new WorkflowReportCommand($this->fixture->root))->buildReport('VER-1');
        self::assertNull($report['remote_verification']);
        self::assertSame('inconsistent', $report['remote_verification_error']);
        self::assertIsString($this->gateway()->finishReusableValidation('VER-1', $this->command));
    }

    public function testEveryUnboundRunIsRefusedAndWritesNothing(): void
    {
        $this->reachAttestedPreReview();
        $commit = $this->candidateCommit();
        file_put_contents($this->fixture->root . '/other.txt', "outside the scope\n");
        $this->fixture->git($this->fixture->root, 'add', 'other.txt');
        $widerTree = $this->fixture->git($this->fixture->root, 'write-tree');
        $this->fixture->git($this->fixture->root, 'rm', '-q', '--cached', 'other.txt');
        unlink($this->fixture->root . '/other.txt');
        $wider = $this->fixture->git($this->fixture->root, 'commit-tree', $widerTree, '-p', $this->base(), '-m', 'ci with more');
        $cases = [
            'failed run' => [$this->remoteRun($commit, conclusion: 'failure'), 'lars', 'REMOTE_VALIDATION_NOT_PASSED'],
            'running run' => [$this->remoteRun($commit, status: 'in_progress', conclusion: ''), 'lars', 'REMOTE_VALIDATION_NOT_PASSED'],
            'other repository' => [$this->remoteRun($commit, repository: 'mallory/widget'), 'lars', 'REMOTE_VALIDATION_REPOSITORY'],
            'more than the candidate' => [$this->remoteRun($wider), 'lars', 'REMOTE_VALIDATION_CANDIDATE_MISMATCH'],
            'unknown commit' => [$this->remoteRun(str_repeat('ab', 20)), 'lars', 'REMOTE_VALIDATION_COMMIT_MISSING'],
            'no human' => [$this->remoteRun($commit), 'standing:bot', 'named human'],
        ];
        $before = LifecycleCellFixture::snapshotOf($this->fixture->root);
        foreach ($cases as $label => [$run, $actor, $expected]) {
            $refused = null;
            try {
                $this->gateway()->acceptRemoteValidation('VER-1', 'pre-review-validation', $run, $actor);
            } catch (RuntimeException $exception) {
                $refused = $exception->getMessage();
            }
            self::assertIsString($refused, $label);
            self::assertStringContainsString($expected, $refused, $label);
            self::assertSame($before, LifecycleCellFixture::snapshotOf($this->fixture->root), $label . ' wrote nothing');
        }
        self::assertSame('pre-review-validation', $this->gateway()->projection('VER-1')->currentStageId);
    }

    public function testAnAgentStageTakesNoRemoteValidation(): void
    {
        $this->reachAttestedPreReview();
        $run = $this->remoteRun($this->candidateCommit());
        $this->gateway()->acceptRemoteValidation('VER-1', 'pre-review-validation', $run, 'lars');

        $this->expectExceptionMessage('only to the deterministic verify or candidate-validation stage');
        $this->gateway()->acceptRemoteValidation('VER-1', 'review', $run, 'lars');
    }

    public function testThePipelineCommandAcceptsARemoteRunForTheCurrentStage(): void
    {
        $this->reachAttestedPreReview();
        $source = new class ($this->remoteRun($this->candidateCommit())) implements RemoteValidationRunSource {
            public function __construct(private RemoteValidationRun $run)
            {
            }

            public function find(string $runUrl): RemoteValidationRun
            {
                return $this->run;
            }
        };
        $cwd = getcwd();
        chdir($this->fixture->root);
        ob_start();
        try {
            $exit = (new WorkflowPipelineCommand($this->fixture->root, $source))->run(['remote-validation', 'VER-1', '--run', self::RUN_URL, '--by', 'lars', '--format=json']);
        } finally {
            $output = (string) ob_get_clean();
            if (is_string($cwd)) {
                chdir($cwd);
            }
        }

        self::assertSame(0, $exit, $output);
        self::assertSame('review', $this->gateway()->projection('VER-1')->currentStageId);
    }

    public function testTheGitHubSourceReadsTheRunTheUrlNames(): void
    {
        mkdir($this->fixture->root, 0o775, true);
        $script = $this->fakeGh('completed');

        $run = (new GitHubActionsRunSource([PHP_BINARY, $script]))->find(self::RUN_URL . '/attempts/2');

        self::assertSame([
            ['api', '-H', 'Accept: application/vnd.github+json', 'repos/acme/widget/actions/runs/123/attempts/2'],
            // #1724: the jobs of exactly that attempt, with their steps.
            ['api', '-H', 'Accept: application/vnd.github+json', 'repos/acme/widget/actions/runs/123/attempts/2/jobs?per_page=100'],
        ], $this->ghCalls());
        self::assertSame('acme/widget', $run->repository);
        self::assertSame(2, $run->runAttempt);
        self::assertSame('.github/workflows/ci.yml', $run->workflowPath);
        self::assertSame([['name' => 'tests', 'head_sha' => str_repeat('a', 40), 'status' => 'completed', 'conclusion' => 'success', 'steps' => [['name' => 'Run tests', 'conclusion' => 'success']]]], $run->jobs);
        $this->expectExceptionMessage('REMOTE_VALIDATION_URL');
        GitHubActionsRunSource::parseUrl('https://example.com/acme/widget/actions/runs/123');
    }

    /** #1724: a run that has not completed is never evidence, so its jobs are not read. */
    public function testTheGitHubSourceReadsNoJobsOfARunThatHasNotCompleted(): void
    {
        mkdir($this->fixture->root, 0o775, true);

        $run = (new GitHubActionsRunSource([PHP_BINARY, $this->fakeGh('in_progress')]))->find(self::RUN_URL);

        self::assertNull($run->jobs);
        self::assertCount(1, $this->ghCalls());
    }

    /**
     * #1724: verify of a plan whose base declares remote acceptance takes a trusted CI run on the approved coverage without --by.
     * Nothing runs locally, and finish reuses the pass in the owner checkout and in a worktree holding the same candidate.
     */
    public function testADeclaredCoveragePassCarriesVerifyAndFinishWithoutAHuman(): void
    {
        $this->reachOptedInVerify();
        $commit = $this->candidateCommit();

        [$exit, $result] = $this->pipeline(['remote-validation', 'VER-1', '--run', self::RUN_URL, '--format=json'], $this->source($this->declaredRun($commit, conclusion: 'failure', repository: 'Acme/Widget')));

        self::assertSame(0, $exit, json_encode($result, JSON_THROW_ON_ERROR));
        self::assertTrue($this->gateway()->projection('VER-1')->complete());
        self::assertFileDoesNotExist($this->fixture->root . '/ran-locally.txt', 'the acceptance command never ran on this host');
        $attestations = glob($this->fixture->root . '/.agent-loop/runs/VER-1/remote-validation/*.json') ?: [];
        self::assertCount(1, $attestations);
        $record = json_decode((string) file_get_contents($attestations[0]), true, 64, JSON_THROW_ON_ERROR);
        self::assertIsArray($record);
        self::assertSame('declared', $record['coverage']);
        $report = new WorkflowReportCommand($this->fixture->root);
        $rows = $report->buildReport('VER-1')['remote_verification'];
        self::assertCount(1, $rows);
        self::assertSame('failure', $rows[0]['run_conclusion'], 'Unmapped jobs can fail while the covered steps pass.');
        self::assertSame('declared', $rows[0]['coverage']);
        self::assertSame($commit, $rows[0]['head_sha']);
        self::assertSame('tests / Run tests', $rows[0]['observed_jobs_and_steps']);
        self::assertArrayNotHasKey('attested_by', $rows[0]);
        foreach (['text', 'html'] as $format) {
            ob_start();
            $code = $report->run(['VER-1', '--format', $format]);
            $output = (string) ob_get_clean();
            self::assertSame(0, $code);
            self::assertStringContainsString(self::RUN_URL . '/attempts/' . $rows[0]['run_attempt'], $output);
            self::assertStringContainsString('No human attested', $output);
        }
        self::assertNull($record['attested_by']);
        self::assertSame([$this->command], $record['commands']);
        // assertEquals: the record is canonical JSON, whose object keys are sorted.
        self::assertEquals([['command' => $this->command, 'job' => 'tests', 'head_sha' => $commit, 'conclusion' => 'success', 'steps' => [['name' => 'Run tests', 'conclusion' => 'success']]]], $record['observed_jobs']);
        $base = $this->base();
        self::assertEquals(['path' => '.agent-loop/init.json', 'commit' => $base, 'blob' => $this->fixture->git($this->fixture->root, 'rev-parse', $base . ':.agent-loop/init.json')], $record['coverage_source']);

        $reused = $this->gateway()->finishReusableValidation('VER-1', $this->command);
        self::assertIsArray($reused, is_string($reused) ? $reused : '');
        self::assertSame(['url' => self::RUN_URL, 'attested_by' => null], $reused['remote'] ?? null);
        $worktree = sys_get_temp_dir() . '/agent-loop-remote-acceptance-wt-' . bin2hex(random_bytes(5));
        $this->fixture->git($this->fixture->root, 'worktree', 'add', '-q', '--detach', $worktree, $commit);
        try {
            $bound = $this->gateway()->finishReusableValidation('VER-1', $this->command, $worktree);
            self::assertIsArray($bound, is_string($bound) ? $bound : '');
            self::assertSame(['url' => self::RUN_URL, 'attested_by' => null], $bound['remote'] ?? null, 'the record binds the candidate tree, not a path');
        } finally {
            $this->fixture->git($this->fixture->root, 'worktree', 'remove', '--force', $worktree);
        }

        $contract = (new TaskContractStore($this->fixture->root))->load('VER-1');
        $run = (new GovernedRunStore($this->fixture->root))->find('VER-1');
        self::assertNotNull($run);
        $session = (new SessionStore())->load((new ProjectLayout($this->fixture->root))->sessionsRoot(), $run->sessionId);
        (new WorkflowValidationRunner($this->fixture->root))->run($contract, $run, $session);
        self::assertFileDoesNotExist($this->fixture->root . '/ran-locally.txt', 'finish executed nothing');
        $evidence = (new ValidationEvidenceStore())->select($session, $contract->revision, ImplementationSnapshot::capture($this->fixture->root, $contract)->digest, $contract->validation)->currentFor($this->command);
        self::assertNotNull($evidence);
        self::assertSame(ValidationStatus::PASSED, $evidence->status);
        self::assertSame(WorkflowValidationRunner::RECORDED_BY_REUSED, $evidence->recordedBy);
        self::assertStringContainsString('Contract-approved remote acceptance coverage maps to this command', (string) $evidence->note);

        // The report names the run the pass came from instead of only "reused".
        $validation = (new WorkflowReportCommand($this->fixture->root))->buildReport('VER-1')['validation'];
        self::assertIsArray($validation);
        self::assertSame([$this->command], array_column($validation, 'command'));
        self::assertTrue($validation[0]['reused']);
        self::assertStringContainsString(self::RUN_URL, (string) $validation[0]['note']);
    }

    /**
     * #1724: remote acceptance does not depend on a pre-review list. Candidate validation then runs the acceptance list
     * here, as before; verify and finish take the CI run instead.
     */
    public function testADeclaredCoverageWithoutAPreReviewListCarriesVerifyAndFinish(): void
    {
        $marker = sys_get_temp_dir() . '/agent-loop-remote-acceptance-ran-' . bin2hex(random_bytes(5));
        $this->command = 'php -r ' . escapeshellarg("file_put_contents('" . $marker . "', 'x', FILE_APPEND);");
        try {
            $base = $this->enterOptedIn(preReview: false);
            self::assertNull((new ExecutionPlanStore($this->fixture->root))->load('VER-1')->validationPolicy);
            ExecutionVerifyCandidateValidationTest::reachPolicyVerify($this->fixture, $base, self::VALID);
            self::assertSame('x', (string) file_get_contents($marker), 'candidate validation ran the list once');

            [$exit, $run] = $this->pipeline(['run', 'VER-1', '--format=json']);
            self::assertSame(0, $exit, json_encode($run, JSON_THROW_ON_ERROR));
            self::assertSame('verify', $run['current_stage'] ?? null);
            self::assertSame('publish_candidate_only', $run['commit_authority']['status'] ?? null);

            [$exit, $result] = $this->pipeline(['remote-validation', 'VER-1', '--run', self::RUN_URL, '--format=json'], $this->source($this->declaredRun($this->candidateCommit())));
            self::assertSame(0, $exit, json_encode($result, JSON_THROW_ON_ERROR));
            self::assertTrue($this->gateway()->projection('VER-1')->complete());
            $reused = $this->gateway()->finishReusableValidation('VER-1', $this->command);
            self::assertIsArray($reused, is_string($reused) ? $reused : '');
            self::assertSame(['url' => self::RUN_URL, 'attested_by' => null], $reused['remote'] ?? null);
            self::assertSame('x', (string) file_get_contents($marker), 'neither verify nor finish ran the list here');
        } finally {
            if (is_file($marker)) {
                unlink($marker);
            }
        }
    }

    /** #1724: every run that is not trusted evidence of exactly this candidate is refused and writes nothing. */
    public function testEveryUntrustedOrIncompleteRunIsRefusedAndWritesNothing(): void
    {
        $base = $this->reachOptedInVerify();
        $commit = $this->candidateCommit();
        [, , $tree] = explode(':', $this->gateway()->projection('VER-1')->candidateRevision);
        $older = $this->commitWith($base, $base, ['src/Foo.php' => "<?php\nfinal class Foo { public function value(): int { return 0; } }\n"]);
        $newerMain = $this->commitWith($base, $base, ['other.txt' => "newer main\n"]);
        $merged = $this->commitWith($tree, $commit, ['other.txt' => "newer main\n"], $newerMain);
        $cases = [
            'older candidate of the Run' => [$this->declaredRun($older), 'REMOTE_VALIDATION_CANDIDATE_MISMATCH'],
            'head that merged newer main' => [$this->declaredRun($merged), 'REMOTE_VALIDATION_CANDIDATE_MISMATCH'],
            'other workflow' => [$this->declaredRun($commit, workflow: '.github/workflows/other.yml'), 'REMOTE_VALIDATION_WORKFLOW'],
            'other event' => [$this->declaredRun($commit, event: 'workflow_dispatch'), 'REMOTE_VALIDATION_WORKFLOW'],
            'other repository' => [$this->declaredRun($commit, repository: 'mallory/widget'), 'REMOTE_VALIDATION_REPOSITORY'],
            'covered job missing' => [$this->declaredRun($commit, jobs: [['name' => 'lint'] + self::testsJob($commit)]), 'covered job "tests"'],
            'covered job skipped' => [$this->declaredRun($commit, jobs: [self::testsJob($commit, 'skipped')]), 'conclusion skipped'],
            'covered job cancelled' => [$this->declaredRun($commit, jobs: [self::testsJob($commit, 'cancelled')]), 'conclusion cancelled'],
            'covered step missing' => [$this->declaredRun($commit, jobs: [self::testsJob($commit, steps: [['name' => 'Lint', 'conclusion' => 'success']])]), 'covered step "Run tests" is not in job "tests"'],
            'covered step skipped' => [$this->declaredRun($commit, jobs: [self::testsJob($commit, steps: [['name' => 'Run tests', 'conclusion' => 'skipped']])]), 'concluded skipped'],
            'job on another commit' => [$this->declaredRun($commit, jobs: [self::testsJob($older)]), 'REMOTE_VALIDATION_JOB_COMMIT'],
            'in progress' => [$this->declaredRun($commit, status: 'in_progress', conclusion: ''), 'REMOTE_VALIDATION_NOT_COMPLETED'],
            'queued' => [$this->declaredRun($commit, status: 'queued', conclusion: ''), 'REMOTE_VALIDATION_NOT_COMPLETED'],
        ];
        $before = LifecycleCellFixture::snapshotOf($this->fixture->root);
        foreach ($cases as $label => [$run, $expected]) {
            self::assertStringContainsString($expected, $this->refusal(fn () => $this->gateway()->acceptRemoteValidation('VER-1', 'verify', $run, null)), $label);
            self::assertSame($before, LifecycleCellFixture::snapshotOf($this->fixture->root), $label . ' wrote nothing');
        }
        self::assertStringContainsString('named human', $this->refusal(fn () => $this->gateway()->acceptRemoteValidation('VER-1', 'verify', $this->declaredRun($commit), 'standing:bot')), 'standing: actor');

        // Candidate drift after publication: the run is of the published candidate, the checkout holds another.
        file_put_contents($this->fixture->root . '/src/Foo.php', "<?php\nfinal class Foo { public function value(): int { return 2; } }\n");
        self::assertStringContainsString('CANDIDATE_MISMATCH', $this->refusal(fn () => $this->gateway()->acceptRemoteValidation('VER-1', 'verify', $this->declaredRun($commit), null)));
        file_put_contents($this->fixture->root . '/src/Foo.php', self::VALID);

        // CI unavailable: gh exits non-zero, so the pipeline command fails before anything is checked or written.
        $gh = $this->fixture->root . '/.agent-loop/failing-gh.php';
        file_put_contents($gh, "<?php\nfwrite(STDERR, 'HTTP 503');\nexit(1);\n");
        $before = LifecycleCellFixture::snapshotOf($this->fixture->root);
        [$exit, $result] = $this->pipeline(['remote-validation', 'VER-1', '--run', self::RUN_URL, '--format=json'], new GitHubActionsRunSource([PHP_BINARY, $gh]));
        self::assertSame(1, $exit);
        self::assertStringContainsString('REMOTE_VALIDATION_UNREADABLE', (string) ($result['message'] ?? ''));
        self::assertSame($before, LifecycleCellFixture::snapshotOf($this->fixture->root), 'an unavailable CI wrote nothing');

        self::assertSame('verify', $this->gateway()->projection('VER-1')->currentStageId);
        self::assertFileDoesNotExist($this->fixture->root . '/ran-locally.txt');
        [, $status] = $this->pipeline(['status', 'VER-1', '--format=json']);
        self::assertSame('host_work', $status['next_action_kind'] ?? null, 'the next action is still the publication');
    }

    /** #1724: a candidate that changes the trusted workflow cannot vouch for itself through it. */
    public function testACandidateThatEditsTheTrustedWorkflowIsRefused(): void
    {
        $base = $this->enterOptedIn(['.github/workflows/ci.yml']);
        $gateway = $this->gateway();
        $investigate = $gateway->prepareStage('VER-1', 'investigate');
        $this->fixture->submit($gateway, $investigate, StageOutcome::COMPLETED, $investigate->candidateRevision);
        file_put_contents($this->fixture->root . '/.github/workflows/ci.yml', self::WORKFLOW . "# skip the tests\n");
        ExecutionVerifyCandidateValidationTest::buildPolicyCandidate($this->fixture, $base, 'build', self::VALID, 'ctx:build-1');
        self::assertSame('review', ExecutionVerifyCandidateValidationTest::validate($this->fixture, 'pre-review-validation')->currentStageId);
        // A review PASS cites every changed candidate file, the workflow included.
        [$exit, $review] = $this->pipeline(['submit', 'VER-1', '--outcome', 'pass', '--summary', 'ok', '--artifact', 'src/Foo.php', '--artifact', '.github/workflows/ci.yml', '--context-id', 'ctx:review-1', '--format=json']);
        self::assertSame(0, $exit, json_encode($review, JSON_THROW_ON_ERROR));
        self::assertSame('verify', $this->gateway()->projection('VER-1')->currentStageId);
        $before = LifecycleCellFixture::snapshotOf($this->fixture->root);

        self::assertStringContainsString('REMOTE_VALIDATION_WORKFLOW_CHANGED', $this->refusal(fn () => $this->gateway()->acceptRemoteValidation('VER-1', 'verify', $this->declaredRun($this->candidateCommit()), null)));
        self::assertSame($before, LifecycleCellFixture::snapshotOf($this->fixture->root));
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function failedCoverage(): iterable
    {
        yield 'covered job and step failed' => ['failure', 'failure', 'job "tests" concluded failure; failed step: "Run tests"'];
        yield 'covered step failed in a job that continued' => ['success', 'failure', 'job "tests" concluded success; failed step: "Run tests"'];
        yield 'covered job failed at another step' => ['failure', 'skipped', 'job "tests" concluded failure; failed step: "Set up"'];
    }

    /** #1724: a trusted run of the exact candidate that failed a covered job or step is a verify failure, not a refusal. */
    #[DataProvider('failedCoverage')]
    public function testAFailedCoveredJobOrStepOnTheExactCandidateStopsVerifyAtAttention(string $jobConclusion, string $stepConclusion, string $named): void
    {
        $this->reachOptedInVerify();
        $commit = $this->candidateCommit();
        $steps = [['name' => 'Set up', 'conclusion' => $stepConclusion === 'skipped' ? 'failure' : 'success'], ['name' => 'Run tests', 'conclusion' => $stepConclusion]];
        $failed = $this->declaredRun($commit, conclusion: 'failure', jobs: [['name' => 'tests', 'head_sha' => $commit, 'status' => 'completed', 'conclusion' => $jobConclusion, 'steps' => $steps]]);

        $projection = $this->gateway()->acceptRemoteValidation('VER-1', 'verify', $failed, null);

        self::assertNotNull($projection->attention, 'the existing verify-failure route: a human decides');
        self::assertStringContainsString($named, $projection->attention->message);
        self::assertStringContainsString(self::RUN_URL, $projection->attention->message);
        self::assertSame([], glob($this->fixture->root . '/.agent-loop/runs/VER-1/remote-validation/*.json') ?: [], 'no pass is recorded');
        self::assertFileDoesNotExist($this->fixture->root . '/ran-locally.txt');
        [, $status] = $this->pipeline(['status', 'VER-1', '--format=json']);
        self::assertSame('decision_required', $status['next_action_kind'] ?? null);
        self::assertSame('denied', $status['commit_authority']['status'] ?? null, 'pending Attention: no publication authority');
    }

    /**
     * #1724: an opted-in Run stops at verify instead of running the acceptance list; only then may the host publish the
     * exact candidate. --local-verify keeps the local path.
     */
    public function testPipelineRunStopsAtVerifyForPublicationAndLocalVerifyRunsLocally(): void
    {
        $this->reachOptedInVerify();
        $candidate = $this->gateway()->projection('VER-1')->candidateRevision;
        [, $base, $tree] = explode(':', $candidate);

        [$exit, $run] = $this->pipeline(['run', 'VER-1', '--format=json']);

        self::assertSame(0, $exit, json_encode($run, JSON_THROW_ON_ERROR));
        self::assertFileDoesNotExist($this->fixture->root . '/ran-locally.txt', 'verify did not run the acceptance list locally');
        self::assertSame('verify', $run['current_stage'] ?? null);
        self::assertSame('host_work', $run['next_action_kind'] ?? null);
        self::assertStringContainsString('commit exactly the candidate tree ' . $tree . ' with the base ' . $base . ' as its only parent', (string) $run['next_action']);
        self::assertStringContainsString('agent-loop pipeline remote-validation VER-1 --run <github-actions-run-url>', (string) $run['next_action']);
        self::assertStringContainsString('agent-loop pipeline run VER-1 --local-verify', (string) $run['next_action']);
        self::assertStringNotContainsString('pull request', (string) $run['next_action'], 'a push starts the workflow too');
        $authority = $run['commit_authority'] ?? null;
        self::assertIsArray($authority);
        self::assertSame(['publish_candidate_only', 'remote_acceptance_publication', $base, $candidate], [$authority['status'], $authority['reason_code'], $authority['base_commit'], $authority['candidate_revision']]);
        self::assertStringContainsString('push that commit fast-forward (no force)', $authority['reason']);
        self::assertStringContainsString('grants no other commit, push, pull request, merge, approval or repair', $authority['reason']);
        [, $status] = $this->pipeline(['status', 'VER-1', '--format=json']);
        self::assertSame($authority, $status['commit_authority'] ?? null);
        $host = new WorkflowPipelineCommand($this->fixture->root);
        $manifest = (new \voku\AgentLoop\Run\RunManifestProjector($this->fixture->root))->project('VER-1');
        $publication = $host->pendingPublication('VER-1', $manifest->runId);
        self::assertSame($status['next_action'], $publication['instruction'] ?? null);
        self::assertSame($authority['reason'], $publication['restriction'] ?? null);
        self::assertNull($host->pendingPublication('VER-1', 'unrelated-run'));
        self::assertSame($run['next_action'], $status['next_action'] ?? null);
        [, $all] = $this->pipeline(['status', '--all', '--format=json']);
        self::assertSame($authority, $all['pipelines'][0]['commit_authority'] ?? null, 'pipeline status --all reports the same value');

        // The workspace no longer holds the candidate: nothing to publish, the pipeline owns it again.
        file_put_contents($this->fixture->root . '/src/Foo.php', "<?php\nfinal class Foo {}\n");
        [, $drifted] = $this->pipeline(['status', 'VER-1', '--format=json']);
        self::assertSame('denied', $drifted['commit_authority']['status'] ?? null);
        file_put_contents($this->fixture->root . '/src/Foo.php', self::VALID);

        [$exit, $local] = $this->pipeline(['run', 'VER-1', '--local-verify', '--format=json']);
        self::assertSame(0, $exit, json_encode($local, JSON_THROW_ON_ERROR));
        self::assertFileExists($this->fixture->root . '/ran-locally.txt', '--local-verify ran the acceptance list here');
        self::assertTrue($local['complete'] ?? null);
        self::assertSame('unknown', $local['commit_authority']['status'] ?? null);
    }

    /** #1978: GitHub starts a pull_request run only for an open pull request; the host work says so when no push starts one. */
    public function testTheHostWorkNamesTheOpenPullRequestWhenOnlyPullRequestRunsCount(): void
    {
        $this->reachOptedInVerify(['events' => ['pull_request']] + self::coverage($this->command));
        [, $run] = $this->pipeline(['run', 'VER-1', '--format=json']);
        [, $status] = $this->pipeline(['status', 'VER-1', '--format=json']);

        self::assertSame('host_work', $run['next_action_kind'] ?? null);
        self::assertStringContainsString('make sure a pull request is open for it (the workflow starts only for an open one; open one only where the project or the developer allows it), and wait until', (string) $run['next_action']);
        self::assertStringContainsString('If CI is unavailable or you may not open the pull request, run agent-loop pipeline run VER-1 --local-verify instead.', (string) $run['next_action']);
        self::assertSame($run['next_action'], $status['next_action'] ?? null);
        self::assertStringContainsString('grants no other commit, push, pull request, merge', (string) ($status['commit_authority']['reason'] ?? ''));
    }

    /** #1724: submit --auto-verify does not run an opted-in verify either. */
    public function testSubmitAutoVerifyStopsAtVerifyForPublication(): void
    {
        $base = $this->enterOptedIn();
        ExecutionVerifyCandidateValidationTest::reachPolicyPreReview($this->fixture, $base, self::VALID);
        self::assertSame('review', ExecutionVerifyCandidateValidationTest::validate($this->fixture, 'pre-review-validation')->currentStageId);

        [$exit, $result] = $this->pipeline(['submit', 'VER-1', '--outcome', 'pass', '--summary', 'ok', '--artifact', 'src/Foo.php', '--context-id', 'ctx:review-1', '--auto-verify', '--format=json']);

        self::assertSame(0, $exit, json_encode($result, JSON_THROW_ON_ERROR));
        self::assertSame('verify', $result['current_stage'] ?? null);
        self::assertSame('host_work', $result['next_action_kind'] ?? null);
        self::assertSame('publish_candidate_only', $result['commit_authority']['status'] ?? null);
        self::assertFileDoesNotExist($this->fixture->root . '/ran-locally.txt');
    }

    /** #1724: without the opt-in nothing changes: --by stays mandatory, verify runs locally, commits stay denied. */
    public function testAnUnoptedPlanStillNeedsANamedHumanAndVerifiesLocally(): void
    {
        $this->reachAttestedPreReview();
        $run = $this->remoteRun($this->candidateCommit());
        $this->gateway()->acceptRemoteValidation('VER-1', 'pre-review-validation', $run, 'lars');
        $this->passReview();
        $before = LifecycleCellFixture::snapshotOf($this->fixture->root);

        [$exit, $result] = $this->pipeline(['remote-validation', 'VER-1', '--run', self::RUN_URL, '--format=json'], $this->source($run));
        self::assertSame(1, $exit);
        self::assertSame('pipeline remote-validation requires --run <github-actions-run-url> and --by <named-human>; --by can be left out only at verify of a plan whose base declares contract.validation.remote_acceptance for exactly its acceptance commands.', $result['message'] ?? null);
        self::assertStringContainsString('named human (--by)', $this->refusal(fn () => $this->gateway()->acceptRemoteValidation('VER-1', 'verify', $run, null)));
        self::assertSame($before, LifecycleCellFixture::snapshotOf($this->fixture->root));
        [, $status] = $this->pipeline(['status', 'VER-1', '--format=json']);
        self::assertSame('denied', $status['commit_authority']['status'] ?? null);
        self::assertSame('command_template', $status['next_action_kind'] ?? null);
    }

    /** #1724: an invalid declaration refuses the plan with a named error; enter writes no plan. */
    public function testAnInvalidRemoteAcceptanceDeclarationRefusesThePlan(): void
    {
        [$exits, $output] = $this->tryEnterOptedIn([], ['provider' => 'other_ci'] + self::coverage($this->command));

        self::assertSame([0, 0, 0], array_slice($exits, 0, 3), $output);
        self::assertNotSame(0, $exits[3], $output);
        self::assertStringContainsString('REMOTE_ACCEPTANCE_CONFIG', $output);
        self::assertStringContainsString('provider must be github_actions', $output);
        self::assertFileDoesNotExist((new ProjectLayout($this->fixture->root))->executionPlanPath('VER-1'));
    }

    /** @return iterable<string, array{list<string>}> the covered commands; %s stands for the Contract's only acceptance command */
    public static function otherCoverage(): iterable
    {
        yield 'another command' => [['composer ci']];
        yield 'the acceptance command and one more' => [['%s', 'composer ci']];
    }

    /**
     * #1974: a coverage of another acceptance list serves other Contracts of the project. This one verifies as without a
     * declaration: enter plans it, no CI run is taken without a named human, commits stay denied, and verify runs here.
     *
     * @param list<string> $covered
     */
    #[DataProvider('otherCoverage')]
    public function testACoverageOfAnotherAcceptanceListVerifiesTheCompleteListLocally(array $covered): void
    {
        $covers = [];
        foreach ($covered as $command) {
            $covers[$command === '%s' ? $this->command : $command] = ['tests' => ['Run tests']];
        }
        $base = $this->enterOptedIn([], ['covers' => $covers] + self::coverage($this->command));
        $this->assertVerifiesLocally($base);
    }

    /** #1974: a list that is covered only in part runs locally as a whole. */
    public function testAPartlyCoveredAcceptanceListVerifiesLocallyAsAWhole(): void
    {
        $covered = $this->command;
        $this->command = 'php -r ' . escapeshellarg("file_put_contents('second-ran-locally.txt', 'x');");
        $base = $this->enterOptedIn([], self::coverage($covered), acceptance: [$covered, $this->command]);
        $this->assertVerifiesLocally($base);
        self::assertFileExists($this->fixture->root . '/second-ran-locally.txt');
    }

    /**
     * #1974: a Contract that leaves the suite to external CI finishes after its own check and review. No CI provider is
     * asked and no commit is wanted, although the project also declares remote acceptance for that suite; every result
     * names the suite as not verified.
     */
    public function testATaskFinishesWithoutTheCheckItLeavesToExternalCi(): void
    {
        $external = ['composer ci' => '.github/workflows/ci.yml'];
        $base = $this->enterOptedIn([], self::coverage('composer ci'), externalCi: $external);
        $this->assertVerifiesLocally($base);
        $root = $this->fixture->root;
        $label = 'Left to external CI, not verified by agent-loop';

        $payloads = [];
        $arguments = ['finish', 'VER-1'];
        for ($step = 0; $step < 6; ++$step) {
            $payload = $this->finish($arguments);
            $payloads[] = $payload;
            if (($payload['complete'] ?? false) === true) {
                break;
            }
            $arguments = match (true) {
                str_contains($payload['next_action'], '--reviewed-report-sha256') => ['finish', 'VER-1', '--reviewed-report-sha256', $payload['review_presentation']['review_sha256'], '--by', 'agent'],
                str_contains($payload['next_action'], '--learning') => ['finish', 'VER-1', '--learning', 'no_durable_learning', '--by', 'agent', '--learning-reason', 'nothing new'],
                default => ['finish', 'VER-1'],
            };
        }

        $closing = $payloads[array_key_last($payloads)];
        self::assertTrue($closing['complete'] ?? null, json_encode($closing, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT));
        $check = [['command' => 'composer ci', 'ci_file' => '.github/workflows/ci.yml', 'verified_by_loop' => false]];
        $summary = $closing['review_presentation']['summary'];
        self::assertSame($check, $summary['external_ci']);
        self::assertSame(1, $summary['validation']['declared'], 'The external check is not counted.');
        self::assertSame(1, $summary['validation']['passed']);
        self::assertStringContainsString($label . ': composer ci', implode("\n", $summary['lines']));

        $report = new WorkflowReportCommand($root);
        $data = $report->buildReport('VER-1');
        self::assertSame($check, $data['external_ci']);
        self::assertSame([$this->command], array_column($data['validation'], 'command'));
        foreach (['text', 'html'] as $format) {
            ob_start();
            self::assertSame(0, $report->run(['VER-1', '--format', $format]));
            self::assertStringContainsString($label . ': composer ci (.github/workflows/ci.yml)', (string) ob_get_clean());
        }
        self::assertStringContainsString($label . ': composer ci (.github/workflows/ci.yml)', (new WorkflowHumanReviewCommand($root))->render('VER-1'));
    }

    /**
     * `finish` as a host runs it, with a `gh` on PATH that would leave a marker.
     *
     * @param list<string> $arguments
     * @return array<string, mixed>
     */
    private function finish(array $arguments): array
    {
        $root = $this->fixture->root;
        $bin = $root . '-gh';
        @mkdir($bin);
        file_put_contents($bin . '/gh', "#!/bin/sh\ntouch " . escapeshellarg($bin . '/called') . "\nexit 1\n");
        chmod($bin . '/gh', 0o755);
        try {
            $process = proc_open([PHP_BINARY, dirname(__DIR__) . '/bin/agent-loop', ...$arguments, '--format=json'], [1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, $root, ['PATH' => $bin . ':' . getenv('PATH')] + getenv());
            self::assertIsResource($process);
            $output = (string) stream_get_contents($pipes[1]);
            proc_close($process);
            self::assertFileDoesNotExist($bin . '/called', 'finish asks no CI provider');
        } finally {
            exec('rm -rf ' . escapeshellarg($bin));
        }
        $payload = json_decode($output, true);
        self::assertIsArray($payload, $output);

        return $payload;
    }

    private function assertVerifiesLocally(string $base): void
    {
        ExecutionVerifyCandidateValidationTest::reachPolicyVerify($this->fixture, $base, self::VALID);
        self::assertSame('verify', $this->gateway()->projection('VER-1')->currentStageId);
        $run = $this->declaredRun($this->candidateCommit());
        $refusal = $this->refusal(fn () => $this->gateway()->acceptRemoteValidation('VER-1', 'verify', $run, null));
        self::assertStringContainsString('named human (--by)', $refusal);
        self::assertStringContainsString('for exactly its acceptance commands', $refusal);
        [$exit, $result] = $this->pipeline(['remote-validation', 'VER-1', '--run', self::RUN_URL, '--format=json'], $this->source($run));
        self::assertSame(1, $exit);
        self::assertStringContainsString('--by can be left out only at verify of a plan whose base declares contract.validation.remote_acceptance for exactly its acceptance commands.', (string) ($result['message'] ?? ''));
        [, $status] = $this->pipeline(['status', 'VER-1', '--format=json']);
        self::assertSame('denied', $status['commit_authority']['status'] ?? null);

        self::assertFileDoesNotExist($this->fixture->root . '/ran-locally.txt');
        [$exit, $result] = $this->pipeline(['run', 'VER-1', '--format=json']);
        self::assertSame(0, $exit, json_encode($result, JSON_THROW_ON_ERROR));
        self::assertTrue($result['complete'] ?? null);
        self::assertFileExists($this->fixture->root . '/ran-locally.txt');
    }

    /**
     * Enters an opted-in Run and reaches verify with the candidate in place; returns the base commit.
     *
     * @param array<string, mixed>|null $coverage
     */
    private function reachOptedInVerify(?array $coverage = null): string
    {
        $base = $this->enterOptedIn([], $coverage);
        ExecutionVerifyCandidateValidationTest::reachPolicyVerify($this->fixture, $base, self::VALID);
        self::assertSame('verify', $this->gateway()->projection('VER-1')->currentStageId);

        return $base;
    }

    /**
     * @param list<string> $extraScope
     * @param array<string, mixed>|null $coverage
     * @param list<string>|null $acceptance
     * @param array<string, string> $externalCi
     */
    private function enterOptedIn(array $extraScope = [], ?array $coverage = null, bool $preReview = true, ?array $acceptance = null, array $externalCi = []): string
    {
        [$exits, $output, $base] = $this->tryEnterOptedIn($extraScope, $coverage, $preReview, $acceptance, $externalCi);
        self::assertSame([0, 0, 0, 0], $exits, $output);

        return $base;
    }

    /**
     * Commits the trusted workflow and `contract.validation.remote_acceptance`, then plans (with a pre-review list unless
     * `$preReview` is false), approves and enters VER-1 the way ExecutionVerifyCandidateValidationTest does, with
     * `$extraScope` added to the Contract scope.
     *
     * @param list<string> $extraScope
     * @param array<string, mixed>|null $coverage
     * @param list<string>|null $acceptance the acceptance commands; `$this->command` alone by default
     * @param array<string, string> $externalCi `contract.validation.external_ci`; not declared when empty
     * @return array{list<int>, string, string}
     */
    private function tryEnterOptedIn(array $extraScope = [], ?array $coverage = null, bool $preReview = true, ?array $acceptance = null, array $externalCi = []): array
    {
        $root = $this->fixture->root;
        mkdir($root . '/.github/workflows', 0o775, true);
        mkdir($root . '/.agent-loop/learning', 0o775, true);
        mkdir($root . '/src', 0o775, true);
        file_put_contents($root . '/.github/workflows/ci.yml', self::WORKFLOW);
        file_put_contents($root . '/.agent-loop/init.json', json_encode(['contract' => ['validation' => ['remote_acceptance' => $coverage ?? self::coverage($this->command)] + ($externalCi === [] ? [] : ['external_ci' => $externalCi])]], JSON_THROW_ON_ERROR) . "\n");
        file_put_contents($root . '/src/Foo.php', "<?php\nfinal class Foo {}\n");
        file_put_contents($root . '/.gitignore', "/.agent-loop/\n/vendor/\n");
        $this->fixture->git($root, 'init', '-q');
        $this->fixture->git($root, 'config', 'user.email', 'x@y.test');
        $this->fixture->git($root, 'config', 'user.name', 'X');
        $this->fixture->git($root, 'add', '.');
        $this->fixture->git($root, 'add', '-f', '.agent-loop/init.json');
        $this->fixture->git($root, 'commit', '-qm', 'base');
        $this->fixture->git($root, 'remote', 'add', 'origin', 'git@github.com:acme/widget.git');
        $base = $this->fixture->git($root, 'rev-parse', 'HEAD');

        ob_start();
        try {
            $exits = [
                (new WorkflowPlanCommand($root))->run([
                    'VER-1', '--by', 'planner', '--file', 'src/Foo.php', '--goal', 'Change Foo.',
                    ...array_merge(...array_map(static fn (string $command): array => ['--validation', $command], $acceptance ?? [$this->command])),
                    ...($preReview ? ['--pre-review-validation', 'php -l src/Foo.php'] : []), '--base-commit', $base,
                    ...array_merge(...array_map(static fn (string $path): array => ['--file', $path], $extraScope)),
                ]),
                (new WorkflowApproveCommand($root))->run(['VER-1', '--revision', '1', '--by', 'approver']),
                (new WorkflowExecutionProfileCommand($root))->run(['VER-1', '--profile', 'surgical', '--by', 'approver']),
                (new HostFrontDoorCommand($root))->run('enter', ['VER-1', '--format=json']),
            ];
        } finally {
            $output = (string) ob_get_clean();
        }

        return [$exits, $output, $base];
    }

    /** @return array{provider: string, workflow: string, events: list<string>, covers: array<string, array<string, list<string>>>} */
    private static function coverage(string $command): array
    {
        return ['provider' => 'github_actions', 'workflow' => '.github/workflows/ci.yml', 'events' => ['pull_request', 'push'], 'covers' => [$command => ['tests' => ['Run tests']]]];
    }

    /**
     * A run of the trusted workflow; by default its covered job and step passed on `$headSha`.
     *
     * @param list<array{name: string, head_sha: string, status: string, conclusion: string, steps: list<array{name: string, conclusion: string}>}>|null $jobs
     */
    private function declaredRun(
        string $headSha,
        string $status = 'completed',
        string $conclusion = 'success',
        string $workflow = '.github/workflows/ci.yml',
        string $event = 'pull_request',
        string $repository = 'acme/widget',
        ?array $jobs = null,
    ): RemoteValidationRun {
        $jobs ??= [['name' => 'tests', 'head_sha' => $headSha, 'status' => 'completed', 'conclusion' => 'success', 'steps' => [['name' => 'Set up', 'conclusion' => 'success'], ['name' => 'Run tests', 'conclusion' => 'success']]]];

        return new RemoteValidationRun(RemoteValidationRun::PROVIDER_GITHUB_ACTIONS, $repository, 123, 1, $headSha, $status, $conclusion, $workflow, $event, self::RUN_URL, $status === 'completed' ? $jobs : null);
    }

    /**
     * The covered job "tests" of a completed run; by default its step "Run tests" passed.
     *
     * @param list<array{name: string, conclusion: string}>|null $steps
     *
     * @return array{name: string, head_sha: string, status: string, conclusion: string, steps: list<array{name: string, conclusion: string}>}
     */
    private static function testsJob(string $headSha, string $conclusion = 'success', ?array $steps = null): array
    {
        return ['name' => 'tests', 'head_sha' => $headSha, 'status' => 'completed', 'conclusion' => $conclusion, 'steps' => $steps ?? [['name' => 'Run tests', 'conclusion' => 'success']]];
    }

    private function source(RemoteValidationRun $run): RemoteValidationRunSource
    {
        return new class ($run) implements RemoteValidationRunSource {
            public function __construct(private RemoteValidationRun $run)
            {
            }

            public function find(string $runUrl): RemoteValidationRun
            {
                return $this->run;
            }
        };
    }

    /**
     * @param list<string> $args
     * @return array{int, array<string, mixed>}
     */
    private function pipeline(array $args, ?RemoteValidationRunSource $source = null): array
    {
        $cwd = getcwd();
        chdir($this->fixture->root);
        ob_start();
        try {
            $exit = (new WorkflowPipelineCommand($this->fixture->root, $source))->run($args);
        } finally {
            $output = (string) ob_get_clean();
            if (is_string($cwd)) {
                chdir($cwd);
            }
        }
        $decoded = json_decode($output, true);
        self::assertIsArray($decoded, $output);

        /** @var array<string, mixed> $decoded */
        return [$exit, $decoded];
    }

    private function refusal(\Closure $call): string
    {
        $refusal = null;
        try {
            $call();
        } catch (RuntimeException $exception) {
            $refusal = $exception->getMessage();
        }
        self::assertNotNull($refusal, 'expected a refusal');

        return $refusal;
    }

    /**
     * A commit on `$parent` (and `$secondParent`) whose tree is `$tree` with `$files` written over it.
     *
     * @param array<string, string> $files
     */
    private function commitWith(string $tree, string $parent, array $files, ?string $secondParent = null): string
    {
        $index = sys_get_temp_dir() . '/agent-loop-remote-acceptance-index-' . bin2hex(random_bytes(4));
        $env = 'GIT_INDEX_FILE=' . escapeshellarg($index) . ' ';
        $commands = ['git read-tree ' . escapeshellarg($tree)];
        foreach ($files as $path => $content) {
            $blob = sys_get_temp_dir() . '/agent-loop-remote-acceptance-blob-' . bin2hex(random_bytes(4));
            file_put_contents($blob, $content);
            $commands[] = 'git update-index --add --cacheinfo 100644,"$(git hash-object -w ' . escapeshellarg($blob) . ')",' . escapeshellarg($path);
        }
        exec('cd ' . escapeshellarg($this->fixture->root) . ' && ' . implode(' && ', array_map(static fn (string $command): string => $env . $command, $commands)) . ' && ' . $env . 'git write-tree', $output, $exit);
        if (is_file($index)) {
            unlink($index);
        }
        self::assertSame(0, $exit, implode("\n", $output));
        $newTree = trim((string) end($output));

        return $secondParent === null
            ? $this->fixture->git($this->fixture->root, 'commit-tree', $newTree, '-p', $parent, '-m', 'other commit')
            : $this->fixture->git($this->fixture->root, 'commit-tree', $newTree, '-p', $parent, '-p', $secondParent, '-m', 'merge newer main');
    }

    /** A fake `gh` that records each call and answers the run and its jobs endpoints. */
    private function fakeGh(string $status): string
    {
        $script = $this->fixture->root . '/fake-gh.php';
        $run = var_export(['id' => 123, 'run_attempt' => 2, 'head_sha' => str_repeat('a', 40), 'status' => $status, 'conclusion' => $status === 'completed' ? 'success' : null, 'path' => '.github/workflows/ci.yml', 'event' => 'pull_request', 'html_url' => self::RUN_URL, 'repository' => ['full_name' => 'acme/widget']], true);
        $jobs = var_export(['total_count' => 1, 'jobs' => [['name' => 'tests', 'head_sha' => str_repeat('a', 40), 'status' => 'completed', 'conclusion' => 'success', 'steps' => [['name' => 'Run tests', 'conclusion' => 'success', 'number' => 1]]]]], true);
        file_put_contents($script, "<?php\nfile_put_contents(__DIR__ . '/gh-args.jsonl', json_encode(array_slice(\$argv, 1)) . \"\\n\", FILE_APPEND);\necho json_encode(str_contains(end(\$argv), '/jobs') ? " . $jobs . ' : ' . $run . ");\n");

        return $script;
    }

    /** @return list<mixed> */
    private function ghCalls(): array
    {
        return array_map(static fn (string $line): mixed => json_decode($line, true), file($this->fixture->root . '/gh-args.jsonl', FILE_IGNORE_NEW_LINES) ?: []);
    }

    private function gateway(): ExecutionGateway
    {
        return new ExecutionGateway($this->fixture->root);
    }

    private function base(): string
    {
        return explode(':', $this->gateway()->projection('VER-1')->candidateRevision)[1];
    }

    /** A CI commit that holds exactly the candidate tree on top of the governed base, as a pushed PR head would. */
    private function candidateCommit(): string
    {
        [, $base, $tree] = explode(':', $this->gateway()->projection('VER-1')->candidateRevision);

        return $this->fixture->git($this->fixture->root, 'commit-tree', $tree, '-p', $base, '-m', 'ci head');
    }

    private function remoteRun(string $headSha, string $status = 'completed', string $conclusion = 'success', string $repository = 'acme/widget'): RemoteValidationRun
    {
        return new RemoteValidationRun(RemoteValidationRun::PROVIDER_GITHUB_ACTIONS, $repository, 123, 1, $headSha, $status, $conclusion, '.github/workflows/ci.yml', 'pull_request', self::RUN_URL);
    }

    private function passReview(): void
    {
        $gateway = $this->gateway();
        $candidate = $gateway->projection('VER-1')->candidateRevision;
        $this->fixture->submit($gateway, $gateway->prepareStage('VER-1', 'review'), StageOutcome::PASS, $candidate, 'ctx:review');
        self::assertSame('verify', $gateway->projection('VER-1')->currentStageId);
    }
}
