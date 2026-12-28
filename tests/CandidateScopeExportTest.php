<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\TestCase;
use RuntimeException;
use voku\AgentLoop\Execution\CandidateWorkspaceIdentity;
use voku\AgentLoop\Execution\ExecutionGateway;
use voku\AgentLoop\Tests\Support\VerifyStageRunFixture;

/**
 * In a checkout shared with other tasks, verify judges the accepted candidate on its approved scope and runs the
 * declared validation against an exported copy of that candidate, so foreign uncommitted files can neither block
 * a correct candidate nor make a failing one pass (#858).
 */
final class CandidateScopeExportTest extends TestCase
{
    private const GOOD = "<?php\nfinal class Foo { public const int X = 1; }\n";

    private VerifyStageRunFixture $run;

    /** Paths this test allocated outside the fixture; only these are ever removed (#1486). */
    private ?string $workingDirectoryRecord = null;

    /** @var list<string> */
    private array $foreignExports = [];

    protected function setUp(): void
    {
        $this->run = new VerifyStageRunFixture();
    }

    protected function tearDown(): void
    {
        $this->run->remove();
        if ($this->workingDirectoryRecord !== null && is_file($this->workingDirectoryRecord)) {
            unlink($this->workingDirectoryRecord);
        }
        foreach ($this->foreignExports as $directory) {
            if (is_file($directory . '/sentinel.txt')) {
                unlink($directory . '/sentinel.txt');
            }
            if (is_dir($directory)) {
                rmdir($directory);
            }
        }
    }

    public function testPreReviewValidationUsesScopedExportInSharedCheckout(): void
    {
        $this->run->reachPreReviewWith(self::GOOD, ['php -r "exit(is_file(\'helper.txt\') ? 0 : 1);"']);
        file_put_contents($this->run->root . '/src/Foo.php', self::GOOD);
        file_put_contents($this->run->root . '/helper.txt', 'foreign work');
        $gateway = new ExecutionGateway($this->run->root);
        $result = $gateway->runDeterministicStage('VER-1', 'pre-review-validation');
        self::assertSame('build', $result->currentStageId);
        self::assertStringContainsString('[export]', $gateway->prepareStage('VER-1', 'build')->prompt);
        self::assertStringContainsString('[FAIL]', $gateway->prepareStage('VER-1', 'build')->prompt);
    }

    public function testPreReviewValidationAllowsValidScopedExport(): void
    {
        $this->run->reachPreReviewWith(self::GOOD, ['php -l src/Foo.php']);
        file_put_contents($this->run->root . '/src/Foo.php', self::GOOD);
        file_put_contents($this->run->root . '/helper.txt', 'foreign work');
        $result = (new ExecutionGateway($this->run->root))->runDeterministicStage('VER-1', 'pre-review-validation');
        self::assertSame('review', $result->currentStageId);
        self::assertNull($result->attention);
    }

    public function testPreReviewRejectsCommandsThatRepairOnlyTheExport(): void
    {
        $broken = "<?php\nthis is broken\n";
        $this->run->reachPreReviewWith($broken, [
            'php -r "copy(\'src/Foo.php\', \'original.txt\'); file_put_contents(\'src/Foo.php\', \'<?php echo 1;\');"',
            'php -l src/Foo.php',
            'php -r "copy(\'original.txt\', \'src/Foo.php\');"',
        ]);
        file_put_contents($this->run->root . '/src/Foo.php', $broken);
        file_put_contents($this->run->root . '/helper.txt', 'foreign work');

        $gateway = new ExecutionGateway($this->run->root);
        $result = $gateway->runDeterministicStage('VER-1', 'pre-review-validation');

        self::assertSame('build', $result->currentStageId);
        self::assertStringContainsString('changed candidate files in the export', $gateway->prepareStage('VER-1', 'build')->prompt);
        self::assertSame($broken, file_get_contents($this->run->root . '/src/Foo.php'));
    }

    public function testPreReviewRejectsNewUntrackedFilesInExport(): void
    {
        $this->run->reachPreReviewWith(self::GOOD, [
            'php -r "file_put_contents(\'src/Generated.php\', \'<?php return true;\');"',
            'php -l src/Generated.php',
        ], additionalScope: ['src']);
        file_put_contents($this->run->root . '/src/Foo.php', self::GOOD);
        file_put_contents($this->run->root . '/helper.txt', 'foreign work');

        $gateway = new ExecutionGateway($this->run->root);
        $result = $gateway->runDeterministicStage('VER-1', 'pre-review-validation');

        self::assertSame('build', $result->currentStageId);
        self::assertStringContainsString('changed candidate files in the export', $gateway->prepareStage('VER-1', 'build')->prompt);
    }

    public function testForeignFileCannotTurnAFailingCandidateIntoAPassingVerify(): void
    {
        $this->acceptCandidate(self::GOOD, ['php -r "exit(is_file(\'helper.txt\') ? 0 : 1);"']);
        file_put_contents($this->run->root . '/helper.txt', 'another task left this here');

        $projection = $this->verify();

        self::assertFalse($projection->complete());
        self::assertNotNull($projection->attention);
        self::assertStringContainsString('[FAIL]', $projection->attention->message);
    }

    public function testForeignFilesOutsideTheScopeDoNotBlockACorrectCandidate(): void
    {
        $this->acceptCandidate(self::GOOD, ['php -l src/Foo.php']);
        file_put_contents($this->run->root . '/notes-of-another-task.txt', 'work in progress');
        file_put_contents($this->run->root . '/prepare.php', "<?php\n// edited by another task\n");

        $projection = $this->verify();

        self::assertTrue($projection->complete());
        self::assertNull($projection->attention);
    }

    public function testScopedFileChangedAfterAcceptanceStillBlocksVerify(): void
    {
        $this->acceptCandidate(self::GOOD, ['php -l src/Foo.php']);
        file_put_contents($this->run->root . '/src/Foo.php', "<?php\nfinal class Foo { public const int X = 2; }\n");

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('CANDIDATE_MISMATCH');

        $this->verify();
    }

    public function testCleanOwnerCheckoutKeepsValidatingInPlace(): void
    {
        $this->acceptCandidate(self::GOOD, [$this->workingDirectoryIs($this->run->root, true)]);

        $projection = $this->verify();

        self::assertTrue($projection->complete(), 'Without foreign files the declared validation runs in the checkout as before.');
    }

    public function testForeignFilesMoveValidationIntoAnExportThatIsRemovedAfterwards(): void
    {
        $this->acceptCandidate(self::GOOD, [$this->workingDirectoryIs($this->run->root, false), $this->recordWorkingDirectory(), 'php -r "file_put_contents(\'validation-output.txt\', \'x\');"']);
        file_put_contents($this->run->root . '/notes-of-another-task.txt', 'work in progress');

        $projection = $this->verify();

        self::assertTrue($projection->complete(), (string) $projection->attention?->message);
        self::assertFileDoesNotExist($this->run->root . '/validation-output.txt', 'Validation output stays out of the shared checkout.');
        self::assertDirectoryDoesNotExist($this->recordedWorkingDirectory(), 'The export directory is removed.');
    }

    public function testExportCleanupLeavesAConcurrentProcessExportAlone(): void
    {
        // Another process's export uses the same name prefix in the same temp dir (#1486).
        $foreign = sys_get_temp_dir() . '/agent-loop-candidate-export-' . bin2hex(random_bytes(8));
        self::assertTrue(mkdir($foreign));
        $this->foreignExports[] = $foreign;
        file_put_contents($foreign . '/sentinel.txt', 'in use by another process');
        $this->acceptCandidate(self::GOOD, [$this->workingDirectoryIs($this->run->root, false), $this->recordWorkingDirectory()]);
        file_put_contents($this->run->root . '/notes-of-another-task.txt', 'work in progress');

        $projection = $this->verify();

        self::assertTrue($projection->complete(), (string) $projection->attention?->message);
        self::assertNotSame(realpath($foreign), $this->recordedWorkingDirectory(), 'Validation ran in its own export.');
        self::assertDirectoryDoesNotExist($this->recordedWorkingDirectory(), 'The own export directory is removed.');
        self::assertFileExists($foreign . '/sentinel.txt', 'An export of another process survives this verify.');
    }

    public function testExportIsRemovedEvenWhenValidationLeavesAnUnreadableDirectory(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            self::markTestSkipped('Directory permissions do not restrict root.');
        }
        $this->acceptCandidate(self::GOOD, [$this->recordWorkingDirectory(), 'php -r "mkdir(\'locked\'); file_put_contents(\'locked/data.txt\', \'x\'); chmod(\'locked\', 0);"']);
        file_put_contents($this->run->root . '/notes-of-another-task.txt', 'work in progress');

        try {
            $projection = $this->verify();
        } finally {
            // Only the export this verify ran in, as its validation command recorded it, is cleaned up.
            $record = $this->workingDirectoryRecord;
            $export = $record !== null && is_file($record) ? (string) file_get_contents($record) : '';
            $leaked = $export !== '' && is_dir($export);
            if ($leaked) {
                exec('chmod -R u+rwx ' . escapeshellarg($export) . ' && rm -rf ' . escapeshellarg($export));
            }
        }
        self::assertFalse($leaked, 'The export (a copy of tracked sources) must not outlive verify.');
        self::assertTrue($projection->complete(), (string) $projection->attention?->message);
    }

    public function testForeignEditWhileValidationRunsInTheExportDoesNotBlockVerify(): void
    {
        $this->acceptCandidate(self::GOOD, [sprintf('php -r "file_put_contents(\'%s/late-foreign.txt\', \'x\');"', $this->run->root)]);
        file_put_contents($this->run->root . '/notes-of-another-task.txt', 'work in progress');

        $projection = $this->verify();

        self::assertTrue($projection->complete(), (string) $projection->attention?->message);
    }

    public function testExportCandidatePreservesTrackedSymlinksAndExecutableModes(): void
    {
        $source = sys_get_temp_dir() . '/agent-loop-export-source-' . bin2hex(random_bytes(8));
        $export = sys_get_temp_dir() . '/agent-loop-export-copy-' . bin2hex(random_bytes(8));

        try {
            self::assertTrue(mkdir($source, 0o775, true));
            self::assertTrue(mkdir($export, 0o775, true));
            self::assertNotFalse(file_put_contents($source . '/target.txt', 'target'));
            self::assertNotFalse(file_put_contents($source . '/run.sh', "#!/bin/sh\nexit 0\n"));
            self::assertTrue(chmod($source . '/run.sh', 0o755));
            if (!@symlink('target.txt', $source . '/link.txt')) {
                self::markTestSkipped('Symbolic links are unavailable.');
            }

            $this->run->git($source, 'init', '-q');
            $this->run->git($source, 'config', 'user.name', 'Evidence Lab');
            $this->run->git($source, 'config', 'user.email', 'evidence@example.invalid');
            $this->run->git($source, 'add', 'target.txt', 'link.txt', 'run.sh');
            $this->run->git($source, 'commit', '-qm', 'candidate');
            $base = $this->run->git($source, 'rev-parse', 'HEAD');

            $identity = new CandidateWorkspaceIdentity();
            $candidate = $identity->observe($source, $base);
            $identity->exportCandidate($source, $base, $candidate, $export);

            self::assertTrue(is_link($export . '/link.txt'));
            self::assertSame('target.txt', readlink($export . '/link.txt'));
            $mode = fileperms($export . '/run.sh');
            self::assertIsInt($mode);
            self::assertNotSame(0, $mode & 0o111);
        } finally {
            exec('rm -rf ' . escapeshellarg($source) . ' ' . escapeshellarg($export));
        }
    }

    /**
     * In the shared checkout only the approved scope is the candidate (#1407): a file outside it that appears while
     * validation runs in place, written by the command or by another task, does not fail verify, but is reported.
     */
    public function testAnOutOfScopeWriteWhileValidationRunsInPlaceIsReportedNotRefused(): void
    {
        $this->acceptCandidate(self::GOOD, ['php -r "file_put_contents(\'side-effect.txt\', \'x\');"']);

        self::assertTrue($this->verify()->complete());
        $state = (new \voku\AgentLoop\Execution\ExecutionStateStore($this->run->root))->find('VER-1');
        self::assertNotNull($state);
        $history = $state->toArray()['history'];
        self::assertIsArray($history);
        $last = end($history);
        self::assertIsArray($last);
        self::assertStringContainsString('Files outside the approved scope changed', (string) $last['result']['summary']);
    }

    public function testAnInScopeWriteWhileValidationRunsInPlaceIsStillRefused(): void
    {
        $this->acceptCandidate(self::GOOD, ['php -r "file_put_contents(\'src/Foo.php\', PHP_EOL, FILE_APPEND);"']);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('CANDIDATE_MISMATCH');

        $this->verify();
    }

    public function testFailureInTheExportSaysItRanAgainstAnExport(): void
    {
        $this->acceptCandidate(self::GOOD, ['php -r "exit(1);"']);
        file_put_contents($this->run->root . '/notes-of-another-task.txt', 'work in progress');

        $projection = $this->verify();

        self::assertNotNull($projection->attention);
        self::assertStringContainsString('[export]', $projection->attention->message);
        self::assertStringContainsString('declare their preparation', $projection->attention->message);
        // A merge of main during the task has the same effect, but another way out than a changed Contract.
        self::assertStringContainsString('agent-loop workflow plan VER-1 --supersede', $projection->attention->message);
        self::assertStringContainsString('--base-commit set to the merged main commit', $projection->attention->message);
    }

    public function testExplicitCandidateWorktreeKeepsTheExactWholeTreeIdentity(): void
    {
        $this->acceptCandidate(self::GOOD, ['php -l src/Foo.php']);
        file_put_contents($this->run->workspace . '/notes-of-another-task.txt', 'work in progress');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('CANDIDATE_MISMATCH');

        (new ExecutionGateway($this->run->root))->runDeterministicStage('VER-1', 'verify', $this->run->workspace);
    }

    /** @param list<string> $validation */
    private function acceptCandidate(string $source, array $validation): void
    {
        $this->run->reachVerifyWith($source, $validation);
        // The shared checkout holds the accepted change in place, like a host-native builder leaves it.
        file_put_contents($this->run->root . '/src/Foo.php', $source);
    }

    private function verify(): \voku\AgentLoop\Execution\ExecutionProjection
    {
        return (new ExecutionGateway($this->run->root))->runDeterministicStage('VER-1', 'verify');
    }

    /**
     * A validation command that records the directory it runs in, so the test knows which export its own verify
     * created instead of guessing from the shared export name prefix (#1486).
     */
    private function recordWorkingDirectory(): string
    {
        $record = tempnam(sys_get_temp_dir(), 'agent-loop-export-cwd-');
        self::assertIsString($record);
        $this->workingDirectoryRecord = $record;

        return sprintf('php -r "file_put_contents(\'%s\', getcwd());"', $record);
    }

    private function recordedWorkingDirectory(): string
    {
        self::assertNotNull($this->workingDirectoryRecord);
        $directory = (string) file_get_contents($this->workingDirectoryRecord);
        self::assertNotSame('', $directory, 'The validation command recorded its working directory.');
        self::assertNotSame(realpath($this->run->root), realpath($directory) ?: $directory, 'Validation ran outside the checkout.');

        return $directory;
    }

    private function workingDirectoryIs(string $directory, bool $expected): string
    {
        return sprintf(
            'php -r "exit((realpath(getcwd()) === realpath(\'%s\')) === %s ? 0 : 1);"',
            $directory,
            $expected ? 'true' : 'false',
        );
    }
}
