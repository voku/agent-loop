<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use Composer\InstalledVersions;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use voku\AgentLoop\Dispatcher;
use voku\AgentLoop\Workflow\WorkflowTaskId;
use PHPUnit\Framework\Attributes\Group;
use voku\AgentMap\Index\IndexReader;

#[Group('slow')]
final class DispatcherTest extends TestCase
{
    /**
     * @param list<string>           $argv
     * @param non-empty-list<string> $expectedNeedles
     */
    private function assertRun(array $argv, int $expectedExit, array $expectedNeedles, string $root = '.'): void
    {
        $dispatcher = new Dispatcher($root);

        ob_start();
        $exit = $dispatcher->run($argv);
        $output = (string) ob_get_clean();

        self::assertSame($expectedExit, $exit);
        foreach ($expectedNeedles as $needle) {
            self::assertStringContainsString($needle, $output);
        }
    }

    public function testHelpIsPrintedAndSucceeds(): void
    {
        $this->assertRun(['agent-loop', 'help'], 0, ['agent-loop - unified CLI', 'edit', 'board', 'learn', 'map', 'recall', 'memory', 'workflow', 'setup']);
    }

    public function testHelpOfRecallCompileDoesNotReportWrittenArtifacts(): void
    {
        ob_start();
        try {
            (new Dispatcher('.'))->run(['agent-loop', 'recall', 'compile', '--help']);
        } finally {
            $output = (string) ob_get_clean();
        }

        self::assertStringNotContainsString('Recall artifacts were written', $output);
    }

    public function testNoArgumentsShowsHelp(): void
    {
        $this->assertRun(['agent-loop'], 0, ['agent-loop - unified CLI']);
    }

    public function testVersionPrintsTheInstalledPackageVersion(): void
    {
        $version = InstalledVersions::getPrettyVersion('voku/agent-loop');
        self::assertIsString($version);

        $this->expectOutputString('agent-loop ' . $version . "\n");

        self::assertSame(0, (new Dispatcher('.'))->run(['agent-loop', '--version']));
    }

    public function testUnknownNamespaceFails(): void
    {
        $dispatcher = new Dispatcher('.');

        ob_start();
        $exit = $dispatcher->run(['agent-loop', 'does-not-exist']);
        ob_end_clean();

        self::assertSame(1, $exit);
    }

    public function testPackageNamespacesRouteToTheirOwners(): void
    {
        foreach ([
            ['board'],
            ['learn', 'help'],
            ['recall', 'help'],
            ['recall', 'prompt', 'guidance-gaps'],
            ['session', 'help'],
        ] as $args) {
            ob_start();
            $exit = (new Dispatcher('.'))->run(['agent-loop', ...$args]);
            ob_end_clean();
            self::assertSame(0, $exit, implode(' ', $args));
        }
    }

    public function testDelegatedBoardGeneratesDistinctPersistentLocalTaskIds(): void
    {
        $root = sys_get_temp_dir() . '/agent-loop-generated-card-' . bin2hex(random_bytes(6));
        mkdir($root . '/.agent-loop/todo/cards', 0o775, true);
        file_put_contents(
            $root . '/.agent-loop/todo/kanban.config.json',
            json_encode(['projectPrefix' => 'LOCAL'], JSON_THROW_ON_ERROR),
        );

        try {
            $dispatcher = new Dispatcher($root);
            $createdIds = [];

            foreach (['First follow-up', 'Second follow-up'] as $title) {
                ob_start();
                $exit = $dispatcher->run([
                    'agent-loop',
                    'board',
                    'card',
                    'create',
                    '--generate-id',
                    '--title=' . $title,
                    '--format=json',
                ]);
                $output = (string) ob_get_clean();

                self::assertSame(0, $exit, $output);
                /** @var array{card: string} $payload */
                $payload = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
                $id = $payload['card'];

                self::assertMatchesRegularExpression('/^LOCAL-[1-9][0-9]*$/', $id);
                self::assertFileExists($root . '/.agent-loop/todo/cards/' . $id . '.md');
                self::assertTrue(WorkflowTaskId::isValid($id));

                ob_start();
                $showExit = $dispatcher->run(['agent-loop', 'board', 'card', 'show', $id, '--format=json']);
                $shown = (string) ob_get_clean();

                self::assertSame(0, $showExit, $shown);
                self::assertStringContainsString($title, $shown);
                $createdIds[] = $id;
            }

            self::assertNotSame($createdIds[0], $createdIds[1]);
        } finally {
            $this->removeDirectory($root);
        }
    }

    public function testGeneratedLocalCardRespectsConfiguredLaneAndRequiredBrief(): void
    {
        $root = sys_get_temp_dir() . '/agent-loop-custom-board-' . bin2hex(random_bytes(6));
        mkdir($root . '/.agent-loop/todo/cards', 0o775, true);
        file_put_contents(
            $root . '/.agent-loop/todo/kanban.config.json',
            json_encode([
                'projectPrefix' => 'LOCAL',
                'lanes' => ['PLANNED', 'DOING'],
                'requiredFieldsByLane' => ['PLANNED' => ['taskBrief']],
            ], JSON_THROW_ON_ERROR),
        );

        try {
            ob_start();
            $exit = (new Dispatcher($root))->run([
                'agent-loop',
                'board',
                'card',
                'create',
                '--generate-id',
                '--title=Local implementation',
                '--lane=PLANNED',
                '--brief=Prove the configured creation lane',
                '--format=json',
            ]);
            $output = (string) ob_get_clean();

            self::assertSame(0, $exit, $output);
            /** @var array{card: string} $payload */
            $payload = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
            $id = $payload['card'];
            self::assertMatchesRegularExpression('/^LOCAL-[1-9][0-9]*$/', $id);

            $path = $root . '/.agent-loop/todo/cards/' . $id . '.md';
            self::assertFileExists($path);
            $card = (string) file_get_contents($path);
            self::assertStringContainsString('**Lane:** PLANNED', $card);
            self::assertStringContainsString('Prove the configured creation lane', $card);
        } finally {
            $this->removeDirectory($root);
        }
    }

    public function testDelegatedBoardAcceptsEqualsAndSpacedLongOptionValues(): void
    {
        $root = sys_get_temp_dir() . '/agent-loop-board-' . bin2hex(random_bytes(6));
        mkdir($root . '/.agent-loop/todo', 0o775, true);
        file_put_contents($root . '/.agent-loop/todo/board.md', "- **Project prefix:** SLOP\n");

        try {
            foreach ([['--by=Claude'], ['--by', 'Claude']] as $byTokens) {
                $this->assertRun(
                    [
                        'agent-loop',
                        'board',
                        'card',
                        'claim',
                        'SLOP-1',
                        ...$byTokens,
                        '--move-to-doing',
                        '--format=json',
                        '--compact',
                    ],
                    2,
                    ['"exception":"NotFoundException"', '"cardId":"SLOP-1"'],
                    $root,
                );
            }
        } finally {
            $this->removeDirectory($root);
        }
    }

    public function testDelegatedBoardValidationErrorsStayUserFacing(): void
    {
        $this->assertRun(
            [
                'agent-loop',
                'board',
                'card',
                'claim',
                'SLOP-1',
                '--by',
                '--move-to-doing',
                '--format=json',
                '--compact',
            ],
            1,
            ['"exception":"ValidationException"', 'Option --by requires a non-empty value.'],
        );
    }

    public function testWorkflowNamespaceRoutesToGovernedWorkflowCli(): void
    {
        $dispatcher = new Dispatcher('.');
        ob_start();
        $exit = $dispatcher->run(['agent-loop', 'workflow', 'help']);
        $output = (string) ob_get_clean();

        self::assertSame(0, $exit);
        self::assertStringContainsString('agent-loop workflow plan', $output);
        self::assertStringContainsString('agent-loop workflow close', $output);
        self::assertStringNotContainsString('agent-loop workflow start', $output);
    }

    public function testInitEditAndMapNamespacesRoute(): void
    {
        $this->assertRun(['agent-loop', 'setup', 'help'], 0, ['agent-loop setup doctor', 'install-assets', 'sync-hooks']);
        $this->assertRun(['agent-loop', 'edit', 'help'], 0, ['agent-loop edit CLASS::METHOD', '--runner-command']);
        $this->assertRun(['agent-loop', 'map', 'help'], 0, ['agent-map - compact PHP symbol maps', 'agent-map query']);
    }

    public function testMapBuildQueryAndRefreshUseDispatcherRootDefaults(): void
    {
        $root = sys_get_temp_dir() . '/agent-loop-map-' . bin2hex(random_bytes(6));
        mkdir($root . '/src', 0o775, true);
        file_put_contents($root . '/src/LoopMapService.php', $this->mapFixture('LoopMapService'));

        try {
            $this->assertRun(
                ['agent-loop', 'map', 'build', '--paths=src'],
                0,
                ['Wrote 1 file(s),', $root . '/.agent-loop/map/php-symbols.json'],
                $root,
            );
            $this->assertRun(
                ['agent-loop', 'map', 'query', 'LoopMapService'],
                0,
                ['src/LoopMapService.php', 'class Demo\Loop\LoopMapService'],
                $root,
            );

            file_put_contents($root . '/src/LoopMapSecond.php', $this->mapFixture('LoopMapSecond'));
            $this->assertRun(['agent-loop', 'map', 'refresh'], 0, ['Refreshed 1 changed'], $root);
            $this->assertRun(['agent-loop', 'map', 'stale'], 0, ['OK'], $root);
            $this->assertRun(['agent-loop', 'map', 'query', 'LoopMapSecond'], 0, ['src/LoopMapSecond.php'], $root);
        } finally {
            $this->removeDirectory($root);
        }
    }

    public function testMapBuildUsesPersistedPathsUnlessTheCommandSuppliesAnOverride(): void
    {
        $root = sys_get_temp_dir() . '/agent-loop-map-configured-paths-' . bin2hex(random_bytes(6));
        mkdir($root . '/src', 0o775, true);
        mkdir($root . '/tests', 0o775, true);
        mkdir($root . '/.agent-loop', 0o775, true);
        file_put_contents($root . '/src/Source.php', $this->mapFixture('Source'));
        file_put_contents($root . '/tests/SourceTest.php', $this->mapFixture('SourceTest'));
        file_put_contents($root . '/.agent-loop/init.json', '{"map":{"paths":["tests"]}}');

        try {
            ob_start();
            $defaultExit = (new Dispatcher($root))->run(['agent-loop', 'map', 'build']);
            $defaultOutput = (string) ob_get_clean();
            self::assertSame(0, $defaultExit, $defaultOutput);
            $defaultMap = (new IndexReader())->read($root . '/.agent-loop/map/php-symbols.json');
            self::assertNotNull($defaultMap->file('tests/SourceTest.php'));
            self::assertNull($defaultMap->file('src/Source.php'));

            ob_start();
            $overrideExit = (new Dispatcher($root))->run(['agent-loop', 'map', 'build', '--paths=src']);
            $overrideOutput = (string) ob_get_clean();
            self::assertSame(0, $overrideExit, $overrideOutput);
            $overrideMap = (new IndexReader())->read($root . '/.agent-loop/map/php-symbols.json');
            self::assertNotNull($overrideMap->file('src/Source.php'));
            self::assertNull($overrideMap->file('tests/SourceTest.php'));
        } finally {
            $this->removeDirectory($root);
        }
    }

    public function testMapBuildRefusesConfiguredAgentMapDefaultExcludedScopes(): void
    {
        $root = sys_get_temp_dir() . '/agent-loop-map-excluded-path-' . bin2hex(random_bytes(6));
        mkdir($root . '/vendor', 0o775, true);
        mkdir($root . '/src', 0o775, true);
        mkdir($root . '/.agent-loop', 0o775, true);
        file_put_contents($root . '/vendor/Dependency.php', $this->mapFixture('Dependency'));
        file_put_contents($root . '/src/Source.php', $this->mapFixture('Source'));
        file_put_contents($root . '/.agent-loop/init.json', '{"map":{"paths":["vendor"]}}');

        try {
            ob_start();
            $exit = (new Dispatcher($root))->run(['agent-loop', 'map', 'build']);
            $output = (string) ob_get_clean();
            self::assertSame(1, $exit, $output);
            self::assertFileDoesNotExist($root . '/.agent-loop/map/php-symbols.json');

            $this->assertRun(
                ['agent-loop', 'map', 'build', '--paths=src'],
                0,
                ['Wrote 1 file(s),'],
                $root,
            );
            $map = (new IndexReader())->read($root . '/.agent-loop/map/php-symbols.json');
            self::assertNotNull($map->file('src/Source.php'), 'an explicit CLI path remains an intentional override');
            self::assertNull($map->file('vendor/Dependency.php'));
        } finally {
            $this->removeDirectory($root);
        }
    }

    public function testConfiguredStateRootMovesTheWholeMapTree(): void
    {
        $root = sys_get_temp_dir() . '/agent-loop-map-root-' . bin2hex(random_bytes(6));
        mkdir($root . '/src', 0o775, true);
        mkdir($root . '/.agent-loop', 0o775, true);
        file_put_contents($root . '/src/LoopMapService.php', $this->mapFixture('LoopMapService'));
        file_put_contents(
            $root . '/.agent-loop/init.json',
            json_encode(['version' => 1, 'paths' => ['state_root' => 'var/agent-state']], JSON_THROW_ON_ERROR),
        );

        try {
            $this->assertRun(
                ['agent-loop', 'map', 'build', '--paths=src'],
                0,
                ['Wrote 1 file(s),', $root . '/var/agent-state/map/php-symbols.json'],
                $root,
            );

            self::assertFileExists($root . '/var/agent-state/map/php-symbols.json');
            self::assertFileExists($root . '/var/agent-state/map/structural-cache.json');
            self::assertDirectoryExists($root . '/var/agent-state/map/phpstan-cache');
            self::assertDirectoryDoesNotExist($root . '/.agent-loop/map');
        } finally {
            $this->removeDirectory($root);
        }
    }

    public function testMemoryNamespaceUsesDefaultRootFile(): void
    {
        $this->assertRun(
            ['agent-loop', 'memory', 'review'],
            0,
            ['MEMORY promotion review', 'Rows still needing promotion review: 1'],
            __DIR__ . '/fixtures/root-with-memory',
        );
    }

    private function mapFixture(string $class): string
    {
        return <<<PHP
        <?php

        declare(strict_types=1);

        namespace Demo\Loop;

        final class {$class}
        {
            public function run(): void
            {
            }
        }
        PHP;
    }

    private function removeDirectory(string $path): void
    {
        if (!is_dir($path)) {
            return;
        }

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($path, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($iterator as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }

        rmdir($path);
    }
}
