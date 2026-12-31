<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use FilesystemIterator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/** voku/agent-edit is optional: only `agent-loop edit` needs it, and says so. */
final class EditWithoutAgentEditTest extends TestCase
{
    private const string MISSING = '[ERROR] `agent-loop edit` needs the package voku/agent-edit, which is not installed: composer require --dev voku/agent-edit';

    private string $root;

    private string $project;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/agent-loop-no-edit-' . bin2hex(random_bytes(6));
        $this->project = $this->root . '/project';
        mkdir($this->project . '/src', 0o775, true);
        file_put_contents($this->project . '/src/A.php', "<?php\n\nnamespace Demo;\n\nfinal class A\n{\n    public function x(): int\n    {\n        return 2;\n    }\n}\n");
        file_put_contents($this->project . '/plan.json', '{"type": "method_rename_plan"}');
        $autoload = var_export(dirname(__DIR__) . '/vendor/autoload.php', true);
        file_put_contents($this->root . '/without-agent-edit.php', <<<PHP
            <?php
            \$loader = require {$autoload};
            \$loader->setPsr4('voku\\\\AgentEdit\\\\', []);
            if (class_exists('voku\\\\AgentEdit\\\\EditEngine')) {
                exit(99);
            }
            PHP);
    }

    protected function tearDown(): void
    {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->root);
    }

    /** @param list<string> $arguments */
    #[DataProvider('callsThatNeedThePackage')]
    public function testACallThatNeedsThePackageNamesItAndWritesNothing(array $arguments): void
    {
        $before = $this->files();

        [$exit, $output, $error] = $this->execute([dirname(__DIR__) . '/bin/agent-loop', 'edit', ...$arguments]);

        self::assertSame(1, $exit, $output . $error);
        self::assertSame(self::MISSING, trim($error));
        self::assertSame('', $output);
        self::assertSame($before, $this->files());
    }

    /** @return iterable<string, array{list<string>}> */
    public static function callsThatNeedThePackage(): iterable
    {
        yield 'edit' => [['Demo\A::x', '--runner=mechanical', '--replace-old=return 2;', '--replace-new=return 3;', '--', 'Return three']];
        yield 'edit, prompt only' => [['Demo\A::x', '--', 'Return three']];
        yield 'edit refactor' => [['refactor', 'plan.json', '--task=LOCAL-1']];
        yield 'edit refactor, dry run' => [['refactor', 'plan.json', '--task=LOCAL-1', '--dry-run']];
        yield 'edit refactor verify' => [['refactor', 'verify', '--bundle=.agent-loop/edit/LOCAL-1']];
        yield 'edit refactor verify without arguments' => [['refactor', 'verify']];
    }

    /** @param list<string> $arguments */
    #[DataProvider('callsThatWorkWithoutIt')]
    public function testTheOtherCallsWorkWithoutThePackage(array $arguments, int $expectedExit, string $expected): void
    {
        [$exit, $output, $error] = $this->execute([dirname(__DIR__) . '/bin/agent-loop', ...$arguments]);

        self::assertSame($expectedExit, $exit, $output . $error);
        self::assertStringContainsString($expected, $output . $error);
        self::assertStringNotContainsString(self::MISSING, $error);
    }

    /** @return iterable<string, array{list<string>, int, string}> */
    public static function callsThatWorkWithoutIt(): iterable
    {
        yield 'edit' => [['edit'], 0, 'Needs the package voku/agent-edit: composer require --dev voku/agent-edit'];
        yield 'edit help' => [['edit', 'help'], 0, 'agent-loop edit CLASS::METHOD'];
        yield 'edit refactor' => [['edit', 'refactor'], 0, 'agent-loop edit refactor PLAN'];
        yield 'edit refactor --help' => [['edit', 'refactor', '--help'], 0, 'agent-loop edit refactor PLAN'];
        yield 'edit refactor verify --help' => [['edit', 'refactor', 'verify', '--help'], 0, 'edit refactor verify'];
        yield 'edit verify --help' => [['edit', 'verify', '--help'], 0, 'edit verify'];
        yield 'edit verify reads its bundle' => [['edit', 'verify', '--bundle=missing'], 2, 'missing'];
        yield 'a wrong call says what is wrong' => [['edit', 'Demo\A::x'], 1, 'edit requires `--` before the implementation instruction.'];
        yield 'another command' => [['workflow', 'status', '--all'], 0, ''];
    }

    /** What reads all production classes, for example an analyser, must not fail when the package is absent (MEMORY.md). */
    public function testEveryProductionClassLoadsWithoutThePackage(): void
    {
        $source = var_export(dirname(__DIR__) . '/src/', true);
        file_put_contents($this->root . '/load.php', <<<PHP
            <?php
            \$count = 0;
            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator({$source}, FilesystemIterator::SKIP_DOTS)) as \$file) {
                \$name = 'voku\\\\AgentLoop\\\\' . strtr(substr(\$file->getPathname(), strlen({$source}), -4), '/', '\\\\');
                \$count += (int) (class_exists(\$name) || interface_exists(\$name) || trait_exists(\$name));
            }
            echo \$count;
            PHP);

        [$exit, $output, $error] = $this->execute([$this->root . '/load.php']);

        self::assertSame(0, $exit, $output . $error);
        self::assertGreaterThan(300, (int) $output);
    }

    public function testComposerKeepsAnotherVersionOut(): void
    {
        $composer = json_decode((string) file_get_contents(dirname(__DIR__) . '/composer.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($composer);

        self::assertSame('^0.9.0', $composer['require-dev']['voku/agent-edit']);
        self::assertSame('<0.9.0 || >=0.10.0', $composer['conflict']['voku/agent-edit']);
        self::assertStringContainsString('(^0.9.0)', $composer['suggest']['voku/agent-edit']);
    }

    /**
     * @param list<string> $arguments
     * @return array{int, string, string}
     */
    private function execute(array $arguments): array
    {
        $process = proc_open(
            [PHP_BINARY, '-d', 'auto_prepend_file=' . $this->root . '/without-agent-edit.php', ...$arguments],
            [['pipe', 'r'], ['file', $this->root . '/out', 'w'], ['file', $this->root . '/err', 'w']],
            $pipes,
            $this->project,
        );
        self::assertIsResource($process);
        fclose($pipes[0]);
        $exit = proc_close($process);

        return [$exit, (string) file_get_contents($this->root . '/out'), (string) file_get_contents($this->root . '/err')];
    }

    /** @return array<string, string> */
    private function files(): array
    {
        $files = [];
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->project, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST) as $file) {
            $files[$file->getPathname()] = $file->isDir() ? '' : (string) file_get_contents($file->getPathname());
        }
        ksort($files);

        return $files;
    }
}
