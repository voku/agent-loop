<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use voku\AgentLearning\RunLearningDecision;
use voku\AgentLearning\RunLearningDecisionStore;
use voku\AgentLoop\Dispatcher;
use voku\AgentLoop\ProjectLayout;
use voku\AgentLoop\Run\ClosedRunRecord;
use voku\AgentLoop\Run\GovernedRun;
use voku\AgentLoop\Run\GovernedRunStore;
use voku\AgentLoop\Run\RunManifestProjector;
use voku\AgentLoop\Run\RunRetirementStore;
use voku\AgentLoop\Run\RunVerificationReceiptStore;
use voku\AgentLoop\Workflow\HostFrontDoorCommand;
use voku\AgentLoop\Workflow\TaskContractStore;
use voku\AgentLoop\Workflow\WorkflowLearningRoot;
use voku\AgentLoop\Workflow\WorkflowRunPreparer;
use voku\AgentMap\Inspect\MapReadinessInspector;
use voku\AgentMap\MapArtifactPaths;
use voku\AgentSession\SessionStatus;
use voku\AgentSession\SessionStore;

/**
 * A Run that `finish` closed is frozen: its receipt and Learning decision are
 * final, so a later edit in the owner checkout does not reopen it. An amendment
 * goes through a new approved Contract revision, which gets a new Run (#1237).
 */
#[Group('slow')]
final class ClosedRunFreezeTest extends TestCase
{
    private const TASK = 'FREEZE-1237';

    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/agent-loop-closed-run-freeze-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/src', 0o775, true);
        $this->writeImplementation('Hello ');
        self::assertSame(0, $this->dispatch([
            'agent-loop', 'workflow', 'plan', self::TASK,
            '--by', 'lars',
            '--file', 'src/Greeter.php',
            '--goal', 'Freeze a closed Run against later edits.',
            '--validation', 'php -l src/Greeter.php',
        ]));
        $this->close();
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->root);
    }

    public function testAnInScopeEditAfterCloseLeavesTheClosedRunComplete(): void
    {
        $receipt = (new RunVerificationReceiptStore($this->root))->find(self::TASK);
        self::assertNotNull($receipt);
        self::assertNotNull(ClosedRunRecord::find($this->root, self::TASK), 'finish must leave a frozen Run');

        $this->writeImplementation('Hello, ');

        $manifest = $this->statusPayload()['manifest'];
        self::assertSame('complete', $manifest['state']);
        self::assertSame('none', $manifest['next_action']);
        self::assertSame('none', $manifest['next_action_kind']);
        self::assertSame('closed', $manifest['references']['closure']['state'] ?? null);
        self::assertSame($receipt->runId, $manifest['references']['closure']['run_id'] ?? null);
        self::assertSame('passed', $manifest['references']['verification']['state'] ?? null);
        self::assertSame(
            $receipt->implementationSnapshot,
            $manifest['references']['verification']['implementation_snapshot'] ?? null,
            'the frozen projection reports the recorded snapshot, not the edited workspace',
        );
        self::assertSame('decided', $manifest['references']['learning']['state'] ?? null);
    }

    public function testTheTextStatusOfAClosedRunNamesTheAmendmentAction(): void
    {
        $manifest = $this->statusPayload()['manifest'];
        $amendment = $manifest['references']['closure']['amendment_action'] ?? null;
        self::assertIsString($amendment);

        ob_start();
        $exit = (new Dispatcher($this->root))->run(['agent-loop', 'workflow', 'status', self::TASK]);
        $text = (string) ob_get_clean();

        self::assertSame(0, $exit, $text);
        self::assertStringContainsString("Amend (closed Run):\n  " . $amendment . "\n", $text);
    }

    public function testACorruptLearningDecisionOnAClosedRunIsReportedInsteadOfFailingTheProjection(): void
    {
        $run = $this->governedRun();
        $learningPath = (new RunLearningDecisionStore(WorkflowLearningRoot::forRun($this->root, $run)))->path($run->runId);
        file_put_contents($learningPath, '{');

        ob_start();
        $exit = (new Dispatcher($this->root))->run(['agent-loop', 'workflow', 'status', self::TASK, '--details', '--format=json']);
        $payload = json_decode((string) ob_get_clean(), true, 512, JSON_THROW_ON_ERROR);

        // The projection survives: a blocked task, exit 2 as for any blocked state, not a failed command (exit 1).
        self::assertSame(2, $exit, json_encode($payload, JSON_THROW_ON_ERROR));
        $manifest = $payload['manifest'];
        self::assertSame('blocked', $manifest['state']);
        self::assertSame('invalid', $manifest['references']['learning']['state'] ?? null);
        self::assertContains('learning.unreadable', array_column($manifest['disagreements'], 'code'));
        self::assertArrayNotHasKey('closure', $manifest['references']);
    }

    public function testAClosedRunIsProjectedWithoutInspectingTheWorkspace(): void
    {
        // An implementation snapshot refuses a symlinked scope, so any capture would fail.
        unlink($this->root . '/src/Greeter.php');
        file_put_contents($this->root . '/elsewhere.php', "<?php\n");
        symlink($this->root . '/elsewhere.php', $this->root . '/src/Greeter.php');

        $manifest = $this->statusPayload()['manifest'];
        self::assertSame('complete', $manifest['state']);
        self::assertSame('none', $manifest['next_action']);
        self::assertSame([], $manifest['disagreements']);
    }

    public function testEnterOnAClosedRunNeitherReopensItsSessionNorRecordsANewReceipt(): void
    {
        $receiptPath = (new RunVerificationReceiptStore($this->root))->path(self::TASK);
        $receiptBytes = file_get_contents($receiptPath);
        $run = $this->governedRun();
        $this->writeImplementation('Hello, ');

        [$exit, $payload] = $this->frontDoorJson('enter');

        self::assertSame(0, $exit);
        self::assertFalse($payload['mutation_ready']);
        self::assertSame('none', $payload['next_action']);
        $amendment = (string) ($payload['manifest']['references']['closure']['amendment_action'] ?? '');
        self::assertStringContainsString('agent-loop workflow plan ' . self::TASK, $amendment);
        self::assertStringContainsString('--supersede', $amendment);
        self::assertSame($receiptBytes, file_get_contents($receiptPath), 'enter must not start a superseding receipt');
        $session = (new SessionStore())->load((new ProjectLayout($this->root))->sessionsRoot(), $run->sessionId);
        self::assertSame(SessionStatus::DONE, $session->status, 'enter must not reopen the closed Session');
        self::assertSame($run->runId, $this->governedRun()->runId);
    }

    public function testPreparingAClosedRunRefusesAndNamesTheSupersedeRoute(): void
    {
        $contract = (new TaskContractStore($this->root))->load(self::TASK);
        $readiness = (new MapReadinessInspector())->inspect(
            MapArtifactPaths::forProject($this->root, (new ProjectLayout($this->root))->mapRoot()),
            false,
        );

        try {
            (new WorkflowRunPreparer($this->root))->prepare($contract, $readiness);
            self::fail('a closed Run must not be prepared again');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('agent-loop workflow plan ' . self::TASK, $exception->getMessage());
            self::assertStringContainsString('--supersede', $exception->getMessage());
        }

        $session = (new SessionStore())->load((new ProjectLayout($this->root))->sessionsRoot(), $this->governedRun()->sessionId);
        self::assertSame(SessionStatus::DONE, $session->status);
    }

    public function testWorkflowCloseOnAClosedRunIsAlreadyClosedWithoutInspectingTheWorkspace(): void
    {
        unlink($this->root . '/src/Greeter.php');
        file_put_contents($this->root . '/elsewhere.php', "<?php\n");
        symlink($this->root . '/elsewhere.php', $this->root . '/src/Greeter.php');

        ob_start();
        $exit = (new Dispatcher($this->root))->run(['agent-loop', 'workflow', 'close', self::TASK, '--status', 'done', '--format=json']);
        $payload = json_decode((string) ob_get_clean(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(0, $exit, json_encode($payload, JSON_THROW_ON_ERROR));
        self::assertIsArray($payload);
        self::assertSame('already_closed', $payload['status']);
        self::assertSame('none', $payload['next_action']);
    }

    /**
     * #1350 item 2: when the receipt still binds but the Learning decision no
     * longer does, the closed-Run check uses the projection's one read of the
     * decision. The persisted decision still binds, so a second read from the
     * store would project the Run as closed.
     */
    public function testTheClosedRunCheckUsesTheProjectionsLearningDecisionRead(): void
    {
        $run = $this->governedRun();
        $persisted = (new RunLearningDecisionStore(WorkflowLearningRoot::forRun($this->root, $run)))->find($run->runId);
        self::assertNotNull($persisted);
        $unbound = new RunLearningDecision(
            $persisted->runId,
            $persisted->decision,
            $persisted->decidedBy,
            $persisted->decidedAt,
            $persisted->reason,
            $persisted->findingIds,
            $persisted->followUpRef,
            $persisted->path,
            $persisted->contractRevision,
            'sha256:' . str_repeat('a', 64),
            $persisted->validationEvidenceSha256,
            $persisted->reviewEvidenceSha256,
        );
        $calls = 0;
        $finder = static function () use (&$calls, $unbound): RunLearningDecision {
            ++$calls;

            return $unbound;
        };

        $manifest = (new RunManifestProjector($this->root, $finder))->project(self::TASK);

        self::assertSame(1, $calls, 'the closed-Run check and the Learning reference share one read');
        self::assertArrayNotHasKey('closure', $manifest->references);
        self::assertNotSame('complete', $manifest->state);
        self::assertSame('stale', $manifest->references['learning']['state'] ?? null);
    }

    /** @return iterable<string, array{string}> */
    public static function unfrozenCases(): iterable
    {
        yield 'Contract digest changed after close' => ['contract_digest'];
        yield 'Contract revision changed after close' => ['contract_revision'];
        yield 'a newer Run exists' => ['newer_run'];
        yield 'Run retired' => ['retired'];
        yield 'Session reopened' => ['session_reopened'];
        yield 'receipt bound to another Run id' => ['receipt_run_id'];
        yield 'receipt bound to another revision' => ['receipt_revision'];
        yield 'receipt bound to another Contract digest' => ['receipt_digest'];
        yield 'receipt without implementation snapshot' => ['receipt_snapshot'];
        yield 'receipt not satisfied' => ['receipt_verdict'];
        yield 'Learning decision missing' => ['learning_missing'];
        yield 'Learning decision bound to another revision' => ['learning_revision'];
        yield 'Learning decision bound to another snapshot' => ['learning_snapshot'];
        yield 'Learning decision by a reserved standing actor' => ['learning_standing'];
    }

    #[DataProvider('unfrozenCases')]
    public function testAClosedRunWhoseRecordsNoLongerBindIsNotFrozen(string $case): void
    {
        self::assertNotNull(ClosedRunRecord::find($this->root, self::TASK));
        $this->unbind($case);
        $this->writeImplementation('Hello, ');

        self::assertNull(ClosedRunRecord::find($this->root, self::TASK), $case);
        $manifest = $this->statusPayload()['manifest'];
        self::assertArrayNotHasKey('closure', $manifest['references'], $case);
        if ($case === 'retired') {
            self::assertSame('retired', $manifest['state'], 'retirement keeps its own lifecycle answer');

            return;
        }
        self::assertNotSame('complete', $manifest['state'], $case . ': today\'s checks must apply');
        self::assertNotSame('none', $manifest['next_action'], $case);
    }

    private function unbind(string $case): void
    {
        $run = $this->governedRun();
        $receiptPath = (new RunVerificationReceiptStore($this->root))->path(self::TASK);
        $learningPath = (new RunLearningDecisionStore(WorkflowLearningRoot::forRun($this->root, $run)))->path($run->runId);
        $otherDigest = 'sha256:' . str_repeat('a', 64);
        match ($case) {
            'contract_digest' => file_put_contents(
                (new TaskContractStore($this->root))->load(self::TASK)->path,
                "\n",
                FILE_APPEND,
            ),
            'contract_revision' => self::assertSame(0, $this->dispatch($this->supersedePlan())),
            'newer_run' => $this->amend(),
            'retired' => $this->retire($run, $receiptPath),
            'session_reopened' => (new SessionStore())->reopen(
                (new SessionStore())->load((new ProjectLayout($this->root))->sessionsRoot(), $run->sessionId),
                'freeze fixture',
            ),
            'receipt_run_id' => $this->rewrite($receiptPath, ['run_id' => 'run:' . self::TASK . ':0000000000000000']),
            'receipt_revision' => $this->rewrite($receiptPath, ['contract_revision' => 7]),
            'receipt_digest' => $this->rewrite($receiptPath, ['contract_sha256' => $otherDigest]),
            'receipt_snapshot' => $this->rewrite($receiptPath, ['schema_version' => '1.0', 'implementation_snapshot' => null, 'supersedes' => null]),
            'receipt_verdict' => $this->rewrite($receiptPath, ['verdict' => 'unsatisfied']),
            'learning_missing' => unlink($learningPath),
            'learning_revision' => $this->rewrite($learningPath, ['contract_revision' => 7]),
            'learning_snapshot' => $this->rewrite($learningPath, ['implementation_snapshot' => $otherDigest]),
            'learning_standing' => $this->rewrite($learningPath, ['decided_by' => 'standing:fixture']),
            default => self::fail('unknown unbinding case: ' . $case),
        };
    }

    /**
     * The retirement owner refuses a Run with final verification evidence, so the
     * persisted retired state is reached with the receipt set aside for the write.
     */
    private function retire(GovernedRun $run, string $receiptPath): void
    {
        self::assertTrue(rename($receiptPath, $receiptPath . '.aside'));
        (new RunRetirementStore($this->root))->record($run, 'abandoned', 'freeze fixture', 'lars');
        self::assertTrue(rename($receiptPath . '.aside', $receiptPath));
    }

    /** @param array<string, mixed> $changes a null value removes the key */
    private function rewrite(string $path, array $changes): void
    {
        $data = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($data);
        foreach ($changes as $key => $value) {
            if ($value === null) {
                unset($data[$key]);
                continue;
            }
            $data[$key] = $value;
        }
        file_put_contents($path, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");
    }

    private function amend(): void
    {
        self::assertSame(0, $this->dispatch($this->supersedePlan()), 'supersede plan');
        self::assertSame(0, $this->dispatch(['agent-loop', 'workflow', 'approve', self::TASK, '--revision', '2', '--by', 'lars']), 'approve revision 2');
        $before = $this->governedRun()->runId;
        self::assertSame(0, $this->frontDoor('enter'), 'enter the amendment');
        self::assertNotSame($before, $this->governedRun()->runId, 'an amendment gets a new Run');
    }

    /** @return list<string> */
    private function supersedePlan(): array
    {
        return [
            'agent-loop', 'workflow', 'plan', self::TASK, '--supersede',
            '--by', 'lars',
            '--file', 'src/Greeter.php',
            '--goal', 'Amend the frozen Run through a new revision.',
            '--validation', 'php -l src/Greeter.php',
        ];
    }

    private function close(): void
    {
        self::assertSame(0, $this->dispatch(['agent-loop', 'map', 'build', '--paths=src', '--backend=structural']), 'map build');
        self::assertSame(0, $this->dispatch(['agent-loop', 'workflow', 'approve', self::TASK, '--revision', '1', '--by', 'lars']), 'approve');
        self::assertSame(0, $this->frontDoor('enter'), 'enter');
        $this->writeImplementation('Hello ', '!');
        $this->frontDoor('finish');
        $this->frontDoor('finish', ['--reviewed-report-sha256', $this->reviewSha256(), '--by', 'lars']);
        $this->frontDoor('finish', ['--learning', 'no_durable_learning', '--learning-reason', 'none', '--by', 'lars']);
        $manifest = $this->statusPayload()['manifest'];
        self::assertSame('complete', $manifest['state'], 'finish must close the Run');
    }

    private function governedRun(): GovernedRun
    {
        $run = (new GovernedRunStore($this->root))->find(self::TASK);
        self::assertNotNull($run);

        return $run;
    }

    private function writeImplementation(string $greeting, string $suffix = ''): void
    {
        file_put_contents(
            $this->root . '/src/Greeter.php',
            "<?php\n\ndeclare(strict_types=1);\n\nnamespace Consumer;\n\nfinal class Greeter\n{\n    public function greet(string \$name): string\n    {\n        return '" . $greeting . "' . \$name . '" . $suffix . "';\n    }\n}\n",
        );
    }

    private function reviewSha256(): string
    {
        $sha = $this->statusPayload()['manifest']['references']['review']['source']['sha256'] ?? null;
        self::assertIsString($sha);

        return $sha;
    }

    /** @return array<string, mixed> */
    private function statusPayload(): array
    {
        ob_start();
        (new Dispatcher($this->root))->run(['agent-loop', 'workflow', 'status', self::TASK, '--details', '--format=json']);
        $decoded = json_decode((string) ob_get_clean(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        return $decoded;
    }

    /**
     * @param list<string> $rest
     * @return array{0: int, 1: array<string, mixed>}
     */
    private function frontDoorJson(string $command, array $rest = []): array
    {
        ob_start();
        $exit = (new HostFrontDoorCommand($this->root))->run($command, [self::TASK, '--format=json', ...$rest]);
        $decoded = json_decode((string) ob_get_clean(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        return [$exit, $decoded];
    }

    /** @param list<string> $rest */
    private function frontDoor(string $command, array $rest = []): int
    {
        if ($command === 'enter') {
            \voku\AgentLoop\Tests\Support\ManualProfileLifecycleFixture::beforeEnter($this->root, self::TASK);
        }
        ob_start();
        $exit = (new HostFrontDoorCommand($this->root))->run($command, [self::TASK, ...$rest]);
        ob_end_clean();

        return $exit;
    }

    /** @param list<string> $argv */
    private function dispatch(array $argv): int
    {
        ob_start();
        $exit = (new Dispatcher($this->root))->run($argv);
        ob_end_clean();

        return $exit;
    }

    private function removeDirectory(string $directory): void
    {
        if (!is_dir($directory)) {
            return;
        }
        foreach (new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($directory, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        ) as $file) {
            $file->isDir() && !$file->isLink() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($directory);
    }
}
