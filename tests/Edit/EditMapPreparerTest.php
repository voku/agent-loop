<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests\Edit;

use voku\AgentLoop\ProjectLayout;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use voku\AgentLoop\Edit\EditMapPreparer;
use voku\AgentLoop\Edit\EditRequest;
use voku\AgentLoop\Map\ProjectMapBuilder;
use voku\AgentLoop\Tests\Support\CachedAgentMapBuilder;
use voku\AgentMap\Index\IndexReader;
use voku\AgentMap\Index\IndexWriter;

/**
 * Pins how the edit pipeline obtains its map: missing, current, stale, added, deleted and moved
 * files, a runtime root that differs from the indexed root, and the read-only `--no-rebuild-map`
 * mode. These are the semantics that must survive moving map maintenance behind agent-map's owner API.
 */
#[Group('slow')]
final class EditMapPreparerTest extends TestCase
{
    private string $root;

    private string $index;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/agent-loop-edit-map-' . bin2hex(random_bytes(6));
        $this->index = (new ProjectLayout($this->root))->mapIndex();
        mkdir($this->root . '/src', 0o775, true);
        $this->write('src/Alpha.php', 'Alpha', 'run');
        $this->write('src/Beta.php', 'Beta', 'go');
    }

    protected function tearDown(): void
    {
        $this->removeTree($this->root);
    }

    public function testMissingIndexIsBuiltAndPublishedWhenRebuildingIsAllowed(): void
    {
        $map = (new EditMapPreparer())->prepare($this->request());

        self::assertFileExists($this->index);
        self::assertSame(['src/Alpha.php', 'src/Beta.php'], $this->paths($map));
        self::assertSame('src/Alpha.php', $map->resolveMethod('Demo\Alpha::run')->file->path);
        self::assertSame(['.agent-loop', 'src'], array_values(array_diff(scandir($this->root) ?: [], ['.', '..'])), 'Caches belong to the state folder too.');
    }

    public function testMissingIndexIsRefusedWithoutWritingWhenRebuildingIsForbidden(): void
    {
        try {
            (new EditMapPreparer())->prepare($this->request(allowRebuild: false));
            self::fail('A missing map must not be built when rebuilding is forbidden.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('automatic rebuilding is disabled', $exception->getMessage());
        }

        self::assertFileDoesNotExist($this->index);
    }

    public function testCurrentIndexIsReusedWithoutRewriting(): void
    {
        (new EditMapPreparer())->prepare($this->request());
        $before = $this->snapshot($this->index);

        $map = (new EditMapPreparer())->prepare($this->request());

        self::assertSame($before, $this->snapshot($this->index));
        self::assertSame(['src/Alpha.php', 'src/Beta.php'], $this->paths($map));
    }

    public function testStaleIndexIsRebuiltAndPublishedWhenAllowed(): void
    {
        $this->seedCurrentIndex();
        $this->write('src/Alpha.php', 'Alpha', 'runRenamed');

        $map = (new EditMapPreparer())->prepare($this->request(target: 'Demo\Alpha::runRenamed'));

        self::assertSame([], $map->staleEntries());
        self::assertSame([], (new IndexReader())->read($this->index)->staleEntries(), 'the rebuilt map is published');
    }

    public function testAStaleMapKeepsItsPathsAndExcludesUnlessTheEditNamesOthers(): void
    {
        mkdir($this->root . '/src/legacy');
        mkdir($this->root . '/lib');
        $this->write('src/legacy/Alpha.php', 'Alpha', 'run');
        $this->write('lib/Gamma.php', 'Gamma', 'fire');
        (new IndexWriter())->write(CachedAgentMapBuilder::build($this->root, ['src'], ['~^src/legacy/~']), $this->index);
        $this->write('src/Beta.php', 'Beta', 'goRenamed');

        $map = (new EditMapPreparer())->prepare($this->request(mapPaths: null));

        self::assertSame('src/Alpha.php', $map->resolveMethod('Demo\Alpha::run')->file->path);
        $published = (new IndexReader())->read($this->index);
        self::assertSame([], $published->staleEntries());
        self::assertSame(['src/Alpha.php', 'src/Beta.php'], $this->paths($published));
        self::assertSame(['src'], $published->fingerprint?->semanticScope?->paths);
        self::assertSame(['~^src/legacy/~'], $published->fingerprint->semanticScope->excludes);

        unlink($this->root . '/src/legacy/Alpha.php');
        $this->write('src/Beta.php', 'Beta', 'go');
        self::assertSame(
            ['lib/Gamma.php', 'src/Alpha.php', 'src/Beta.php'],
            $this->paths((new EditMapPreparer())->prepare($this->request(mapPaths: ['.']))),
            'An explicit --map-paths=. is no default.',
        );
    }

    public function testAStaleMapOfTaskFilesIsStillReplacedByOneOfTheProject(): void
    {
        (new IndexWriter())->write(CachedAgentMapBuilder::build($this->root, ['src/Beta.php']), $this->index);
        $this->write('src/Beta.php', 'Beta', 'goRenamed');

        $map = (new EditMapPreparer())->prepare($this->request(target: 'Demo\Beta::goRenamed', mapPaths: null));

        self::assertSame(['src/Alpha.php', 'src/Beta.php'], $this->paths($map));
    }

    public function testStaleIndexIsRefusedAndLeftUntouchedWhenRebuildingIsForbidden(): void
    {
        $this->seedCurrentIndex();
        $this->write('src/Alpha.php', 'Alpha', 'runRenamed');
        $before = $this->snapshot($this->index);

        try {
            (new EditMapPreparer())->prepare($this->request(allowRebuild: false));
            self::fail('A stale map must not be rebuilt when rebuilding is forbidden.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('stale and automatic rebuilding is disabled', $exception->getMessage());
            self::assertStringContainsString('src/Alpha.php', $exception->getMessage());
        }

        self::assertSame($before, $this->snapshot($this->index));
    }

    public function testDeletedFileIsDroppedFromTheRebuiltMap(): void
    {
        $this->seedCurrentIndex();
        unlink($this->root . '/src/Beta.php');

        $map = (new EditMapPreparer())->prepare($this->request());

        self::assertSame(['src/Alpha.php'], $this->paths($map));
    }

    public function testMovedFileIsReindexedUnderItsNewPath(): void
    {
        $this->seedCurrentIndex();
        mkdir($this->root . '/src/Moved', 0o775, true);
        rename($this->root . '/src/Beta.php', $this->root . '/src/Moved/Beta.php');

        $map = (new EditMapPreparer())->prepare($this->request());

        self::assertSame(['src/Alpha.php', 'src/Moved/Beta.php'], $this->paths($map));
    }

    /**
     * Characterization: a file that was added next to an otherwise current map is invisible to the
     * stale check, so the map is reused as is. Only a forced rebuild picks it up.
     */
    public function testAddedFileIsNotPickedUpUnlessTheMapIsRebuilt(): void
    {
        $this->seedCurrentIndex();
        $this->write('src/Gamma.php', 'Gamma', 'fire');

        self::assertSame(['src/Alpha.php', 'src/Beta.php'], $this->paths((new EditMapPreparer())->prepare($this->request())));
        self::assertSame(
            ['src/Alpha.php', 'src/Beta.php', 'src/Gamma.php'],
            $this->paths((new EditMapPreparer())->prepare($this->request(forceRebuild: true))),
        );
    }

    public function testForcedRebuildRewritesACurrentMapButIsRefusedWhenRebuildingIsForbidden(): void
    {
        $this->seedCurrentIndex();
        $before = $this->snapshot($this->index);

        $refused = false;
        try {
            (new EditMapPreparer())->prepare($this->request(forceRebuild: true, allowRebuild: false));
        } catch (RuntimeException) {
            $refused = true;
        }
        self::assertTrue($refused, 'A forced rebuild must be refused when rebuilding is forbidden.');
        self::assertSame($before, $this->snapshot($this->index));

        $map = (new EditMapPreparer())->prepare($this->request(forceRebuild: true));
        self::assertSame(['src/Alpha.php', 'src/Beta.php'], $this->paths($map));
    }

    public function testRuntimeRootOverridesTheIndexedRootWithoutTouchingThePublishedIndex(): void
    {
        $this->seedCurrentIndex();
        $before = $this->snapshot($this->index);
        $runtime = $this->root . '/runtime-view';
        mkdir($runtime . '/src', 0o775, true);
        copy($this->root . '/src/Alpha.php', $runtime . '/src/Alpha.php');
        copy($this->root . '/src/Beta.php', $runtime . '/src/Beta.php');

        $map = (new EditMapPreparer())->prepare($this->request(mapRoot: $runtime));

        self::assertSame($runtime, $map->root);
        self::assertSame($before, $this->snapshot($this->index));
    }

    public function testTargetThatDoesNotResolveFailsAtTheBoundary(): void
    {
        $this->expectException(RuntimeException::class);

        (new EditMapPreparer())->prepare($this->request(target: 'Demo\Alpha::missing'));
    }

    /** `quick` and `enter` build a missing map from the files of the task alone. */
    public function testAMapOfTaskFilesIsBuiltOnlyWhenTheTargetIsElsewhere(): void
    {
        (new IndexWriter())->write(CachedAgentMapBuilder::build($this->root, ['src/Beta.php']), $this->index);
        $before = $this->snapshot($this->index);

        (new EditMapPreparer())->prepare($this->request(target: 'Demo\Beta::go'));
        self::assertSame($before, $this->snapshot($this->index), 'A target in the map needs no build.');
        foreach (['Demo\Beta::missing', 'Demo\Alpha::run'] as $target) {
            try {
                (new EditMapPreparer())->prepare($this->request(allowRebuild: false, target: $target));
                self::fail('The target must not resolve: ' . $target);
            } catch (RuntimeException $exception) {
                self::assertStringContainsString('Method target not found: ' . $target, $exception->getMessage());
                self::assertSame($target === 'Demo\Alpha::run', str_contains($exception->getMessage(), 'The map covers only src/Beta.php.'));
            }
        }
        self::assertSame($before, $this->snapshot($this->index));

        $map = (new EditMapPreparer())->prepare($this->request());

        self::assertSame('src/Alpha.php', $map->resolveMethod('Demo\Alpha::run')->file->path);
        self::assertSame(['src/Alpha.php', 'src/Beta.php'], $this->paths((new IndexReader())->read($this->index)));
    }

    public function testAMapOfTaskFilesStaysOneAfterATaskFileWasRenamed(): void
    {
        $map = CachedAgentMapBuilder::build($this->root, ['src/Beta.php']);
        (new IndexWriter())->write($map, $this->index);
        $data = json_decode((string) file_get_contents($this->index), true, 512, JSON_THROW_ON_ERROR);
        $data['fingerprint']['semantic_scope']['paths'] = ['src/Before.php', 'src/Beta.php'];
        file_put_contents($this->index, json_encode($data, JSON_THROW_ON_ERROR));

        self::assertSame(['src/Beta.php'], ProjectMapBuilder::scopeOfSingleFiles((new IndexReader())->read($this->index)));
        self::assertSame('src/Alpha.php', (new EditMapPreparer())->prepare($this->request())->resolveMethod('Demo\Alpha::run')->file->path);
    }

    public function testAShortClassNameInAMapOfTaskFilesDoesNotHideTheClassElsewhere(): void
    {
        mkdir($this->root . '/src/Other');
        file_put_contents($this->root . '/src/Other/Beta.php', "<?php\nnamespace Demo\\Other;\nfinal class Beta\n{\n    public function other(): void\n    {\n    }\n}\n");
        (new IndexWriter())->write(CachedAgentMapBuilder::build($this->root, ['src/Beta.php']), $this->index);

        $map = (new EditMapPreparer())->prepare($this->request(target: 'Beta::other'));

        self::assertSame('src/Other/Beta.php', $map->resolveMethod('Beta::other')->file->path);
    }

    public function testTheRefusalRepeatsTheOptionsThatTheMapWasBuiltWith(): void
    {
        $this->seedCurrentIndex();
        $map = json_decode((string) file_get_contents($this->index), true, 512, JSON_THROW_ON_ERROR);
        $map['fingerprint']['semantic_scope']['excludes'] = ['~^src/legacy/~'];
        file_put_contents($this->index, json_encode($map, JSON_THROW_ON_ERROR));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage("--rebuild-map --map-paths=src,<directory> --map-exclude='~^src/legacy/~'.");

        (new EditMapPreparer())->prepare($this->request(target: 'Demo\Gamma::fire'));
    }

    /** @param list<string> $paths */
    #[TestWith([['.']])]
    #[TestWith([['src']])]
    public function testTheRefusalNamesTheExcludesThatMayHideTheClass(array $paths): void
    {
        mkdir($this->root . '/src/legacy');
        $this->write('src/legacy/Gamma.php', 'Gamma', 'fire');
        (new IndexWriter())->write(CachedAgentMapBuilder::build($this->root, $paths, ['~^src/legacy/~']), $this->index);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('The map leaves out ~^src/legacy/~. If the class is there, use --rebuild-map without --map-exclude.');

        (new EditMapPreparer())->prepare($this->request(target: 'Demo\Gamma::fire'));
    }

    public function testAMapOfDirectoriesIsKeptAndTheRefusalNamesItsScope(): void
    {
        mkdir($this->root . '/lib');
        $this->write('lib/Gamma.php', 'Gamma', 'fire');
        $this->seedCurrentIndex();
        $before = $this->snapshot($this->index);

        try {
            (new EditMapPreparer())->prepare($this->request(target: 'Demo\Gamma::fire'));
            self::fail('The target is outside the map.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('Method target not found: Demo\Gamma::fire', $exception->getMessage());
            self::assertStringContainsString('The map covers only src. For a class elsewhere, name its directory as well: --rebuild-map --map-paths=src,<directory>.', $exception->getMessage());
        }
        self::assertSame($before, $this->snapshot($this->index));
    }

    /**
     * Publishes a current map of the pristine fixture, as a first prepare() call would, from the
     * content-keyed test cache instead of a fresh PHPStan run. Tests of the missing-index path and
     * of reusing a map that prepare() itself published keep building through EditMapPreparer.
     */
    private function seedCurrentIndex(): void
    {
        (new IndexWriter())->write(CachedAgentMapBuilder::build($this->root, ['src']), $this->index);
    }

    /** @param list<string>|null $mapPaths null when the edit names no map options */
    private function request(
        bool $forceRebuild = false,
        bool $allowRebuild = true,
        ?string $mapRoot = null,
        string $target = 'Demo\Alpha::run',
        ?array $mapPaths = ['src'],
    ): EditRequest {
        return new EditRequest(
            taskId: 'MAP-PREP',
            target: $target,
            instruction: 'prepare the map',
            projectRoot: $this->root,
            recallRoot: $this->root . '/.agent-loop/recall',
            mapIndex: $this->index,
            mapRoot: $mapRoot ?? $this->root,
            outputDirectory: $this->root . '/.agent-loop/edit/MAP-PREP',
            mapPaths: $mapPaths ?? ['.'],
            forceMapRebuild: $forceRebuild,
            allowMapRebuild: $allowRebuild,
            mapScopeProvided: $mapPaths !== null,
        );
    }

    private function write(string $path, string $class, string $method): void
    {
        file_put_contents($this->root . '/' . $path, sprintf(
            "<?php\n\ndeclare(strict_types=1);\n\nnamespace Demo;\n\nfinal class %s\n{\n    public function %s(): void\n    {\n    }\n}\n",
            $class,
            $method,
        ));
    }

    private function removeTree(string $path): void
    {
        foreach (scandir($path) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $child = $path . '/' . $entry;
            is_dir($child) ? $this->removeTree($child) : unlink($child);
        }
        rmdir($path);
    }

    /** @return list<string> */
    private function paths(\voku\AgentMap\Index\AgentMapIndex $map): array
    {
        $paths = array_map(static fn ($file): string => $file->path, $map->files);
        sort($paths);

        return $paths;
    }

    private function snapshot(string $file): string
    {
        return hash_file('sha256', $file) . ':' . filemtime($file);
    }
}
