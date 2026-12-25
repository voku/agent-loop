<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests\Edit\Verify;

use voku\AgentLoop\ProjectLayout;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use voku\AgentLoop\PathResolver;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use voku\AgentLoop\Edit\Verify\MapRefresher;
use voku\AgentLoop\Edit\Verify\ObjectiveGateRunner;
use voku\AgentLoop\Edit\Verify\VerificationBundle;
use voku\AgentLoop\Tests\Support\CachedAgentMapBuilder;
use voku\AgentLoop\Tests\Support\PhpUnitProjectFixture;
use voku\AgentLoop\Tests\Support\VerificationPlanFixture;
use voku\AgentMap\Index\IndexWriter;

/**
 * Pins the post-edit map refresh and the two gates that read it. Verification is an observation:
 * the shared index must stay byte-identical, and a refresh that cannot run must read `not_run`.
 */
#[Group('slow')]
final class MapRefresherTest extends TestCase
{
    private const TARGET = 'Demo\Alpha::run';

    private string $root;
    private string $bundle;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/agent-loop-map-refresher-' . bin2hex(random_bytes(6));
        $this->bundle = $this->root . '/.agent-loop/edit/REFRESH';
        mkdir($this->root . '/src', 0o775, true);
        mkdir($this->bundle, 0o775, true);
        $this->write('src/Alpha.php', 'Alpha', 'run');
        $this->write('src/Beta.php', 'Beta', 'go');

        $index = CachedAgentMapBuilder::build($this->root, ['src']);
        // A build that the test cache does not serve leaves its own caches in the project; they are no part of the fixture.
        if (is_dir($this->root . '/.agent-map')) {
            rename($this->root . '/.agent-map', $this->root . '/fixture-build-cache');
        }
        (new IndexWriter())->write($index, $this->sharedIndex());
        file_put_contents($this->bundle . '/request.json', json_encode(['map_index' => $this->sharedIndex()], JSON_THROW_ON_ERROR));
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

    /** Regression for the old symbols-only copy: the companion now travels with the bundle index. */
    public function testIndexWithARelationsCompanionIsMaterializedIntoTheBundleCompleteAndReadable(): void
    {
        $result = (new MapRefresher())->refresh($this->loadBundle(), $this->root);

        self::assertTrue($result['available'], $result['detail']);
        self::assertFileExists(\voku\AgentMap\MapArtifactPaths::relationsFileFor($this->bundleIndex()));
        self::assertSame(['src/Alpha.php', 'src/Beta.php'], $this->indexedPaths($this->bundleIndex()));
    }

    public function testBundleWithoutAMapIndexReportsUnavailable(): void
    {
        unlink($this->bundle . '/request.json');

        $result = (new MapRefresher())->refresh($this->loadBundle(), $this->root);

        self::assertFalse($result['available']);
        self::assertNull($result['index']);
    }

    public function testCurrentMapIsCopiedIntoTheBundleAndSharedIndexIsUntouched(): void
    {
        $before = $this->sharedSnapshot();

        $result = (new MapRefresher())->refresh($this->loadBundle(), $this->root);

        self::assertTrue($result['available'], $result['detail']);
        self::assertSame([], $result['stale']);
        self::assertSame($this->bundleIndex(), $result['index']);
        self::assertFileExists($this->bundleIndex());
        self::assertSame($before, $this->sharedSnapshot());
        // A refresh that could have read or written either index names both (finding.2026-09-09.3db1d5).
        self::assertStringContainsString(PathResolver::relativeTo($this->root, $this->sharedIndex()), $result['detail']);
        self::assertStringContainsString(PathResolver::relativeTo($this->root, $this->bundleIndex()), $result['detail']);
    }

    public function testChangedFileIsRefreshedInTheBundleCopyOnly(): void
    {
        $before = $this->sharedSnapshot();
        $this->write('src/Alpha.php', 'Alpha', 'runRenamed');

        $result = (new MapRefresher())->refresh($this->loadBundle(), $this->root);

        self::assertTrue($result['available']);
        self::assertSame([], $result['stale']);
        self::assertSame($before, $this->sharedSnapshot(), 'verification must not rewrite the shared index');
        self::assertDirectoryDoesNotExist($this->root . '/.agent-map', 'Caches belong to the state folder.');
        self::assertSame('src/Alpha.php', $this->readIndex($this->bundleIndex())->resolveMethod('Demo\Alpha::runRenamed')->file->path);
    }

    /** The Map owner prunes a deleted file instead of reporting it stale. */
    public function testDeletedFileIsPrunedFromTheBundleIndex(): void
    {
        $before = $this->sharedSnapshot();
        unlink($this->root . '/src/Beta.php');

        $result = (new MapRefresher())->refresh($this->loadBundle(), $this->root);

        self::assertTrue($result['available'], $result['detail']);
        self::assertSame([], $result['stale']);
        self::assertSame(['src/Alpha.php'], $this->indexedPaths($this->bundleIndex()));
        self::assertSame($before, $this->sharedSnapshot(), 'the shared index keeps the deleted entry');
    }

    public function testAddedFileIsIndexedInTheBundleCopyOnly(): void
    {
        $this->write('src/Gamma.php', 'Gamma', 'fire');

        $result = (new MapRefresher())->refresh($this->loadBundle(), $this->root);

        self::assertSame([], $result['stale']);
        self::assertSame(['src/Alpha.php', 'src/Beta.php', 'src/Gamma.php'], $this->indexedPaths($this->bundleIndex()));
        self::assertSame(['src/Alpha.php', 'src/Beta.php'], $this->indexedPaths($this->sharedIndex()));
    }

    public function testNewFileInAnExcludedDirectoryOfTheRecordedScopeIsNotIndexed(): void
    {
        file_put_contents($this->bundle . '/request.json', json_encode([
            'map_index' => $this->sharedIndex(),
            'map_paths' => ['src'],
            'map_excludes' => ['#src/Excluded#'],
        ], JSON_THROW_ON_ERROR));
        mkdir($this->root . '/src/Excluded', 0o775, true);
        $this->write('src/Excluded/Skipped.php', 'Skipped', 'never');
        $this->write('src/Gamma.php', 'Gamma', 'fire');

        $result = (new MapRefresher())->refresh($this->loadBundle(), $this->root);

        self::assertTrue($result['available'], $result['detail']);
        self::assertSame(['src/Alpha.php', 'src/Beta.php', 'src/Gamma.php'], $this->indexedPaths($this->bundleIndex()));
    }

    public function testMovedFileIsIndexedUnderItsNewPathAndNotStale(): void
    {
        mkdir($this->root . '/src/Moved', 0o775, true);
        rename($this->root . '/src/Beta.php', $this->root . '/src/Moved/Beta.php');

        $result = (new MapRefresher())->refresh($this->loadBundle(), $this->root);

        self::assertSame([], $result['stale']);
        self::assertSame(['src/Alpha.php', 'src/Moved/Beta.php'], $this->indexedPaths($this->bundleIndex()));
    }

    public function testUnreadableIndexReportsUnavailableInsteadOfPassing(): void
    {
        file_put_contents($this->sharedIndex(), '{not json');

        $result = (new MapRefresher())->refresh($this->loadBundle(), $this->root);

        self::assertFalse($result['available']);
        self::assertStringContainsString('refresh failed', $result['detail']);
    }

    public function testGatesPassForACurrentMapWithAResolvableTarget(): void
    {
        self::assertSame(['passed', 'passed'], $this->gateStatuses());
    }

    public function testGatesPassWhenAChangedFileStillResolvesTheTarget(): void
    {
        file_put_contents($this->root . '/src/Alpha.php', <<<'PHP'
        <?php

        declare(strict_types=1);

        namespace Demo;

        final class Alpha
        {
            public function run(): void
            {
            }

            public function extra(): void
            {
            }
        }
        PHP);

        self::assertSame(['passed', 'passed'], $this->gateStatuses());
    }

    /**
     * The reason pruning deleted files is safe: with the deleted entry gone, `target_resolvable`
     * itself fails for a deleted target file. Before the owner migration the stale entry kept the
     * target resolving and only `post_edit_map_fresh` stood between that edit and a pass.
     */
    public function testDeletingTheTargetFileFailsTargetResolvableByItself(): void
    {
        unlink($this->root . '/src/Alpha.php');

        self::assertSame(['passed', 'failed'], $this->gateStatuses());
    }

    public function testRenamingTheTargetMethodFailsTargetResolvable(): void
    {
        $this->write('src/Alpha.php', 'Alpha', 'runRenamed');

        self::assertSame(['passed', 'failed'], $this->gateStatuses());
    }

    public function testDeletingAnUnrelatedFileKeepsBothGatesPassing(): void
    {
        unlink($this->root . '/src/Beta.php');

        self::assertSame(['passed', 'passed'], $this->gateStatuses());
    }

    public function testGatesReadNotRunWhenNoMapWasProduced(): void
    {
        unlink($this->bundle . '/request.json');

        self::assertSame(['not_run', 'not_run'], $this->gateStatuses());
    }

    public function testATestCommandPassesOnlyWhenItExecutesATest(): void
    {
        PhpUnitProjectFixture::create($this->root);
        $commands = array_map(PhpUnitProjectFixture::command(...), ['tests/PassTest.php', 'tests/SkipTest.php', 'empty']);
        $this->writeVerificationArtifacts(array_map(
            static fn (string $command): array => ['id' => $command, 'kind' => 'approved_validation_command', 'required' => true, 'provenance' => ['command' => $command]],
            $commands,
        ));

        $results = array_column((new ObjectiveGateRunner())->run(VerificationBundle::load($this->bundle), $this->root, true), null, 'id');

        self::assertSame(['passed', $commands[0] . ' exited 0.'], [$results[$commands[0]]['status'], $results[$commands[0]]['detail']]);
        foreach ([$commands[1], $commands[2]] as $command) {
            self::assertSame(['failed', $command . ' exited 0, but no test was executed.'], [$results[$command]['status'], $results[$command]['detail']]);
        }
    }

    /** @return array{0: string, 1: string} [post_edit_map_fresh, target_resolvable] */
    private function gateStatuses(): array
    {
        $this->writeVerificationArtifacts();

        $results = (new ObjectiveGateRunner())->run(VerificationBundle::load($this->bundle), $this->root, false);
        $byKind = [];
        foreach ($results as $gate) {
            $byKind[$gate['kind']] = $gate['status'];
        }

        return [$byKind['post_edit_map_fresh'], $byKind['target_resolvable']];
    }

    /** @param list<array<string, mixed>> $gates further gates of the plan */
    private function writeVerificationArtifacts(array $gates = []): void
    {
        $recall = $this->root . '/.agent-loop/recall/REFRESH';
        mkdir($recall, 0o775, true);
        $plan = json_encode(VerificationPlanFixture::shape([
            'task_id' => 'REFRESH',
            'target' => self::TARGET,
            'objective_gates' => [
                ['id' => 'map_fresh', 'kind' => 'post_edit_map_fresh', 'required' => true],
                ['id' => 'target', 'kind' => 'target_resolvable', 'required' => true],
                ...$gates,
            ],
        ]), JSON_THROW_ON_ERROR);
        file_put_contents($recall . '/verification-plan.json', $plan);
        $sha = 'sha256:' . hash('sha256', $plan);
        file_put_contents($recall . '/verification-key.json', json_encode(['plan_sha256' => $sha, 'target' => self::TARGET, 'probes' => []], JSON_THROW_ON_ERROR));
        file_put_contents($this->bundle . '/agent-result.json', json_encode(['task_id' => 'REFRESH', 'target' => self::TARGET, 'verification_plan_sha256' => $sha], JSON_THROW_ON_ERROR));
        file_put_contents($this->bundle . '/execution.json', json_encode(['task_id' => 'REFRESH', 'artifacts' => ['recall' => $recall]], JSON_THROW_ON_ERROR));
    }

    private function loadBundle(): VerificationBundle
    {
        $this->writeVerificationArtifacts();

        return VerificationBundle::load($this->bundle);
    }

    private function sharedIndex(): string
    {
        return (new ProjectLayout($this->root))->mapIndex();
    }

    private function bundleIndex(): string
    {
        return (string) realpath($this->bundle) . '/' . MapRefresher::FILE_NAME;
    }

    private function sharedSnapshot(): string
    {
        return hash_file('sha256', $this->sharedIndex()) . ':' . filemtime($this->sharedIndex());
    }

    private function readIndex(string $file): \voku\AgentMap\Index\AgentMapIndex
    {
        return (new \voku\AgentMap\Index\IndexReader())->read($file);
    }

    /** @return list<string> */
    private function indexedPaths(string $file): array
    {
        $paths = array_map(static fn ($entry): string => $entry->path, $this->readIndex($file)->files);
        sort($paths);

        return $paths;
    }

    private function write(string $path, string $class, string $method): void
    {
        file_put_contents($this->root . '/' . $path, <<<PHP
        <?php

        declare(strict_types=1);

        namespace Demo;

        final class {$class}
        {
            public function {$method}(): void
            {
            }
        }
        PHP);
    }
}
