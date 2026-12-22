<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use voku\AgentLoop\Dispatcher;
use voku\AgentLoop\ProjectLayout;
use voku\AgentLoop\Run\RunVerificationReceiptStore;
use voku\AgentLoop\Workflow\HostFrontDoorCommand;
use PHPUnit\Framework\Attributes\Group;

/**
 * A stale verification receipt must converge instead of naming itself.
 *
 * Real `voku/agent-ui` dogfood (agent-loop#399) recorded exact-head evidence
 * for implementation A, amended the implementation to B, and then watched the
 * lifecycle project the correctly stale receipt while recommending the
 * read-only `workflow status` command, which can never change the fact it just
 * reported. Verification currentness is a Loop fact, so the convergence has to
 * come from Loop rather than from a consumer working around it.
 */
#[Group('slow')]
final class StaleVerificationConvergenceTest extends TestCase
{
    private const TASK = 'STALE-399';

    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/agent-loop-stale-verification-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/src', 0o775, true);
        $this->writeImplementation('Hello ');
        self::assertSame(0, $this->dispatch([
            'agent-loop', 'workflow', 'plan', self::TASK,
            '--by', 'lars',
            '--file', 'src/Greeter.php',
            '--goal', 'Keep verification evidence convergent after the implementation changes.',
            '--validation', 'php -l src/Greeter.php',
        ]));
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->root);
    }

    public function testAmendedImplementationConvergesThroughAFreshExactHeadReceipt(): void
    {
        $this->closeWithExactHeadEvidence();
        $receiptA = (new RunVerificationReceiptStore($this->root))->find(self::TASK);
        self::assertNotNull($receiptA);
        self::assertNotNull($receiptA->implementationSnapshot);
        $receiptABytes = file_get_contents($receiptA->path);

        // Implementation A -> B after finish closed the Run. A closed Run is
        // frozen (#1237): its receipt keeps describing A as recorded history,
        // and the lifecycle does not reopen it for B.
        $this->writeImplementation('Hello, ');

        self::assertSame('complete', $this->statusPayload()['manifest']['state'] ?? null);
        self::assertSame('none', $this->nextAction(), 'a closed Run is final; it is not reopened by a later edit');
        self::assertSame(
            $receiptA->implementationSnapshot,
            $this->reference('verification')['implementation_snapshot'] ?? null,
            'the closed Run reports the implementation it attested, never B',
        );

        // enter neither reopens the closed Session nor starts a superseding receipt.
        self::assertSame(0, $this->frontDoor('enter'));
        self::assertSame($receiptABytes, file_get_contents($receiptA->path), 'the closed receipt must stay untouched');
        $amendment = (string) ($this->reference('closure')['amendment_action'] ?? '');
        self::assertStringContainsString('agent-loop workflow plan ' . self::TASK, $amendment);
        self::assertStringContainsString('--supersede', $amendment);

        // The amendment is a new approved Contract revision, which gets a new Run.
        self::assertSame(0, $this->dispatch([
            'agent-loop', 'workflow', 'plan', self::TASK, '--supersede',
            '--by', 'lars',
            '--file', 'src/Greeter.php',
            '--goal', 'Keep verification evidence convergent after the implementation changes.',
            '--validation', 'php -l src/Greeter.php',
        ]), 'supersede plan');
        self::assertSame(0, $this->dispatch(['agent-loop', 'workflow', 'approve', self::TASK, '--revision', '2', '--by', 'lars']), 'approve revision 2');

        // Obeying the canonical action must reach a fresh exact-head receipt.
        self::assertSame(0, $this->obeyUntilComplete(), 'the canonical action must converge');

        $receiptB = (new RunVerificationReceiptStore($this->root))->find(self::TASK);
        self::assertNotNull($receiptB);
        self::assertNotSame($receiptA->runId, $receiptB->runId, 'an amendment gets a new Run');
        self::assertSame(2, $receiptB->contractRevision);
        self::assertNotSame(
            $receiptA->implementationSnapshot,
            $receiptB->implementationSnapshot,
            'a fresh receipt must describe the amended implementation',
        );
        self::assertSame([], $receiptB->supersedes, 'the new Run never reuses the old Run\'s evidence');
        self::assertSame('passed', $this->reference('verification')['state'] ?? null);
        self::assertSame('none', $this->nextAction());

        // The closed Run's receipt is preserved as history rather than rewritten.
        $archived = glob((new ProjectLayout($this->root))->runHistoryRoot(self::TASK) . '/*/verification.json') ?: [];
        self::assertCount(1, $archived);
        self::assertSame($receiptABytes, file_get_contents($archived[0]));
    }

    private function obeyUntilComplete(): int
    {
        $seen = [];
        for ($step = 0; $step < 6; ++$step) {
            $action = $this->nextAction();
            if ($action === 'none') {
                return 0;
            }
            self::assertArrayNotHasKey(
                $action,
                $seen,
                'obeying the canonical action repeated "' . $action . '" without changing the lifecycle',
            );
            $seen[$action] = true;
            if (str_contains($action, '--learning <')) {
                // A command template's placeholders are model-owned; filling
                // them is exactly what a host does when it obeys the action.
                $this->frontDoor('finish', [
                    '--learning', 'no_durable_learning',
                    '--learning-reason', 're-verifying the amended implementation',
                    '--by', 'lars',
                ]);
                continue;
            }
            if (str_contains($action, '--reviewed-report-sha256 ')) {
                $this->frontDoor('finish', ['--reviewed-report-sha256', $this->reviewSha256(), '--by', 'lars']);
                continue;
            }
            if (str_starts_with($action, 'perform the approved host-native implementation for ')) {
                // Implementation B is already in the workspace; the amendment only
                // had to approve it as a new revision.
                $this->frontDoor('finish');
                continue;
            }
            if (str_starts_with($action, 'agent-loop finish ')) {
                $this->frontDoor('finish');
                continue;
            }
            if (str_starts_with($action, 'agent-loop enter ')) {
                $this->frontDoor('enter');
                continue;
            }
            self::fail('unexpected canonical action for a stale verification receipt: ' . $action);
        }

        return 1;
    }

    private function closeWithExactHeadEvidence(): void
    {
        self::assertSame(0, $this->dispatch(['agent-loop', 'map', 'build', '--paths=src', '--backend=structural']), 'map build');
        self::assertSame(0, $this->dispatch(['agent-loop', 'workflow', 'approve', self::TASK, '--revision', '1', '--by', 'lars']), 'approve');
        self::assertSame(0, $this->frontDoor('enter'), 'enter');
        $this->writeImplementation('Hello ', '!');
        $this->frontDoor('finish');
        $this->frontDoor('finish', ['--reviewed-report-sha256', $this->reviewSha256(), '--by', 'lars']);
        $this->frontDoor('finish', ['--learning', 'no_durable_learning', '--learning-reason', 'none', '--by', 'lars']);
        self::assertSame('passed', $this->reference('verification')['state'] ?? null, 'exact-head close must persist a receipt');
    }

    private function writeImplementation(string $greeting, string $suffix = ''): void
    {
        file_put_contents(
            $this->root . '/src/Greeter.php',
            "<?php\n\ndeclare(strict_types=1);\n\nnamespace Consumer;\n\nfinal class Greeter\n{\n    public function greet(string \$name): string\n    {\n        return '" . $greeting . "' . \$name . '" . $suffix . "';\n    }\n}\n",
        );
    }

    /** @return array<string, mixed> */
    private function reference(string $name): array
    {
        $reference = $this->statusPayload()['manifest']['references'][$name] ?? null;
        self::assertIsArray($reference);

        return $reference;
    }

    private function nextAction(): string
    {
        $action = $this->statusPayload()['manifest']['next_action'] ?? null;
        self::assertIsString($action);

        return $action;
    }

    private function reviewSha256(): string
    {
        $sha = $this->reference('review')['source']['sha256'] ?? null;
        self::assertIsString($sha);

        return $sha;
    }

    /** @return array<string, mixed> */
    private function statusPayload(): array
    {
        ob_start();
        (new Dispatcher($this->root))->run(['agent-loop', 'workflow', 'status', self::TASK, '--details', '--format=json']);
        $output = (string) ob_get_clean();
        $decoded = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        return $decoded;
    }

    /** @param list<string> $rest */
    private function frontDoor(string $command, array $rest = []): int
    {
        if ($command === 'enter') {
            \voku\AgentLoop\Tests\Support\ManualProfileLifecycleFixture::beforeEnter($this->root, self::TASK);
        }
        $dispatcher = new Dispatcher($this->root);
        $runner = static function (array $args) use ($dispatcher): int {
            /** @var list<string> $argv */
            $argv = ['agent-loop', 'recall', ...array_values($args)];

            return $dispatcher->run($argv);
        };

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
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($directory);
    }
}
