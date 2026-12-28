<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use voku\AgentLearning\FindingClassifier;
use voku\AgentLearning\LearningClassification;
use voku\AgentLearning\ValidationCase;
use voku\AgentLoop\Execution\ExecutionPlanStore;
use voku\AgentLoop\Init\InitSyncGitHooksCommand;
use voku\AgentLoop\Run\ClosedRunRecord;
use voku\AgentLoop\Workflow\HostFrontDoorCommand;
use voku\AgentLoop\Workflow\ReviewAcknowledgementStore;
use voku\AgentLoop\Workflow\TaskContractStore;
use voku\AgentMap\Build\PhpStanSemanticAnalyzer;
use voku\AgentMap\Index\AgentMapBuilder;
use voku\AgentMap\Index\AgentMapIndex;
use voku\AgentMap\Index\AnalysisFingerprint;
use voku\AgentMap\Index\IndexWriter;
use voku\AgentMap\Index\SemanticScope;
use voku\AgentMap\IO\SourceLanguage;

/** #1142 item 14: `quick` without `--verify` derives a real check for non-PHP files instead of `git status --porcelain`. */
final class QuickDefaultValidationTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/agent-loop-quick-default-' . bin2hex(random_bytes(5));
        mkdir($this->root . '/src', 0o775, true);
        file_put_contents($this->root . '/src/app.ts', "export const x = 1;\n");
        file_put_contents($this->root . '/src/config.json', "{\"a\": 1}\n");
        file_put_contents($this->root . '/src/Foo.php', "<?php\n");
    }

    /** @return array<string, string> */
    private function snapshot(string $dir): array
    {
        $files = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file instanceof \SplFileInfo && $file->isFile()) {
                $files[$file->getPathname()] = (string) hash_file('sha256', $file->getPathname());
            }
        }
        ksort($files);

        return $files;
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    public function testABudgetBelowTheEnterFloorIsRefusedBeforeAnyContractIsWritten(): void
    {
        $this->commit('{}');

        $refusal = $this->quick('QUICK-BUDGET', 'src/Foo.php', ['--max-bytes=100']);
        self::assertStringContainsString('Context budgets require at least --max-lines=12 and --max-bytes=512.', json_encode($refusal, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        self::assertDirectoryDoesNotExist($this->root . '/.agent-loop/contracts/QUICK-BUDGET', 'Nothing is created or approved first.');
    }

    public function testARetryAfterAnApprovedQuickTaskNamesEnterAsTheWayToContinue(): void
    {
        $this->commit('{}');
        $this->quick('QUICK-AGAIN', 'src/Foo.php');
        $contractDir = $this->root . '/.agent-loop/contracts/QUICK-AGAIN';
        self::assertDirectoryExists($contractDir, 'The first quick creates the Contract.');
        $before = $this->snapshot($contractDir);

        $retry = $this->quick('QUICK-AGAIN', 'src/Foo.php', ['--max-bytes=20000']);

        self::assertStringContainsString('Task QUICK-AGAIN already has a Contract. Continue it with `agent-loop enter QUICK-AGAIN` (with a larger --max-bytes if its context did not fit)', json_encode($retry, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        self::assertSame($before, $this->snapshot($contractDir), 'The refused retry writes nothing to the Contract.');
    }

    public function testAnUnreadableContractIsRefusedWithTheJsonError(): void
    {
        $this->commit('{}');
        $contract = $this->root . '/.agent-loop/contracts/QUICK-DAMAGED/contract.json';
        mkdir(dirname($contract), 0o775, true);
        file_put_contents($contract, "<<<<<<< HEAD\n{}\n");

        $refusal = $this->quick('QUICK-DAMAGED', 'src/Foo.php');

        self::assertSame('error', $refusal['status']);
        self::assertStringStartsWith('Invalid Contract JSON in ' . $contract, $refusal['error']['message']);
        self::assertSame($refusal['error']['message'], $refusal['next_action']);
    }

    public function testAFileThatTheMapCannotReadLeavesNoContractAndQuickWorksOnceItIsFixed(): void
    {
        file_put_contents($this->root . '/src/Foo.php', "<?php\nclass {\n");
        $this->commit('{}');

        $refusal = $this->quick('QUICK-BROKEN', 'src/Foo.php');

        self::assertSame('error', $refusal['status']);
        self::assertStringContainsString('Parsing failed for src/Foo.php', $refusal['error']['message']);
        self::assertStringEndsWith("\nquick created no Contract. Fix the cause, then run the same command again.", $refusal['error']['message']);
        self::assertSame([$refusal['error']['message'], 'host_work'], [$refusal['next_action'], $refusal['next_action_kind']]);
        self::assertDirectoryDoesNotExist($this->root . '/.agent-loop/contracts/QUICK-BROKEN', 'Nothing is created or approved first.');

        file_put_contents($this->root . '/src/Foo.php', "<?php\nclass Foo {}\n");
        self::assertTrue($this->quick('QUICK-BROKEN', 'src/Foo.php')['mutation_ready']);
    }

    public function testAFailureAfterTheApprovalNamesTheGeneratedTaskAndHowToContinue(): void
    {
        $this->commit('{}');
        $broken = static fn (): never => throw new RuntimeException('Recall is broken.');

        ob_start();
        $exit = (new HostFrontDoorCommand($this->root, recallCompiler: $broken))->run('quick', ['Change it', '--file=src/Foo.php', '--format=json']);
        $refusal = json_decode((string) ob_get_clean(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(1, $exit);
        $contracts = glob($this->root . '/.agent-loop/contracts/*/contract.json') ?: [];
        self::assertCount(1, $contracts);
        $taskId = basename(dirname($contracts[0]));
        self::assertSame(
            "Recall is broken.\nTask " . $taskId . ' has an approved Contract. Fix the cause, then continue it with `agent-loop enter ' . $taskId . '`; do not run quick for it again.',
            $refusal['error']['message'],
        );
        self::assertSame($taskId, $refusal['task_id']);
        self::assertSame('agent-loop enter ' . $taskId, $refusal['next_action']);
    }

    public function testAWrongRemoteAcceptanceLeavesNoContractAndQuickWorksOnceItIsCommitted(): void
    {
        $this->commit('{"contract":{"validation":{"remote_acceptance":"ci"}}}');

        $refusal = $this->quick('QUICK-REMOTE', 'src/Foo.php');

        self::assertStringContainsString('REMOTE_ACCEPTANCE_CONFIG', $refusal['error']['message']);
        self::assertDirectoryDoesNotExist($this->root . '/.agent-loop/contracts/QUICK-REMOTE', 'A Contract would keep the wrong base commit.');
    }

    public function testAPathThatCannotBeRecordedStopsBeforeTheRunSoThatEnterRecordsTheOthersLater(): void
    {
        $this->commit('{}');
        file_put_contents($this->root . '/notes.txt', 'mine');
        symlink($this->root . '/src', $this->root . '/linked');

        self::assertStringContainsString('Unable to capture fast-path scope baseline for: linked', $this->quick('QUICK-LINK', 'src/Foo.php')['error']['message']);
        self::assertDirectoryDoesNotExist($this->root . '/.agent-loop/runs/QUICK-LINK');

        unlink($this->root . '/linked');
        ob_start();
        $exit = (new HostFrontDoorCommand($this->root))->run('enter', ['QUICK-LINK']);
        $output = (string) ob_get_clean();

        self::assertSame(0, $exit, $output);
        $baseline = json_decode((string) file_get_contents($this->root . '/.agent-loop/runs/QUICK-LINK/fast-path-scope-baseline.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(['notes.txt'], array_keys($baseline['entries']));
    }

    public function testTheSearchWarningSaysThatTheMapHoldsOnlyTheFilesOfTheTask(): void
    {
        file_put_contents($this->root . '/src/Foo.php', "<?php\nfinal class Foo {}\n");
        file_put_contents($this->root . '/src/Bar.php', "<?php\nfinal class Bar {}\n");
        $this->commit('{}');

        self::assertSame(
            'agent-map Search is missing at .agent-loop/map/search.sqlite; Recall compiles without ranked map evidence.'
            . ' The map holds only src/Foo.php. If the project has other source files, queries and callers miss them:'
            . ' run `agent-loop map build --paths=<source directories>`, then `agent-loop map search-index build`.',
            $this->quick('QUICK-NARROW', 'src/Foo.php')['warnings'][0]['message'],
        );
    }

    /** The map keeps the files of every earlier task, so a full list would grow with each one. */
    public function testTheSearchWarningNamesAtMostThreeFilesAndTheCountOfTheOthers(): void
    {
        foreach (['A', 'B', 'C', 'D', 'E'] as $name) {
            file_put_contents($this->root . '/src/' . $name . '.php', "<?php\nfinal class " . $name . " {}\n");
        }
        $this->commit('{}');
        $message = fn (string $taskId, string $files): string => $this->quick($taskId, $files)['warnings'][0]['message'];

        $message('QUICK-ONE', 'src/A.php');
        self::assertStringContainsString(' The map holds only src/A.php, src/B.php, src/C.php. If ', $message('QUICK-TWO', 'src/B.php,src/C.php'));
        self::assertStringContainsString(' The map holds only src/A.php, src/B.php, src/C.php and 2 more. If ', $message('QUICK-THREE', 'src/D.php,src/E.php'));
    }

    public function testANonPhpFileGetsADiffCheckThatFailsOnAConflictMarker(): void
    {
        $base = $this->commit('{}');

        $validation = $this->quick('QUICK-TS', 'src/app.ts')['validation'];

        self::assertSame(['git -c core.whitespace=-trailing-space,-space-before-tab,cr-at-eol diff --check ' . escapeshellarg($base) . " -- 'src/app.ts'"], $validation);
        self::assertSame(0, $this->exitCode($validation[0]), 'An unchanged file passes.');
        file_put_contents($this->root . '/src/app.ts', "export const x = 1;  \r\nexport const y = 2;\r\n");
        self::assertSame(0, $this->exitCode($validation[0]), 'Trailing spaces (a Markdown hard break) and CRLF line ends are valid changes.');
        file_put_contents($this->root . '/src/app.ts', "<<<<<<< ours\nexport const x = 1;\n=======\nexport const x = 2;\n>>>>>>> theirs\n");
        self::assertNotSame(0, $this->exitCode($validation[0]), 'A left-over conflict marker must fail the check.');
    }

    public function testAJsonFileGetsAParseCheck(): void
    {
        $this->commit('{}');

        $validation = $this->quick('QUICK-JSON', 'src/config.json')['validation'];

        self::assertCount(1, $validation);
        self::assertStringStartsWith('php -r ', $validation[0]);
        self::assertStringEndsWith(" -- 'src/config.json'", $validation[0], 'A file name is never read as a PHP option.');
        self::assertSame(0, $this->exitCode($validation[0]));
        file_put_contents($this->root . '/src/config.json', "{\"a\": 1,}\n");
        self::assertNotSame(0, $this->exitCode($validation[0]), 'Invalid JSON must fail the check.');
    }

    public function testAnUntrackedFileGetsAConflictMarkerScan(): void
    {
        $this->commit('{}');
        file_put_contents($this->root . '/src/new.md', "Title\n=======\n\ntext  \n");

        $validation = $this->quick('QUICK-NEW', 'src/new.md')['validation'];

        self::assertCount(1, $validation);
        self::assertStringStartsWith('php -r ', $validation[0]);
        self::assertSame(0, $this->exitCode($validation[0]), 'A Markdown heading underline and a hard line break are not conflict markers.');
        file_put_contents($this->root . '/src/new.md', "<<<<<<<\r\na\n");
        self::assertNotSame(0, $this->exitCode($validation[0]), 'A bare marker with a CRLF line end is still a marker.');
        file_put_contents($this->root . '/src/new.md', "<<<<<<< ours\na\n=======\nb\n>>>>>>> theirs\n");
        self::assertNotSame(0, $this->exitCode($validation[0]), 'git diff never sees an untracked file, so the scan must catch the marker.');
    }

    public function testATrackedFileInASubdirectoryProjectGetsTheDiffCheck(): void
    {
        $repository = $this->root . '-repo';
        mkdir($repository, 0o775, true);
        rename($this->root, $repository . '/sub');
        mkdir($this->root, 0o775, true);
        try {
            $project = $repository . '/sub';
            mkdir($project . '/.agent-loop', 0o775, true);
            file_put_contents($project . '/.agent-loop/init.json', '{}');
            file_put_contents($project . '/CHANGELOG.md', "# Changelog\n");
            $git = 'git -C ' . escapeshellarg($repository) . ' -c user.email=x@y.test -c user.name=X ';
            exec('git init -q ' . escapeshellarg($repository) . ' && ' . $git . 'add -A && ' . $git . 'commit -qm base 2>&1', $output, $exit);
            self::assertSame(0, $exit, implode("\n", $output));

            ob_start();
            try {
                (new HostFrontDoorCommand($project))->run('quick', ['QUICK-SUB', 'Change it', '--file=src/app.ts', '--format=json']);
            } finally {
                $payload = json_decode((string) ob_get_clean(), true, 512, JSON_THROW_ON_ERROR);
            }

            self::assertSame(['src/app.ts', 'CHANGELOG.md'], $payload['scope'], 'the changelog of the project, not of the repository');
            self::assertStringStartsWith('git -c core.whitespace=', $payload['validation'][0], 'A file tracked under the project subdirectory is tracked, not scanned as untracked.');
        } finally {
            exec('rm -rf ' . escapeshellarg($repository));
        }
    }

    public function testADeletedJsonFilePassesItsParseCheck(): void
    {
        $this->commit('{}');

        $validation = $this->quick('QUICK-DEL', 'src/config.json')['validation'];
        unlink($this->root . '/src/config.json');

        self::assertSame(0, $this->exitCode($validation[0]), 'Deleting the file is a valid change.');
    }

    public function testDeclaredProjectChecksReplaceTheFallbackForNonPhpFilesAndPhpKeepsLint(): void
    {
        $this->commit('{"contract": {"validation": {"checks": ["npm test"]}}}');

        $validation = $this->quick('QUICK-MIXED', 'src/Foo.php,src/app.ts')['validation'];

        self::assertSame(["php -l 'src/Foo.php'", 'npm test'], $validation);
    }

    /** The rule of two files left no room for the changelog entry of a fix that already has its code and its test. */
    public function testTheChangelogIsAllowedNextToTwoFilesAndBringsOnlyItsOwnCheck(): void
    {
        file_put_contents($this->root . '/src/FooTest.php', "<?php\n");
        file_put_contents($this->root . '/CHANGELOG.md', "# Changelog\n");
        $this->commit('{"contract": {"validation": {"checks": ["composer ci"]}}}');

        $payload = $this->quick('QUICK-LOG', 'src/Foo.php,src/FooTest.php,CHANGELOG.md');

        self::assertSame(['src/Foo.php', 'src/FooTest.php', 'CHANGELOG.md'], (new TaskContractStore($this->root))->load('QUICK-LOG')->scope);
        self::assertSame([
            "php -l 'src/Foo.php'",
            "php -l 'src/FooTest.php'",
            self::markerCheck('CHANGELOG.md'),
        ], $payload['validation']);
        self::assertNotContains('quick.scope_not_indexed', array_column($payload['warnings'] ?? [], 'code'), 'nobody expects a changelog in the map');
    }

    /** Agents write the entry after the fix. An undeclared file was refused then, and they took the entry out again. */
    public function testQuickAddsTheProjectsOwnChangelogToTheScope(): void
    {
        file_put_contents($this->root . '/Changelog.md', "# Changelog\n");
        $this->commit('{}');

        $payload = $this->quick('QUICK-OWN', 'src/Foo.php');
        self::assertSame(['src/Foo.php', 'Changelog.md'], $payload['scope']);
        self::assertSame(["php -l 'src/Foo.php'", self::markerCheck('Changelog.md')], $payload['validation']);

        file_put_contents($this->root . '/src/Foo.php', "<?php\n// fixed\n");
        file_put_contents($this->root . '/Changelog.md', "# Changelog\n\nv1.10.0\n=======\n\n- Foo is fixed.\n");
        self::assertSame('', $this->finish('QUICK-OWN'), 'a heading of seven characters is no conflict marker');
    }

    /** They counted as lines of the fix, and finish told the agent to undo what the developer had written. */
    public function testEarlierUncommittedEntriesDoNotCountTowardsTheLineLimit(): void
    {
        file_put_contents($this->root . '/CHANGELOG.md', "# Changelog\n");
        $this->commit('{}');
        $entries = "# Changelog\n" . str_repeat("- earlier\n", 100);
        file_put_contents($this->root . '/CHANGELOG.md', $entries);
        self::assertSame(['src/Foo.php', 'CHANGELOG.md'], $this->quick('QUICK-SECOND', 'src/Foo.php')['scope']);

        file_put_contents($this->root . '/src/Foo.php', "<?php\n" . str_repeat("// fixed\n", 59));
        self::assertSame('', $this->finish('QUICK-SECOND'), 'untouched');

        file_put_contents($this->root . '/CHANGELOG.md', $entries . "- one\n- two\n");
        $this->quick('QUICK-THIRD', 'src/app.ts');
        file_put_contents($this->root . '/CHANGELOG.md', $entries . str_repeat("- new\n", 63));
        self::assertStringContainsString('Fast-path line limit exceeded: 61 modified lines', $this->finish('QUICK-THIRD'), 'its own entries count');
        file_put_contents($this->root . '/src/app.ts', str_repeat("// line\n", 61));
        file_put_contents($this->root . '/CHANGELOG.md', "# Changelog\n");
        self::assertStringContainsString('Fast-path line limit exceeded', $this->finish('QUICK-THIRD'), 'removed entries make no room for code');

        file_put_contents($this->root . '/src/app.ts', "const a = 2;\n");
        file_put_contents($this->root . '/CHANGELOG.md', $entries . str_repeat("- new\n", 58));
        self::assertSame('', $this->finish('QUICK-THIRD'));
    }

    public function testEarlierUncommittedLinesCountButNobodyIsToldToUndoThem(): void
    {
        $this->commit('{}');
        $workInProgress = "<?php\n" . str_repeat("// unfinished\n", 63);
        file_put_contents($this->root . '/src/Foo.php', $workInProgress);
        $warnings = array_column($this->quick('QUICK-WIP', 'src/Foo.php')['warnings'], 'message', 'code');
        self::assertSame(
            'Already changed and not committed: src/Foo.php (63 lines). These lines count towards the 60 of this fix, so finish will refuse it.'
            . ' Keep them. If the fix needs more, change nothing yet: ask the developer to commit them, then start a new quick task.',
            $warnings['quick.earlier_lines'] ?? null,
        );

        file_put_contents($this->root . '/src/Foo.php', $workInProgress . "// fixed\n");
        $refusal = $this->finish('QUICK-WIP');
        self::assertStringContainsString('64 modified lines (limit: 60). Up to 63 of them were there when the task started (src/Foo.php): keep those. Undo only lines of your own', $refusal);

        // What both texts advise: the earlier lines committed without the fix, then a new task.
        file_put_contents($this->root . '/src/Foo.php', $workInProgress);
        self::assertSame(0, $this->exitCode('git add src/Foo.php && git -c user.email=x@y.test -c user.name=X commit -qm wip'));
        self::assertArrayNotHasKey('quick.earlier_lines', array_column($this->quick('QUICK-AGAIN', 'src/Foo.php')['warnings'] ?? [], 'message', 'code'));
        file_put_contents($this->root . '/src/Foo.php', $workInProgress . "// fixed\n");
        self::assertSame('', $this->finish('QUICK-AGAIN'));

        file_put_contents($this->root . '/src/app.ts', str_repeat("// new\n", 61));
        self::assertArrayNotHasKey('quick.earlier_lines', array_column($this->quick('QUICK-CLEAN', 'src/Bar.php')['warnings'] ?? [], 'message', 'code'));
    }

    public function testAFewEarlierLinesLeaveRoomForTheRest(): void
    {
        $this->commit('{}');
        file_put_contents($this->root . '/src/Foo.php', "<?php\n" . str_repeat("// earlier\n", 5));
        self::assertStringContainsString('so 55 are left.', implode("\n", array_column($this->quick('QUICK-SOME', 'src/Foo.php')['warnings'], 'message')));
        file_put_contents($this->root . '/src/Foo.php', "<?php\n" . str_repeat("// earlier\n", 5) . str_repeat("// fixed\n", 55));
        self::assertSame('', $this->finish('QUICK-SOME'));
    }

    /** An isolated Run changes its own worktree, while the uncommitted entries are in the developer's checkout. */
    public function testEarlierEntriesMakeNoRoomForCodeInAnIsolatedRun(): void
    {
        file_put_contents($this->root . '/CHANGELOG.md', "# Changelog\n");
        $this->commit('{"contract": {"workspace": "isolated"}}');
        file_put_contents($this->root . '/CHANGELOG.md', "# Changelog\n" . str_repeat("- earlier\n", 100));
        file_put_contents($this->root . '/src/Foo.php', "<?php\n" . str_repeat("// unfinished\n", 70));
        self::assertNotContains('quick.earlier_lines', array_column($this->quick('QUICK-ISO', 'src/Foo.php')['warnings'] ?? [], 'code'));
        $workspace = (new ExecutionPlanStore($this->root))->boundWorkspace('QUICK-ISO');
        self::assertIsString($workspace);
        self::assertNotSame($this->root, $workspace);

        try {
            file_put_contents($workspace . '/src/Foo.php', "<?php\n" . str_repeat("// more\n", 61));
            file_put_contents($workspace . '/CHANGELOG.md', "# Changelog\n- entry\n- entry\n");
            $refusal = $this->finish('QUICK-ISO');
            self::assertStringContainsString('Fast-path line limit exceeded', $refusal);
            self::assertStringNotContainsString('when the task started', $refusal, 'the worktree began without them');
        } finally {
            exec('git -C ' . escapeshellarg($this->root) . ' worktree remove --force ' . escapeshellarg($workspace) . ' 2>&1');
        }
    }

    /** finish compared the files of the developer's checkout, so an edit of the same file in the worktree passed. */
    public function testTheDevelopersChangesDoNotDecideTheScopeOfAnIsolatedRun(): void
    {
        file_put_contents($this->root . '/CHANGELOG.md', "# Changelog\n");
        file_put_contents($this->root . '/src/Bar.php', "<?php\n");
        $this->commit('{"contract": {"workspace": "isolated"}}');
        file_put_contents($this->root . '/src/Bar.php', "<?php\n// unfinished\n");
        file_put_contents($this->root . '/CHANGELOG.md', "# Changelog\n" . str_repeat("- earlier\n", 90));
        $this->quick('QUICK-ISO', 'src/Foo.php');
        $workspace = (new ExecutionPlanStore($this->root))->boundWorkspace('QUICK-ISO');
        self::assertIsString($workspace);

        try {
            file_put_contents($workspace . '/src/Foo.php', "<?php\n// fixed\n");
            file_put_contents($workspace . '/src/Bar.php', "<?php\n// not in the scope\n");
            $this->assertFinishes('QUICK-ISO', 'Fast-path scope violated: modified undeclared file(s): src/Bar.php');

            file_put_contents($workspace . '/src/Bar.php', "<?php\n");
            file_put_contents($workspace . '/CHANGELOG.md', "# Changelog\n" . str_repeat("- new\n", 90));
            $this->assertFinishes('QUICK-ISO', 'Fast-path line limit exceeded: 91 modified lines');

            file_put_contents($workspace . '/CHANGELOG.md', "# Changelog\n- new\n");
            file_put_contents($this->root . '/src/Bar.php', "<?php\n// the developer goes on\n");
            self::assertSame('', $this->finish('QUICK-ISO'), 'work in the other checkout is not a change of this Run');
        } finally {
            exec('git -C ' . escapeshellarg($this->root) . ' worktree remove --force ' . escapeshellarg($workspace) . ' 2>&1');
        }
    }

    public function testEarlierRestylingOfAChangelogMakesNoRoomForCode(): void
    {
        file_put_contents($this->root . '/CHANGELOG.md', str_repeat("v1.x\n------\n", 100));
        $this->commit('{}');
        file_put_contents($this->root . '/CHANGELOG.md', str_repeat("v1.x\n", 100));
        $this->quick('QUICK-STYLE', 'src/Foo.php');
        file_put_contents($this->root . '/src/Foo.php', "<?php\n" . str_repeat("// more\n", 61));
        self::assertStringContainsString('Fast-path line limit exceeded: 61 modified lines', $this->finish('QUICK-STYLE'));
    }

    /** @return iterable<string, array{string, string, string}> file before, file after and what finish refuses, '' for nothing */
    public static function changesAtTheLineLimit(): iterable
    {
        $lines = static fn (int $count, string $line = "// more\n"): string => "<?php\n" . str_repeat($line, $count);
        $sixtyOne = 'Fast-path line limit exceeded: 61 modified lines';
        yield '60 added' => [$lines(0), $lines(60), ''];
        yield '61 added' => [$lines(0), $lines(61), $sixtyOne];
        // `+++$i;` and `--- old` in the patch look like its file headers.
        yield '60 added and an increment' => [$lines(0), $lines(60) . "++\$i;\n", $sixtyOne];
        yield '60 added and a decrement' => [$lines(0), $lines(60) . "--\$i;\n", $sixtyOne];
        yield '60 removed and a decrement' => [$lines(60) . "--\$i;\n", $lines(0), $sixtyOne];
        yield '61 increments' => [$lines(0), $lines(61, "++\$i;\n"), $sixtyOne];
        yield '30 replaced' => [$lines(30, "--\$i;\n"), $lines(30, "++\$i;\n"), ''];
        yield '30 replaced and one added' => [$lines(30, "--\$i;\n"), $lines(31, "++\$i;\n"), $sixtyOne];
        yield 'the last line without a newline' => [$lines(0), $lines(60) . '++$i;', $sixtyOne];
        yield 'a binary file' => [$lines(0), "<?php\n\0", 'and Git has none for: src/Foo.php (binary, or marked -diff)'];
    }

    #[DataProvider('changesAtTheLineLimit')]
    public function testTheLineLimitCountsEveryChangedLine(string $before, string $after, string $refusal): void
    {
        file_put_contents($this->root . '/src/Foo.php', $before);
        $this->commit('{}');
        // The limit is what is tested, so the change need not be valid PHP.
        $this->quick('QUICK-LIMIT', 'src/Foo.php', ['--verify=php -v']);
        file_put_contents($this->root . '/src/Foo.php', $after);
        $this->assertFinishes('QUICK-LIMIT', $refusal);
    }

    /** Git shows no lines for a file marked `-diff`, and other ones with a `textconv`. Both passed as a small change. */
    public function testAChangeThatThePatchHidesDoesNotCloseAsSmall(): void
    {
        file_put_contents($this->root . '/.gitattributes', "src/Foo.php -diff\nsrc/Bar.php diff=quiet\n");
        file_put_contents($this->root . '/src/Bar.php', "<?php\n");
        $this->commit('{}');
        exec('git -C ' . escapeshellarg($this->root) . ' config diff.quiet.textconv true');
        foreach (['Foo' => 'and Git has none for: src/Foo.php', 'Bar' => 'Fast-path line limit exceeded: 61 modified lines'] as $file => $refusal) {
            $this->quick('QUICK-' . $file, 'src/' . $file . '.php');
            file_put_contents($this->root . '/src/' . $file . '.php', "<?php\n" . str_repeat("// more\n", 61));
            $this->assertFinishes('QUICK-' . $file, $refusal);
            file_put_contents($this->root . '/src/' . $file . '.php', "<?php\n");
        }
    }

    public function testANewFileCountsLikeAChangedOne(): void
    {
        $this->commit('{}');
        file_put_contents($this->root . '/src/New.php', "<?php\n");
        $this->quick('QUICK-NEW', 'src/New.php', ['--verify=php -v']);
        file_put_contents($this->root . '/src/New.php', "<?php\n" . str_repeat("++\$i;\n", 60));
        $this->assertFinishes('QUICK-NEW', 'Fast-path line limit exceeded: 61 modified lines');
        file_put_contents($this->root . '/src/New.php', "\0");
        $this->assertFinishes('QUICK-NEW', 'and Git has none for: src/New.php');
        file_put_contents($this->root . '/src/New.php', "<?php\n" . str_repeat("++\$i;\n", 59));
        $this->assertFinishes('QUICK-NEW', '');
    }

    /** A refused change is neither acknowledged nor closed, however often finish runs; an accepted one is closed. */
    private function assertFinishes(string $taskId, string $refusal): void
    {
        foreach ([1, 2] as $call) {
            $output = $this->finish($taskId);
            $refusal === '' ? self::assertSame('', $output) : self::assertStringContainsString($refusal, $output, 'call ' . $call);
            self::assertSame($refusal === '', (new ReviewAcknowledgementStore($this->root))->find($taskId) !== null);
            self::assertSame($refusal === '', ClosedRunRecord::find($this->root, $taskId) !== null);
        }
    }

    public function testAnUncommittedChangelogThatIsNamedCountsOnlyItsNewLines(): void
    {
        $this->commit('{}');
        file_put_contents($this->root . '/CHANGELOG.md', str_repeat("- old\n", 100));
        $this->quick('QUICK-NEWLOG', 'src/Foo.php,CHANGELOG.md');
        file_put_contents($this->root . '/CHANGELOG.md', str_repeat("- old\n", 100) . "- new\n");
        self::assertSame('', $this->finish('QUICK-NEWLOG'));
    }

    public function testAChangelogThatQuotesAMarkerDoesNotFailEveryFix(): void
    {
        file_put_contents($this->root . '/CHANGELOG.md', "# Changelog\n<<<<<<< HEAD\n");
        $this->commit('{}');
        $this->quick('QUICK-QUOTE', 'src/Foo.php');
        file_put_contents($this->root . '/src/Foo.php', "<?php\n// fixed\n");
        self::assertSame('', $this->finish('QUICK-QUOTE'));
    }

    public function testQuickSaysWhenNothingChecksTheCommitsOfThisCheckout(): void
    {
        $this->commit('{}');
        $codes = fn (string $taskId): array => array_column($this->quick($taskId, 'src/Foo.php')['warnings'] ?? [], 'message', 'code');
        self::assertArrayNotHasKey('quick.git_hooks_inactive', $codes('QUICK-NORULES'), 'a project without commit rules');

        file_put_contents($this->root . '/.agent-loop/githooks.json', '{"commit_msg": {"required_section": "WHY"}}');
        self::assertSame(
            'Nothing checks your commits against .agent-loop/githooks.json in this checkout. Git hooks: project policy exists but core.hooksPath is unset;'
            . ' run vendor/bin/agent-loop setup sync-githooks --hooks-dir=.githooks.'
            . ' Do this after `finish` and before you commit: files that it writes are outside the scope of this task.',
            $codes('QUICK-NOHOOK')['quick.git_hooks_inactive'] ?? null,
        );

        // What the text advises works in this order.
        file_put_contents($this->root . '/src/Foo.php', "<?php\n// fixed\n");
        self::assertSame('', $this->finish('QUICK-NOHOOK'));

        $hooks = $this->root . '/.git/hooks';
        file_put_contents($hooks . '/pre-push', "#!/bin/sh\n");
        chmod($hooks . '/pre-push', 0o755);
        self::assertStringContainsString('would disable them', $codes('QUICK-LFS')['quick.git_hooks_inactive'] ?? '', 'another hook does not check a commit');
        unlink($hooks . '/pre-push');

        // A commit hook that the project wrote itself may call agent-loop.
        $own = $hooks . '/commit-msg';
        file_put_contents($own, "#!/bin/sh\nvendor/bin/agent-loop githooks commit-msg \"$1\"\n");
        chmod($own, 0o755);
        self::assertArrayNotHasKey('quick.git_hooks_inactive', $codes('QUICK-OWNHOOK'));
        unlink($own);

        ob_start();
        self::assertSame(0, (new InitSyncGitHooksCommand($this->root))->run(['--hooks-dir=.githooks']), (string) ob_get_clean());
        self::assertArrayNotHasKey('quick.git_hooks_inactive', $codes('QUICK-HOOKED'));
        file_put_contents($this->root . '/.githooks/commit-msg', "\n# an older version\n", FILE_APPEND);
        self::assertArrayNotHasKey('quick.git_hooks_inactive', $codes('QUICK-OLDHOOK'), 'an older hook still checks');
    }

    public function testQuickSaysWhyItLeavesAChangelogOut(): void
    {
        mkdir($this->root . '/changelog.md', 0o775);
        file_put_contents($this->root . '/changelog', "#!/bin/sh\n");
        $this->commit('{}');
        $payload = $this->quick('QUICK-NONE', 'src/Foo.php');
        self::assertSame(['src/Foo.php'], $payload['scope'], 'a directory and a script are no changelog');
        self::assertNotContains('quick.changelog_left_out', array_column($payload['warnings'], 'code'));

        file_put_contents($this->root . '/CHANGELOG.md', "# Changelog\n");
        $this->assertLeftOut('CHANGELOG.md to the scope: it is not committed yet.', 'QUICK-UNTRACKED');

        file_put_contents($this->root . '/CHANGELOG.txt', "x\n");
        $this->assertLeftOut('CHANGELOG.md and CHANGELOG.txt to the scope: there is more than one.', 'QUICK-TWO');

        unlink($this->root . '/CHANGELOG.txt');
        unlink($this->root . '/CHANGELOG.md');
        symlink('README.md', $this->root . '/CHANGELOG.md');
        file_put_contents($this->root . '/README.md', "x\n");
        exec('git -C ' . escapeshellarg($this->root) . ' add CHANGELOG.md README.md && git -C ' . escapeshellarg($this->root) . ' -c user.email=x@y.test -c user.name=X commit -qm link', $output, $exit);
        self::assertSame(0, $exit);
        $this->assertLeftOut('CHANGELOG.md to the scope: it is a link to another file.', 'QUICK-LINK');
    }

    private function assertLeftOut(string $reason, string $taskId): void
    {
        $payload = $this->quick($taskId, 'src/Foo.php');
        self::assertSame(['src/Foo.php'], $payload['scope']);
        $messages = array_column($payload['warnings'], 'message', 'code');
        self::assertStringContainsString('quick did not add ' . $reason, $messages['quick.changelog_left_out'] ?? '');
    }

    /** @return string why finish refused; empty when the task is complete */
    private function finish(string $taskId): string
    {
        ob_start();
        try {
            $exit = (new HostFrontDoorCommand($this->root))->run('finish', [$taskId, '--format=json']);
        } finally {
            $output = (string) ob_get_clean();
        }

        return $exit === 0 ? '' : 'refused: ' . $output;
    }

    private static function markerCheck(string $file): string
    {
        return 'php -r ' . escapeshellarg('exit(is_file($argv[1]) && preg_match(\'/^(<{7}|>{7})( |\\r?$)/m\', (string) file_get_contents($argv[1])) === 1 ? 1 : 0);') . ' -- ' . escapeshellarg($file);
    }

    #[DataProvider('tooManyFiles')]
    public function testOnlyOneChangelogDoesNotCountAsAFile(string $files): void
    {
        mkdir($this->root . '/lib');
        mkdir($this->root . '/bin');
        foreach (['CHANGELOG.md', 'lib/CHANGELOG.md', 'bin/changelog', 'src/Changelog.php', 'README.md'] as $file) {
            file_put_contents($this->root . '/' . $file, "x\n");
        }
        $this->commit('{}');

        $refusal = json_encode($this->quick('QUICK-MANY', $files), JSON_THROW_ON_ERROR);

        self::assertStringContainsString('allows at most 2 files and one CHANGELOG', $refusal);
        self::assertDirectoryDoesNotExist($this->root . '/.agent-loop/contracts/QUICK-MANY');
    }

    /** @return iterable<string, array{string}> */
    public static function tooManyFiles(): iterable
    {
        yield 'three files' => ['src/Foo.php,src/app.ts,src/config.json'];
        yield 'three files and a changelog' => ['src/Foo.php,src/app.ts,src/config.json,CHANGELOG.md'];
        yield 'two files and two changelogs' => ['src/Foo.php,src/app.ts,CHANGELOG.md,lib/CHANGELOG.md'];
        yield 'a script of that name is code' => ['src/Foo.php,src/app.ts,bin/changelog'];
        yield 'a class of that name is code' => ['src/Foo.php,src/app.ts,src/Changelog.php'];
        yield 'another document' => ['src/Foo.php,src/app.ts,README.md'];
    }

    public function testAChangelogAloneOrNextToADocumentStillRunsTheDeclaredChecks(): void
    {
        file_put_contents($this->root . '/CHANGELOG.md', "# Changelog\n");
        file_put_contents($this->root . '/README.md', "# X\n");
        $this->commit('{"contract": {"validation": {"checks": ["composer ci"]}}}');

        self::assertSame(['composer ci'], $this->quick('QUICK-ALONE', 'CHANGELOG.md')['validation']);
        self::assertSame(["php -l 'src/Foo.php'", 'composer ci'], $this->quick('QUICK-DOC', 'src/Foo.php,README.md,CHANGELOG.md')['validation']);
    }

    public function testPhpOnlyScopeIsUnchanged(): void
    {
        $this->commit('{"contract": {"validation": {"checks": ["composer ci"]}}}');

        self::assertSame(["php -l 'src/Foo.php'"], $this->quick('QUICK-PHP', 'src/Foo.php')['validation']);
    }

    public function testQuickWarnsAboutPhpScopeOutsideAPhpStanMapsRecordedScope(): void
    {
        // #1867: quick prepares like enter, so it reports the same warning instead of preparing silently.
        mkdir($this->root . '/resources', 0o775, true);
        file_put_contents($this->root . '/resources/de.php', "<?php\n\nreturn [];\n");
        $this->commit('{}');
        mkdir($this->root . '/.agent-loop/map', 0o775, true);
        (new IndexWriter())->write(
            new AgentMapIndex(
                schemaVersion: '2.0',
                root: $this->root,
                backend: AgentMapBuilder::forLanguages([SourceLanguage::PHP], new PhpStanSemanticAnalyzer())->backend(),
                files: [],
                fingerprint: new AnalysisFingerprint('2.2.0', 'sha256:config', 'sha256:lock', 'sha256:current', semanticScope: new SemanticScope(['src'], [], [])),
            ),
            $this->root . '/.agent-loop/map/php-symbols.json',
        );

        $result = $this->quick('QUICK-UNINDEXED', 'resources/de.php');

        $warnings = is_array($result['warnings'] ?? null) ? $result['warnings'] : [];
        $warning = array_values(array_filter($warnings, static fn (mixed $entry): bool => is_array($entry) && ($entry['code'] ?? null) === 'quick.scope_not_indexed'))[0] ?? [];
        self::assertSame('agent-map', $warning['owner'] ?? null);
        self::assertStringContainsString('is not indexed: resources/de.php.', (string) ($warning['message'] ?? ''));
        self::assertStringContainsString('add its directory to map.paths', (string) ($warning['message'] ?? ''));
    }

    /**
     * #2064: the shell reads the `|` as a pipe, so the check could never pass, or passed whatever the tests said. Once
     * the Contract exists its validation stays, so the call is refused before it does.
     */
    #[DataProvider('unquotedPatterns')]
    public function testAnUnquotedPatternInVerifyLeavesNoContractAndTheSameCallWorksOnceItIsQuoted(string $verify): void
    {
        $this->commit('{}');

        $refusal = $this->quick('QUICK-PIPE', 'src/Foo.php', ['--verify=' . $verify]);
        self::assertStringContainsString($verify, $refusal['error']['message']);
        self::assertStringContainsString('quick created no Contract', $refusal['error']['message']);
        self::assertDirectoryDoesNotExist($this->root . '/.agent-loop/contracts/QUICK-PIPE');

        $quoted = "php -r 'exit(0);' -- 'Nth|Split'";
        self::assertSame([$quoted], $this->quick('QUICK-PIPE', 'src/Foo.php', ['--verify=' . $quoted])['validation']);
    }

    /** @return iterable<string, array{string}> */
    public static function unquotedPatterns(): iterable
    {
        yield 'first observed run' => ['php vendor/bin/phpunit --no-coverage --filter Nth|Split'];
        yield 'second observed run' => ['php vendor/bin/phpunit --no-coverage --filter=/nth|split/i'];
        yield 'an existing command after it hides every failure' => ['php vendor/bin/phpunit --filter Split|sort'];
        yield 'between two anchors' => ['php vendor/bin/phpunit --filter ^testNth$|^testSplit$'];
        yield 'in a group' => ['php vendor/bin/phpunit --filter (Nth|Split)'];
        yield 'after a quoted pattern' => ["php vendor/bin/phpunit --filter 'a|b' --group x|y"];
        yield 'between two quoted words' => ['php vendor/bin/phpunit --filter "Nth"|"Split"'];
    }

    /** Other uses of the character keep working, also a pipe that is meant. */
    public function testAQuotedPatternAndAPipeWithASpaceAreAccepted(): void
    {
        $this->commit('{}');

        $commands = [
            "phpunit --filter 'Nth|Split'", 'phpunit --filter "Nth|Split"', 'phpunit --filter "a\\"b|c"', "phpunit --filter \"\\\nNth|Split\"",
            'phpunit --filter Nth\\|Split', 'phpunit --filter "' . str_repeat('a', 20_000) . '|b"',
            'php -l src/Foo.php | grep -q syntax', 'php -l src/Foo.php |grep -q syntax', 'php -l src/Foo.php| grep -q syntax',
            'php -l src/Foo.php||exit 1', 'php -l src/Foo.php >|out.txt',
            'test "$(grep -cE "TODO|FIXME" src/Foo.php)" = 0', 'test "`grep -cE "TODO|FIXME" src/Foo.php`" = 0',
        ];
        self::assertSame($commands, $this->quick('QUICK-PIPE', 'src/Foo.php', array_map(static fn (string $command): string => '--verify=' . $command, $commands))['validation']);
    }

    public function testEveryVerifyValueIsChecked(): void
    {
        $this->commit('{}');

        $refusal = $this->quick('QUICK-PIPE', 'src/Foo.php', ['--verify=php -l src/Foo.php', '--verify=phpunit --filter a|b']);
        self::assertStringContainsString('phpunit --filter a|b', $refusal['error']['message']);
        self::assertDirectoryDoesNotExist($this->root . '/.agent-loop/contracts/QUICK-PIPE');
    }

    /** The way out is the refusal before the approval. An approved validation cannot be exchanged for another one. */
    public function testTheValidationOfAnApprovedQuickTaskCannotBeReplaced(): void
    {
        $this->commit('{}');
        $this->quick('QUICK-PIPE', 'src/Foo.php', ['--verify=php -r "exit(1);"']);

        // The second value is refused for the Contract, too: correcting the pattern would not help here.
        foreach (['php -l src/Foo.php', 'phpunit --filter a|b'] as $other) {
            $refusal = $this->quick('QUICK-PIPE', 'src/Foo.php', ['--verify=' . $other]);
            self::assertStringContainsString('already has a Contract', $refusal['error']['message']);
        }
        self::assertSame(['php -r "exit(1);"'], (new TaskContractStore($this->root))->load('QUICK-PIPE')->validation);
    }

    public function testExplicitVerifyStillWins(): void
    {
        $this->commit('{}');

        self::assertSame(['make lint'], $this->quick('QUICK-VERIFY', 'src/app.ts', ['--verify=make lint'])['validation']);
    }

    /**
     * @param list<string> $extra
     *
     * @return array<string, mixed>
     */
    private function quick(string $taskId, string $files, array $extra = []): array
    {
        ob_start();
        try {
            (new HostFrontDoorCommand($this->root))->run('quick', [$taskId, 'Change it', '--file=' . $files, '--format=json', ...$extra]);
        } finally {
            $output = (string) ob_get_clean();
        }

        return json_decode($output, true, 512, JSON_THROW_ON_ERROR);
    }

    /** Recall offers a Finding by its path only, so one that was captured without a scope reached no later task. */
    public function testTheFinishTextFillsTheScopeOfASuggestedFindingWithoutTheChangelog(): void
    {
        file_put_contents($this->root . '/CHANGELOG.md', "# Changelog\n");
        file_put_contents($this->root . '/src/My Foo.php', "<?php\n");
        $this->commit('{}');
        self::assertSame(['src/Foo.php', 'src/My Foo.php', 'CHANGELOG.md'], $this->quick('QUICK-HINT', 'src/Foo.php,src/My Foo.php')['scope']);
        file_put_contents($this->root . '/src/Foo.php', "<?php\n// fixed\n");

        $text = $this->finishText('QUICK-HINT');

        self::assertStringContainsString("agent-loop learn capture --task QUICK-HINT --by <actor> --observation TEXT --hypothesis TEXT --evidence TEXT --scope 'src/Foo.php' --scope 'src/My Foo.php'\n", $text);
        self::assertStringContainsString('Change it to where the lesson applies.', $text);

        $this->quick('QUICK-LOG', 'CHANGELOG.md');
        file_put_contents($this->root . '/CHANGELOG.md', "# Changelog\n\n- Foo is fixed.\n");
        self::assertStringContainsString("--evidence TEXT --scope PATH\n", $this->finishText('QUICK-LOG'), 'the agent has to name where the lesson applies');
    }

    public function testTheFinishTextNamesTheRecordedFindingAndItsClassifyStepInsteadOfAskingForOne(): void
    {
        $this->commit('{"prompting": {"language": "en"}}');
        $this->quick('QUICK-FOUND', 'src/Foo.php');
        file_put_contents($this->root . '/src/Foo.php', "<?php\n// fixed\n");

        $first = $this->finishText('QUICK-FOUND', [
            '--by', 'lars',
            '--finding-observation', 'Foo was wrong.',
            '--finding-hypothesis', 'Nobody checked it.',
            '--finding-conclusion', 'Check Foo.',
            '--finding-confidence', 'high',
            '--finding-sensitivity', 'public',
        ]);

        $files = glob($this->root . '/.agent-loop/learning/findings/validated/*.json') ?: [];
        self::assertCount(1, $files);
        $id = basename($files[0], '.json');
        foreach ([$first, $this->finishText('QUICK-FOUND')] as $text) {
            self::assertStringContainsString('Recorded as Finding: ' . $id . "\n", $text);
            self::assertStringContainsString('ADD_LEARNING_NOTE', $text);
            self::assertStringContainsString('  agent-loop learn finding-classify ' . $id . ' <classification> ', $text);
            self::assertStringNotContainsString('record a Finding:', $text);
            self::assertStringNotContainsString('learn capture', $text);
        }

        (new FindingClassifier())->classify(
            root: $this->root . '/.agent-loop/learning',
            findingId: $id,
            classification: LearningClassification::ADD_LEARNING_NOTE,
            patternKey: 'foo.check',
            validationCase: new ValidationCase(given: 'A Foo.', when: 'It changes.', then: 'It is checked.'),
        );
        $classified = $this->finishText('QUICK-FOUND');
        self::assertStringContainsString('Recorded as Finding: ' . $id . "\n", $classified);
        self::assertStringNotContainsString('finding-classify', $classified);

        unlink($files[0]);
        $missing = $this->finishText('QUICK-FOUND');
        self::assertStringContainsString('The Findings of this Run could not be read: ', $missing);
        self::assertStringContainsString($id, $missing);
    }

    /** @param list<string> $options */
    private function finishText(string $taskId, array $options = []): string
    {
        ob_start();
        try {
            $exit = (new HostFrontDoorCommand($this->root))->run('finish', [$taskId, ...$options]);
        } finally {
            $output = (string) ob_get_clean();
        }
        self::assertSame(0, $exit, $output);

        return $output;
    }

    private function exitCode(string $command): int
    {
        exec('cd ' . escapeshellarg($this->root) . ' && ' . $command . ' >/dev/null 2>&1', $output, $exit);

        return $exit;
    }

    private function commit(string $config): string
    {
        mkdir($this->root . '/.agent-loop', 0o775, true);
        file_put_contents($this->root . '/.agent-loop/init.json', $config);
        $git = 'git -C ' . escapeshellarg($this->root) . ' -c user.email=x@y.test -c user.name=X ';
        exec('git init -q ' . escapeshellarg($this->root) . ' && ' . $git . 'add -A && ' . $git . 'commit -qm base 2>&1', $output, $exit);
        if ($exit !== 0) {
            throw new RuntimeException('Unable to commit the quick fixture: ' . implode("\n", $output));
        }

        return trim((string) shell_exec('git -C ' . escapeshellarg($this->root) . ' rev-parse HEAD'));
    }
}
