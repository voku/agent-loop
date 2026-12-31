<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use voku\AgentLoop\Run\GovernedRunStore;
use voku\AgentLoop\Workflow\ImplementationSnapshot;
use voku\AgentLoop\Workflow\HostFrontDoorCommand;
use voku\AgentLoop\Workflow\TaskContractStore;
use voku\AgentLoop\Workflow\ValidationDiagnostic;
use voku\AgentLoop\Workflow\ValidationDiagnosticStore;
use voku\AgentSession\Session;
use voku\AgentSession\SessionStore;
use voku\AgentSession\ValidationEvidenceStore;
use voku\AgentSession\ValidationStatus;
use voku\AgentLoop\Tests\Support\ManualProfileLifecycleFixture;
use voku\AgentLoop\Tests\Support\PhpUnitProjectFixture;
use voku\AgentLoop\Workflow\WorkflowRepairCommand;
use voku\AgentLoop\Workflow\WorkflowReportCommand;

final class WorkflowFinishValidationTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/agent-loop-finish-validation-' . bin2hex(random_bytes(5));
        if (!mkdir($this->root . '/src', 0o775, true) && !is_dir($this->root . '/src')) {
            throw new RuntimeException('Unable to create source fixture directory.');
        }
        if (!mkdir($this->root . '/.agent-loop/learning', 0o775, true) && !is_dir($this->root . '/.agent-loop/learning')) {
            throw new RuntimeException('Unable to create learning fixture directory.');
        }
        file_put_contents($this->root . '/src/Foo.php', "<?php\nreturn 'current';\n");
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->root);
    }

    public function testFinishExecutesDeclaredValidationOnceForCurrentImplementation(): void
    {
        [$command, $session] = $this->prepareRun('FINISH-1', 'php -r "exit(0);"');

        $first = $this->finish('FINISH-1');

        self::assertSame(1, $first['exit']);
        self::assertFalse($first['payload']['complete'] ?? true);
        self::assertStringContainsString('--reviewed-report-sha256', (string) ($first['payload']['next_action'] ?? ''));

        $evidence = (new ValidationEvidenceStore())->all($session);
        self::assertCount(1, $evidence);
        self::assertSame($command, $evidence[0]->command);
        self::assertSame(ValidationStatus::PASSED, $evidence[0]->status);
        self::assertSame(0, $evidence[0]->exitCode);
        self::assertSame(
            ImplementationSnapshot::capture($this->root, (new TaskContractStore($this->root))->load('FINISH-1'))->digest,
            $evidence[0]->implementationSnapshot,
        );

        $second = $this->finish('FINISH-1');

        self::assertSame(1, $second['exit']);
        self::assertStringContainsString('--reviewed-report-sha256', (string) ($second['payload']['next_action'] ?? ''));
        self::assertCount(1, (new ValidationEvidenceStore())->all($session), 'Current passing evidence must be reused, not duplicated.');
    }

    public function testFinishRecordsObservedValidationFailureWithoutInventingSuccess(): void
    {
        [$command, $session] = $this->prepareRun('FINISH-2', 'php -r "exit(7);"');

        $result = $this->finish('FINISH-2');

        self::assertSame(1, $result['exit']);
        self::assertFalse($result['payload']['complete'] ?? true);
        // finish must not name itself after observing its own failure.
        self::assertSame('host_work', $result['payload']['next_action_kind'] ?? null);
        self::assertStringContainsString(
            'change the implementation',
            (string) ($result['payload']['next_action'] ?? ''),
        );
        self::assertSame(
            $command,
            $result['payload']['manifest']['references']['verification']['action'] ?? null,
            'The observed failing validation command must stay visible in the manifest.',
        );

        $evidence = (new ValidationEvidenceStore())->all($session);
        self::assertCount(1, $evidence);
        self::assertSame(ValidationStatus::FAILED, $evidence[0]->status);
        self::assertSame(7, $evidence[0]->exitCode);
        self::assertNotNull($evidence[0]->implementationSnapshot);
    }

    public function testATestCommandThatExecutesNoTestIsAFailureThatKeepsItsExitCode(): void
    {
        PhpUnitProjectFixture::create($this->root);
        [$command, $session] = $this->prepareRun('FINISH-NONE', PhpUnitProjectFixture::command('tests/SkipTest.php'));

        $result = $this->finish('FINISH-NONE');

        self::assertSame(1, $result['exit']);
        self::assertSame('host_work', $result['payload']['next_action_kind'] ?? null);
        self::assertStringNotContainsString('--reviewed-report-sha256', (string) ($result['payload']['next_action'] ?? ''));
        self::assertStringContainsString($command . ' (failed: exit 0, but no test was executed)', (string) $result['payload']['next_action'], 'the reason stands where the agent reads first');
        ob_start();
        (new WorkflowReportCommand($this->root))->run(['FINISH-NONE']);
        self::assertMatchesRegularExpression('/\(exit 0, executed .*\)\n    exit 0, but no test was executed\n/', (string) ob_get_clean());
        $evidence = (new ValidationEvidenceStore())->all($session);
        self::assertCount(1, $evidence);
        self::assertSame([$command, ValidationStatus::FAILED, 0, 'exit 0, but no test was executed'], [$evidence[0]->command, $evidence[0]->status, $evidence[0]->exitCode, $evidence[0]->note]);

        ob_start();
        $exit = (new WorkflowRepairCommand($this->root))->run(['FINISH-NONE', '--format=json']);
        $repair = json_decode((string) ob_get_clean(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame([0, 'ready'], [$exit, $repair['status']]);
        self::assertSame('No test was executed, so this command proves nothing; check its path, filter and group, and whether all tests were skipped', $repair['errors'][0]['message']);
    }

    public function testAFailedValidationSaysWhyInOneLineAndNamesRepair(): void
    {
        $long = str_repeat('x', 300);
        file_put_contents($this->root . '/check.php', "<?php\necho \"PHPUnit\\n\\n1) FooTest::testBar\\nFailed\\tasserting \\e that " . $long . "\\n--- Expected\\n+++ Actual\\n\\n/app/tests/FooTest.php:7\\n\";\nexit(1);\n");
        $this->prepareRun('FINISH-WHY', 'php check.php');
        $error = mb_strimwidth('/app/tests/FooTest.php:7 - FooTest::testBar: Failed    asserting  that ' . $long, 0, 200, '…', 'UTF-8');

        $finish = $this->finish('FINISH-WHY')['payload'];

        self::assertStringContainsString('php check.php (failed); details: ' . $error . ' (agent-loop repair FINISH-WHY shows more); if the cause', $finish['next_action']);
        self::assertSame($finish['next_action'], $this->finish('FINISH-WHY', 'enter')['payload']['next_action']);

        // repair refuses a third failure, so the answer does not send the agent there.
        $diagnostics = new ValidationDiagnosticStore($this->root);
        $diagnostics->incrementRepairAttempt('FINISH-WHY', 1);
        $diagnostics->incrementRepairAttempt('FINISH-WHY', 1);
        self::assertStringContainsString('details: ' . $error . '; if the cause', $this->finish('FINISH-WHY')['payload']['next_action']);
    }

    /** @return iterable<string, array{string, string}> */
    public static function outputsWithoutAReport(): iterable
    {
        $trace = "Stack trace:\n#0 deep.php(5): a()\n#1 deep.php(4): b()\n#2 deep.php(3): c()\n#3 deep.php(2): d()\n#4 {main}\n  thrown in deep.php on line 9\n";
        yield 'one line, which is all there is' => ["FAIL: 199 is not 237\n", 'FAIL: 199 is not 237'];
        yield 'a script that dies' => ["PHP Fatal error:  Uncaught RuntimeException: rate missing in deep.php:9\n" . $trace, 'deep.php:9 - Fatal error: Uncaught RuntimeException: rate missing (agent-loop repair FINISH-OUT shows more)'];
        // Not called an error, and cut in front: a tool sums up at the end.
        yield 'many lines' => [str_repeat("1 of 3 bundles is not written, because its entry has no output.\n", 8) . "Found 8 errors.\n", "because its entry has no output. | Found 8 errors. (agent-loop repair FINISH-OUT shows more)"];
        $tsc = "src/a.ts(49,3): error TS2322: Type 'string' is not assignable to type 'number'.\n";
        yield 'a compiler behind npm' => ["\n> app@1.0.0 check\n> tsc --noEmit\n\n" . $tsc, "details: src/a.ts:49 - Type 'string' is not assignable to type 'number'. [TS2322]"];
        yield 'an error below a warning' => ["src/b.ts:4:1: warning: unused\n" . $tsc . "in/b.go:3:25: undefined: x\n", "details: src/a.ts:49 - Type 'string' is not assignable to type 'number'. [TS2322] (agent-loop repair FINISH-OUT shows more)"];
        yield 'a report in JSON' => ['[{"filePath":"/app/a.js","messages":[{"ruleId":"no-undef","severity":2,"message":"x is not defined.","line":3}]}]', 'details: /app/a.js:3 - x is not defined. [no-undef]'];
        $group = "# Subtest: a group\n    not ok 1 - adds\n      ---\n      location: '/app/a.test.ts:3:29'\n      error: |-\n        not equal:\n        \n        2 !== 3\n      code: 'ERR_ASSERTION'\n      ...\n"
            . "not ok 1 - a group\n  ---\n  location: '/app/a.test.ts:2:1'\n  failureType: 'subtestsFailed'\n  ...\nnot ok 2 - later # TODO\n";
        yield 'node --test, captured' => ["TAP version 13\nnot ok 3 - says \"no\"\n  ---\n  location: '/app/b.test.ts:7:1'\n  error: \"no: such 'thing'\"\n  ...\n# fail 1\n", "details: /app/b.test.ts:7 - says \"no\": no: such 'thing'"];
        yield 'a failed test in a group' => [$group . "# fail 1\n", 'details: /app/a.test.ts:3 - adds: not equal: (agent-loop repair FINISH-OUT shows more)'];
        yield 'node --test as a list' => ["✖ adds (1.1ms)\n\n✖ failing tests:\n\ntest at a.test.ts:2:1\n✖ adds (1.1ms)\n  Error: 2 is not 3\n      at Test.run (node:internal:1:2) {\n    code: 'X'\n  }\n", 'details: a.test.ts:2 - adds: Error: 2 is not 3'];
        yield 'any other TAP' => ["1..2\nok 1 adds\nnot ok 2 divides\n# 1 of 2 failed\n", 'details: divides'];
        // A warning need not be why it failed.
        yield 'only a warning' => ["src/b.ts:4:1: warning: unused\n0 of 3 bundles written\n", 'details: src/b.ts:4:1: warning: unused | 0 of 3 bundles written'];
    }

    #[DataProvider('outputsWithoutAReport')]
    public function testTheReasonOfAnyOtherCheckComesFromItsOutputAndNamesRepairOnlyForMore(string $output, string $detail): void
    {
        file_put_contents($this->root . '/check.php', "<?php\necho " . var_export($output, true) . ";\nexit(1);\n");
        $this->prepareRun('FINISH-OUT', 'php check.php');

        $action = $this->finish('FINISH-OUT')['payload']['next_action'];

        self::assertStringContainsString($detail . '; if the cause', $action);
        self::assertStringContainsString('php check.php (failed); details: ', $action);
    }

    /** @return iterable<string, array{int, string, string}> */
    public static function diagnosticsOfAnotherFailure(): iterable
    {
        yield 'an earlier Run' => [1, 'php check.php', '2026-01-01T00:00:00+00:00'];
        yield 'another Contract revision' => [2, 'php check.php', '2999-01-01T00:00:00+00:00'];
        yield 'another check' => [1, 'php other.php', '2999-01-01T00:00:00+00:00'];
    }

    #[DataProvider('diagnosticsOfAnotherFailure')]
    public function testADiagnosticOfAnotherFailureIsNotGivenAsTheReason(int $revision, string $command, string $recordedAt): void
    {
        file_put_contents($this->root . '/check.php', "<?php\nexit(1);\n");
        $this->prepareRun('FINISH-OTHER', 'php check.php');
        $this->finish('FINISH-OTHER');
        (new ValidationDiagnosticStore($this->root))->record(new ValidationDiagnostic('FINISH-OTHER', $revision, $command, 1, '', 'generic', [['message' => 'old error']], $recordedAt));

        $payload = $this->finish('FINISH-OTHER')['payload'];

        self::assertStringContainsString('php check.php (failed); if the cause', $payload['next_action']);
        self::assertNull($payload['manifest']['references']['verification']['repair_action']);
    }

    public function testFinishHandlesLargeStderrWithoutDeadlock(): void
    {
        // 128KB of stderr before exiting; would deadlock sequential reads
        [$command, $session] = $this->prepareRun('FINISH-LARGE-ERR', 'php -r "fwrite(STDERR, str_repeat(\"x\", 131072)); exit(0);"');

        $result = $this->finish('FINISH-LARGE-ERR');

        self::assertSame(1, $result['exit']);
        $evidence = (new ValidationEvidenceStore())->all($session);
        self::assertCount(1, $evidence);
        self::assertSame(ValidationStatus::PASSED, $evidence[0]->status);
        self::assertSame(0, $evidence[0]->exitCode);
    }

    /** @return array{0: string, 1: Session} */
    private function prepareRun(string $taskId, string $validation): array
    {
        $contracts = new TaskContractStore($this->root);
        $contracts->create(
            $taskId,
            'Let finish own deterministic validation evidence.',
            ['src/Foo.php'],
            [],
            [$validation],
            'fixture-planner',
        );
        $contract = $contracts->approve($taskId, 'fixture-approver', $contracts->load($taskId)->revision);
        $sessions = new SessionStore();
        $session = $sessions->create($this->root . '/.agent-loop/sessions', $taskId, by: 'fixture-agent');
        ManualProfileLifecycleFixture::run($this->root, $contract, $session, $this->root . '/.agent-loop/learning');

        $recallDirectory = $this->root . '/.agent-loop/recall/' . $taskId;
        if (!mkdir($recallDirectory, 0o775, true) && !is_dir($recallDirectory)) {
            throw new RuntimeException('Unable to create Recall fixture directory.');
        }
        file_put_contents(
            $recallDirectory . '/meta.json',
            json_encode([
                'schema_version' => '1.0',
                'task_id' => $taskId,
                'compilation_id' => strtolower($taskId) . '-fixture',
                'bundle_sha256' => str_repeat('a', 64),
                'selected_guidance' => [],
                'selected_constraints' => [],
                'output_hashes' => [],
            ], JSON_THROW_ON_ERROR),
        );
        file_put_contents($recallDirectory . '/validation-plan.md', "# Validation\n\nRun the approved commands.\n");

        return [$validation, $session];
    }

    /** @return array{exit: int, payload: array<string, mixed>} */
    private function finish(string $taskId, string $command = 'finish'): array
    {
        ob_start();
        try {
            $exit = (new HostFrontDoorCommand($this->root))->run($command, [$taskId, '--format=json']);
            $stdout = ob_get_contents();
        } finally {
            ob_end_clean();
        }
        if (!is_string($stdout)) {
            throw new RuntimeException('Unable to capture finish JSON.');
        }
        $payload = json_decode($stdout, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($payload)) {
            throw new RuntimeException('Finish JSON did not decode to an object.');
        }

        return ['exit' => $exit, 'payload' => $payload];
    }

    private function removeDirectory(string $path): void
    {
        if (!is_dir($path)) {
            return;
        }
        foreach (new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($path, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        ) as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($path);
    }
}
