<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\TestCase;
use voku\AgentLoop\ProjectLayout;
use voku\AgentLoop\Tests\Support\CachedAgentMapBuilder;
use voku\AgentLoop\Workflow\ContractReach;
use voku\AgentLoop\Workflow\TaskContractStore;
use voku\AgentLoop\Workflow\WorkflowCli;
use voku\AgentMap\Index\AgentMapIndex;
use voku\AgentMap\Index\FileEntry;
use voku\AgentMap\Index\IndexReader;
use voku\AgentMap\Index\IndexWriter;
use voku\AgentMap\Index\RelationEntry;

/** @internal */
final class ContractReachTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/agent-loop-reach-' . bin2hex(random_bytes(5));
        mkdir($this->root . '/src/Core', 0o775, true);
        foreach ([
            'Core/Money.php' => 'final class Money { public static function zero(): int { return 0; } }',
            'Core/Tax.php' => 'final class Tax { public static function of(): int { return Money::zero(); } }',
            'Invoice.php' => 'final class Invoice { public static function sum(): int { return Core\Tax::of() + Core\Money::zero(); } }',
            'Other.php' => 'final class Other { public static function run(): int { return 1; } }',
        ] as $file => $code) {
            file_put_contents($this->root . '/src/' . $file, "<?php\n\nnamespace App" . (str_starts_with($file, 'Core/') ? '\Core' : '') . ";\n\n" . $code . "\n");
        }
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    public function testADirectoryReachesTheFilesOutsideItThatUseIt(): void
    {
        $this->map();

        $reach = (new ContractReach($this->root))->of(['src/Core', 'src/New.php']);
        self::assertSame(['current', 4, ['src/Invoice.php'], false], [$reach['map'], $reach['mapped'], $reach['outside'], $reach['truncated']]);
        self::assertSame(
            [['src/Core', 2, 2, ['src/Invoice.php']], ['src/New.php', 0, 0, []]],
            array_map(static fn (array $entry): array => [$entry['path'], $entry['files'], $entry['analysed'], $entry['outside']], $reach['entries']),
        );
        // What one entry reaches inside another one is no surprise for the person who approves both.
        self::assertSame([], (new ContractReach($this->root))->of(['src/Core', 'src/Invoice.php'])['outside']);
    }

    public function testUsersBeyondTheSearchedStepsAreReportedAsMissing(): void
    {
        foreach (['First' => 'Invoice::sum', 'Second' => 'First::run', 'Third' => 'Second::run'] as $class => $uses) {
            file_put_contents($this->root . '/src/' . $class . '.php', "<?php\n\nnamespace App;\n\nfinal class " . $class . ' { public static function run(): int { return ' . $uses . "(); } }\n");
        }
        $this->map();
        $reach = fn (string ...$scope): array => array_intersect_key((new ContractReach($this->root))->of(array_values($scope)), ['outside' => true, 'truncated' => true]);

        // Third uses Second, which is the last step of the search.
        self::assertSame(['outside' => ['src/First.php', 'src/Second.php'], 'truncated' => true], $reach('src/Invoice.php'));
        self::assertSame(['outside' => ['src/Second.php', 'src/Third.php'], 'truncated' => false], $reach('src/First.php'));
        // Third is too far from Invoice, but the other path of the scope finds it.
        self::assertSame(['outside' => ['src/Second.php', 'src/Third.php'], 'truncated' => false], $reach('src/Invoice.php', 'src/First.php'));
        self::assertSame(['outside' => ['src/Second.php'], 'truncated' => false], $reach('src/Invoice.php', 'src/First.php', 'src/Third.php'));
    }

    public function testAMapThatIsMissingDamagedOrOldIsNoAnswerThatNothingDependsOnIt(): void
    {
        self::assertSame('missing', (new ContractReach($this->root))->of(['src/Core'])['map']);

        $path = $this->map();
        file_put_contents($this->root . '/src/Other.php', "<?php\n");
        self::assertSame('stale', (new ContractReach($this->root))->of(['src/Core'])['map']);

        file_put_contents($path, '{');
        self::assertSame(['map' => 'unreadable', 'mapped' => 0, 'entries' => [], 'outside' => [], 'truncated' => false], (new ContractReach($this->root))->of(['src/Core']));
    }

    public function testAFileWhoseUsesTheMapDoesNotHoldIsUnknown(): void
    {
        $php = CachedAgentMapBuilder::build($this->root, ['src'], []);
        $scripts = array_map(static fn (string $name): FileEntry => FileEntry::fromArray(['path' => 'src/' . $name . '.ts', 'sha256' => '', 'language' => 'typescript', 'symbols' => [['kind' => 'class', 'name' => $name, 'fqn' => 'src/' . $name . '.ts#' . $name]]]), ['Shape', 'Circle']);
        $extends = RelationEntry::create('class:src/Circle.ts#Circle', 'extends', ['class:src/Shape.ts#Shape'], 'src/Circle.ts', 1, 1, 'structural_only');
        $reach = function (string $backend, string $path) use ($php, $scripts, $extends): array {
            $this->write(new AgentMapIndex(AgentMapIndex::POLYGLOT_SCHEMA_VERSION, $php->root, $backend, [...$php->files, ...$scripts], [...$php->relations, $extends]));
            $entry = (new ContractReach($this->root))->of([$path])['entries'][0];

            return [$entry['files'], $entry['analysed'], $entry['outside'], $entry['uncertain']];
        };

        self::assertSame([0, 0, [], false], $reach('typescript-compiler+phpstan', 'src/Circle.ts'));
        self::assertSame([1, 1, ['src/Circle.ts'], true], $reach('typescript-compiler+phpstan', 'src/Shape.ts'));
        self::assertSame([1, 1, [], false], $reach('typescript-compiler+phpstan', 'src/Other.php'));
        self::assertSame([5, 5, [], true], $reach('typescript-compiler+phpstan', 'src'));
        self::assertSame([0, 0, [], false], $reach('typescript-compiler+structural-only', 'src/Other.php'));
    }

    public function testTheCommandNamesTheRevisionItLookedAt(): void
    {
        $this->map();
        [$exit, $facts] = $this->scope();
        self::assertSame([1, 'error'], [$exit, $facts['status']]);

        (new TaskContractStore($this->root))->create('KAN-1', 'Change Money.', ['src/Core/Money.php'], [], ['true'], 'planner');
        [$exit, $facts] = $this->scope();
        self::assertSame(
            [0, '1.0', 'workflow scope', 'KAN-1', 'none', 1, ['src/Core/Tax.php', 'src/Invoice.php']],
            [$exit, $facts['schema_version'], $facts['command'], $facts['task'], $facts['authority'], $facts['revision'], $facts['outside']],
        );
    }

    private function map(): string
    {
        return $this->write(CachedAgentMapBuilder::build($this->root, ['src'], []));
    }

    private function write(AgentMapIndex $index): string
    {
        $path = (new ProjectLayout($this->root))->mapIndex();
        (new IndexWriter())->write($index, $path);
        IndexReader::clearCache();

        return $path;
    }

    /** @return array{int, array<string, mixed>} */
    private function scope(): array
    {
        ob_start();
        try {
            $exit = (new WorkflowCli($this->root))->run(['scope', 'KAN-1', '--format=json']);
        } finally {
            $output = (string) ob_get_clean();
        }
        $facts = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($facts);

        return [$exit, $facts];
    }
}
