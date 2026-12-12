<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\TestCase;
use RuntimeException;
use voku\AgentLoop\Execution\ExecutionEvidenceClaim;
use voku\AgentLoop\Execution\ExecutionEvidenceKind;
use voku\AgentLoop\Execution\ExecutionEvidenceStore;
use voku\AgentLoop\Execution\ExecutionGateway;
use voku\AgentLoop\Execution\ExecutionPlan;
use voku\AgentLoop\Execution\ExecutionProfileName;
use voku\AgentLoop\Execution\ExecutionRole;
use voku\AgentLoop\Execution\ExecutionStage;
use voku\AgentLoop\Execution\ExecutionStageKind;
use voku\AgentLoop\Execution\ExecutionStageResultAuthority;
use voku\AgentLoop\Execution\ExecutionState;
use voku\AgentLoop\Execution\ExecutionStateStore;
use voku\AgentLoop\Execution\StageOutcome;
use voku\AgentLoop\Execution\StageResult;
use voku\AgentLoop\Execution\ValidationReuseIdentity;
use voku\AgentLoop\Tests\Support\VerifyStageRunFixture;

/**
 * verify reuses a command that this Run's latest candidate validation passed in place on the same candidate, whole
 * tree and environment; in every other case it executes the command as before.
 */
final class ExecutionVerifyValidationReuseTest extends TestCase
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

    public function testVerifyReusesEveryCommandThePreReviewPassedOnTheSameTree(): void
    {
        $fixture = new VerifyStageRunFixture(inPlace: true);
        try {
            [$first, $second] = [$this->counter(), $this->counter()];
            $this->reachVerify($fixture, [$this->countingCommand($first), $this->countingCommand($second)]);

            $projection = (new ExecutionGateway($fixture->root))->runDeterministicStage('VER-1', 'verify', $fixture->root);

            self::assertTrue($projection->complete());
            self::assertSame(1, $this->executions($first));
            self::assertSame(1, $this->executions($second));
            $verify = $this->verifyResult($fixture);
            self::assertSame(StageOutcome::PASS, $verify->outcome);
            self::assertSame(
                [ExecutionEvidenceKind::REUSED_VALIDATION->value, ExecutionEvidenceKind::REUSED_VALIDATION->value],
                $this->kinds($fixture, $verify->validationReferences),
            );
            self::assertSame(2, substr_count($verify->summary, '[REUSED] '));
            self::assertStringContainsString('pre-review-validation attempt 1 passed it on this candidate', $verify->summary);
            self::assertCount(1, $verify->consistencyReferences, 'the agent-loop verify consistency check still runs');
            foreach ($verify->validationReferences as $reference) {
                $reused = $this->evidence($fixture, $reference);
                self::assertSame('verify', $reused['stage_id']);
                self::assertIsString($reused['source_reference']);
                self::assertStringStartsWith('reused:execution-evidence:sha256:', $reused['source_reference']);
                $receipt = $this->evidence($fixture, substr($reused['source_reference'], strlen('reused:')));
                self::assertSame(ExecutionEvidenceKind::VALIDATION_IDENTITY->value, $receipt['evidence_kind']);
                self::assertSame('pre-review-validation', $receipt['stage_id']);
                self::assertSame($verify->candidateRevision, $receipt['candidate_revision']);
            }
        } finally {
            $fixture->remove();
        }
    }

    public function testForeignUntrackedFileMakesVerifyExecute(): void
    {
        $fixture = new VerifyStageRunFixture(inPlace: true);
        try {
            $counter = $this->counter();
            $this->reachVerify($fixture, [$this->countingCommand($counter)]);
            file_put_contents($fixture->root . '/notes.txt', "not part of the candidate\n");

            self::assertTrue((new ExecutionGateway($fixture->root))->runDeterministicStage('VER-1', 'verify', $fixture->root)->complete());

            self::assertSame(2, $this->executions($counter));
            self::assertSame([ExecutionEvidenceKind::VALIDATION->value], $this->kinds($fixture, $this->verifyResult($fixture)->validationReferences));
        } finally {
            $fixture->remove();
        }
    }

    public function testExportedPreReviewValidationLeavesNothingToReuse(): void
    {
        $fixture = new VerifyStageRunFixture(inPlace: true);
        try {
            $counter = $this->counter();
            $fixture->reachPreReviewWith(self::VALID, [$this->countingCommand($counter)]);
            file_put_contents($fixture->root . '/notes.txt', "forces an exported validation\n");
            $gateway = new ExecutionGateway($fixture->root);
            self::assertSame('review', $gateway->runDeterministicStage('VER-1', 'pre-review-validation', $fixture->root)->currentStageId);
            unlink($fixture->root . '/notes.txt');
            $this->passReview($fixture);

            self::assertTrue($gateway->runDeterministicStage('VER-1', 'verify', $fixture->root)->complete());

            self::assertSame(2, $this->executions($counter));
            self::assertSame([ExecutionEvidenceKind::VALIDATION->value], $this->kinds($fixture, $this->verifyResult($fixture)->validationReferences));
        } finally {
            $fixture->remove();
        }
    }

    public function testCandidateWorktreeIsNeverReused(): void
    {
        $fixture = new VerifyStageRunFixture();
        try {
            $counter = $this->counter();
            $fixture->reachPreReviewWith(self::VALID, [$this->countingCommand($counter)]);
            $gateway = new ExecutionGateway($fixture->root);
            self::assertSame('review', $gateway->runDeterministicStage('VER-1', 'pre-review-validation', $fixture->workspace)->currentStageId);
            $this->passReview($fixture);

            self::assertTrue($gateway->runDeterministicStage('VER-1', 'verify', $fixture->workspace)->complete());

            self::assertSame(2, $this->executions($counter));
            self::assertSame([ExecutionEvidenceKind::VALIDATION->value], $this->kinds($fixture, $this->verifyResult($fixture)->validationReferences));
        } finally {
            $fixture->remove();
        }
    }

    public function testChangedInstalledDependenciesMakeVerifyExecute(): void
    {
        $fixture = new VerifyStageRunFixture(inPlace: true);
        try {
            $counter = $this->counter();
            $fixture->reachPreReviewWith(self::VALID, [$this->countingCommand($counter)]);
            mkdir($fixture->root . '/vendor/composer', 0o775, true);
            file_put_contents($fixture->root . '/vendor/composer/installed.json', "{\"packages\":[]}\n");
            $gateway = new ExecutionGateway($fixture->root);
            self::assertSame('review', $gateway->runDeterministicStage('VER-1', 'pre-review-validation', $fixture->root)->currentStageId);
            $this->passReview($fixture);
            file_put_contents($fixture->root . '/vendor/composer/installed.json', "{\"packages\":[{\"name\":\"demo/changed\"}]}\n");

            self::assertTrue($gateway->runDeterministicStage('VER-1', 'verify', $fixture->root)->complete());

            self::assertSame(2, $this->executions($counter));
            self::assertSame([ExecutionEvidenceKind::VALIDATION->value], $this->kinds($fixture, $this->verifyResult($fixture)->validationReferences));
        } finally {
            $fixture->remove();
        }
    }

    public function testMissingIdentityReceiptMakesVerifyExecute(): void
    {
        $fixture = new VerifyStageRunFixture(inPlace: true);
        try {
            $counter = $this->counter();
            $this->reachVerify($fixture, [$this->countingCommand($counter)]);
            $this->removeIdentityReceipts($fixture);

            self::assertTrue((new ExecutionGateway($fixture->root))->runDeterministicStage('VER-1', 'verify', $fixture->root)->complete());

            self::assertSame(2, $this->executions($counter));
            $verify = $this->verifyResult($fixture);
            self::assertSame([ExecutionEvidenceKind::VALIDATION->value], $this->kinds($fixture, $verify->validationReferences));
            self::assertStringContainsString('(executed; not reused: no matching identity receipt (MISSING_EVIDENCE))', $verify->summary);
        } finally {
            $fixture->remove();
        }
    }

    public function testUnreadableIdentityReceiptMakesVerifyExecute(): void
    {
        $fixture = new VerifyStageRunFixture(inPlace: true);
        try {
            $counter = $this->counter();
            $this->reachVerify($fixture, [$this->countingCommand($counter)]);
            foreach ($this->identityReceipts($fixture) as $path) {
                file_put_contents($path, '{ not json');
            }

            self::assertTrue((new ExecutionGateway($fixture->root))->runDeterministicStage('VER-1', 'verify', $fixture->root)->complete());

            self::assertSame(2, $this->executions($counter));
        } finally {
            $fixture->remove();
        }
    }

    public function testChangedTrackedStateRootFileMakesVerifyExecute(): void
    {
        $fixture = new VerifyStageRunFixture(inPlace: true);
        try {
            $counter = $this->counter();
            $fixture->reachPreReviewWith(self::VALID, [$this->countingCommand($counter)]);
            $this->boardWithOwnCard($fixture);
            file_put_contents($fixture->root . '/.agent-loop/todo/cards/VER-2.md', "- **Validation:** php -l src/Foo.php\n");
            $fixture->git($fixture->root, 'add', '-f', '.agent-loop/todo/cards/VER-2.md');
            $gateway = new ExecutionGateway($fixture->root);
            self::assertSame('review', $gateway->runDeterministicStage('VER-1', 'pre-review-validation', $fixture->root)->currentStageId);
            $this->passReview($fixture);
            // Another task edits a tracked board card that a declared command may read; the candidate is unchanged.
            file_put_contents($fixture->root . '/.agent-loop/todo/cards/VER-2.md', "- **Validation:** none\n");

            self::assertTrue($gateway->runDeterministicStage('VER-1', 'verify', $fixture->root)->complete());

            self::assertSame(2, $this->executions($counter));
            $verify = $this->verifyResult($fixture);
            self::assertSame([ExecutionEvidenceKind::VALIDATION->value], $this->kinds($fixture, $verify->validationReferences));
            self::assertStringContainsString('not reused: no matching identity receipt', $verify->summary);
        } finally {
            $fixture->remove();
        }
    }

    /** @return iterable<string, array{\Closure(VerifyStageRunFixture): void}> */
    public static function gitMetadataChanges(): iterable
    {
        yield 'a commit moves HEAD' => [static function (VerifyStageRunFixture $fixture): void {
            $fixture->git($fixture->root, 'commit', '-q', '--allow-empty', '-m', 'host commits between the stages');
        }];
        yield 'an index-only change' => [static function (VerifyStageRunFixture $fixture): void {
            $fixture->git($fixture->root, 'update-index', '--chmod=+x', 'prepare.php');
        }];
        yield 'a new ref' => [static function (VerifyStageRunFixture $fixture): void {
            $fixture->git($fixture->root, 'update-ref', 'refs/heads/elsewhere', 'HEAD');
        }];
    }

    /** @param \Closure(VerifyStageRunFixture): void $change */
    #[\PHPUnit\Framework\Attributes\DataProvider('gitMetadataChanges')]
    public function testChangedGitMetadataMakesVerifyExecute(\Closure $change): void
    {
        $fixture = new VerifyStageRunFixture(inPlace: true);
        try {
            $counter = $this->counter();
            $this->reachVerify($fixture, [$this->countingCommand($counter)]);
            // The whole-tree observation does not depend on Git metadata, but `git diff --exit-code` and similar do.
            $change($fixture);

            self::assertTrue((new ExecutionGateway($fixture->root))->runDeterministicStage('VER-1', 'verify', $fixture->root)->complete());

            self::assertSame(2, $this->executions($counter));
            $verify = $this->verifyResult($fixture);
            self::assertSame([ExecutionEvidenceKind::VALIDATION->value], $this->kinds($fixture, $verify->validationReferences));
            self::assertStringContainsString('not reused: no matching identity receipt', $verify->summary);
        } finally {
            $fixture->remove();
        }
    }

    /** @param \Closure(VerifyStageRunFixture): void $change */
    #[\PHPUnit\Framework\Attributes\DataProvider('gitMetadataChanges')]
    public function testChangedGitMetadataMakesVerifyExecuteADeclaredGitIndependentCommand(\Closure $change): void
    {
        $fixture = new VerifyStageRunFixture(inPlace: true);
        try {
            $counter = $this->counter();
            $command = $this->countingCommand($counter);
            $this->declareGitIndependentAtTheBase($fixture, $command);
            $this->reachVerify($fixture, [$command]);
            self::assertContains('git-independent:' . $command, $this->identitySources($fixture), 'the pre-review pass recorded the Git-independent receipt');
            $change($fixture);

            self::assertTrue((new ExecutionGateway($fixture->root))->runDeterministicStage('VER-1', 'verify', $fixture->root)->complete());

            self::assertSame(2, $this->executions($counter), 'verify keeps the strict Git binding for a declared command');
            $verify = $this->verifyResult($fixture);
            self::assertSame([ExecutionEvidenceKind::VALIDATION->value], $this->kinds($fixture, $verify->validationReferences));
            self::assertStringContainsString('not reused: no matching identity receipt', $verify->summary);
        } finally {
            $fixture->remove();
        }
    }

    public function testAcceptanceRefusesAGitIndependentReceiptAsVerifyValidationEvidence(): void
    {
        $fixture = new VerifyStageRunFixture(inPlace: true);
        try {
            $command = $this->countingCommand($this->counter());
            $this->declareGitIndependentAtTheBase($fixture, $command);
            $this->reachVerify($fixture, [$command]);
            $receipt = null;
            foreach ($this->identityReceipts($fixture) as $path) {
                $data = json_decode((string) file_get_contents($path), true, 64, JSON_THROW_ON_ERROR);
                if (is_array($data) && ($data['source_reference'] ?? null) === 'git-independent:' . $command) {
                    $receipt = 'execution-evidence:sha256:' . basename($path, '.json');
                }
            }
            self::assertNotNull($receipt, 'the pre-review pass recorded the Git-independent receipt');
            $gateway = new ExecutionGateway($fixture->root);
            $verify = $gateway->prepareStage('VER-1', 'verify');

            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessageMatches('/MISSING_EVIDENCE|STALE_EVIDENCE|EVIDENCE_MISMATCH/');
            $gateway->submitStageResult(new StageResult(
                'submission:git-independent-verify',
                $verify->taskId,
                $verify->runId,
                $verify->contractRevision,
                $verify->executionPlanDigest,
                $verify->stageId,
                $verify->attempt,
                StageOutcome::PASS,
                $verify->candidateRevision,
                [],
                [$receipt],
                'cites the Git-independent receipt as validation',
            ));
        } finally {
            $fixture->remove();
        }
    }

    public function testGitIndependentIdentityLeavesOutHeadIndexAndRefsButBindsTheLocalConfiguration(): void
    {
        $workspace = sys_get_temp_dir() . '/agent-loop-reuse-identity-' . bin2hex(random_bytes(4));
        mkdir($workspace, 0o775, true);
        try {
            $identity = static fn (string $head, string $index, string $refs, string $config): ValidationReuseIdentity => new ValidationReuseIdentity(
                '.agent-loop',
                static fn (string $probe): string => match (true) {
                    str_contains($probe, 'command -v '), str_contains($probe, ' ls-files -z ') => '',
                    str_contains($probe, ' rev-parse --verify -q HEAD') => $head,
                    str_contains($probe, ' ls-files -s -z') => $index,
                    str_contains($probe, ' for-each-ref ') => $refs,
                    str_contains($probe, ' config --local --list -z') => $config,
                    default => 'v0',
                },
            );
            $base = $identity('h1', 'i1', 'r1', 'c1');
            $independent = $base->gitIndependentDigest($workspace, 'git-tree-v1:a:b', 'composer ci');
            self::assertNotNull($independent);
            self::assertNotSame($base->digest($workspace, 'git-tree-v1:a:b', 'composer ci'), $independent, 'a distinct schema');
            self::assertSame($independent, $identity('h2', 'i2', 'r2', 'c1')->gitIndependentDigest($workspace, 'git-tree-v1:a:b', 'composer ci'));
            self::assertNotSame(
                $base->digest($workspace, 'git-tree-v1:a:b', 'composer ci'),
                $identity('h2', 'i1', 'r1', 'c1')->digest($workspace, 'git-tree-v1:a:b', 'composer ci'),
                'the ordinary identity still binds HEAD',
            );
            self::assertNotSame($independent, $identity('h1', 'i1', 'r1', 'c2')->gitIndependentDigest($workspace, 'git-tree-v1:a:b', 'composer ci'));
            self::assertNotSame($independent, $base->gitIndependentDigest($workspace, 'git-tree-v1:a:c', 'composer ci'));
            self::assertNotSame($independent, $base->gitIndependentDigest($workspace, 'git-tree-v1:a:b', 'composer test'));
        } finally {
            exec('rm -rf ' . escapeshellarg($workspace));
        }
    }

    public function testStateChangedDuringThePreReviewCommandRecordsNoReceipt(): void
    {
        $fixture = new VerifyStageRunFixture(inPlace: true);
        try {
            $counter = $this->counter();
            $card = '.agent-loop/todo/cards/VER-2.md';
            // The command itself changes a tracked board card while it runs, as a concurrent task could.
            $command = 'php -r ' . escapeshellarg(
                'file_put_contents(' . var_export($counter, true) . ', "x", FILE_APPEND);'
                . ' file_put_contents(' . var_export($card, true) . ', "- **Validation:** changed " . microtime(true) . "\\n");',
            );
            $fixture->reachPreReviewWith(self::VALID, [$command]);
            $this->boardWithOwnCard($fixture);
            file_put_contents($fixture->root . '/' . $card, "- **Validation:** php -l src/Foo.php\n");
            $fixture->git($fixture->root, 'add', '-f', $card);
            $gateway = new ExecutionGateway($fixture->root);
            self::assertSame('review', $gateway->runDeterministicStage('VER-1', 'pre-review-validation', $fixture->root)->currentStageId);
            foreach (glob($fixture->root . '/.agent-loop/runs/VER-1/execution-evidence/*.json') ?: [] as $path) {
                $data = json_decode((string) file_get_contents($path), true, 64, JSON_THROW_ON_ERROR);
                self::assertNotSame(ExecutionEvidenceKind::VALIDATION_IDENTITY->value, is_array($data) ? ($data['evidence_kind'] ?? null) : null, 'no receipt for an identity that changed during the command');
            }
            $this->passReview($fixture);

            self::assertTrue($gateway->runDeterministicStage('VER-1', 'verify', $fixture->root)->complete());

            self::assertSame(2, $this->executions($counter));
            self::assertSame([ExecutionEvidenceKind::VALIDATION->value], $this->kinds($fixture, $this->verifyResult($fixture)->validationReferences));
        } finally {
            $fixture->remove();
        }
    }

    public function testToolsAreResolvedFromTheWorkspace(): void
    {
        $workspace = sys_get_temp_dir() . '/agent-loop-reuse-resolve-' . bin2hex(random_bytes(4));
        mkdir($workspace, 0o775, true);
        try {
            $probes = [];
            $identity = new ValidationReuseIdentity('.agent-loop', static function (string $probe) use (&$probes): string {
                $probes[] = $probe;

                return str_contains($probe, 'command -v ') || str_contains($probe, ' ls-files ') ? '' : 'v0';
            });
            self::assertNotNull($identity->digest($workspace, 'git-tree-v1:a:b', 'composer ci'));

            $resolutions = array_values(array_filter($probes, static fn (string $probe): bool => str_contains($probe, 'command -v ')));
            self::assertCount(4, $resolutions, 'php, node, composer and npm');
            foreach ($resolutions as $probe) {
                self::assertStringStartsWith('cd ' . escapeshellarg($workspace) . ' && sh -c command -v ', $probe);
            }
        } finally {
            exec('rm -rf ' . escapeshellarg($workspace));
        }
    }

    public function testOnceOneCommandExecutesEveryLaterCommandExecutesToo(): void
    {
        $fixture = new VerifyStageRunFixture(inPlace: true);
        try {
            [$first, $second] = [$this->counter(), $this->counter()];
            $firstCommand = $this->countingCommand($first);
            $this->reachVerify($fixture, [$firstCommand, $this->countingCommand($second)]);
            foreach ($this->identityReceipts($fixture) as $path) {
                $data = json_decode((string) file_get_contents($path), true, 64, JSON_THROW_ON_ERROR);
                if (is_array($data) && ($data['source_reference'] ?? null) === $firstCommand) {
                    unlink($path);
                }
            }

            self::assertTrue((new ExecutionGateway($fixture->root))->runDeterministicStage('VER-1', 'verify', $fixture->root)->complete());

            self::assertSame(2, $this->executions($first));
            self::assertSame(2, $this->executions($second));
            self::assertSame(
                [ExecutionEvidenceKind::VALIDATION->value, ExecutionEvidenceKind::VALIDATION->value],
                $this->kinds($fixture, $this->verifyResult($fixture)->validationReferences),
            );
        } finally {
            $fixture->remove();
        }
    }

    public function testChangedScopeFileIsRefusedAndNeverReused(): void
    {
        $fixture = new VerifyStageRunFixture(inPlace: true);
        try {
            $counter = $this->counter();
            $this->reachVerify($fixture, [$this->countingCommand($counter)]);
            file_put_contents($fixture->root . '/src/Foo.php', "<?php\nfinal class Foo { public int \$y = 2; }\n");

            try {
                (new ExecutionGateway($fixture->root))->runDeterministicStage('VER-1', 'verify', $fixture->root);
                self::fail('A changed scope file must be refused before any command runs.');
            } catch (RuntimeException $exception) {
                self::assertStringContainsString('CANDIDATE_MISMATCH', $exception->getMessage());
            }
            self::assertSame(1, $this->executions($counter), 'the command was neither executed nor reused');
        } finally {
            $fixture->remove();
        }
    }

    public function testRepairedCandidateReusesOnlyItsOwnPassingValidation(): void
    {
        $fixture = new VerifyStageRunFixture(inPlace: true);
        try {
            $counter = $this->counter();
            $fixture->reachPreReviewWith("<?php\nthis is broken\n", ['php -l src/Foo.php', $this->countingCommand($counter)]);
            $gateway = new ExecutionGateway($fixture->root);
            self::assertSame('build', $gateway->runDeterministicStage('VER-1', 'pre-review-validation', $fixture->root)->currentStageId);
            self::assertSame(0, $this->executions($counter), 'the failed first command stops the run before the counter');

            file_put_contents($fixture->root . '/src/Foo.php', self::VALID);
            $candidate = $fixture->candidate();
            $build = $gateway->prepareStage('VER-1', 'build');
            $gateway->recordStageCandidate(new \voku\AgentLoop\Execution\StageCandidateObservation(
                $build->taskId,
                $build->runId,
                $build->contractRevision,
                $build->executionPlanDigest,
                $build->stageId,
                $build->attempt,
                $build->candidateRevision,
                $candidate,
            ));
            $fixture->submit($gateway, $build, StageOutcome::COMPLETED, $candidate, 'ctx:build');
            self::assertSame('review', $gateway->runDeterministicStage('VER-1', 'pre-review-validation', $fixture->root)->currentStageId);
            $this->passReview($fixture);

            self::assertTrue($gateway->runDeterministicStage('VER-1', 'verify', $fixture->root)->complete());

            self::assertSame(1, $this->executions($counter));
            $verify = $this->verifyResult($fixture);
            self::assertStringContainsString('pre-review-validation attempt 2 passed it on this candidate', $verify->summary);
            self::assertStringNotContainsString('attempt 1 passed', $verify->summary);
        } finally {
            $fixture->remove();
        }
    }

    public function testAcceptanceRefusesReusedEvidenceWithoutAMatchingIdentityReceipt(): void
    {
        $fixture = new VerifyStageRunFixture(inPlace: true);
        try {
            $command = $this->countingCommand($this->counter());
            $this->reachVerify($fixture, [$command]);
            $gateway = new ExecutionGateway($fixture->root);
            $verify = $gateway->prepareStage('VER-1', 'verify');
            $forgedIdentity = 'execution-evidence:sha256:' . str_repeat('a', 64);
            $forged = (new ExecutionEvidenceStore($fixture->root))->record(new ExecutionEvidenceClaim(
                $verify->taskId,
                $verify->runId,
                $verify->contractRevision,
                $verify->executionPlanDigest,
                $verify->stageId,
                $verify->attempt,
                $verify->candidateRevision,
                ExecutionEvidenceKind::REUSED_VALIDATION,
                'reused:' . $forgedIdentity,
                'sha256:' . hash('sha256', $command . "\0" . $forgedIdentity),
            ));

            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessageMatches('/MISSING_EVIDENCE|STALE_EVIDENCE/');
            $gateway->submitStageResult(new StageResult(
                'submission:forged-verify',
                $verify->taskId,
                $verify->runId,
                $verify->contractRevision,
                $verify->executionPlanDigest,
                $verify->stageId,
                $verify->attempt,
                StageOutcome::PASS,
                $verify->candidateRevision,
                [],
                [$forged],
                'forged reuse',
            ));
        } finally {
            $fixture->remove();
        }
    }

    public function testIdentityBindsCommandTreeDependenciesAndKnownToolchain(): void
    {
        $workspace = sys_get_temp_dir() . '/agent-loop-reuse-identity-' . bin2hex(random_bytes(4));
        mkdir($workspace . '/vendor/composer', 0o775, true);
        try {
            $identity = new ValidationReuseIdentity('.agent-loop', static fn (string $probe): string => str_contains($probe, 'command -v ') || str_contains($probe, ' ls-files ') ? '' : 'v0');
            $base = $identity->digest($workspace, 'git-tree-v1:a:b', 'composer ci');
            self::assertNotNull($base);
            self::assertSame($base, $identity->digest($workspace, 'git-tree-v1:a:b', 'composer ci'), 'the identity is deterministic');
            self::assertNotSame($base, $identity->digest($workspace, 'git-tree-v1:a:b', 'composer test'));
            self::assertNotSame($base, $identity->digest($workspace, 'git-tree-v1:a:c', 'composer ci'));
            file_put_contents($workspace . '/vendor/composer/installed.json', '{}');
            self::assertNotSame($base, $identity->digest($workspace, 'git-tree-v1:a:b', 'composer ci'), 'present differs from absent');

            $unknownToolchain = new ValidationReuseIdentity('.agent-loop', static fn (string $probe): string => str_contains($probe, 'command -v ') ? '/no/such/php' : '');
            self::assertNull($unknownToolchain->digest($workspace, 'git-tree-v1:a:b', 'composer ci'), 'an unresolvable toolchain is never reused');
            $noStateRoot = new ValidationReuseIdentity(null, static fn (string $probe): string => str_contains($probe, 'command -v ') ? '' : 'v0');
            self::assertNull($noStateRoot->digest($workspace, 'git-tree-v1:a:b', 'composer ci'), 'a state root outside the workspace leaves the identity unknown');
        } finally {
            exec('rm -rf ' . escapeshellarg($workspace));
        }
    }

    /**
     * #1724: the identity binds the canonical path of the workspace, so the same content in another checkout or
     * worktree never matches a receipt (a command may depend on its directory), while a symbolic link to the same
     * directory resolves to the same identity.
     */
    public function testIdentityBindsTheCanonicalWorkspacePath(): void
    {
        $first = sys_get_temp_dir() . '/agent-loop-reuse-path-a-' . bin2hex(random_bytes(4));
        $second = sys_get_temp_dir() . '/agent-loop-reuse-path-b-' . bin2hex(random_bytes(4));
        $link = sys_get_temp_dir() . '/agent-loop-reuse-path-link-' . bin2hex(random_bytes(4));
        mkdir($first, 0o775, true);
        mkdir($second, 0o775, true);
        symlink($first, $link);
        try {
            $identity = new ValidationReuseIdentity('.agent-loop', static fn (string $probe): string => str_contains($probe, 'command -v ') || str_contains($probe, ' ls-files ') ? '' : 'v0');
            $digest = $identity->digest($first, 'git-tree-v1:a:b', 'composer ci');
            self::assertNotNull($digest);
            self::assertNotSame($digest, $identity->digest($second, 'git-tree-v1:a:b', 'composer ci'), 'identical content in another directory');
            self::assertSame($digest, $identity->digest($link, 'git-tree-v1:a:b', 'composer ci'), 'a symbolic link to the same directory');
            self::assertNotSame(
                $identity->gitIndependentDigest($first, 'git-tree-v1:a:b', 'composer ci'),
                $identity->gitIndependentDigest($second, 'git-tree-v1:a:b', 'composer ci'),
                'the Git-independent identity binds the path too',
            );
            self::assertNull($identity->digest($first . '/missing', 'git-tree-v1:a:b', 'composer ci'), 'an unresolvable workspace has no identity');
        } finally {
            unlink($link);
            exec('rm -rf ' . escapeshellarg($first) . ' ' . escapeshellarg($second));
        }
    }

    /** @return iterable<string, array{string, string, string}> variable, the value pointing at the other repository (relative to it), the plain Git command it redirects */
    public static function inheritedGitLocations(): iterable
    {
        yield 'GIT_INDEX_FILE' => ['GIT_INDEX_FILE', '.git/index', 'ls-files -s'];
        yield 'GIT_DIR' => ['GIT_DIR', '.git', 'rev-parse HEAD'];
    }

    /**
     * #1728 review: a Git location variable inherited from a Git hook or an outer tool must not change what the identity
     * observes, as it does not change what a declared command (DeclaredValidationShell) observes; a real change to the
     * workspace's own repository still changes the identity. Each variable is checked on its own.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('inheritedGitLocations')]
    public function testInheritedGitLocationDoesNotChangeTheIdentity(string $variable, string $relativeValue, string $redirectedGit): void
    {
        $workspace = $this->repositoryWithFile('workspace', "a\n");
        $other = $this->repositoryWithFile('other', "b\n");
        $value = $other . '/' . $relativeValue;
        try {
            $identity = new ValidationReuseIdentity('.agent-loop');
            $clean = $identity->digest($workspace, 'git-tree-v1:a:b', 'composer ci');
            self::assertNotNull($clean);
            $plain = static fn (): string => (string) shell_exec('git -C ' . escapeshellarg($workspace) . ' ' . $redirectedGit . ' 2>/dev/null');
            self::assertNotSame($plain(), self::withEnvironment($variable, $value, $plain), $variable . ' redirects plain Git, so the check is not vacuous');

            self::assertSame($clean, self::withEnvironment($variable, $value, static fn (): ?string => $identity->digest($workspace, 'git-tree-v1:a:b', 'composer ci')), 'an inherited ' . $variable . ' does not change the identity');

            file_put_contents($workspace . '/f', "changed\n");
            exec('git -C ' . escapeshellarg($workspace) . ' add f');
            $changed = self::withEnvironment($variable, $value, static fn (): ?string => $identity->digest($workspace, 'git-tree-v1:a:b', 'composer ci'));
            self::assertNotSame($clean, $changed, 'a change to the workspace\'s own index still changes the identity');
        } finally {
            exec('rm -rf ' . escapeshellarg($workspace) . ' ' . escapeshellarg($other));
        }
        self::assertFalse(getenv($variable), $variable . ' is restored');
    }

    /**
     * Runs `$callback` with `$variable` set to `$value` in this process's environment, which child processes inherit, and
     * restores the earlier value afterwards, also when `$callback` fails.
     *
     * @param \Closure(): ?string $callback
     */
    private static function withEnvironment(string $variable, string $value, \Closure $callback): ?string
    {
        $previous = getenv($variable);
        putenv($variable . '=' . $value);
        try {
            return $callback();
        } finally {
            putenv($previous === false ? $variable : $variable . '=' . $previous);
        }
    }

    /** A new repository with one committed file `f`. */
    private function repositoryWithFile(string $name, string $content): string
    {
        $root = sys_get_temp_dir() . '/agent-loop-reuse-git-env-' . $name . '-' . bin2hex(random_bytes(4));
        mkdir($root, 0o775, true);
        file_put_contents($root . '/f', $content);
        $git = 'git -C ' . escapeshellarg($root) . ' -c user.email=x@y.test -c user.name=X ';
        exec('git init -q ' . escapeshellarg($root) . ' && ' . $git . 'add f && ' . $git . 'commit -qm ' . escapeshellarg($name), $output, $exit);
        self::assertSame(0, $exit, 'the ' . $name . ' repository was created');

        return $root;
    }

    /** Commits `.agent-loop/init.json` declaring `$command` Git-independent before the fixture's base commit. */
    private function declareGitIndependentAtTheBase(VerifyStageRunFixture $fixture, string $command): void
    {
        mkdir($fixture->root . '/.agent-loop', 0o775, true);
        file_put_contents(
            $fixture->root . '/.agent-loop/init.json',
            json_encode(['validation' => ['reuse' => ['git_independent_commands' => [$command]]]], JSON_THROW_ON_ERROR) . "\n",
        );
        $fixture->git($fixture->root, 'init', '-q');
        $fixture->git($fixture->root, 'config', 'user.email', 'x@y.test');
        $fixture->git($fixture->root, 'config', 'user.name', 'X');
        $fixture->git($fixture->root, 'add', '-f', '.agent-loop/init.json');
        $fixture->git($fixture->root, 'commit', '-qm', 'declare Git-independent validation');
    }

    /** @return list<string> */
    private function identitySources(VerifyStageRunFixture $fixture): array
    {
        $sources = [];
        foreach ($this->identityReceipts($fixture) as $path) {
            $data = json_decode((string) file_get_contents($path), true, 64, JSON_THROW_ON_ERROR);
            self::assertIsArray($data);
            self::assertIsString($data['source_reference']);
            $sources[] = $data['source_reference'];
        }

        return $sources;
    }

    public function testPolicyVerifyReusesOnlyTheExactCommandsPreReviewRanAndExecutesTheRest(): void
    {
        $fixture = new VerifyStageRunFixture(inPlace: true);
        try {
            [$shared, $acceptanceOnly] = [$this->counter(), $this->counter()];
            $base = ExecutionVerifyCandidateValidationTest::enterPolicyRun(
                $fixture,
                [$this->countingCommand($shared)],
                [$this->countingCommand($shared), $this->countingCommand($acceptanceOnly)],
            );
            ExecutionVerifyCandidateValidationTest::reachPolicyPreReview($fixture, $base, self::VALID);
            self::assertSame('review', ExecutionVerifyCandidateValidationTest::validate($fixture, 'pre-review-validation')->currentStageId);
            self::assertSame([1, 0], [$this->executions($shared), $this->executions($acceptanceOnly)], 'pre-review runs exactly its frozen list');
            ExecutionVerifyCandidateValidationTest::passPolicyReview($fixture, 'ctx:review-1');

            self::assertTrue(ExecutionVerifyCandidateValidationTest::validate($fixture, 'verify')->complete());

            self::assertSame([1, 1], [$this->executions($shared), $this->executions($acceptanceOnly)]);
            $verify = $this->verifyResult($fixture);
            self::assertSame(StageOutcome::PASS, $verify->outcome);
            self::assertSame(
                [ExecutionEvidenceKind::REUSED_VALIDATION->value, ExecutionEvidenceKind::VALIDATION->value],
                $this->kinds($fixture, $verify->validationReferences),
            );
        } finally {
            $fixture->remove();
        }
    }

    public function testPreReviewEvidenceNeverSatisfiesAnAcceptanceCommandItDidNotRun(): void
    {
        $fixture = new VerifyStageRunFixture(inPlace: true);
        try {
            [$fast, $full] = [$this->counter(), $this->counter()];
            $base = ExecutionVerifyCandidateValidationTest::enterPolicyRun($fixture, [$this->countingCommand($fast)], [$this->countingCommand($full)]);
            ExecutionVerifyCandidateValidationTest::reachPolicyVerify($fixture, $base, self::VALID);

            self::assertTrue(ExecutionVerifyCandidateValidationTest::validate($fixture, 'verify')->complete());

            self::assertSame([1, 1], [$this->executions($fast), $this->executions($full)]);
            $verify = $this->verifyResult($fixture);
            self::assertSame([ExecutionEvidenceKind::VALIDATION->value], $this->kinds($fixture, $verify->validationReferences));
            self::assertStringNotContainsString('[REUSED]', $verify->summary);
        } finally {
            $fixture->remove();
        }
    }

    public function testPolicyVerifyPassRequiresEvidenceForEveryFrozenAcceptanceCommandInOrder(): void
    {
        $root = sys_get_temp_dir() . '/agent-loop-1518-authority-' . bin2hex(random_bytes(5));
        mkdir($root, 0o775, true);
        try {
            [$plan, $state] = $this->policyVerifyContext();
            $consistency = $this->recordVerify($root, $plan, $state, ExecutionEvidenceKind::CONSISTENCY, 'agent-loop verify --task-id=TEST-1518');
            $first = $this->recordVerify($root, $plan, $state, ExecutionEvidenceKind::VALIDATION, 'composer test');
            $second = $this->recordVerify($root, $plan, $state, ExecutionEvidenceKind::VALIDATION, 'composer ci');
            $fast = $this->recordVerify($root, $plan, $state, ExecutionEvidenceKind::VALIDATION, 'composer ci:fast');
            $authority = new ExecutionStageResultAuthority($root);

            $authority->assertAcceptable($plan, $state, $plan->stage('verify'), $this->policyVerifyResult($plan, $state, StageOutcome::PASS, [$first, $second], [$consistency]));
            foreach ([[$first], [$second, $first], [$fast, $second], [$first, $second, $fast]] as $index => $references) {
                try {
                    $authority->assertAcceptable($plan, $state, $plan->stage('verify'), $this->policyVerifyResult($plan, $state, StageOutcome::PASS, $references, [$consistency]));
                    self::fail('case ' . $index . ' must be refused');
                } catch (RuntimeException $refused) {
                    self::assertStringContainsString('MISSING_EVIDENCE: verification requires current evidence for each frozen acceptance command in order', $refused->getMessage());
                }
            }
            // A failed verify is accepted only with the passing consistency receipt and the commands it ran in order.
            $authority->assertAcceptable($plan, $state, $plan->stage('verify'), $this->policyVerifyResult($plan, $state, StageOutcome::FAILED, [$first], [$consistency]));
            foreach ([[[$first], []], [[], [$consistency]], [[$second], [$consistency]]] as $index => [$references, $receipts]) {
                try {
                    $authority->assertAcceptable($plan, $state, $plan->stage('verify'), $this->policyVerifyResult($plan, $state, StageOutcome::FAILED, $references, $receipts));
                    self::fail('failed case ' . $index . ' must be refused');
                } catch (RuntimeException $refused) {
                    self::assertStringContainsString('MISSING_EVIDENCE: a failed verification needs a passing consistency receipt', $refused->getMessage());
                }
            }
        } finally {
            exec('rm -rf ' . escapeshellarg($root));
        }
    }

    /** @return array{ExecutionPlan, ExecutionState} */
    private function policyVerifyContext(): array
    {
        $plan = ExecutionPlan::resolve(
            new \voku\AgentLoop\Execution\ExecutionProfile(ExecutionProfileName::SURGICAL, [new ExecutionRole('builder', true, ['inspect', 'mutate', 'validate'])], [
                new ExecutionStage('build', ExecutionStageKind::AGENT, 'builder', true, [], [StageOutcome::COMPLETED->value => 'verify']),
                new ExecutionStage('verify', ExecutionStageKind::DETERMINISTIC, null, false, ['build'], [StageOutcome::PASS->value => null]),
            ]),
            'TEST-1518',
            'run:TEST-1518',
            1,
            ['path' => '.agent-loop/contracts/TEST-1518.json', 'sha256' => 'sha256:' . str_repeat('1', 64)],
            str_repeat('2', 40),
            '2026-12-06T00:00:00+00:00',
            validationPolicy: ['pre_review' => ['composer ci:fast'], 'acceptance' => ['composer test', 'composer ci']],
        );
        $state = new ExecutionState($plan->taskId, $plan->runId, $plan->contractRevision, $plan->digest(), 'verify', 1, (string) $plan->baseCommit, null, []);

        return [$plan, $state];
    }

    /** @return non-empty-string */
    private function recordVerify(string $root, ExecutionPlan $plan, ExecutionState $state, ExecutionEvidenceKind $kind, string $command): string
    {
        return (new ExecutionEvidenceStore($root))->record(new ExecutionEvidenceClaim(
            $plan->taskId,
            $plan->runId,
            $plan->contractRevision,
            $plan->digest(),
            'verify',
            1,
            $state->candidateRevision,
            $kind,
            $command,
            'sha256:' . hash('sha256', $command),
        ));
    }

    /**
     * @param list<non-empty-string> $validations
     * @param list<non-empty-string> $consistency
     */
    private function policyVerifyResult(ExecutionPlan $plan, ExecutionState $state, StageOutcome $outcome, array $validations, array $consistency): StageResult
    {
        return new StageResult(
            'submission:verify:' . bin2hex(random_bytes(4)),
            $plan->taskId,
            $plan->runId,
            $plan->contractRevision,
            $plan->digest(),
            'verify',
            1,
            $outcome,
            $state->candidateRevision,
            [],
            $validations,
            'Owner verification.',
            null,
            $consistency,
        );
    }

    /** @param list<string> $validation */
    private function reachVerify(VerifyStageRunFixture $fixture, array $validation): void
    {
        $fixture->reachPreReviewWith(self::VALID, $validation);
        self::assertSame('review', (new ExecutionGateway($fixture->root))->runDeterministicStage('VER-1', 'pre-review-validation', $fixture->root)->currentStageId);
        $this->passReview($fixture);
    }

    private function passReview(VerifyStageRunFixture $fixture): void
    {
        $gateway = new ExecutionGateway($fixture->root);
        $candidate = $gateway->projection('VER-1')->candidateRevision;
        $fixture->submit($gateway, $gateway->prepareStage('VER-1', 'review'), StageOutcome::PASS, $candidate, 'ctx:review');
        self::assertSame('verify', $gateway->projection('VER-1')->currentStageId);
    }

    private function verifyResult(VerifyStageRunFixture $fixture): StageResult
    {
        $state = (new ExecutionStateStore($fixture->root))->find('VER-1');
        self::assertNotNull($state);
        foreach (array_reverse($state->history) as $accepted) {
            if ($accepted->result->stageId === 'verify') {
                return $accepted->result;
            }
        }
        self::fail('No accepted verify result.');
    }

    /**
     * @param list<string> $references
     * @return list<string>
     */
    private function kinds(VerifyStageRunFixture $fixture, array $references): array
    {
        $kinds = [];
        foreach ($references as $reference) {
            $path = $fixture->root . '/.agent-loop/runs/VER-1/execution-evidence/' . substr($reference, strlen('execution-evidence:sha256:')) . '.json';
            $data = json_decode((string) file_get_contents($path), true, 64, JSON_THROW_ON_ERROR);
            self::assertIsArray($data);
            self::assertIsString($data['evidence_kind']);
            $kinds[] = $data['evidence_kind'];
        }

        return $kinds;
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

    /** @return list<string> */
    private function identityReceipts(VerifyStageRunFixture $fixture): array
    {
        $receipts = [];
        foreach (glob($fixture->root . '/.agent-loop/runs/VER-1/execution-evidence/*.json') ?: [] as $path) {
            $data = json_decode((string) file_get_contents($path), true, 64, JSON_THROW_ON_ERROR);
            if (is_array($data) && ($data['evidence_kind'] ?? null) === ExecutionEvidenceKind::VALIDATION_IDENTITY->value) {
                $receipts[] = $path;
            }
        }
        self::assertNotSame([], $receipts, 'the in-place pre-review pass recorded identity receipts');

        return $receipts;
    }

    private function removeIdentityReceipts(VerifyStageRunFixture $fixture): void
    {
        foreach ($this->identityReceipts($fixture) as $path) {
            unlink($path);
        }
    }

    private function counter(): string
    {
        $counter = sys_get_temp_dir() . '/agent-loop-reuse-counter-' . bin2hex(random_bytes(5));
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

    /**
     * Starts the board with VER-1's own active card: once a board exists, a task whose card is missing from it is
     * no longer wanted, and the gateway refuses to run its stages (#1483).
     */
    private function boardWithOwnCard(VerifyStageRunFixture $fixture): void
    {
        mkdir($fixture->root . '/.agent-loop/todo/cards', 0o775, true);
        file_put_contents(
            $fixture->root . '/.agent-loop/todo/cards/VER-1.md',
            "# VER-1: Reuse validation\n\n- **Ticket:** VER-1\n- **Lane:** DOING\n- **Status:** Selected\n",
        );
        $fixture->git($fixture->root, 'add', '-f', '.agent-loop/todo/cards/VER-1.md');
    }
}
