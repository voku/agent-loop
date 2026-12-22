<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use voku\AgentLoop\Dispatcher;
use voku\AgentLoop\Workflow\HostFrontDoorCommand;
use voku\AgentLoop\Workflow\WorkflowReviewReportReader;
use PHPUnit\Framework\Attributes\Group;

/**
 * Obeying the canonical next action must make progress.
 *
 * A live host dogfood found the opposite: with existing PHP scope and no map
 * snapshot, approve refused deterministically while next_action kept naming
 * approve, so a host following the kernel's own instruction looped forever and
 * could only escape by reading prose or holding a private "map missing means
 * build the map" rule.
 */
#[Group('slow')]
final class CanonicalNextActionConvergenceTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/agent-loop-convergence-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/src', 0o775, true);
        file_put_contents(
            $this->root . '/src/Greeter.php',
            "<?php\n\ndeclare(strict_types=1);\n\nnamespace Consumer;\n\nfinal class Greeter\n{\n    public function greet(string \$name): string\n    {\n        return 'Hello ' . \$name;\n    }\n}\n",
        );
        $this->plannedContract();
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->root);
    }

    /**
     * The loop this class was created for is now removed at its source.
     *
     * Originally `next_action` named `workflow approve` while approve
     * deterministically refused for want of a Map snapshot, so obeying it
     * looped forever; #221 fixed the symptom by naming the Map repair instead.
     * Map readiness is deterministic preparation, so approval no longer
     * requires it at all and the canonical action is simply approve, which
     * succeeds.
     */
    public function testNextActionNamesApproveAndNoLongerAnyHostRunDiscovery(): void
    {
        $next = $this->nextAction();

        self::assertStringContainsString('workflow approve', $next);
        self::assertStringNotContainsString('map build', $next);
        self::assertStringNotContainsString('map refresh', $next);
    }

    public function testObeyingNextActionConvergesInsteadOfRepeatingTheSameAction(): void
    {
        $first = $this->nextAction();
        self::assertSame(0, $this->dispatchAction($first), 'the canonical action must be executable');

        $second = $this->nextAction();
        self::assertNotSame(
            $first,
            $second,
            'obeying next_action returned the same action again, so the host cannot make progress',
        );
    }

    public function testAStaleMapStillDoesNotAskTheHostToRepairDiscovery(): void
    {
        self::assertSame(0, $this->dispatch(['agent-loop', 'map', 'build', '--paths=src', '--backend=structural']));
        file_put_contents($this->root . '/src/Greeter.php', "\n// changed after the map was built\n", FILE_APPEND);

        $next = $this->nextAction();

        self::assertStringContainsString('workflow approve', $next);
        self::assertStringNotContainsString('map refresh', $next);
        self::assertSame(0, $this->dispatchAction($next), 'approval must not depend on Map freshness');
    }

    public function testAFailingValidationAsksForHostWorkInsteadOfRepeatingFinish(): void
    {
        $this->reachMutationReady();
        $this->breakDeclaredValidation();

        [$action, $kind] = $this->nextStep();

        self::assertSame('host_work', $kind, 'the required step is model work, not a command');
        self::assertStringNotContainsString('agent-loop', $action, 'a host action must not read as a command');
        self::assertStringContainsString('validation', $action);
    }

    public function testHostWorkAdvancesOnlyAfterTheHostReturnsThroughFinish(): void
    {
        $this->reachMutationReady();
        $this->breakDeclaredValidation();
        self::assertSame('host_work', $this->nextStep()[1]);

        // Editing the workspace is deliberately not workflow authority. The
        // host must return through finish before deterministic evidence can
        // advance the lifecycle.
        $this->repairDeclaredValidation();
        self::assertSame('host_work', $this->nextStep()[1]);
        self::assertNotSame(0, $this->frontDoor('finish'), 'finish should stop at the delegated review checkpoint');

        [$action, $kind] = $this->nextStep();
        self::assertSame('command_template', $kind);
        self::assertStringContainsString('--reviewed-report-sha256', $action);
    }

    public function testStandardPipelineFinishesBeforeRequestingReportAcknowledgement(): void
    {
        $this->enterStandardPipeline();

        self::assertSame('agent-loop pipeline status CONV-001 --format=json', $this->nextStep()[0]);
        $this->repairDeclaredValidation();

        ob_start();
        $exit = (new HostFrontDoorCommand($this->root))->run('finish', ['CONV-001', '--format=json']);
        $finish = json_decode((string) ob_get_clean(), true, 512, JSON_THROW_ON_ERROR);
        self::assertNotSame(0, $exit);
        self::assertSame('execution_review', $finish['manifest']['references']['verification']['gate'] ?? null);
        self::assertSame('unacknowledged', $finish['manifest']['references']['review']['state'] ?? null);
        self::assertSame('agent-loop pipeline status CONV-001 --format=json', $finish['next_action'] ?? null);
        self::assertSame(['agent-loop pipeline status CONV-001 --format=json', 'command'], $this->nextStep());
    }

    public function testInvalidReportDoesNotPreemptAnIncompleteStandardPipeline(): void
    {
        $this->enterStandardPipeline();

        $reportPath = (new WorkflowReviewReportReader($this->root))->absolutePath('CONV-001');
        if (!is_dir(dirname($reportPath))) {
            self::assertTrue(mkdir(dirname($reportPath), 0o775, true));
        }
        self::assertNotFalse(file_put_contents($reportPath, '{invalid report'));

        ob_start();
        $statusExit = $this->dispatchInRoot([
            'agent-loop',
            'workflow',
            'status',
            'CONV-001',
            '--details', '--format=json',
        ]);
        $statusOutput = (string) ob_get_clean();
        $status = json_decode($statusOutput, true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(2, $statusExit, $statusOutput);
        self::assertSame('review.report_invalid', $status['manifest']['disagreements'][0]['code'] ?? null);
        self::assertSame('invalid', $status['manifest']['references']['review']['state'] ?? null);
        self::assertSame('execution_review', $status['manifest']['references']['verification']['gate'] ?? null);
        self::assertStringContainsString(
            'incomplete at stage investigate',
            $status['manifest']['references']['verification']['reason'] ?? '',
        );
        self::assertSame(
            'agent-loop pipeline status CONV-001 --format=json',
            $status['manifest']['next_action'] ?? null,
        );
        self::assertSame('command', $status['manifest']['next_action_kind'] ?? null);

        ob_start();
        $finishExit = (new HostFrontDoorCommand($this->root))->run('finish', ['CONV-001', '--format=json']);
        $finish = json_decode((string) ob_get_clean(), true, 512, JSON_THROW_ON_ERROR);

        self::assertNotSame(0, $finishExit);
        self::assertSame('review.report_invalid', $finish['manifest']['disagreements'][0]['code'] ?? null);
        self::assertSame('agent-loop pipeline status CONV-001 --format=json', $finish['next_action'] ?? null);
        self::assertStringNotContainsString('--reviewed-report-sha256', $finish['next_action'] ?? '');
    }

    private function enterStandardPipeline(): void
    {
        exec('git -C ' . escapeshellarg($this->root) . ' init --quiet', $output, $exit);
        self::assertSame(0, $exit);
        exec('git -C ' . escapeshellarg($this->root) . ' config user.name fixture', $output, $exit);
        self::assertSame(0, $exit);
        exec('git -C ' . escapeshellarg($this->root) . ' config user.email fixture@example.invalid', $output, $exit);
        self::assertSame(0, $exit);
        exec('git -C ' . escapeshellarg($this->root) . ' add src/Greeter.php', $output, $exit);
        self::assertSame(0, $exit);
        exec('git -C ' . escapeshellarg($this->root) . ' commit --quiet -m fixture', $output, $exit);
        self::assertSame(0, $exit);

        self::assertSame(0, $this->dispatch(['agent-loop', 'map', 'build', '--paths=src', '--backend=structural']), 'map build');
        self::assertSame(0, $this->dispatch([
            'agent-loop',
            'workflow',
            'approve',
            'CONV-001',
            '--revision',
            '1',
            '--by',
            'lars',
        ]), 'approve');
        self::assertSame(0, $this->dispatch([
            'agent-loop',
            'workflow',
            'execution-profile',
            'CONV-001',
            '--profile',
            'standard',
            '--by',
            'lars',
        ]), 'execution profile');
        self::assertSame(0, $this->frontDoor('enter'), 'enter succeeds while exposing the pending pipeline as next action');
    }

    private function frontDoor(string $command): int
    {
        if ($command === 'enter') {
            \voku\AgentLoop\Tests\Support\ManualProfileLifecycleFixture::beforeEnter($this->root, 'CONV-001');
        }
        $dispatcher = new Dispatcher($this->root);
        $runner = static function (array $rest) use ($dispatcher): int {
            /** @var list<string> $argv */
            $argv = ['agent-loop', 'recall', ...array_values($rest)];

            return $dispatcher->run($argv);
        };

        ob_start();
        $exit = (new HostFrontDoorCommand($this->root))->run($command, ['CONV-001']);
        ob_end_clean();

        return $exit;
    }

    /** @return array{0: string, 1: string} */
    private function nextStep(): array
    {
        ob_start();
        $this->dispatchInRoot(['agent-loop', 'workflow', 'status', 'CONV-001', '--details', '--format=json']);
        $output = (string) ob_get_clean();
        $status = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($status);
        $action = $status['manifest']['next_action'] ?? null;
        self::assertIsString($action);
        // A manifest without the field is the old command-only contract, so it
        // reads as 'command' here. That keeps these tests failing on the
        // behaviour they describe rather than on the field's absence.
        $kind = $status['manifest']['next_action_kind'] ?? 'command';
        self::assertIsString($kind);

        return [$action, $kind];
    }

    private function reachMutationReady(): void
    {
        self::assertSame(0, $this->dispatch(['agent-loop', 'map', 'build', '--paths=src', '--backend=structural']), 'map build');
        self::assertSame(0, $this->dispatch(['agent-loop', 'workflow', 'approve', 'CONV-001', '--revision', '1', '--by', 'lars']), 'approve');
        // enter/finish are front-door commands wired in bin/agent-loop rather
        // than the Dispatcher, so the owner is invoked directly here. Its exit
        // code is 0 only once mutation is authorized, which these tests need.
        self::assertSame(0, $this->frontDoor('enter'), 'enter');
    }

    /**
     * Reproduce the observed loop: break the implementation, then run finish so
     * the declared obligation actually executes and records failed evidence.
     * That is the state where finish used to name itself forever.
     */
    private function breakDeclaredValidation(): void
    {
        file_put_contents($this->root . '/src/Greeter.php', "<?php\n\nthis is not valid php\n");
        self::assertNotSame(0, $this->frontDoor('finish'), 'finish must refuse on failing validation');
    }

    private function repairDeclaredValidation(): void
    {
        file_put_contents(
            $this->root . '/src/Greeter.php',
            "<?php\n\ndeclare(strict_types=1);\n\nnamespace Consumer;\n\nfinal class Greeter\n{\n    public function greet(string \$name): string\n    {\n        return 'Hello ' . \$name . '!';\n    }\n}\n",
        );
    }

    public function testAnOwnerRepairableDisagreementNamesTheRepairAndConverges(): void
    {
        $this->reachMutationReady();
        $this->invalidateReviewReport();

        [$action, $kind] = $this->nextStep();
        self::assertSame('command', $kind);
        self::assertStringContainsString('review blindspots', $action);

        self::assertSame(0, $this->dispatchAction($action), 'the named repair must be executable');
        self::assertNotSame([$action, $kind], $this->nextStep(), 'obeying the repair must change the state');
    }

    public function testADisagreementWithNoOwnerRepairAsksForHostWorkNotAnInspectionCommand(): void
    {
        $this->reachMutationReady();
        file_put_contents($this->root . '/.agent-loop/recall/CONV-001/meta.json', '{');

        [$action, $kind] = $this->nextStep();

        // `workflow manifest --format=json` is read-only, so naming it here can
        // never alter the state that produced the disagreement.
        self::assertSame('host_work', $kind);
        self::assertStringNotContainsString('workflow manifest', $action);
        self::assertStringContainsString('agent-recall-compiler', $action);
    }

    private function invalidateReviewReport(): void
    {
        $this->repairDeclaredValidation();
        $this->frontDoor('finish');
        foreach (glob($this->root . '/.agent-loop/recall/CONV-001/reviews/*.json') ?: [] as $report) {
            $decoded = json_decode((string) file_get_contents($report), true, 512, JSON_THROW_ON_ERROR);
            self::assertIsArray($decoded);
            $decoded['status'] = 'fail';
            file_put_contents($report, json_encode($decoded, JSON_THROW_ON_ERROR));
        }
    }

    private function nextAction(): string
    {
        ob_start();
        $this->dispatchInRoot(['agent-loop', 'workflow', 'status', 'CONV-001', '--details', '--format=json']);
        $output = (string) ob_get_clean();
        $status = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($status);

        $next = $status['manifest']['next_action'] ?? null;
        self::assertIsString($next);

        return $next;
    }

    private function dispatchAction(string $action): int
    {
        $argv = preg_split('/\s+/', trim($action)) ?: [];
        self::assertNotSame([], $argv);

        return $this->dispatch(['agent-loop', ...array_slice($argv, 1)]);
    }

    /** @param list<string> $argv */
    private function dispatch(array $argv): int
    {
        ob_start();
        $exit = $this->dispatchInRoot($argv);
        ob_end_clean();

        return $exit;
    }

    /** @param list<string> $argv */
    private function dispatchInRoot(array $argv): int
    {
        return (new Dispatcher($this->root))->run($argv);
    }

    private function plannedContract(): void
    {
        self::assertSame(0, $this->dispatch([
            'agent-loop', 'workflow', 'plan', 'CONV-001',
            '--by', 'lars',
            '--file', 'src/Greeter.php',
            '--goal', 'Keep the canonical next action executable.',
            '--validation', 'php -l src/Greeter.php',
        ]));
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
