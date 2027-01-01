<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use voku\AgentLoop\PackageResources;
use voku\AgentMap\Language\Languages;

/**
 * A Git transition that changes only composer.lock can change a PHPStan
 * semantic map even though its indexed PHP files are byte-identical.
 *
 * Exercise the actual shipped shell hook with two real Git revisions rather
 * than searching its source text for the right pathspec.
 */
final class AgentMapGitHookRefreshTest extends TestCase
{
    private string $root;

    private string $logPath;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/agent-loop-map-hook-' . bin2hex(random_bytes(6));
        $this->logPath = $this->root . '/hook-executions.log';
        mkdir($this->root . '/src', 0o775, true);
        mkdir($this->root . '/vendor/bin', 0o775, true);
        mkdir($this->root . '/.agent-loop/map', 0o775, true);
        mkdir($this->root . '/.githooks/lib', 0o775, true);

        $resources = dirname(__DIR__) . '/' . PackageResources::GIT_HOOKS;
        foreach (['agent-map-refresh.sh', 'lib/agent-loop-hooks.sh'] as $resource) {
            if (!copy($resources . '/' . $resource, $this->root . '/.githooks/' . $resource)) {
                throw new RuntimeException('Unable to stage real Git hook: ' . $resource);
            }
        }

        // This stub deliberately records the real shell command's arguments.
        // It is invoked by PHP through the *actual* host-mode Git hook, not by
        // a mocked shell function.
        file_put_contents($this->root . '/vendor/bin/agent-map', <<<'PHP'
<?php

declare(strict_types=1);

file_put_contents(
    (string) getenv('MAP_HOOK_TEST_LOG'),
    implode(' ', $argv) . "\n",
    FILE_APPEND,
);
// The arguments as separate values, so a test can see exactly what agent-map received.
file_put_contents((string) getenv('MAP_HOOK_TEST_LOG') . '.json', json_encode(array_slice($argv, 1)));
fwrite(STDOUT, (string) getenv('MAP_HOOK_TEST_STDOUT'));
fwrite(STDERR, (string) getenv('MAP_HOOK_TEST_STDERR'));
exit((int) getenv('MAP_HOOK_TEST_EXIT'));
PHP);
        file_put_contents($this->root . '/src/Example.php', "<?php\nclass Example {}\n");
        file_put_contents($this->root . '/composer.lock', '{"packages":[]}' . "\n");
        file_put_contents($this->root . '/README.md', "# Example\n");
        file_put_contents($this->root . '/.agent-loop/map/php-symbols.json', "{}\n");

        $this->command(['git', 'init', '--quiet']);
        $this->commit('initial fixture');
    }

    protected function tearDown(): void
    {
        if (!isset($this->root) || !is_dir($this->root)) {
            return;
        }

        $entries = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->root, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($entries as $entry) {
            // A symlink to a directory is removed as a link, not as the directory it points to.
            $entry->isDir() && !$entry->isLink() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }
        rmdir($this->root);
    }

    public function testComposerLockOnlyTransitionTriggersRefresh(): void
    {
        $old = $this->revision();
        file_put_contents($this->root . '/composer.lock', '{"packages":[{"name":"example/new-version"}]}' . "\n");
        $this->commit('dependency update');

        self::assertSame(0, $this->runHook($old, $this->revision()));
        self::assertSame(1, $this->refreshCount());
    }

    public function testPhpChangeStillTriggersRefresh(): void
    {
        $old = $this->revision();
        file_put_contents($this->root . '/src/Example.php', "<?php\nclass Example { public function go(): void {} }\n");
        $this->commit('change PHP source');

        self::assertSame(0, $this->runHook($old, $this->revision()));
        self::assertSame(1, $this->refreshCount());
    }

    public function testPhtmlAndPhpStanConfigTransitionsTriggerRefresh(): void
    {
        $old = $this->revision();
        file_put_contents($this->root . '/src/view.phtml', "<div><?= 'hi' ?></div>\n");
        $this->commit('phtml template change');

        self::assertSame(0, $this->runHook($old, $this->revision()));
        self::assertSame(1, $this->refreshCount());

        $beforeNeon = $this->revision();
        file_put_contents($this->root . '/phpstan.neon.dist', "parameters:\n  level: 8\n");
        $this->commit('phpstan config change');

        self::assertSame(0, $this->runHook($beforeNeon, $this->revision()));
        self::assertSame(2, $this->refreshCount());

        $beforeNested = $this->revision();
        mkdir($this->root . '/config');
        file_put_contents($this->root . '/config/phpstan.neon', "parameters:\n  level: 7\n");
        $this->commit('nested phpstan config change');

        self::assertSame(0, $this->runHook($beforeNested, $this->revision()));
        self::assertSame(3, $this->refreshCount());
    }

    public function testPathsWithSpacesAreQuotedForRefreshAndSearch(): void
    {
        mkdir($this->root . '/map dir', 0o775, true);
        $index = 'map dir/php symbols.json';
        $database = 'map dir/search db.sqlite';
        file_put_contents($this->root . '/' . $index, "{}\n");
        file_put_contents($this->root . '/' . $database, "");

        $old = $this->revision();
        file_put_contents($this->root . '/src/Example.php', "<?php\nclass Example { public function spaced(): void {} }\n");
        $this->commit('spaced path change');

        self::assertSame(0, $this->runHook($old, $this->revision(), [
            'AGENT_LOOP_MAP_INDEX' => $index,
            'AGENT_LOOP_MAP_SEARCH_DATABASE' => $database,
        ]));

        $lines = file($this->logPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        self::assertIsArray($lines);
        self::assertCount(1, $lines);
        self::assertStringContainsString('--index=' . $index, $lines[0]);
        self::assertStringContainsString('--database=' . $database, $lines[0]);
        self::assertStringContainsString('--if-exists', $lines[0]);
        self::assertStringContainsString('--with-search', $lines[0]);
        self::assertStringContainsString('--backend=existing', $lines[0]);
    }

    public function testUnrelatedOnlyTransitionDoesNotRefresh(): void
    {
        $old = $this->revision();
        file_put_contents($this->root . '/README.md', "# Updated docs\n");
        $this->commit('docs only');

        self::assertSame(0, $this->runHook($old, $this->revision()));
        self::assertSame(0, $this->refreshCount());
    }

    public function testDeclaredPhpStanConfigWithoutNeonExtensionTriggersRefresh(): void
    {
        mkdir($this->root . '/tools dir', 0o775, true);
        $configuration = 'tools dir/phpstan config';
        file_put_contents($this->root . '/' . $configuration, "parameters:\n  level: 5\n");
        $this->declarePhpStanConfig($configuration);
        $this->commit('declare a PHPStan configuration without a .neon extension');

        $beforeUnrelated = $this->revision();
        file_put_contents($this->root . '/README.md', "# Updated docs\n");
        $this->commit('docs only');

        self::assertSame(0, $this->runHook($beforeUnrelated, $this->revision()));
        self::assertSame(0, $this->refreshCount());

        $old = $this->revision();
        file_put_contents($this->root . '/' . $configuration, "parameters:\n  level: 6\n");
        $this->commit('change the declared PHPStan configuration only');

        self::assertSame(0, $this->runHook($old, $this->revision()));
        self::assertSame(1, $this->refreshCount());
        self::assertContains('--phpstan-config=' . $configuration, $this->refreshArguments());
    }

    public function testDeletingTheDeclaredPhpStanConfigTriggersARefreshThatAgentMapRefuses(): void
    {
        mkdir($this->root . '/tools', 0o775, true);
        $configuration = 'tools/phpstan.cfg';
        file_put_contents($this->root . '/' . $configuration, "parameters:\n  level: 5\n");
        $this->declarePhpStanConfig($configuration);
        $this->commit('declare a PHPStan configuration without a .neon extension');
        $old = $this->revision();
        unlink($this->root . '/' . $configuration);
        $this->commit('delete the declared PHPStan configuration only');
        $refusal = "Cannot refresh .agent-loop/map/php-symbols.json without --phpstan-config.\n";

        $result = $this->runHookWithOutput($old, $this->revision(), [
            'MAP_HOOK_TEST_STDERR' => $refusal,
            'MAP_HOOK_TEST_EXIT' => '1',
        ]);

        self::assertSame(0, $result['exit']);
        self::assertSame(1, $this->refreshCount(), 'a deleted declared configuration is a change');
        // The refresh keeps the strict reader: a configuration that no longer exists is not passed on.
        self::assertSame([], array_values(array_filter($this->refreshArguments(), static fn (string $argument): bool => str_starts_with($argument, '--phpstan-config'))));
        self::assertSame(
            "agent-loop: agent-map refresh did not complete (exit 1); the Git operation continues. agent-map reported:\n" . $refusal,
            $result['stderr'],
        );
    }

    public function testChangingASymlinkedPhpStanConfigTargetTriggersRefresh(): void
    {
        mkdir($this->root . '/tools', 0o775, true);
        file_put_contents($this->root . '/tools/phpstan-target.cfg', "parameters:\n  level: 5\n");
        symlink('tools/phpstan-target.cfg', $this->root . '/phpstan.cfg');
        $this->declarePhpStanConfig('phpstan.cfg');
        $this->commit('declare a symlinked PHPStan configuration');

        $beforeUnrelated = $this->revision();
        file_put_contents($this->root . '/README.md', "# Updated docs\n");
        $this->commit('docs only');
        self::assertSame(0, $this->runHook($beforeUnrelated, $this->revision()));
        self::assertSame(0, $this->refreshCount(), 'an unrelated commit still does not refresh');

        $old = $this->revision();
        file_put_contents($this->root . '/tools/phpstan-target.cfg', "parameters:\n  level: 6\n");
        $this->commit('change only the symlinked configuration target');

        self::assertSame(0, $this->runHook($old, $this->revision()));
        self::assertSame(1, $this->refreshCount());
        self::assertContains('--phpstan-config=phpstan.cfg', $this->refreshArguments());
    }

    /** #1537 review follow-up: deleting only the target of a symlinked configuration leaves a dangling link. */
    public function testDeletingTheTargetOfASymlinkedPhpStanConfigTriggersRefresh(): void
    {
        mkdir($this->root . '/tools', 0o775, true);
        file_put_contents($this->root . '/tools/phpstan-target.cfg', "parameters:\n  level: 5\n");
        symlink('phpstan-target.cfg', $this->root . '/tools/phpstan-link.cfg');
        $this->declarePhpStanConfig('tools/phpstan-link.cfg');
        $this->commit('declare a symlinked PHPStan configuration');

        $old = $this->revision();
        unlink($this->root . '/tools/phpstan-target.cfg');
        $this->commit('delete only the symlinked configuration target');

        self::assertSame(0, $this->runHook($old, $this->revision()));
        self::assertSame(1, $this->refreshCount());
        self::assertNotContains('--phpstan-config=tools/phpstan-link.cfg', $this->refreshArguments());
    }

    /**
     * #1537: a declared path that named a directory is no configuration while the directory exists. Once a commit
     * deletes it, the trigger reader no longer sees a directory, and its path matches the deleted files as a
     * pathspec prefix, so the commit triggers a refresh; agent-map still receives no configuration.
     */
    public function testDeletingADeclaredDirectoryTriggersARefreshWithoutAConfiguration(): void
    {
        mkdir($this->root . '/tools/phpstan', 0o775, true);
        file_put_contents($this->root . '/tools/phpstan/phpstan.cfg', "parameters:\n  level: 5\n");
        $this->declarePhpStanConfig('tools/phpstan');
        $this->commit('declare a directory as the PHPStan configuration');

        $old = $this->revision();
        file_put_contents($this->root . '/tools/phpstan/phpstan.cfg', "parameters:\n  level: 6\n");
        $this->commit('change a file inside the declared directory');
        self::assertSame(0, $this->runHook($old, $this->revision()));
        self::assertSame(0, $this->refreshCount(), 'an existing directory is no declared configuration');

        $old = $this->revision();
        unlink($this->root . '/tools/phpstan/phpstan.cfg');
        rmdir($this->root . '/tools/phpstan');
        $this->commit('delete the declared directory');
        self::assertSame(0, $this->runHook($old, $this->revision()));
        self::assertSame(1, $this->refreshCount(), 'the deleted directory matches its former files as a prefix');
        self::assertSame([], array_values(array_filter($this->refreshArguments(), static fn (string $argument): bool => str_starts_with($argument, '--phpstan-config'))));
    }

    /**
     * #1537: the strict reader (what agent-map receives) and the trigger reader (what counts as a change) share
     * one syntax check. A value the strict reader passes on is always a trigger path, and a value rejected for its
     * syntax reaches neither.
     */
    public function testTheStrictAndTriggerReadersAgreeOnTheDeclaredPathSyntax(): void
    {
        mkdir($this->root . '/config', 0o775, true);
        file_put_contents($this->root . '/config/phpstan.cfg', "parameters:\n  level: 5\n");
        $cases = [
            ['config/phpstan.cfg', 'config/phpstan.cfg', ['config/phpstan.cfg']],
            ['./config/phpstan.cfg', './config/phpstan.cfg', ['./config/phpstan.cfg', 'config/phpstan.cfg']],
            ['missing.cfg', '', ['missing.cfg']],
            ['config', '', []],
            ['config/../config/phpstan.cfg', '', []],
            [$this->root . '/config/phpstan.cfg', '', []],
            ['config\\phpstan.cfg', '', []],
            ["config/phpstan.cfg\x01", '', []],
            ['', '', []],
            [['config/phpstan.cfg'], '', []],
            [7, '', []],
        ];

        foreach ($cases as [$value, $strict, $triggers]) {
            $label = json_encode($value, JSON_THROW_ON_ERROR);
            $this->declarePhpStanConfig($value);
            $readers = $this->declaredConfigReaders();

            self::assertSame($strict, $readers['strict'], $label);
            self::assertSame($triggers, $readers['trigger'], $label);
            if ($readers['strict'] !== '') {
                self::assertContains($readers['strict'], $readers['trigger'], $label . ': a configuration agent-map receives is also a trigger');
            }
        }
    }

    /** #1537: retargeting an intermediate link of a symlink chain changes no other path, and still triggers a refresh. */
    public function testRetargetingAnIntermediateLinkOfASymlinkedPhpStanConfigTriggersRefresh(): void
    {
        mkdir($this->root . '/tools', 0o775, true);
        file_put_contents($this->root . '/tools/phpstan-a.cfg', "parameters:\n  level: 5\n");
        file_put_contents($this->root . '/tools/phpstan-b.cfg', "parameters:\n  level: 6\n");
        symlink('phpstan-a.cfg', $this->root . '/tools/phpstan-mid.cfg');
        symlink('phpstan-mid.cfg', $this->root . '/tools/phpstan-link.cfg');
        $this->declarePhpStanConfig('tools/phpstan-link.cfg');
        $this->commit('declare a PHPStan configuration through a symlink chain');

        $old = $this->revision();
        unlink($this->root . '/tools/phpstan-mid.cfg');
        symlink('phpstan-b.cfg', $this->root . '/tools/phpstan-mid.cfg');
        $this->commit('retarget only the intermediate link');

        self::assertSame(0, $this->runHook($old, $this->revision()));
        self::assertSame(1, $this->refreshCount());
        self::assertContains('--phpstan-config=tools/phpstan-link.cfg', $this->refreshArguments());
    }

    /** #1537: a configuration under a symlinked directory is refreshed when its file changes and when the link is retargeted. */
    public function testAPhpStanConfigUnderASymlinkedDirectoryTriggersRefresh(): void
    {
        mkdir($this->root . '/config-a', 0o775, true);
        mkdir($this->root . '/config-b', 0o775, true);
        file_put_contents($this->root . '/config-a/phpstan.cfg', "parameters:\n  level: 5\n");
        file_put_contents($this->root . '/config-b/phpstan.cfg', "parameters:\n  level: 6\n");
        symlink('config-a', $this->root . '/config');
        $this->declarePhpStanConfig('config/phpstan.cfg');
        $this->commit('declare a PHPStan configuration under a symlinked directory');

        $old = $this->revision();
        file_put_contents($this->root . '/config-a/phpstan.cfg', "parameters:\n  level: 7\n");
        $this->commit('change the configuration through its real directory');
        self::assertSame(0, $this->runHook($old, $this->revision()));
        self::assertSame(1, $this->refreshCount(), 'an edit of the resolved file');

        $old = $this->revision();
        unlink($this->root . '/config');
        symlink('config-b', $this->root . '/config');
        $this->commit('retarget only the symlinked directory');
        self::assertSame(0, $this->runHook($old, $this->revision()));
        self::assertSame(2, $this->refreshCount(), 'a retargeted parent directory link');
        self::assertContains('--phpstan-config=config/phpstan.cfg', $this->refreshArguments());
    }

    public function testLoginShellOutputDoesNotHideTheDeclaredPhpStanConfig(): void
    {
        mkdir($this->root . '/tools', 0o775, true);
        $configuration = 'tools/phpstan.cfg';
        file_put_contents($this->root . '/' . $configuration, "parameters:\n  level: 5\n");
        $this->declarePhpStanConfig($configuration);
        $this->commit('declare a PHPStan configuration without a .neon extension');
        mkdir($this->root . '/home', 0o775, true);
        file_put_contents($this->root . '/home/.bash_profile', "echo 'Welcome banner'\necho 'agent-loop-declared-config'\n");
        $old = $this->revision();
        file_put_contents($this->root . '/' . $configuration, "parameters:\n  level: 6\n");
        $this->commit('change the declared PHPStan configuration only');

        self::assertSame(0, $this->runHook($old, $this->revision(), ['HOME' => $this->root . '/home']));
        self::assertSame(1, $this->refreshCount());
        self::assertContains('--phpstan-config=' . $configuration, $this->refreshArguments());
    }

    public function testInitJsonOnlyTransitionTriggersRefresh(): void
    {
        $old = $this->revision();
        file_put_contents($this->root . '/.agent-loop/init.json', json_encode(['map' => ['paths' => ['src']]], JSON_THROW_ON_ERROR));
        $this->commit('project settings only');

        self::assertSame(0, $this->runHook($old, $this->revision()));
        self::assertSame(1, $this->refreshCount());
    }

    public function testEveryLanguageOfAProjectThatDeclaresLanguagesTriggersRefresh(): void
    {
        $suffixes = [];
        foreach (Languages::known()->all() as $language) {
            $suffixes = [...$suffixes, ...$language->suffixes()];
        }
        self::assertContains('.ts', $suffixes);
        $change = function (string $suffix): int {
            $old = $this->revision();
            file_put_contents($this->root . '/src/file' . $suffix, bin2hex(random_bytes(4)));
            $this->commit('change ' . $suffix);
            $before = $this->refreshCount();
            self::assertSame(0, $this->runHook($old, $this->revision()));

            return $this->refreshCount() - $before;
        };

        self::assertSame(0, $change('.ts'), 'A project that declares nothing has a map of PHP.');
        file_put_contents($this->root . '/.agent-loop/init.json', '{"map": {"languages": ["php", "typescript"]}}');
        $this->commit('languages');
        foreach ($suffixes as $suffix) {
            self::assertSame(1, $change($suffix), $suffix);
        }
        self::assertSame(0, $change('.md'));
    }

    public function testAProjectWithoutComposerRefreshesWithTheConfiguredAgentLoop(): void
    {
        $old = $this->revision();
        mkdir($this->root . '/tools');
        rename($this->root . '/vendor/bin/agent-map', $this->root . '/tools/agent-loop');
        file_put_contents($this->root . '/src/Example.php', "<?php\nclass Example { public function go(): void {} }\n");
        $this->commit('no vendor');

        self::assertSame(0, $this->runHook($old, $this->revision(), ['AGENT_LOOP_BIN' => escapeshellarg(PHP_BINARY) . ' tools/agent-loop']));
        self::assertSame(1, $this->refreshCount());
        self::assertStringStartsWith('tools/agent-loop map refresh --root=. ', (string) file_get_contents($this->logPath));

        // Its command can have a space in its path.
        mkdir($this->root . '/my tools');
        file_put_contents($this->root . '/my tools/agent-loop', "#!/bin/sh\nexec " . escapeshellarg(PHP_BINARY) . " tools/agent-loop \"$@\"\n");
        chmod($this->root . '/my tools/agent-loop', 0755);
        $spaced = $this->runHookWithOutput($old, $this->revision(), ['AGENT_LOOP_BIN' => escapeshellarg($this->root . '/my tools/agent-loop')]);
        self::assertSame([0, ''], [$spaced['exit'], $spaced['stderr']]);
        self::assertSame(2, $this->refreshCount());

        // A command that is not installed is no reason for a message after every pull.
        $quiet = $this->runHookWithOutput($old, $this->revision(), ['AGENT_LOOP_BIN' => 'agent-loop-that-nobody-has']);
        self::assertSame([0, '', ''], [$quiet['exit'], $quiet['stdout'], $quiet['stderr']]);
        self::assertSame(2, $this->refreshCount());
    }

    public function testAProjectWithItsOwnReadersIsLeftAlone(): void
    {
        $old = $this->revision();
        file_put_contents($this->root . '/.agent-loop/init.json', '{"map": {"languages": ["php", "rules"], "readers": [{"name": "rules", "files": [".rule"], "command": ["tools/rules"]}]}}');
        file_put_contents($this->root . '/src/Example.php', "<?php\nclass Example { public function go(): void {} }\n");
        $this->commit('a reader of the project');

        self::assertSame(0, $this->runHook($old, $this->revision()));
        self::assertSame(0, $this->refreshCount());

        // The word alone, and an empty list, name no reader.
        file_put_contents($this->root . '/.agent-loop/init.json', '{"map": {"languages": ["php"], "paths": ["readers"], "readers": []}}');
        self::assertSame(0, $this->runHook($old, $this->revision()));
        self::assertSame(1, $this->refreshCount());
    }

    public function testInvalidDeclaredPhpStanConfigAddsNoTrigger(): void
    {
        foreach (['missing.cfg', $this->root . '/README.md', '../README.md', 'src', ['README.md'], 7] as $index => $invalid) {
            $this->declarePhpStanConfig($invalid);
            $this->commit('declare an invalid PHPStan configuration');
            $old = $this->revision();
            file_put_contents($this->root . '/README.md', "# Docs " . $index . "\n");
            $this->commit('docs only');

            $result = $this->runHookWithOutput($old, $this->revision());

            self::assertSame(0, $result['exit'], json_encode($invalid, JSON_THROW_ON_ERROR));
            self::assertSame(0, $this->refreshCount(), json_encode($invalid, JSON_THROW_ON_ERROR));
            self::assertSame('', $result['stderr'], json_encode($invalid, JSON_THROW_ON_ERROR));
        }
    }

    public function testUnchangedCommitDoesNotRefresh(): void
    {
        $rev = $this->revision();

        self::assertSame(0, $this->runHook($rev, $rev));
        self::assertSame(0, $this->refreshCount());
    }

    public function testMissingIndexDoesNotBuildEvenWhenLockChanges(): void
    {
        $old = $this->revision();
        file_put_contents($this->root . '/composer.lock', '{"packages":[{"name":"example/dependency"}]}' . "\n");
        $this->commit('dependency update');
        unlink($this->root . '/.agent-loop/map/php-symbols.json');

        self::assertSame(0, $this->runHook($old, $this->revision()));
        self::assertSame(0, $this->refreshCount());
    }

    public function testContainerHookSkipsDockerForUnrelatedChangeButRefreshesInContainer(): void
    {
        $environment = $this->containerWithDeclaration();
        $old = $this->revision();
        file_put_contents($this->root . '/README.md', 'notes');
        $this->commit('only documentation');
        self::assertSame(0, $this->runHook($old, $this->revision(), $environment));
        self::assertFileDoesNotExist($this->logPath . '.docker');

        $old = $this->revision();
        file_put_contents($this->root . '/analysis config', 'changed');
        $this->commit('change declared configuration');
        self::assertSame(0, $this->runHook($old, $this->revision(), $environment));
        self::assertSame("compose ps\ncompose exec\n", file_get_contents($this->logPath . '.docker'));
        self::assertContains('--phpstan-config=analysis config', $this->refreshArguments());
    }

    public function testContainerReadsDeclarationWhenHostPhpCannotRun(): void
    {
        $environment = $this->containerWithDeclaration();
        $old = $this->revision();
        file_put_contents($this->root . '/analysis config', 'changed');
        $this->commit('change declared configuration');
        file_put_contents($this->root . '/fake-bin/php', "#!/bin/sh\nexit 1\n");
        chmod($this->root . '/fake-bin/php', 0o755);
        self::assertSame(0, $this->runHook($old, $this->revision(), $environment));
        self::assertSame(str_repeat("compose ps\ncompose exec\n", 2), file_get_contents($this->logPath . '.docker'));
        self::assertContains('--phpstan-config=analysis config', $this->refreshArguments());
    }

    /** @return array{PATH: string} */
    private function containerWithDeclaration(): array
    {
        $this->declarePhpStanConfig('analysis config');
        file_put_contents($this->root . '/analysis config', 'original');
        mkdir($this->root . '/fake-bin');
        file_put_contents($this->root . '/fake-bin/docker', <<<'SH'
#!/usr/bin/env bash
printf '%s\n' "$1 $2" >> "$MAP_HOOK_TEST_LOG.docker"
if [[ "$1 $2" == 'compose ps' ]]; then
    echo container
elif [[ "$1 $2" == 'compose exec' ]]; then
    # Use the fixture checkout with the real PHP CLI as the container.
    export PATH="${PATH#*:}"
    bash -c "${!#}"
fi
SH);
        chmod($this->root . '/fake-bin/docker', 0o755);
        file_put_contents($this->root . '/.githooks/lib/agent-loop-hooks.env', "AGENT_LOOP_CONTAINER_SERVICE='php'\nAGENT_LOOP_CONTAINER_WORKDIR='/container/project'\n");
        $this->commit('configure container and custom path');

        return ['PATH' => $this->root . '/fake-bin:' . getenv('PATH')];
    }

    public function testContainerRuntimeIsSelectedWhenVendorIsAbsentOnHost(): void
    {
        $old = $this->revision();
        file_put_contents($this->root . '/src/Example.php', "<?php\nclass Example { public function go(): void {} }\n");
        $this->commit('change PHP source');
        unlink($this->root . '/vendor/bin/agent-map');
        mkdir($this->root . '/fake-bin');
        file_put_contents($this->root . '/fake-bin/docker', <<<'SH'
#!/usr/bin/env bash
if [[ "$1 $2" == 'compose ps' ]]; then
    echo container
elif [[ "$1 $2" == 'compose exec' ]]; then
    printf '%s\n' "$*" >> "$MAP_HOOK_TEST_LOG"
fi
SH);
        chmod($this->root . '/fake-bin/docker', 0o755);
        file_put_contents($this->root . '/.githooks/lib/agent-loop-hooks.env', "AGENT_LOOP_CONTAINER_SERVICE='php'\nAGENT_LOOP_CONTAINER_WORKDIR='/container/project'\n");

        self::assertSame(0, $this->runHook($old, $this->revision(), ['PATH' => $this->root . '/fake-bin:' . getenv('PATH')]));
        self::assertStringContainsString('compose exec', (string) file_get_contents($this->logPath));
        self::assertStringContainsString('vendor/bin/agent-map refresh', (string) file_get_contents($this->logPath));
    }

    public function testDeclaredPhpStanConfigIsPassedAsOneArgument(): void
    {
        mkdir($this->root . '/config dir', 0o775, true);
        $configuration = 'config dir/phpstan $(touch pwned) ;x.neon';
        file_put_contents($this->root . '/' . $configuration, "parameters:\n  level: 5\n");
        $this->declarePhpStanConfig($configuration);
        $old = $this->revision();
        file_put_contents($this->root . '/src/Example.php', "<?php\nclass Example { public function configured(): void {} }\n");
        $this->commit('change PHP source');

        $result = $this->runHookWithOutput($old, $this->revision());

        self::assertSame(0, $result['exit']);
        self::assertSame(1, $this->refreshCount());
        self::assertContains('--phpstan-config=' . $configuration, $this->refreshArguments());
        self::assertFileDoesNotExist($this->root . '/pwned');
        self::assertSame('', $result['stderr']);
    }

    public function testInvalidDeclaredPhpStanConfigIsIgnored(): void
    {
        $outside = $this->root . '-outside.neon';
        file_put_contents($outside, "parameters:\n  level: 5\n");
        symlink($outside, $this->root . '/outside.neon');
        mkdir($this->root . '/config', 0o775, true);
        file_put_contents($this->root . '/config/phpstan.neon', "parameters:\n  level: 5\n");
        try {
            foreach (['', 'missing.neon', $this->root . '/config/phpstan.neon', '../outside.neon', 'config/../config/phpstan.neon',
                'config\\phpstan.neon', 'config', 'outside.neon', ['config/phpstan.neon'], 7] as $invalid) {
                $this->declarePhpStanConfig($invalid);
                $old = $this->revision();
                file_put_contents($this->root . '/src/Example.php', "<?php\nclass Example { public function v" . bin2hex(random_bytes(3)) . "(): void {} }\n");
                $this->commit('change PHP source');

                self::assertSame(0, $this->runHook($old, $this->revision()));
                foreach ($this->refreshArguments() as $argument) {
                    self::assertStringStartsNotWith('--phpstan-config', $argument, json_encode($invalid, JSON_THROW_ON_ERROR));
                }
            }
        } finally {
            unlink($outside);
        }
    }

    public function testRefusedRefreshIsReportedAsAWarningAndStillExitsZero(): void
    {
        $refusal = "Cannot refresh .agent-loop/map/php-symbols.json without --phpstan-config: the map was built with the PHPStan configuration config/custom.neon.\n"
            . "  agent-map refresh --root=. --index=.agent-loop/map/php-symbols.json --backend=phpstan --phpstan-config=config/custom.neon\n";
        $before = (string) file_get_contents($this->root . '/.agent-loop/map/php-symbols.json');
        $old = $this->revision();
        file_put_contents($this->root . '/src/Example.php', "<?php\nclass Example { public function refused(): void {} }\n");
        $this->commit('change PHP source');

        $result = $this->runHookWithOutput($old, $this->revision(), [
            'MAP_HOOK_TEST_STDERR' => $refusal,
            'MAP_HOOK_TEST_EXIT' => '1',
        ]);

        self::assertSame(0, $result['exit']);
        self::assertSame(1, $this->refreshCount());
        self::assertSame(
            "agent-loop: agent-map refresh did not complete (exit 1); the Git operation continues. agent-map reported:\n" . $refusal,
            $result['stderr'],
        );
        self::assertSame('', $result['stdout']);
        self::assertSame($before, file_get_contents($this->root . '/.agent-loop/map/php-symbols.json'));
    }

    public function testAFailureAfterTheMapWasWrittenIsNotReportedAsAnUnchangedMap(): void
    {
        // agent-map `refresh --with-search` writes the refreshed map, then exits 1 when only the
        // search refresh fails: the hook must not claim that the map was left unchanged.
        $old = $this->revision();
        file_put_contents($this->root . '/src/Example.php', "<?php\nclass Example { public function searched(): void {} }\n");
        $this->commit('change PHP source');

        $result = $this->runHookWithOutput($old, $this->revision(), [
            'MAP_HOOK_TEST_STDOUT' => "Refreshed 1 changed and dropped 0 removed file(s)\n",
            'MAP_HOOK_TEST_STDERR' => "[FAIL] search index stale\n",
            'MAP_HOOK_TEST_EXIT' => '1',
        ]);

        self::assertSame(0, $result['exit']);
        self::assertSame("Refreshed 1 changed and dropped 0 removed file(s)\n", $result['stdout']);
        self::assertSame(
            "agent-loop: agent-map refresh did not complete (exit 1); the Git operation continues. agent-map reported:\n[FAIL] search index stale\n",
            $result['stderr'],
        );
        self::assertStringNotContainsString('unchanged', $result['stderr']);
    }

    public function testSuccessfulRefreshOutputIsPassedThroughUnchanged(): void
    {
        $old = $this->revision();
        file_put_contents($this->root . '/src/Example.php', "<?php\nclass Example { public function quiet(): void {} }\n");
        $this->commit('change PHP source');

        $result = $this->runHookWithOutput($old, $this->revision(), [
            'MAP_HOOK_TEST_STDOUT' => "Refreshed 1 changed and dropped 0 removed file(s)\n",
            'MAP_HOOK_TEST_STDERR' => "a note on stderr\n",
        ]);

        self::assertSame(0, $result['exit']);
        self::assertSame("Refreshed 1 changed and dropped 0 removed file(s)\n", $result['stdout']);
        self::assertSame("a note on stderr\n", $result['stderr']);
        self::assertSame([
            'refresh',
            '--root=.',
            '--index=.agent-loop/map/php-symbols.json',
            '--database=.agent-loop/map/search.sqlite',
            '--backend=existing',
            '--phpstan-memory-limit=3G',
            '--if-exists',
            '--with-search',
        ], $this->refreshArguments(), 'without map.phpstan_config the refresh keeps its arguments');
    }

    public function testOptOutSkipsLockOnlyRefresh(): void
    {
        $old = $this->revision();
        file_put_contents($this->root . '/composer.lock', '{"packages":[{"name":"example/dependency"}]}' . "\n");
        $this->commit('dependency update');

        self::assertSame(0, $this->runHook($old, $this->revision(), ['AGENT_LOOP_SKIP_MAP_REFRESH' => '1']));
        self::assertSame(0, $this->refreshCount());
    }

    private function revision(): string
    {
        $revision = trim($this->command(['git', 'rev-parse', 'HEAD'])['stdout']);
        self::assertMatchesRegularExpression('/^[a-f0-9]{40}$/', $revision);

        return $revision;
    }

    private function commit(string $message): void
    {
        $this->command(['git', 'add', '-A']);
        $this->command([
            'git',
            '-c',
            'user.name=AgentMapHookTest',
            '-c',
            'user.email=agent-map-hook-test@example.invalid',
            'commit',
            '--quiet',
            '-m',
            $message,
        ]);
    }

    /** @param array<string, string> $environment */
    private function runHook(string $old, string $new, array $environment = []): int
    {
        $result = $this->command(
            ['bash', $this->root . '/.githooks/agent-map-refresh.sh', $old, $new],
            $environment,
        );

        return $result['exit'];
    }

    /** @param string|int|list<string> $configuration */
    private function declarePhpStanConfig(string|int|array $configuration): void
    {
        file_put_contents(
            $this->root . '/.agent-loop/init.json',
            json_encode(['map' => ['phpstan_config' => $configuration]], JSON_THROW_ON_ERROR),
        );
    }

    /**
     * Run the hook's own two PHP readers of map.phpstan_config in the fixture, as the hook defines them.
     *
     * @return array{strict: string, trigger: list<string>}
     */
    private function declaredConfigReaders(): array
    {
        $script = 'eval "$(sed -n \'/^declared_config_syntax=/,/^printf -v q_read_trigger_paths/p\' .githooks/agent-map-refresh.sh)"' . "\n"
            . '[ -n "${read_phpstan_config:-}" ] && [ -n "${read_trigger_paths:-}" ] || { echo "hook readers not found" >&2; exit 1; }' . "\n"
            . 'printf "strict:%s\n" "$(php -r "$read_phpstan_config")"' . "\n"
            . 'php -r "$read_trigger_paths"' . "\n";
        $output = $this->command(['bash', '-c', $script])['stdout'];

        $strict = null;
        $trigger = [];
        foreach (explode("\n", $output) as $line) {
            if (str_starts_with($line, 'strict:')) {
                $strict = substr($line, strlen('strict:'));
            } elseif (str_starts_with($line, 'agent-loop-declared-config:')) {
                $trigger[] = substr($line, strlen('agent-loop-declared-config:'));
            }
        }
        self::assertIsString($strict, $output);

        return ['strict' => $strict, 'trigger' => $trigger];
    }

    /** @return list<string> the arguments of the last agent-map call */
    private function refreshArguments(): array
    {
        $json = file_get_contents($this->logPath . '.json');
        self::assertIsString($json);
        $arguments = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($arguments);
        $strings = array_values(array_filter($arguments, is_string(...)));
        self::assertCount(count($arguments), $strings);

        return $strings;
    }

    /**
     * @param array<string, string> $environment
     * @return array{exit: int, stdout: string, stderr: string}
     */
    private function runHookWithOutput(string $old, string $new, array $environment = []): array
    {
        return $this->command(['bash', $this->root . '/.githooks/agent-map-refresh.sh', $old, $new], $environment);
    }

    private function refreshCount(): int
    {
        if (!is_file($this->logPath)) {
            return 0;
        }

        $lines = file($this->logPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        self::assertIsArray($lines);
        foreach ($lines as $line) {
            self::assertStringContainsString(' refresh ', $line);
            self::assertStringContainsString('--index=.agent-loop/map/php-symbols.json', $line);
            self::assertStringContainsString('--if-exists', $line);
            self::assertStringContainsString('--with-search', $line);
            self::assertStringContainsString('--backend=existing', $line);
        }

        return count($lines);
    }

    /**
     * @param list<string> $argv
     * @param array<string, string> $environment
     * @return array{exit: int, stdout: string, stderr: string}
     */
    private function command(array $argv, array $environment = []): array
    {
        $env = getenv();
        $env['MAP_HOOK_TEST_LOG'] = $this->logPath;
        $env['AGENT_LOOP_CONTAINER_WORKDIR'] = '';
        $env['AGENT_LOOP_CONTAINER_IMAGE'] = '';
        $env['AGENT_LOOP_CONTAINER_SERVICE'] = '';
        $env['AGENT_LOOP_SKIP_MAP_REFRESH'] = '0';
        $env['MAP_HOOK_TEST_STDOUT'] = '';
        $env['MAP_HOOK_TEST_STDERR'] = '';
        $env['MAP_HOOK_TEST_EXIT'] = '0';
        foreach ($environment as $key => $value) {
            $env[$key] = $value;
        }

        $process = proc_open(
            $argv,
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $this->root,
            $env,
        );
        if (!is_resource($process)) {
            throw new RuntimeException('Unable to launch Git hook test command.');
        }

        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[2]);
        $exitCode = proc_close($process);
        self::assertSame(0, $exitCode, (string) $stderr . "\n" . (string) $stdout);

        return ['exit' => $exitCode, 'stdout' => (string) $stdout, 'stderr' => (string) $stderr];
    }
}
