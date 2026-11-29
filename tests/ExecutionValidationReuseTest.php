<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use voku\AgentLoop\Execution\ExecutionEvidenceClaim;
use voku\AgentLoop\Execution\ExecutionEvidenceKind;
use voku\AgentLoop\Execution\ExecutionEvidenceStore;
use voku\AgentLoop\Execution\ExecutionGateway;
use voku\AgentLoop\Execution\ExecutionPlanStore;
use voku\AgentLoop\Execution\ExecutionStateStore;
use voku\AgentLoop\Execution\StageOutcome;
use voku\AgentLoop\Execution\ValidationEnvironmentIdentity;
use voku\AgentLoop\ProjectLayout;
use voku\AgentLoop\Run\GovernedRunStore;
use voku\AgentLoop\Tests\Support\VerifyStageRunFixture;
use voku\AgentLoop\Workflow\ImplementationSnapshot;
use voku\AgentLoop\Workflow\TaskContractStore;
use voku\AgentLoop\Workflow\WorkflowPipelineCommand;
use voku\AgentLoop\Workflow\WorkflowValidationRunner;
use voku\AgentSession\SessionStore;
use voku\AgentSession\ValidationEvidenceStore;
use voku\AgentSession\ValidationStatus;

/**
 * GH-1135: within one governed Run a passing in-place PHP validation is reused only when every identity is equal.
 */
final class ExecutionValidationReuseTest extends TestCase
{
    private const string SOURCE = "<?php\nfinal class Foo { public const int X = 1; }\n";
    private const string RUN = 'run:REUSE-1:0000000000000001';
    private const string PLAN = 'sha256:1111111111111111111111111111111111111111111111111111111111111111';
    private const string CONTRACT = 'sha256:2222222222222222222222222222222222222222222222222222222222222222';
    private const string ENVIRONMENT = 'sha256:3333333333333333333333333333333333333333333333333333333333333333';
    private const string CANDIDATE = 'git-tree-v1:aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa:bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';
    private const string COMMAND = 'composer ci';

    private string $counterDirectory = '';
    private string $storeRoot = '';

    protected function setUp(): void
    {
        $this->counterDirectory = sys_get_temp_dir() . '/agent-loop-reuse-counter-' . bin2hex(random_bytes(5));
        mkdir($this->counterDirectory, 0o700);
        file_put_contents($this->counterDirectory . '/count.php', "<?php\nfile_put_contents(__DIR__ . '/count.log', \"x\", FILE_APPEND);\n");
        file_put_contents($this->counterDirectory . '/count.sh', 'printf x >> "$(dirname "$0")/count.log"' . "\n");
        $this->storeRoot = sys_get_temp_dir() . '/agent-loop-reuse-store-' . bin2hex(random_bytes(5));
        mkdir($this->storeRoot . '/.agent-loop', 0o775, true);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->counterDirectory) . ' ' . escapeshellarg($this->storeRoot));
    }

    public function testSecondValidationStageAndFinishReuseTheInPlacePassWithoutExecuting(): void
    {
        $fixture = $this->inPlaceFixture();
        try {
            $gateway = new ExecutionGateway($fixture->root);
            self::assertSame('review', $gateway->runDeterministicStage('VER-1', 'pre-review-validation')->currentStageId);
            self::assertSame(1, $this->executions());
            $source = $this->lastValidationReferences($fixture)[0];

            $candidate = $gateway->projection('VER-1')->candidateRevision;
            $fixture->submit($gateway, $gateway->prepareStage('VER-1', 'review'), StageOutcome::PASS, $candidate, 'ctx:review');
            self::assertTrue($gateway->runDeterministicStage('VER-1', 'verify')->complete());
            self::assertSame(1, $this->executions(), 'verify must reuse the identical pre-review pass.');

            $state = (new ExecutionStateStore($fixture->root))->find('VER-1');
            self::assertNotNull($state);
            $history = $state->history;
            $verify = end($history);
            self::assertNotFalse($verify);
            self::assertStringContainsString('[REUSED] ' . $this->command(), $verify->result->summary);
            self::assertStringContainsString('[validation] 0 executed, 1 reused', $verify->result->summary);
            $reused = $this->claim($fixture->root, $verify->result->validationReferences[0]);
            self::assertSame(ExecutionEvidenceKind::VALIDATION_REUSED, $reused['evidence_kind']);
            self::assertSame($source, $reused['reused_from']);

            $contract = (new TaskContractStore($fixture->root))->load('VER-1');
            $run = (new GovernedRunStore($fixture->root))->find('VER-1');
            self::assertNotNull($run);
            $sessionsRoot = (new ProjectLayout($fixture->root))->sessionsRoot();
            (new WorkflowValidationRunner($fixture->root))->run($contract, $run, (new SessionStore())->load($sessionsRoot, $run->sessionId));
            self::assertSame(1, $this->executions(), 'finish must reuse the identical pipeline pass.');

            $evidence = (new ValidationEvidenceStore())->select(
                (new SessionStore())->load($sessionsRoot, $run->sessionId),
                $contract->revision,
                ImplementationSnapshot::capture($fixture->root, $contract)->digest,
                $contract->validation,
            )->currentFor($this->command());
            self::assertNotNull($evidence);
            self::assertSame(ValidationStatus::PASSED, $evidence->status);
            self::assertStringContainsString($source, (string) $evidence->note);
            self::assertSame(['executed' => 1, 'reused' => 2], $gateway->validationCounts('VER-1'));
        } finally {
            $fixture->remove();
        }
    }

    public function testPipelineStatusReportsExecutedAndReusedValidations(): void
    {
        $fixture = $this->inPlaceFixture();
        try {
            $gateway = $this->reachVerify($fixture);
            self::assertTrue($gateway->runDeterministicStage('VER-1', 'verify')->complete());

            ob_start();
            try {
                $exit = (new WorkflowPipelineCommand($fixture->root))->run(['status', 'VER-1', '--format=json']);
            } finally {
                $json = (string) ob_get_clean();
            }
            self::assertSame(0, $exit, $json);
            $payload = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
            self::assertIsArray($payload);
            self::assertSame(['executed' => 1, 'reused' => 1], $payload['validation_counts']);

            ob_start();
            try {
                (new WorkflowPipelineCommand($fixture->root))->run(['status', 'VER-1']);
            } finally {
                $text = (string) ob_get_clean();
            }
            self::assertStringContainsString("Validation: 1 executed, 1 reused\n", $text);
        } finally {
            $fixture->remove();
        }
    }

    /**
     * A reused claim is validation evidence only while its source is a current, passing, in-place validation of the
     * same Run, plan and candidate.
     *
     * @param array{missing?: true, candidate?: string, exitCode?: int, runId?: string, workspaceMode?: string} $source
     */
    #[DataProvider('invalidReuseSourceProvider')]
    public function testReusedClaimWithInvalidSourceIsRefusedAsEvidence(array $source): void
    {
        $fixture = $this->inPlaceFixture();
        try {
            $gateway = $this->reachVerify($fixture);
            $plan = (new ExecutionPlanStore($fixture->root))->load('VER-1');
            $candidate = $gateway->projection('VER-1')->candidateRevision;
            $store = new ExecutionEvidenceStore($fixture->root);
            $claim = fn (string $stageId, ExecutionEvidenceKind $kind, string $runId, string $candidateRevision, int $exitCode, string $mode, ?string $reusedFrom): ExecutionEvidenceClaim => new ExecutionEvidenceClaim(
                'VER-1',
                $runId,
                $plan->contractRevision,
                $plan->digest(),
                $stageId,
                1,
                $candidateRevision,
                $kind,
                $this->command(),
                'sha256:' . hash('sha256', 'output'),
                self::CONTRACT,
                $exitCode,
                $mode,
                self::ENVIRONMENT,
                $kind === ExecutionEvidenceKind::VALIDATION ? true : null,
                $reusedFrom,
            );

            $validSource = $store->record($claim('pre-review-validation', ExecutionEvidenceKind::VALIDATION, $plan->runId, $candidate, 0, ExecutionEvidenceClaim::WORKSPACE_IN_PLACE, null));
            $valid = $store->record($claim('verify', ExecutionEvidenceKind::VALIDATION_REUSED, $plan->runId, $candidate, 0, ExecutionEvidenceClaim::WORKSPACE_IN_PLACE, $validSource));
            self::assertSame(ExecutionEvidenceKind::VALIDATION_REUSED, $store->assertCurrent($valid, ExecutionEvidenceKind::VALIDATION, $plan, 'verify', 1, $candidate)->kind);

            $sourceReference = isset($source['missing'])
                ? 'execution-evidence:sha256:' . str_repeat('e', 64)
                : $store->record($claim(
                    'pre-review-validation',
                    ExecutionEvidenceKind::VALIDATION,
                    $source['runId'] ?? $plan->runId,
                    $source['candidate'] ?? $candidate,
                    $source['exitCode'] ?? 0,
                    $source['workspaceMode'] ?? ExecutionEvidenceClaim::WORKSPACE_IN_PLACE,
                    null,
                ));
            $reused = $store->record($claim('verify', ExecutionEvidenceKind::VALIDATION_REUSED, $plan->runId, $candidate, 0, ExecutionEvidenceClaim::WORKSPACE_IN_PLACE, $sourceReference));

            $this->expectException(\RuntimeException::class);
            $this->expectExceptionMessage('STALE_EVIDENCE');
            $store->assertCurrent($reused, ExecutionEvidenceKind::VALIDATION, $plan, 'verify', 1, $candidate);
        } finally {
            $fixture->remove();
        }
    }

    /** @return iterable<string, array{array{missing?: true, candidate?: string, exitCode?: int, runId?: string, workspaceMode?: string}}> */
    public static function invalidReuseSourceProvider(): iterable
    {
        yield 'missing source' => [['missing' => true]];
        yield 'stale source (candidate changed)' => [['candidate' => self::CANDIDATE]];
        yield 'failing source' => [['exitCode' => 1]];
        yield 'source from another Run' => [['runId' => 'run:VER-1:ffffffffffffffff']];
        yield 'source validated an export' => [['workspaceMode' => ExecutionEvidenceClaim::WORKSPACE_EXPORT]];
    }

    public function testChangedInstalledDependenciesExecuteAgain(): void
    {
        $fixture = $this->inPlaceFixture();
        try {
            $gateway = $this->reachVerify($fixture);
            file_put_contents($fixture->root . '/vendor/composer/installed.json', '{"packages":[{"name":"changed/package"}]}');
            self::assertTrue($gateway->runDeterministicStage('VER-1', 'verify')->complete());
            self::assertSame(2, $this->executions());
            self::assertSame(['executed' => 2, 'reused' => 0], $gateway->validationCounts('VER-1'));
            $state = (new ExecutionStateStore($fixture->root))->find('VER-1');
            self::assertNotNull($state);
            $history = $state->history;
            $verify = end($history);
            self::assertNotFalse($verify);
            self::assertStringContainsString(
                '[validation] reuse skipped for ' . $this->command() . ': no earlier passing in-place validation of this Run has an equal identity',
                $verify->result->summary,
            );
        } finally {
            $fixture->remove();
        }
    }

    public function testUnreadableEnvironmentIdentityExecutesAgain(): void
    {
        $fixture = $this->inPlaceFixture();
        try {
            $gateway = $this->reachVerify($fixture);
            unlink($fixture->root . '/vendor/composer/installed.json');
            self::assertTrue($gateway->runDeterministicStage('VER-1', 'verify')->complete());
            self::assertSame(2, $this->executions());
        } finally {
            $fixture->remove();
        }
    }

    public function testCorruptSourceEvidenceExecutesInsteadOfFailing(): void
    {
        $fixture = $this->inPlaceFixture();
        try {
            $gateway = $this->reachVerify($fixture);
            $source = $this->lastValidationReferences($fixture, 'pre-review-validation')[0];
            file_put_contents($this->evidencePath($fixture->root, 'VER-1', $source), '{"corrupt":');
            self::assertTrue($gateway->runDeterministicStage('VER-1', 'verify')->complete());
            self::assertSame(2, $this->executions());
        } finally {
            $fixture->remove();
        }
    }

    public function testNonPhpCommandIsAlwaysExecuted(): void
    {
        self::assertTrue(ValidationEnvironmentIdentity::isPhpCommand('composer ci'));
        self::assertTrue(ValidationEnvironmentIdentity::isPhpCommand('php -l src/Foo.php'));
        self::assertTrue(ValidationEnvironmentIdentity::isPhpCommand('vendor/bin/phpunit --filter Foo'));
        foreach (['npm test', 'sh check.sh', 'composer ci && npm test', 'php -r "exit(0);"', 'vendor/bin/phpunit | tee log', 'make php'] as $command) {
            self::assertFalse(ValidationEnvironmentIdentity::isPhpCommand($command), $command);
        }


        $fixture = $this->inPlaceFixture('sh ' . $this->counterDirectory . '/count.sh');
        try {
            $this->reachVerify($fixture);
            self::assertTrue((new ExecutionGateway($fixture->root))->runDeterministicStage('VER-1', 'verify')->complete());
            self::assertSame(2, $this->executions(), 'a non-PHP command is executed by every validation stage.');
        } finally {
            $fixture->remove();
        }
    }

    public function testEqualIdentityFindsTheExecutedPass(): void
    {
        $reference = $this->recordSource();
        $found = $this->find();
        self::assertNotNull($found);
        self::assertSame($reference, $found->reference);
    }

    /**
     * Each identity that differs from the executed pass, or that the pass did not record, executes the command.
     *
     * @param array<string, mixed> $source
     * @param array<string, string> $probe
     */
    #[DataProvider('differingIdentityProvider')]
    public function testAnyDifferingOrUnknownIdentityExecutes(array $source, array $probe): void
    {
        $this->recordSource($source);
        self::assertNull($this->find(...$probe));
    }

    /** @return iterable<string, array{array<string, mixed>, array<string, string>}> */
    public static function differingIdentityProvider(): iterable
    {
        yield 'candidate tree' => [[], ['candidate' => 'git-tree-v1:aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa:cccccccccccccccccccccccccccccccccccccccc']];
        yield 'contract digest' => [[], ['contractDigest' => 'sha256:' . str_repeat('4', 64)]];
        yield 'unknown contract digest' => [['contractDigest' => null], []];
        yield 'execution plan digest' => [[], ['planDigest' => 'sha256:' . str_repeat('5', 64)]];
        yield 'run' => [[], ['runId' => 'run:REUSE-1:0000000000000002']];
        yield 'command' => [[], ['command' => 'composer ci --no-plugins']];
        yield 'exit status' => [['exitCode' => 1], []];
        yield 'unknown exit status' => [['exitCode' => null], []];
        yield 'workspace mode export' => [['workspaceMode' => ExecutionEvidenceClaim::WORKSPACE_EXPORT], []];
        yield 'unknown workspace mode' => [['workspaceMode' => null], []];
        yield 'environment' => [[], ['environmentDigest' => 'sha256:' . str_repeat('6', 64)]];
        yield 'unknown environment' => [['environmentDigest' => null], []];
        yield 'tree changed by the command' => [['treeUnchanged' => false], []];
        yield 'unknown tree observation' => [['treeUnchanged' => null], []];
    }

    /**
     * Every environment input is part of the identity, so a different binary, version, extension set, installed
     * dependency set or project root yields a different digest and the command executes.
     */
    #[DataProvider('environmentInputProvider')]
    public function testEachEnvironmentInputChangesTheIdentity(ValidationEnvironmentIdentity $changed): void
    {
        $base = new ValidationEnvironmentIdentity('/usr/bin/php8.3', '8.3.6', ['json', 'Core'], 'sha256:' . str_repeat('7', 64), '/srv/project');
        self::assertSame($base->digest(), (new ValidationEnvironmentIdentity('/usr/bin/php8.3', '8.3.6', ['core', 'json'], 'sha256:' . str_repeat('7', 64), '/srv/project'))->digest());
        self::assertNotSame($base->digest(), $changed->digest());

        $this->recordSource(['environmentDigest' => $base->digest()]);
        self::assertNotNull($this->find(environmentDigest: $base->digest()));
        self::assertNull($this->find(environmentDigest: $changed->digest()));
    }

    /** @return iterable<string, array{ValidationEnvironmentIdentity}> */
    public static function environmentInputProvider(): iterable
    {
        $installed = 'sha256:' . str_repeat('7', 64);
        yield 'PHP binary' => [new ValidationEnvironmentIdentity('/usr/local/bin/php', '8.3.6', ['core', 'json'], $installed, '/srv/project')];
        yield 'PHP version' => [new ValidationEnvironmentIdentity('/usr/bin/php8.3', '8.3.7', ['core', 'json'], $installed, '/srv/project')];
        yield 'PHP extensions' => [new ValidationEnvironmentIdentity('/usr/bin/php8.3', '8.3.6', ['core', 'json', 'xdebug'], $installed, '/srv/project')];
        yield 'installed.json digest' => [new ValidationEnvironmentIdentity('/usr/bin/php8.3', '8.3.6', ['core', 'json'], 'sha256:' . str_repeat('8', 64), '/srv/project')];
        yield 'project root' => [new ValidationEnvironmentIdentity('/usr/bin/php8.3', '8.3.6', ['core', 'json'], $installed, '/srv/other-worktree')];
    }

    public function testEnvironmentWithoutInstalledDependenciesHasNoIdentity(): void
    {
        self::assertNull(ValidationEnvironmentIdentity::observe($this->counterDirectory));
        mkdir($this->storeRoot . '/vendor/composer', 0o775, true);
        file_put_contents($this->storeRoot . '/vendor/composer/installed.json', '{"packages":[]}');
        $identity = ValidationEnvironmentIdentity::observe($this->storeRoot);
        self::assertNotNull($identity);
        self::assertSame(realpath($this->storeRoot), $identity->projectRoot);
    }

    public function testCorruptOrForeignEvidenceIsSkipped(): void
    {
        $reference = $this->recordSource();
        $path = $this->evidencePath($this->storeRoot, 'REUSE-1', $reference);
        $bytes = (string) file_get_contents($path);
        // A copy stored under another content address is foreign: it does not prove the reference it is filed as.
        $foreign = dirname($path) . '/' . str_repeat('9', 64) . '.json';
        file_put_contents($foreign, $bytes);
        file_put_contents($path, '{"corrupt":');
        self::assertNull($this->find());

        unlink($foreign);
        file_put_contents($path, str_replace('"exit_code": 0', '"exit_code": "0"', $bytes));
        self::assertNull($this->find());
    }

    public function testClaimsWithoutIdentityFieldsKeepTheirContentAddress(): void
    {
        $legacy = new ExecutionEvidenceClaim('REUSE-1', self::RUN, 1, self::PLAN, 'verify', 1, self::CANDIDATE, ExecutionEvidenceKind::VALIDATION, self::COMMAND, self::CONTRACT);
        self::assertSame([
            'task_id', 'run_id', 'contract_revision', 'execution_plan_digest', 'stage_id', 'attempt',
            'candidate_revision', 'evidence_kind', 'source_reference', 'source_digest',
        ], array_keys($legacy->toArray()));
    }

    private function inPlaceFixture(?string $command = null): VerifyStageRunFixture
    {
        $fixture = new VerifyStageRunFixture();
        $fixture->reachPreReviewWith(self::SOURCE, [$command ?? $this->command()]);
        // The owner checkout holds the accepted candidate in place, with its (ignored) installed dependencies.
        file_put_contents($fixture->root . '/src/Foo.php', self::SOURCE);
        mkdir($fixture->root . '/vendor/composer', 0o775, true);
        file_put_contents($fixture->root . '/vendor/composer/installed.json', '{"packages":[]}');

        return $fixture;
    }

    private function reachVerify(VerifyStageRunFixture $fixture): ExecutionGateway
    {
        $gateway = new ExecutionGateway($fixture->root);
        self::assertSame('review', $gateway->runDeterministicStage('VER-1', 'pre-review-validation')->currentStageId);
        $fixture->submit($gateway, $gateway->prepareStage('VER-1', 'review'), StageOutcome::PASS, $gateway->projection('VER-1')->candidateRevision, 'ctx:review');
        self::assertSame(1, $this->executions());

        return $gateway;
    }

    private function command(): string
    {
        return 'php ' . $this->counterDirectory . '/count.php';
    }

    private function executions(): int
    {
        $log = $this->counterDirectory . '/count.log';

        return is_file($log) ? strlen((string) file_get_contents($log)) : 0;
    }

    /** @return list<non-empty-string> */
    private function lastValidationReferences(VerifyStageRunFixture $fixture, ?string $stageId = null): array
    {
        $state = (new ExecutionStateStore($fixture->root))->find('VER-1');
        self::assertNotNull($state);
        foreach (array_reverse($state->history) as $entry) {
            if ($stageId === null || $entry->result->stageId === $stageId) {
                return $entry->result->validationReferences;
            }
        }
        self::fail('No stage result for ' . $stageId);
    }

    /** @return array{evidence_kind: ExecutionEvidenceKind, reused_from: mixed} */
    private function claim(string $root, string $reference): array
    {
        $data = json_decode((string) file_get_contents($this->evidencePath($root, 'VER-1', $reference)), true, 64, JSON_THROW_ON_ERROR);
        self::assertIsArray($data);

        return ['evidence_kind' => ExecutionEvidenceKind::from((string) $data['evidence_kind']), 'reused_from' => $data['reused_from'] ?? null];
    }

    private function evidencePath(string $root, string $taskId, string $reference): string
    {
        return (new ProjectLayout($root))->runChildFile($taskId, 'execution-evidence/' . substr($reference, strlen('execution-evidence:sha256:')) . '.json');
    }

    /** @param array<string, mixed> $overrides */
    private function recordSource(array $overrides = []): string
    {
        $field = static fn (string $name, mixed $default): mixed => array_key_exists($name, $overrides) ? $overrides[$name] : $default;
        $exitCode = $field('exitCode', 0);
        $contractDigest = $field('contractDigest', self::CONTRACT);
        $workspaceMode = $field('workspaceMode', ExecutionEvidenceClaim::WORKSPACE_IN_PLACE);
        $environmentDigest = $field('environmentDigest', self::ENVIRONMENT);
        $treeUnchanged = $field('treeUnchanged', true);

        return (new ExecutionEvidenceStore($this->storeRoot))->record(new ExecutionEvidenceClaim(
            'REUSE-1',
            self::RUN,
            1,
            self::PLAN,
            'pre-review-validation',
            1,
            self::CANDIDATE,
            ExecutionEvidenceKind::VALIDATION,
            self::COMMAND,
            'sha256:' . hash('sha256', 'output'),
            is_string($contractDigest) ? $contractDigest : null,
            is_int($exitCode) ? $exitCode : null,
            is_string($workspaceMode) ? $workspaceMode : null,
            is_string($environmentDigest) ? $environmentDigest : null,
            is_bool($treeUnchanged) ? $treeUnchanged : null,
        ));
    }

    private function find(
        string $runId = self::RUN,
        string $planDigest = self::PLAN,
        string $candidate = self::CANDIDATE,
        string $command = self::COMMAND,
        string $contractDigest = self::CONTRACT,
        string $environmentDigest = self::ENVIRONMENT,
    ): ?\voku\AgentLoop\Execution\ExecutionEvidenceRecord {
        return (new ExecutionEvidenceStore($this->storeRoot))->findReusableValidation(
            'REUSE-1',
            $runId,
            1,
            $planDigest,
            $candidate,
            $command,
            $contractDigest,
            $environmentDigest,
        );
    }
}
