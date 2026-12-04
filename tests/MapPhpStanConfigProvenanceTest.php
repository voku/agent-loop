<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\TestCase;
use RuntimeException;
use voku\AgentLoop\Dispatcher;
use voku\AgentLoop\Edit\EditMapPreparer;
use voku\AgentLoop\Edit\EditRequestParser;
use voku\AgentLoop\Map\ProjectMapBuilder;
use voku\AgentLoop\Workflow\TaskContract;
use voku\AgentLoop\Workflow\WorkflowRunPreparer;
use voku\AgentMap\Build\PhpStanSemanticAnalyzer;
use voku\AgentMap\Cli\AgentMapApplication;
use voku\AgentMap\Index\IndexReader;
use voku\AgentMap\MapArtifactPaths;
use voku\AgentMap\Prepare\MapPreparationService;

/**
 * A map built with an explicit PHPStan configuration is never silently replaced by one built on
 * PHPStan's default configuration through Loop (#1403): enter, its full owner build, edit, and
 * `map build` / `map refresh` either select the configuration `map.phpstan_config` declares, or refuse with a recovery that
 * names --phpstan-config and leave the map byte-identical.
 *
 * Every map here is a real agent-map build on real PHPStan. The configuration's bootstrap file
 * proves whether a run executed it.
 */
final class MapPhpStanConfigProvenanceTest extends TestCase
{
    private const string BOOTSTRAP_MARKER = 'bootstrap-ran';

    private string $root;

    protected function setUp(): void
    {
        if (!PhpStanSemanticAnalyzer::isAvailable()) {
            self::markTestSkipped('PHPStan configuration provenance requires phpstan/phpstan.');
        }

        $this->root = sys_get_temp_dir() . '/agent-loop-phpstan-config-' . bin2hex(random_bytes(6));
        if (!mkdir($this->root . '/src', 0o775, true) || !mkdir($this->root . '/config', 0o775, true)
            || !mkdir($this->root . '/.agent-loop', 0o775, true)) {
            throw new RuntimeException('Unable to create fixture root.');
        }
        $this->writeSource('void');
        file_put_contents(
            $this->root . '/config/custom.neon',
            "parameters:\n    level: 1\n    paths: [../src]\n    bootstrapFiles:\n        - bootstrap.php\n",
        );
        file_put_contents(
            $this->root . '/config/bootstrap.php',
            "<?php\nfile_put_contents(dirname(__DIR__) . '/" . self::BOOTSTRAP_MARKER . "', 'x', FILE_APPEND);\n",
        );
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->root);
    }

    public function testEnterWithoutTheSettingRefusesAStaleExplicitMapWithTheOwnersRecoveryVerbatim(): void
    {
        $this->buildMap('config/custom.neon');
        $this->writeSource('int');
        $before = $this->mapBytes();

        try {
            (new WorkflowRunPreparer($this->root))->reconcileDiscovery($this->contract());
            self::fail('enter must not rebuild an explicit-configuration map on the default configuration.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('Existing map was left untouched.', $exception->getMessage());
            self::assertStringContainsString(
                'Recovery: agent-map refresh --root=' . $this->root . ' --index=' . $this->index() . ' --out=' . $this->index()
                . ' --format=json --backend=phpstan --phpstan-config=config/custom.neon',
                $exception->getMessage(),
            );
        }

        self::assertSame($before, $this->mapBytes());
        self::assertFileDoesNotExist($this->root . '/' . self::BOOTSTRAP_MARKER, 'no configuration may execute');
    }

    public function testEnterWithTheSettingRefreshesAnExplicitMapOnTheDeclaredConfiguration(): void
    {
        $this->declare(['phpstan_config' => 'config/custom.neon']);
        $this->buildMap('config/custom.neon');
        $this->writeSource('int');

        $readiness = (new WorkflowRunPreparer($this->root))->reconcileDiscovery($this->contract());

        self::assertSame('ready', $readiness->mapState);
        $this->assertExplicitProvenanceKept();
        self::assertFileExists($this->root . '/' . self::BOOTSTRAP_MARKER, 'the declared configuration was selected');
    }

    public function testEnterFullOwnerBuildWithoutTheSettingRefusesAnExplicitMap(): void
    {
        $this->declare(['paths' => ['src']]);
        $this->buildMap('config/custom.neon');
        $this->writeSource('int');
        $before = $this->mapBytes();

        try {
            (new WorkflowRunPreparer($this->root))->reconcileDiscovery($this->contract());
            self::fail('The full owner build must not rebuild an explicit-configuration map on the default configuration.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('the PHPStan configuration config/custom.neon', $exception->getMessage());
            self::assertStringContainsString('Existing map was left untouched.', $exception->getMessage());
            self::assertStringContainsString(
                "Recovery: agent-loop map build --languages=php --backend=phpstan --paths='src' --phpstan-config='config/custom.neon'",
                $exception->getMessage(),
            );
            self::assertStringContainsString('set map.phpstan_config in .agent-loop/init.json', $exception->getMessage());
        }

        self::assertSame($before, $this->mapBytes());
        self::assertFileDoesNotExist($this->root . '/' . self::BOOTSTRAP_MARKER, 'no configuration may execute');
    }

    public function testFullOwnerBuildNamesAPlaceholderWhenTheRecordedConfigurationIsGone(): void
    {
        $this->declare(['paths' => ['src']]);
        $this->buildMap('config/custom.neon');
        unlink($this->root . '/config/custom.neon');
        $before = $this->mapBytes();
        $maps = ProjectMapBuilder::forProject($this->root);
        $artifacts = $this->artifacts();

        self::assertSame(
            "agent-loop map build --languages=php --backend=phpstan --paths='src' --phpstan-config='<original-phpstan-config>'",
            $maps->rebuildCommand($artifacts, ['src']),
        );
        try {
            $maps->rebuild($artifacts, ['src']);
            self::fail('A map whose configuration is gone must not be rebuilt on the default configuration.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('an explicit or unknown PHPStan configuration it does not name', $exception->getMessage());
            self::assertStringContainsString("--phpstan-config='<original-phpstan-config>'", $exception->getMessage());
            self::assertStringContainsString('map.phpstan_config', $exception->getMessage());
        }
        self::assertSame($before, $this->mapBytes());
    }

    public function testEnterFullOwnerBuildWithTheSettingKeepsTheConfigurationAndNamesItInRecoveries(): void
    {
        $this->declare(['paths' => ['src'], 'phpstan_config' => 'config/custom.neon']);
        $this->buildMap('config/custom.neon');
        $this->writeSource('int');

        self::assertSame(
            "agent-loop map build --languages=php --backend=phpstan --paths='src' --phpstan-config='config/custom.neon'",
            ProjectMapBuilder::forProject($this->root)->rebuildCommand($this->artifacts(), ['src']),
        );

        $readiness = (new WorkflowRunPreparer($this->root))->reconcileDiscovery($this->contract());

        self::assertSame('ready', $readiness->mapState);
        $this->assertExplicitProvenanceKept();
    }

    public function testADefaultConfigurationMapIsStillRebuiltWithoutTheSetting(): void
    {
        $this->declare(['paths' => ['src']]);
        $this->buildMap();
        $this->writeSource('int');
        self::assertSame(
            "agent-loop map build --languages=php --backend=phpstan --paths='src'",
            ProjectMapBuilder::forProject($this->root)->rebuildCommand($this->artifacts(), ['src']),
        );

        $readiness = (new WorkflowRunPreparer($this->root))->reconcileDiscovery($this->contract());

        self::assertSame('ready', $readiness->mapState);
        $fingerprint = (new IndexReader())->read($this->index())->fingerprint;
        self::assertNotNull($fingerprint);
        self::assertSame(MapPreparationService::defaultConfigurationHash(), $fingerprint->phpStanConfigSha256);
        self::assertNull($fingerprint->phpStanConfigPath);
    }

    public function testStructuralBuildsSelectNoConfigurationEvenWithTheSetting(): void
    {
        $this->declare(['paths' => ['src'], 'phpstan_config' => 'config/custom.neon']);

        // A missing map is built structurally; a structural map stays structural.
        foreach (['missing', 'structural'] as $state) {
            if ($state === 'structural') {
                $this->writeSource('int');
            }
            $readiness = (new WorkflowRunPreparer($this->root))->reconcileDiscovery($this->contract());

            self::assertSame('ready', $readiness->mapState, $state);
            $map = (new IndexReader())->read($this->index());
            self::assertStringEndsWith('+structural-only', $map->backend, $state);
            self::assertNull($map->fingerprint?->phpStanConfigPath, $state);
            self::assertFileDoesNotExist($this->root . '/' . self::BOOTSTRAP_MARKER, $state);
        }
        $recovery = ProjectMapBuilder::forProject($this->root)->rebuildCommand($this->artifacts(), ['src']);
        self::assertStringStartsWith('agent-loop map build --languages=php --backend=structural ', $recovery);
        self::assertStringNotContainsString('--phpstan-config', $recovery);
    }

    public function testPhpOnlyEnterSelectsNoConfigurationForAMissingMap(): void
    {
        $this->declare(['phpstan_config' => 'config/custom.neon']);

        $readiness = (new WorkflowRunPreparer($this->root))->reconcileDiscovery($this->contract());

        self::assertSame('ready', $readiness->mapState);
        self::assertStringEndsWith('+structural-only', (new IndexReader())->read($this->index())->backend);
        self::assertFileDoesNotExist($this->root . '/' . self::BOOTSTRAP_MARKER);
    }

    public function testEditWithoutAConfigurationRefusesToRebuildAnExplicitMap(): void
    {
        $this->buildMap('config/custom.neon');
        $this->writeSource('int');
        $before = $this->mapBytes();

        foreach ([[], ['--rebuild-map']] as $options) {
            try {
                (new EditMapPreparer())->prepare($this->editRequest($options));
                self::fail('edit must not rebuild an explicit-configuration map on the default configuration.');
            } catch (RuntimeException $exception) {
                self::assertStringContainsString('Cannot rebuild ' . $this->index() . ' on the default PHPStan configuration', $exception->getMessage());
                self::assertStringContainsString('the PHPStan configuration config/custom.neon', $exception->getMessage());
                self::assertStringContainsString("Recovery: rerun the edit with --phpstan-config='config/custom.neon'", $exception->getMessage());
                self::assertStringContainsString('set map.phpstan_config in .agent-loop/init.json', $exception->getMessage());
            }
            self::assertSame($before, $this->mapBytes());
        }
        self::assertFileDoesNotExist($this->root . '/' . self::BOOTSTRAP_MARKER, 'no configuration may execute');
    }

    public function testEditDefaultsToTheDeclaredConfigurationAndKeepsTheMapsProvenance(): void
    {
        $this->buildMap('config/custom.neon');
        $this->writeSource('int');
        $this->declare(['phpstan_config' => 'config/custom.neon']);

        $request = $this->editRequest([]);
        self::assertSame('config/custom.neon', $request->phpStanConfiguration);
        self::assertSame('other.neon', $this->editRequest(['--phpstan-config=other.neon'])->phpStanConfiguration);

        (new EditMapPreparer())->prepare($request);

        $this->assertExplicitProvenanceKept();
    }

    public function testMapBuildDefaultsToTheDeclaredConfiguration(): void
    {
        $this->declare(['phpstan_config' => 'config/custom.neon']);

        [$exit, $output] = $this->dispatch(['map', 'build', '--paths=src', '--backend=phpstan']);

        self::assertSame(0, $exit, $output);
        self::assertSame('config/custom.neon', (new IndexReader())->read($this->index())->fingerprint?->phpStanConfigPath);
        self::assertFileExists($this->root . '/' . self::BOOTSTRAP_MARKER, 'map build selected the declared configuration');
    }

    public function testMapRefreshDefaultsToTheDeclaredConfiguration(): void
    {
        $this->declare(['phpstan_config' => 'config/custom.neon']);
        $this->buildMap('config/custom.neon');
        $this->writeSource('int');

        [$exit, $output] = $this->dispatch(['map', 'refresh']);
        self::assertSame(0, $exit, $output);
        $this->assertExplicitProvenanceKept();
        self::assertFileExists($this->root . '/' . self::BOOTSTRAP_MARKER, 'map refresh selected the declared configuration');
    }

    public function testAnExplicitPhpStanConfigOptionWinsOverTheDeclaredConfiguration(): void
    {
        file_put_contents($this->root . '/config/other.neon', "parameters:\n    level: 1\n    paths: [../src]\n");
        $this->declare(['phpstan_config' => 'config/custom.neon']);

        [$exit, $output] = $this->dispatch(['map', 'build', '--paths=src', '--backend=phpstan', '--phpstan-config=config/other.neon']);

        self::assertSame(0, $exit, $output);
        self::assertSame('config/other.neon', (new IndexReader())->read($this->index())->fingerprint?->phpStanConfigPath);
        self::assertFileDoesNotExist($this->root . '/' . self::BOOTSTRAP_MARKER, 'the declared configuration was not selected');
    }

    public function testAPlainRefreshSwitchesAMapBuiltOnAnotherConfigurationToTheDeclaredOneAndSaysSo(): void
    {
        file_put_contents($this->root . '/config/other.neon', "parameters:\n    level: 1\n    paths: [../src]\n");
        $this->buildMap('config/other.neon');
        $this->declare(['phpstan_config' => 'config/custom.neon']);
        $this->writeSource('int');

        [$exit, $output, $errors] = $this->runAgentLoop(['map', 'refresh']);

        self::assertSame(0, $exit, $output . $errors);
        self::assertSame('config/custom.neon', (new IndexReader())->read($this->index())->fingerprint?->phpStanConfigPath);
        self::assertFileExists($this->root . '/' . self::BOOTSTRAP_MARKER, 'map refresh selected the declared configuration');
        self::assertStringContainsString(
            '[INFO] map refresh: using the PHPStan configuration config/custom.neon that map.phpstan_config declares in .agent-loop/init.json; pass --phpstan-config to choose another.',
            $errors,
        );
    }

    public function testASpaceSeparatedPhpStanConfigOptionWinsOverTheDeclaredConfigurationWithoutANotice(): void
    {
        file_put_contents($this->root . '/config/other.neon', "parameters:\n    level: 1\n    paths: [../src]\n");
        $this->declare(['phpstan_config' => 'config/custom.neon']);

        [$exit, $output, $errors] = $this->runAgentLoop(['map', 'build', '--paths=src', '--backend=phpstan', '--phpstan-config', 'config/other.neon']);

        self::assertSame(0, $exit, $output . $errors);
        self::assertSame('config/other.neon', (new IndexReader())->read($this->index())->fingerprint?->phpStanConfigPath);
        self::assertFileDoesNotExist($this->root . '/' . self::BOOTSTRAP_MARKER, 'the declared configuration was not selected');
        self::assertStringNotContainsString('map.phpstan_config declares', $errors);
    }

    public function testPhpOnlyDiscoveryRecoveriesNameTheDeclaredConfiguration(): void
    {
        $this->declare(['phpstan_config' => 'config/custom.neon']);

        try {
            (new WorkflowRunPreparer($this->root))->discoveryReadiness($this->contract());
            self::fail('A missing map must block discovery.');
        } catch (RuntimeException $exception) {
            self::assertStringEndsWith(
                "agent-loop map build --paths=src,tests --phpstan-config='config/custom.neon'",
                $exception->getMessage(),
            );
        }

        $this->buildMap('config/custom.neon');
        $this->writeSource('int');
        try {
            (new WorkflowRunPreparer($this->root))->discoveryReadiness($this->contract());
            self::fail('A stale map must block discovery.');
        } catch (RuntimeException $exception) {
            self::assertStringEndsWith(
                "agent-loop map refresh --phpstan-config='config/custom.neon'",
                $exception->getMessage(),
            );
        }
    }

    private function assertExplicitProvenanceKept(): void
    {
        $map = (new IndexReader())->read($this->index());
        self::assertStringEndsWith('+phpstan', $map->backend);
        self::assertNotNull($map->file('src/A.php'));
        self::assertStringContainsString('function run(): int', (string) file_get_contents($this->root . '/src/A.php'));
        self::assertSame([], $map->staleEntries());
        $fingerprint = $map->fingerprint;
        self::assertNotNull($fingerprint);
        self::assertSame('config/custom.neon', $fingerprint->phpStanConfigPath);
        self::assertSame(
            'sha256:' . hash_file('sha256', $this->root . '/config/custom.neon'),
            $fingerprint->phpStanConfigSha256,
        );
    }

    /** @param list<string> $options */
    private function editRequest(array $options): \voku\AgentLoop\Edit\EditRequest
    {
        return (new EditRequestParser())->parse($this->root, [
            'Demo\\A::run',
            '--map-paths=src',
            ...$options,
            '--',
            'Keep the method.',
        ]);
    }

    /**
     * @param list<string> $tokens
     *
     * @return array{int, string}
     */
    private function dispatch(array $tokens): array
    {
        ob_start();
        try {
            $exit = (new Dispatcher($this->root))->run(['agent-loop', ...$tokens]);
            $output = (string) ob_get_contents();
        } finally {
            ob_end_clean();
        }

        return [$exit, $output];
    }

    /**
     * Runs bin/agent-loop in the fixture root, so its stderr is observable.
     *
     * @param list<string> $arguments
     *
     * @return array{int, string, string}
     */
    private function runAgentLoop(array $arguments): array
    {
        $pipes = [];
        $process = proc_open(
            [PHP_BINARY, dirname(__DIR__) . '/bin/agent-loop', ...$arguments],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $this->root,
        );
        if (!is_resource($process)) {
            throw new RuntimeException('Unable to start agent-loop.');
        }
        fclose($pipes[0]);
        $output = (string) stream_get_contents($pipes[1]);
        $errors = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return [proc_close($process), $output, $errors];
    }

    /** @param array<string, mixed> $map */
    private function declare(array $map): void
    {
        file_put_contents($this->root . '/.agent-loop/init.json', json_encode(['map' => $map], JSON_THROW_ON_ERROR));
    }

    private function buildMap(?string $configuration = null): void
    {
        $arguments = ['agent-map', 'build', '--root=' . $this->root, '--paths=src', '--out=' . $this->index(), '--format=json', '--backend=phpstan'];
        if ($configuration !== null) {
            $arguments[] = '--phpstan-config=' . $configuration;
        }
        ob_start();
        $exit = (new AgentMapApplication())->run($arguments);
        $output = (string) ob_get_clean();
        self::assertSame(0, $exit, $output);
        @unlink($this->root . '/' . self::BOOTSTRAP_MARKER);
    }

    private function writeSource(string $returnType): void
    {
        file_put_contents(
            $this->root . '/src/A.php',
            "<?php\n\ndeclare(strict_types=1);\n\nnamespace Demo;\n\nfinal class A\n{\n    public function run(): {$returnType}\n    {\n"
            . ($returnType === 'void' ? '' : "        return 1;\n") . "    }\n}\n",
        );
    }

    private function contract(): TaskContract
    {
        return new TaskContract(
            taskId: 'MAP-PHPSTAN-CONFIG-1',
            goal: 'Change one PHP file covered by an explicit-configuration map.',
            scope: ['src/A.php'],
            nonGoals: [],
            validation: ['composer ci'],
            status: TaskContract::APPROVED,
            revision: 1,
            createdAt: '2026-12-01T00:00:00+00:00',
            updatedAt: '2026-12-01T00:00:00+00:00',
            path: $this->root . '/contract.json',
            plannedBy: 'planner',
            approvedBy: 'approver',
            approvedAt: '2026-12-01T00:00:00+00:00',
        );
    }

    private function artifacts(): MapArtifactPaths
    {
        return MapArtifactPaths::forProject($this->root, $this->root . '/.agent-loop/map');
    }

    private function index(): string
    {
        return $this->root . '/.agent-loop/map/php-symbols.json';
    }

    private function mapBytes(): string
    {
        return (string) file_get_contents($this->index());
    }

    private function removeDirectory(string $path): void
    {
        if (!is_dir($path)) {
            return;
        }
        foreach (scandir($path) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $full = $path . '/' . $entry;
            is_dir($full) && !is_link($full) ? $this->removeDirectory($full) : unlink($full);
        }
        rmdir($path);
    }
}
