<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use Closure;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use voku\AgentEdit\Apply\RenamePlanApplier;
use voku\AgentEdit\EditEngine;
use voku\AgentLoop\Edit\EditCommand;
use voku\AgentLoop\Edit\EditMutationLock;
use voku\AgentLoop\Edit\Refactor\RefactorEditCommand;
use voku\AgentLoop\Edit\Refactor\RefactorVerifyDispatchCommand;
use voku\AgentLoop\Workflow\TaskContract;
use voku\AgentLoop\Workflow\TaskContractStore;
use voku\AgentMap\Index\AgentMapIndex;
use voku\AgentMap\Index\IndexWriter;
use voku\AgentLoop\Tests\Support\CachedAgentMapBuilder;

final class RefactorEditCommandTest extends TestCase
{
    private string $root;
    private AgentMapIndex $map;
    private string $mapPath;
    private string $planPath;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/agent-loop-refactor-command-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/src', 0o775, true);
        file_put_contents($this->root . '/src/Service.php', <<<'PHP'
<?php

declare(strict_types=1);

namespace Demo;

final class Service
{
    public function oldName(): void
    {
    }
}
PHP);

        $this->map = CachedAgentMapBuilder::build($this->root, ['src'], []);
        $this->mapPath = $this->root . '/map.json';
        (new IndexWriter())->write($this->map, $this->mapPath);
        $this->planPath = $this->root . '/plan.json';
        file_put_contents($this->planPath, json_encode($this->plan(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }

    protected function tearDown(): void
    {
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->root, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($iterator as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($this->root);
    }

    public function testEditCommandRoutesRefactorDryRunBeforeMethodTargetParsing(): void
    {
        $before = (string) file_get_contents($this->root . '/src/Service.php');

        ob_start();
        $exit = (new EditCommand($this->root))->run([
            'refactor',
            $this->planPath,
            '--task=REFACTOR-DRY',
            '--map-index=' . $this->mapPath,
            '--dry-run',
        ]);
        $output = (string) ob_get_clean();

        self::assertSame(0, $exit);
        self::assertStringContainsString('Refactor execution bundle prepared:', $output);
        self::assertSame($before, file_get_contents($this->root . '/src/Service.php'));

        $execution = $this->execution('REFACTOR-DRY');
        self::assertSame('prepared', $execution['status']);
        self::assertSame('method_rename_plan', $execution['plan']['type']);
        self::assertSame('method:Demo\\Service::oldName', $execution['plan']['target_id']);
        self::assertSame('rename-plan', $execution['runner']['name']);
        self::assertTrue($execution['runner']['dry_run']);
        self::assertSame(0, $execution['runner']['model_input_tokens']);
        self::assertSame(0, $execution['runner']['model_tool_calls']);
    }

    public function testMutationPublicationRunsInsideSharedProjectLock(): void
    {
        $state = new class {
            public bool $insideLock = false;
            public bool $observedPublication = false;
        };
        $lock = new EditMutationLock(
            synchronizeOperation: static function (string $projectRoot, Closure $operation) use ($state): mixed {
                self::assertNotSame('', $projectRoot);
                self::assertFalse($state->insideLock);
                $state->insideLock = true;
                try {
                    return $operation();
                } finally {
                    $state->insideLock = false;
                }
            },
        );
        $applier = new RenamePlanApplier(
            renameOperation: static function (string $from, string $to) use ($state): bool {
                self::assertTrue($state->insideLock, 'rename-plan publication must stay inside the shared edit mutation lock');
                if (str_contains($from, '.agent-edit-plan-stage-')) {
                    $state->observedPublication = true;
                }

                return rename($from, $to);
            },
        );
        $command = new RefactorEditCommand(
            $this->root,
            new EditEngine(applierOverrides: [RenamePlanApplier::class => $applier]),
            $lock,
        );

        ob_start();
        $exit = $command->run([
            $this->planPath,
            '--task=REFACTOR-LOCK',
            '--map-index=' . $this->mapPath,
        ]);
        ob_end_clean();

        self::assertSame(0, $exit);
        self::assertTrue($state->observedPublication);
        self::assertFalse($state->insideLock);
        self::assertStringContainsString('function newName()', (string) file_get_contents($this->root . '/src/Service.php'));
        self::assertSame('runner_succeeded', $this->execution('REFACTOR-LOCK')['status']);
    }

    public function testMutationIsRefusedBeforeAnySourceChangeWhenTheExecutionContractIsNotReady(): void
    {
        $this->bindUnreadyL2Task('REFACTOR-GATE');
        $before = (string) file_get_contents($this->root . '/src/Service.php');

        ob_start();
        $exit = (new RefactorEditCommand($this->root))->run([
            $this->planPath,
            '--task=REFACTOR-GATE',
            '--map-index=' . $this->mapPath,
        ]);
        ob_end_clean();

        self::assertSame(1, $exit);
        self::assertSame($before, file_get_contents($this->root . '/src/Service.php'));
        self::assertFileDoesNotExist($this->root . '/.agent-loop/edit/REFACTOR-GATE/execution.json');
    }

    public function testMutationIsRefusedBeforeAnySourceChangeWhileTheContractIsUnapproved(): void
    {
        (new TaskContractStore($this->root))->create('REFACTOR-PLANNED', 'Rename the service method.', ['src/Service.php'], [], ['composer ci'], 'lars');
        $before = (string) file_get_contents($this->root . '/src/Service.php');

        ob_start();
        $exit = (new RefactorEditCommand($this->root))->run([
            $this->planPath,
            '--task=REFACTOR-PLANNED',
            '--map-index=' . $this->mapPath,
        ]);
        $output = (string) ob_get_clean();

        self::assertSame(1, $exit, $output);
        self::assertSame($before, file_get_contents($this->root . '/src/Service.php'));
        self::assertFileDoesNotExist($this->root . '/.agent-loop/edit/REFACTOR-PLANNED/execution.json');
    }

    public function testALocalLabelWithoutAnyContractAppliesTheRefactor(): void
    {
        // A refactor the developer asked for directly, outside any governed task,
        // needs no card or Contract: the label only names the evidence bundle (#1709).
        ob_start();
        $exit = (new RefactorEditCommand($this->root))->run([
            $this->planPath,
            '--task=local-rename',
            '--map-index=' . $this->mapPath,
        ]);
        $output = (string) ob_get_clean();

        self::assertSame(0, $exit, $output);
        self::assertStringContainsString('function newName()', (string) file_get_contents($this->root . '/src/Service.php'));
        self::assertSame('runner_succeeded', $this->execution('local-rename')['status']);
        self::assertDirectoryDoesNotExist($this->root . '/.agent-loop/contracts');
    }

    public function testAnUnrelatedUnapprovedGovernedTaskDoesNotBlockALocalLabel(): void
    {
        // The Contract gate is keyed on the supplied task id. A pending governed task elsewhere in the project must
        // not stop a refactor the developer asked for directly (#1709, #1699).
        (new TaskContractStore($this->root))->create('GOVERNED-ELSEWHERE', 'Harden the importer.', ['src/Importer.php'], [], ['composer ci'], 'lars');

        ob_start();
        $exit = (new RefactorEditCommand($this->root))->run([
            $this->planPath,
            '--task=local-rename',
            '--map-index=' . $this->mapPath,
        ]);
        $output = (string) ob_get_clean();

        self::assertSame(0, $exit, $output);
        self::assertStringContainsString('function newName()', (string) file_get_contents($this->root . '/src/Service.php'));
        self::assertSame(TaskContract::CANDIDATE, (new TaskContractStore($this->root))->load('GOVERNED-ELSEWHERE')->status, 'the governed task is untouched');
    }

    public function testALocalLabelTouchingAnUnapprovedGovernedTaskAppliesAndRecordsTheOverlap(): void
    {
        // #1483 decision: Loop records the overlap and does not block; the label still only names the bundle.
        (new TaskContractStore($this->root))->create('GOV-1', 'Rename the service method.', ['src'], [], ['composer ci'], 'lars');

        ob_start();
        $dry = (new RefactorEditCommand($this->root))->run([$this->planPath, '--task=local-relabel', '--map-index=' . $this->mapPath, '--dry-run']);
        $dryOutput = (string) ob_get_clean();
        self::assertSame(0, $dry, $dryOutput);
        self::assertStringContainsString('- governed overlap (would touch): GOV-1 (contract candidate): src/Service.php', $dryOutput);

        ob_start();
        $exit = (new RefactorEditCommand($this->root))->run([$this->planPath, '--task=local-relabel', '--map-index=' . $this->mapPath]);
        $output = (string) ob_get_clean();

        self::assertSame(0, $exit, $output);
        self::assertStringStartsWith('Refactor execution bundle prepared: ', $output, 'hosts parse the first line');
        self::assertStringContainsString('function newName()', (string) file_get_contents($this->root . '/src/Service.php'));
        self::assertStringContainsString('- governed overlap: GOV-1 (contract candidate): src/Service.php', $output);
        $recorded = json_decode((string) file_get_contents($this->root . '/.agent-loop/edit/local-relabel/governed-overlap.json'), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('local-relabel', $recorded['label']);
        self::assertFalse($recorded['enforced']);
        self::assertSame([['task_id' => 'GOV-1', 'contract_status' => 'candidate', 'contract_revision' => 1, 'paths' => ['src/Service.php']]], $recorded['overlaps']);

        (new IndexWriter())->write(CachedAgentMapBuilder::build($this->root, ['src'], []), $this->mapPath);
        ob_start();
        (new RefactorVerifyDispatchCommand($this->root))->run(['--bundle=.agent-loop/edit/local-relabel', '--map-index=' . $this->mapPath]);
        $verify = (string) ob_get_clean();
        self::assertStringContainsString('- governed overlap recorded at apply: GOV-1 (contract candidate): src/Service.php (not enforced)', $verify);
    }

    public function testAGovernedTaskWhoseScopeTheRefactorDoesNotTouchIsNotRecorded(): void
    {
        (new TaskContractStore($this->root))->create('GOV-2', 'Harden the docs.', ['docs', 'src/Other.php'], [], ['composer ci'], 'lars');

        ob_start();
        $exit = (new RefactorEditCommand($this->root))->run([$this->planPath, '--task=local-rename', '--map-index=' . $this->mapPath]);
        $output = (string) ob_get_clean();

        self::assertSame(0, $exit, $output);
        self::assertStringNotContainsString('governed overlap', $output);
        self::assertFileDoesNotExist($this->root . '/.agent-loop/edit/local-rename/governed-overlap.json');
    }

    /** @return iterable<string, array{0: ?string, 1: list<string>, 2: string}> */
    public static function bundleLocations(): iterable
    {
        yield 'default state root' => [null, [], '.agent-loop/edit/local-rename'];
        yield 'configured paths.state_root' => ['var/agent-state', [], 'var/agent-state/edit/local-rename'];
        yield 'explicit --output-dir' => ['var/agent-state', ['--output-dir=build/rename-evidence'], 'build/rename-evidence'];
    }

    /**
     * Verify must consume the bundle path apply reported, never one rebuilt from the task id (#1710).
     *
     * @param list<string> $extra
     */
    #[DataProvider('bundleLocations')]
    public function testVerifyConsumesTheBundlePathApplyReported(?string $stateRoot, array $extra, string $expectedBundle): void
    {
        if ($stateRoot !== null) {
            mkdir($this->root . '/.agent-loop', 0o775, true);
            file_put_contents(
                $this->root . '/.agent-loop/init.json',
                json_encode(['version' => 1, 'paths' => ['state_root' => $stateRoot]], JSON_THROW_ON_ERROR),
            );
        }

        ob_start();
        $exit = (new RefactorEditCommand($this->root))->run([
            $this->planPath,
            '--task=local-rename',
            '--map-index=' . $this->mapPath,
            ...$extra,
        ]);
        $output = (string) ob_get_clean();

        self::assertSame(0, $exit, $output);
        $bundle = preg_match('/^Refactor execution bundle prepared: (.+)$/m', $output, $match) === 1 ? $match[1] : null;
        self::assertIsString($bundle, $output);
        self::assertSame(realpath($this->root . '/' . $expectedBundle), realpath($bundle));
        self::assertFileExists($bundle . '/execution.json');
        if ($expectedBundle !== '.agent-loop/edit/local-rename') {
            self::assertDirectoryDoesNotExist($this->root . '/.agent-loop/edit');
        }

        (new IndexWriter())->write(CachedAgentMapBuilder::build($this->root, ['src'], []), $this->mapPath);
        ob_start();
        $verifyExit = (new RefactorVerifyDispatchCommand($this->root))->run([
            '--bundle=' . $bundle,
            '--map-index=' . $this->mapPath,
        ]);
        $verifyOutput = (string) ob_get_clean();

        self::assertContains($verifyExit, [0, 3], $verifyOutput);
        self::assertFileExists($bundle . '/verification-result.json');
    }

    public function testRefactorHelpDescribesLocalLabelsAndTheReportedBundlePath(): void
    {
        ob_start();
        $exit = (new RefactorEditCommand($this->root))->run(['--help']);
        $apply = (string) ob_get_clean();
        ob_start();
        $verifyExit = (new RefactorVerifyDispatchCommand($this->root))->run(['--help']);
        $verify = (string) ob_get_clean();

        self::assertSame(0, $exit);
        self::assertSame(0, $verifyExit);
        self::assertStringNotContainsString('Required governed task ID.', $apply);
        self::assertStringContainsString('The governed task ID, or a short local label', $apply);
        self::assertStringContainsString("A governed task's execution contract must be ready before mutation", $apply);
        self::assertStringContainsString('edit/<task-id> under the configured state root', $apply);
        self::assertStringContainsString('agent-loop edit refactor verify --bundle=PATH', $apply);
        self::assertStringContainsString('verify --bundle=PATH', $verify);
        self::assertStringContainsString('"Refactor execution bundle prepared: PATH"', $verify);
        self::assertStringNotContainsString('.agent-loop/edit/', $apply . $verify);
    }

    public function testDryRunIsNotGatedByTheExecutionContract(): void
    {
        $this->bindUnreadyL2Task('REFACTOR-GATE-DRY');

        ob_start();
        $exit = (new RefactorEditCommand($this->root))->run([
            $this->planPath,
            '--task=REFACTOR-GATE-DRY',
            '--map-index=' . $this->mapPath,
            '--dry-run',
        ]);
        ob_end_clean();

        self::assertSame(0, $exit);
        self::assertSame('prepared', $this->execution('REFACTOR-GATE-DRY')['status']);
    }

    public function testRefactorRequiresAnExplicitValidTaskId(): void
    {
        $exit = (new RefactorEditCommand($this->root))->run([$this->planPath, '--map-index=' . $this->mapPath]);

        self::assertSame(1, $exit);
        self::assertDirectoryDoesNotExist($this->root . '/.agent-loop/edit');
    }

    private function bindUnreadyL2Task(string $taskId): void
    {
        $contracts = new TaskContractStore($this->root);
        $contracts->create($taskId, 'Harden the parser.', ['src/Service.php'], [], ['composer ci'], 'lars', tags: [], behaviorAnchors: [], operatingPromptManifest: 'skills/operational-prompting/operating-prompts.json', operatingPrompts: [[
            'id' => 'coverage-mutation',
            'arguments' => ['minimum_percentage_points' => 10, 'mutation_command' => 'vendor/bin/infection'],
        ]]);
        $contracts->approve($taskId, 'lars', $contracts->load($taskId)->revision);
        $recall = $this->root . '/.agent-loop/recall/' . $taskId;
        mkdir($recall, 0o775, true);
        file_put_contents($recall . '/facts.json', json_encode([
            'schema_version' => '1.0',
            'bundle_sha256' => str_repeat('a', 64),
            'facts' => [[
                'id' => 'operating-prompt.coverage-mutation',
                'type' => 'operating_prompt',
                'authority' => 'approved_contract',
                'source_ref' => 'skills/operational-prompting/operating-prompts.json#coverage-mutation',
                'scope' => ['src/Service.php'],
                'payload' => [
                    'prompt_id' => 'coverage-mutation',
                    'level' => 2,
                    'arguments' => ['minimum_percentage_points' => 10, 'mutation_command' => 'vendor/bin/infection'],
                    'content' => 'Create a project-specific test-hardening prompt.',
                    'template_sha256' => str_repeat('c', 64),
                ],
            ]],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }

    /** @return array<string, mixed> */
    private function plan(): array
    {
        $source = (string) file_get_contents($this->root . '/src/Service.php');
        $start = strpos($source, 'oldName');
        self::assertIsInt($start);
        $file = $this->map->file('src/Service.php');
        self::assertNotNull($file);
        $target = 'method:Demo\\Service::oldName';

        return [
            'type' => 'method_rename_plan',
            'contract_version' => '1.0',
            'status' => 'safe',
            'target_id' => $target,
            'provenance' => [
                'map_digest' => $this->map->mapDigest(),
                'backend' => $this->map->backend,
                'analysis_fingerprint' => $this->map->fingerprint?->toArray(),
            ],
            'edits' => [[
                'path' => 'src/Service.php',
                'source_sha256' => $file->sha256,
                'start_file_pos' => $start,
                'end_file_pos' => $start + strlen('oldName') - 1,
                'line_start' => 9,
                'line_end' => 9,
                'expected' => 'oldName',
                'replacement' => 'newName',
                'role' => 'declaration',
                'symbol_id' => $target,
                'resolution' => 'parser_resolved',
            ]],
            'blind_spots' => [],
            'stale_evidence' => [],
            'blockers' => [],
            'not_observable' => [],
        ];
    }

    /** @return array<string, mixed> */
    private function execution(string $taskId): array
    {
        $raw = file_get_contents($this->root . '/.agent-loop/edit/' . $taskId . '/execution.json');
        self::assertIsString($raw);
        $data = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($data);

        return $data;
    }
}
