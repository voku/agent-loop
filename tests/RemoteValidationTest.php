<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use voku\AgentLoop\Execution\ExecutionGateway;
use voku\AgentLoop\Execution\GitHubActionsRunSource;
use voku\AgentLoop\Execution\RemoteValidationRun;
use voku\AgentLoop\Execution\RemoteValidationRunSource;
use voku\AgentLoop\Execution\StageOutcome;
use voku\AgentLoop\Tests\Support\LifecycleCellFixture;
use voku\AgentLoop\Tests\Support\VerifyStageRunFixture;
use voku\AgentLoop\Workflow\WorkflowPipelineCommand;

/**
 * #1602: a host that cannot run the approved checks accepts a passed remote CI run instead of retiring the Run. Loop
 * binds the run to the exact candidate (passed, same repository, commit tree is the candidate); a named human attests
 * that the run covers the commands.
 */
#[Group('slow')]
final class RemoteValidationTest extends TestCase
{
    private const string VALID = "<?php\nfinal class Foo { public function value(): int { return 1; } }\n";

    private const string RUN_URL = 'https://github.com/acme/widget/actions/runs/123';

    private VerifyStageRunFixture $fixture;

    private string $command;

    protected function setUp(): void
    {
        $this->fixture = new VerifyStageRunFixture(inPlace: true);
        // The declared command would leave a marker if this host ran it: a remote pass must not run it locally.
        $this->command = 'php -r ' . escapeshellarg("file_put_contents('ran-locally.txt', 'x');");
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
        $record = json_decode((string) file_get_contents($attestations[0]), true, 64, JSON_THROW_ON_ERROR);
        self::assertIsArray($record);
        self::assertSame([$this->command], $record['commands']);
        self::assertSame('lars', $record['attested_by']);
        self::assertStringContainsString('did not observe which commands ran', $record['statement']);
    }

    public function testATamperedAttestationNoLongerCarriesFinish(): void
    {
        $run = $this->remoteRun($this->candidateCommit());
        $this->gateway()->acceptRemoteValidation('VER-1', 'pre-review-validation', $run, 'lars');
        $this->passReview();
        $this->gateway()->acceptRemoteValidation('VER-1', 'verify', $run, 'lars');
        foreach (glob($this->fixture->root . '/.agent-loop/runs/VER-1/remote-validation/*.json') ?: [] as $path) {
            file_put_contents($path, str_replace('"lars"', '"mallory"', (string) file_get_contents($path)));
        }

        self::assertIsString($this->gateway()->finishReusableValidation('VER-1', $this->command));
    }

    public function testEveryUnboundRunIsRefusedAndWritesNothing(): void
    {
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
        $run = $this->remoteRun($this->candidateCommit());
        $this->gateway()->acceptRemoteValidation('VER-1', 'pre-review-validation', $run, 'lars');

        $this->expectExceptionMessage('only to the deterministic verify or candidate-validation stage');
        $this->gateway()->acceptRemoteValidation('VER-1', 'review', $run, 'lars');
    }

    public function testThePipelineCommandAcceptsARemoteRunForTheCurrentStage(): void
    {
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
        $script = $this->fixture->root . '/fake-gh.php';
        file_put_contents($script, "<?php\nfile_put_contents(__DIR__ . '/gh-args.json', json_encode(array_slice(\$argv, 1)));\necho json_encode(['id' => 123, 'run_attempt' => 2, 'head_sha' => str_repeat('a', 40), 'status' => 'completed', 'conclusion' => 'success', 'path' => '.github/workflows/ci.yml', 'event' => 'pull_request', 'html_url' => 'https://github.com/acme/widget/actions/runs/123', 'repository' => ['full_name' => 'acme/widget']]);\n");

        $run = (new GitHubActionsRunSource([PHP_BINARY, $script]))->find(self::RUN_URL . '/attempts/2');

        self::assertSame(['api', '-H', 'Accept: application/vnd.github+json', 'repos/acme/widget/actions/runs/123/attempts/2'], json_decode((string) file_get_contents($this->fixture->root . '/gh-args.json'), true));
        self::assertSame('acme/widget', $run->repository);
        self::assertSame(2, $run->runAttempt);
        self::assertSame('.github/workflows/ci.yml', $run->workflowPath);
        $this->expectExceptionMessage('REMOTE_VALIDATION_URL');
        GitHubActionsRunSource::parseUrl('https://example.com/acme/widget/actions/runs/123');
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
