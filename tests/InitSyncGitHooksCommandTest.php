<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use voku\AgentLoop\Init\InitSyncGitHooksCommand;

/**
 * @internal
 */
final class InitSyncGitHooksCommandTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/agent-loop-githooks-' . bin2hex(random_bytes(6));
        mkdir($this->root, 0o775, true);
        exec('git -C ' . escapeshellarg($this->root) . ' init --quiet 2>/dev/null');
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->root);
    }

    public function testInstallsHooksAndPointsGitAtThem(): void
    {
        file_put_contents($this->root . '/.gitmessage', "type: subject\n");

        $result = $this->runGitHooksSync(['--commit-template=.gitmessage', '--container-service=php', '--container-image=demo-php', '--container-workdir=/var/www/html', '--container-user=www-data']);

        self::assertSame(0, $result['exit'], $result['output']);
        self::assertFileExists($this->root . '/.githooks/post-merge');
        self::assertFileExists($this->root . '/.githooks/post-checkout');
        self::assertFileExists($this->root . '/.githooks/agent-map-refresh.sh');
        self::assertFileExists($this->root . '/.githooks/lib/agent-loop-hooks.sh');
        self::assertTrue(is_executable($this->root . '/.githooks/post-merge'));

        $environment = (string) file_get_contents($this->root . '/.githooks/lib/agent-loop-hooks.env');
        self::assertStringContainsString("AGENT_LOOP_CONTAINER_IMAGE='demo-php'", $environment);
        self::assertStringContainsString("AGENT_LOOP_CONTAINER_WORKDIR='/var/www/html'", $environment);
        self::assertStringNotContainsString('AGENT_LOOP_MAP_INDEX', $environment);

        self::assertSame('.githooks', $this->gitConfig('core.hooksPath'));
        self::assertSame('.gitmessage', $this->gitConfig('commit.template'));
    }

    public function testDeclaredRuntimeContainerIsUsedWithoutFlags(): void
    {
        $this->declareRuntimeContainer(['service' => 'php', 'image' => 'demo-php', 'workdir' => '/var/www/html', 'user' => 'www-data']);

        self::assertSame(0, $this->runGitHooksSync([])['exit']);

        $environment = $this->environment();
        self::assertStringContainsString("AGENT_LOOP_CONTAINER_SERVICE='php'", $environment);
        self::assertStringContainsString("AGENT_LOOP_CONTAINER_IMAGE='demo-php'", $environment);
        self::assertStringContainsString("AGENT_LOOP_CONTAINER_WORKDIR='/var/www/html'", $environment);
        self::assertStringContainsString("AGENT_LOOP_CONTAINER_USER='www-data'", $environment);
    }

    public function testDeclaredCustomMapRootFlowsIntoHookEnvironment(): void
    {
        mkdir($this->root . '/.agent-loop', 0o775, true);
        file_put_contents(
            $this->root . '/.agent-loop/init.json',
            json_encode(['paths' => ['map_root' => 'var/map']], JSON_THROW_ON_ERROR),
        );

        self::assertSame(0, $this->runGitHooksSync([])['exit']);

        $environment = $this->environment();
        self::assertStringContainsString("AGENT_LOOP_MAP_INDEX='var/map/php-symbols.json'", $environment);
        self::assertStringContainsString("AGENT_LOOP_MAP_SEARCH_DATABASE='var/map/search.sqlite'", $environment);
    }

    public function testStateRootAndAbsoluteMapRootUseProjectLayout(): void
    {
        mkdir($this->root . '/.agent-loop', 0o775, true);
        file_put_contents($this->root . '/.agent-loop/init.json', json_encode(['paths' => ['state_root' => 'var/state']], JSON_THROW_ON_ERROR));
        self::assertSame(0, $this->runGitHooksSync([])['exit']);
        self::assertStringContainsString("AGENT_LOOP_MAP_INDEX='var/state/map/php-symbols.json'", $this->environment());

        file_put_contents($this->root . '/.agent-loop/init.json', json_encode(['paths' => ['map_root' => $this->root . '/var/other']], JSON_THROW_ON_ERROR));
        self::assertSame(0, $this->runGitHooksSync([])['exit']);
        self::assertStringContainsString("AGENT_LOOP_MAP_INDEX='var/other/php-symbols.json'", $this->environment());
        self::assertStringContainsString("AGENT_LOOP_MAP_SEARCH_DATABASE='var/other/search.sqlite'", $this->environment());
    }

    public function testResyncPreservesExplicitMapPathsWithConfiguredMapRoot(): void
    {
        mkdir($this->root . '/.agent-loop', 0o775, true);
        file_put_contents($this->root . '/.agent-loop/init.json', json_encode(['paths' => ['map_root' => 'var/map']], JSON_THROW_ON_ERROR));
        self::assertSame(0, $this->runGitHooksSync(['--map-index=custom/index.json', '--map-search-database=custom/search.sqlite'])['exit']);
        self::assertSame(0, $this->runGitHooksSync([])['exit']);
        self::assertStringContainsString("AGENT_LOOP_MAP_INDEX='custom/index.json'", $this->environment());
        self::assertStringContainsString("AGENT_LOOP_MAP_SEARCH_DATABASE='custom/search.sqlite'", $this->environment());
    }

    public function testExplicitFlagOverridesTheDeclaredRuntime(): void
    {
        $this->declareRuntimeContainer(['service' => 'php', 'user' => 'www-data']);

        self::assertSame(0, $this->runGitHooksSync(['--container-user=root'])['exit']);

        $environment = $this->environment();
        self::assertStringContainsString("AGENT_LOOP_CONTAINER_SERVICE='php'", $environment);
        self::assertStringContainsString("AGENT_LOOP_CONTAINER_USER='root'", $environment);
    }

    public function testResyncWithoutFlagsKeepsThePreviouslyGeneratedRuntime(): void
    {
        // install-assets re-syncs hooks without any runtime flag. That used to
        // rewrite the environment from nothing and silently move a container-bound
        // project's pre-commit checks onto the host.
        self::assertSame(0, $this->runGitHooksSync(['--container-service=php', "--container-workdir=/var/www/it's", '--map-index=.agent-loop/map/index.json'])['exit']);

        self::assertSame(0, $this->runGitHooksSync([])['exit']);

        $environment = $this->environment();
        self::assertStringContainsString("AGENT_LOOP_CONTAINER_SERVICE='php'", $environment);
        self::assertStringContainsString("AGENT_LOOP_CONTAINER_WORKDIR='/var/www/it'\\''s'", $environment);
        self::assertStringContainsString("AGENT_LOOP_MAP_INDEX='.agent-loop/map/index.json'", $environment);
    }

    public function testInstalledHooksPassShellSyntaxCheck(): void
    {
        self::assertSame(0, $this->runGitHooksSync([])['exit']);

        foreach (['post-merge', 'post-checkout', 'post-commit', 'pre-commit', 'commit-msg', 'agent-map-refresh.sh', 'lib/agent-loop-hooks.sh'] as $hook) {
            exec('bash -n ' . escapeshellarg($this->root . '/.githooks/' . $hook) . ' 2>&1', $output, $exitCode);
            self::assertSame(0, $exitCode, $hook . ': ' . implode("\n", $output));
        }
    }

    public function testHostOwnedHooksInTheSameDirectoryAreLeftAlone(): void
    {
        mkdir($this->root . '/.githooks', 0o775, true);
        file_put_contents($this->root . '/.githooks/prepare-commit-msg', "#!/usr/bin/env bash\necho project specific\n");

        self::assertSame(0, $this->runGitHooksSync([])['exit']);

        self::assertStringContainsString('project specific', (string) file_get_contents($this->root . '/.githooks/prepare-commit-msg'));

        $manifest = json_decode((string) file_get_contents($this->root . '/.githooks/.agent-loop-manifest.json'), true);
        self::assertSame('githooks', $manifest['kind']);
        self::assertNotContains('prepare-commit-msg', $manifest['entries']);
        self::assertContains('pre-commit', $manifest['entries']);
        self::assertContains('commit-msg', $manifest['entries']);
    }

    public function testUnmanagedHookIsRefusedUntilForced(): void
    {
        mkdir($this->root . '/.githooks', 0o775, true);
        file_put_contents($this->root . '/.githooks/post-merge', "#!/usr/bin/env bash\necho hand-written\n");

        $blocked = $this->runGitHooksSync([]);
        self::assertSame(1, $blocked['exit']);
        self::assertStringContainsString('unmanaged target already exists', $blocked['output']);
        self::assertStringContainsString('hand-written', (string) file_get_contents($this->root . '/.githooks/post-merge'));

        $forced = $this->runGitHooksSync(['--force']);
        self::assertSame(0, $forced['exit'], $forced['output']);
        self::assertStringNotContainsString('hand-written', (string) file_get_contents($this->root . '/.githooks/post-merge'));
    }

    public function testUpgradeKeepsAProjectsOwnPostCommitHookUntilForced(): void
    {
        // An install from before post-commit was managed: a manifest exists, the hook is the project's own.
        self::assertSame(0, $this->runGitHooksSync([])['exit']);
        unlink($this->root . '/.githooks/post-commit');
        $manifestPath = $this->root . '/.githooks/.agent-loop-manifest.json';
        $manifest = json_decode((string) file_get_contents($manifestPath), true, 512, JSON_THROW_ON_ERROR);
        $manifest['entries'] = array_values(array_diff($manifest['entries'], ['post-commit']));
        file_put_contents($manifestPath, json_encode($manifest, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
        file_put_contents($this->root . '/.githooks/post-commit', "#!/usr/bin/env bash\necho hand-written\n");

        foreach ([1, 2] as $run) {
            $kept = $this->runGitHooksSync([]);
            self::assertSame(0, $kept['exit'], 'run ' . $run . ': ' . $kept['output']);
            self::assertStringContainsString('kept the unmanaged', $kept['output']);
            self::assertStringContainsString('hand-written', (string) file_get_contents($this->root . '/.githooks/post-commit'), 'a later sync must not replace it either');
        }

        // --adopt-existing must not make it managed, or the next sync would replace it.
        $adopt = $this->runGitHooksSync(['--adopt-existing']);
        self::assertSame(0, $adopt['exit'], $adopt['output']);
        $afterAdopt = $this->runGitHooksSync([]);
        self::assertSame(0, $afterAdopt['exit'], $afterAdopt['output']);
        self::assertStringContainsString('hand-written', (string) file_get_contents($this->root . '/.githooks/post-commit'));
        $manifest = json_decode((string) file_get_contents($manifestPath), true, 512, JSON_THROW_ON_ERROR);
        self::assertNotContains('post-commit', $manifest['entries']);

        $forced = $this->runGitHooksSync(['--force']);
        self::assertSame(0, $forced['exit'], $forced['output']);
        self::assertStringNotContainsString('hand-written', (string) file_get_contents($this->root . '/.githooks/post-commit'));
        self::assertTrue(is_executable($this->root . '/.githooks/post-commit'));
    }

    public function testDeletingAKeptPostCommitLetsSyncInstallTheManagedHook(): void
    {
        self::assertSame(0, $this->runGitHooksSync([])['exit']);
        $manifestPath = $this->root . '/.githooks/.agent-loop-manifest.json';
        $manifest = json_decode((string) file_get_contents($manifestPath), true, 512, JSON_THROW_ON_ERROR);
        $manifest['entries'] = array_values(array_diff($manifest['entries'], ['post-commit']));
        file_put_contents($manifestPath, json_encode($manifest, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
        file_put_contents($this->root . '/.githooks/post-commit', "#!/usr/bin/env bash\necho hand-written\n");
        $kept = $this->runGitHooksSync([]);
        self::assertStringContainsString('kept the unmanaged', $kept['output']);

        unlink($this->root . '/.githooks/post-commit');
        $installed = $this->runGitHooksSync([]);

        self::assertSame(0, $installed['exit'], $installed['output']);
        self::assertStringNotContainsString('kept the unmanaged', $installed['output']);
        self::assertSame(
            (string) file_get_contents(\voku\AgentLoop\PackageResources::gitHooksRoot() . '/post-commit'),
            (string) file_get_contents($this->root . '/.githooks/post-commit'),
        );
        $after = json_decode((string) file_get_contents($manifestPath), true, 512, JSON_THROW_ON_ERROR);
        self::assertContains('post-commit', $after['entries']);
    }

    public function testHookEnvironmentPinsTheCliPathThatExistsInThisRepository(): void
    {
        file_put_contents(
            $this->root . '/composer.json',
            json_encode(['name' => 'voku/agent-loop'], \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES),
        );

        self::assertSame(0, $this->runGitHooksSync([])['exit']);

        $environment = (string) file_get_contents($this->root . '/.githooks/lib/agent-loop-hooks.env');
        self::assertStringContainsString("AGENT_LOOP_BIN='bin/agent-loop'", $environment);
    }

    public function testAdoptedHookKeepsItsContentButBecomesExecutable(): void
    {
        mkdir($this->root . '/.githooks', 0o775, true);
        file_put_contents($this->root . '/.githooks/pre-commit', "#!/usr/bin/env bash\necho hand-written\n");
        chmod($this->root . '/.githooks/pre-commit', 0o644);

        $result = $this->runGitHooksSync(['--adopt-existing']);

        self::assertSame(0, $result['exit'], $result['output']);
        self::assertStringContainsString('execute bit added so Git can run it', $result['output']);
        self::assertStringContainsString('hand-written', (string) file_get_contents($this->root . '/.githooks/pre-commit'));
        self::assertTrue(is_executable($this->root . '/.githooks/pre-commit'));
    }

    public function testMissingCommitTemplateFailsBeforeGitIsTouched(): void
    {
        $result = $this->runGitHooksSync(['--commit-template=.gitmessage']);

        self::assertSame(1, $result['exit']);
        self::assertStringContainsString('commit template not found', $result['output']);
        self::assertSame('', $this->gitConfig('commit.template'));
    }

    public function testDryRunWritesNothing(): void
    {
        $result = $this->runGitHooksSync(['--dry-run']);

        self::assertSame(0, $result['exit'], $result['output']);
        self::assertStringContainsString('[DRY-RUN] sync githooks: install post-merge', $result['output']);
        self::assertFileDoesNotExist($this->root . '/.githooks/post-merge');
        self::assertSame('', $this->gitConfig('core.hooksPath'));
    }

    public function testSkipGitConfigLeavesRepositoryConfigurationUntouched(): void
    {
        $result = $this->runGitHooksSync(['--skip-git-config']);

        self::assertSame(0, $result['exit'], $result['output']);
        self::assertFileExists($this->root . '/.githooks/post-merge');
        self::assertSame('', $this->gitConfig('core.hooksPath'));
    }

    public function testRefusesToRepointAHooksPathThatRunsOtherHooksBeforeWritingAnything(): void
    {
        exec('git -C ' . escapeshellarg($this->root) . ' config core.hooksPath .husky');
        mkdir($this->root . '/.husky', 0o775, true);
        file_put_contents($this->root . '/.husky/pre-commit', "#!/bin/sh\necho husky\n");
        chmod($this->root . '/.husky/pre-commit', 0o755);

        $result = $this->runGitHooksSync([]);

        self::assertSame(1, $result['exit'], $result['output']);
        self::assertStringContainsString('core.hooksPath=.husky runs other executable hooks', $result['output']);
        self::assertSame('.husky', $this->gitConfig('core.hooksPath'));
        self::assertDirectoryDoesNotExist($this->root . '/.githooks');

        // Keeping the other hooks and writing inert files stays possible.
        $kept = $this->runGitHooksSync(['--skip-git-config']);
        self::assertSame(0, $kept['exit'], $kept['output']);
        self::assertSame('.husky', $this->gitConfig('core.hooksPath'));
    }

    public function testExpandsAHomeRelativeHooksPathBeforeDecidingWhoseHooksRun(): void
    {
        $home = $this->root . '/home';
        mkdir($home . '/hooks', 0o775, true);
        file_put_contents($home . '/hooks/pre-commit', "#!/bin/sh\nexit 0\n");
        chmod($home . '/hooks/pre-commit', 0o755);
        $previous = getenv('HOME');
        putenv('HOME=' . $home);
        try {
            exec('git -C ' . escapeshellarg($this->root) . ' config core.hooksPath "~/hooks"');
            $result = $this->runGitHooksSync([]);
        } finally {
            putenv($previous === false ? 'HOME' : 'HOME=' . $previous);
        }

        self::assertSame(1, $result['exit'], $result['output']);
        self::assertSame('~/hooks', $this->gitConfig('core.hooksPath'));
    }

    public function testOlderAgentLoopHookDirectoryMigratesOnlyWithoutForeignHooks(): void
    {
        // An older agent-loop hook directory, active via core.hooksPath.
        self::assertSame(0, $this->runGitHooksSync(['--hooks-dir=old-hooks'])['exit']);
        self::assertSame(0, $this->runGitHooksSync([])['exit'], 'package-owned hooks alone migrate');
        self::assertSame('.githooks', $this->gitConfig('core.hooksPath'));

        // The same older directory plus a project hook the package does not own.
        exec('git -C ' . escapeshellarg($this->root) . ' config core.hooksPath old-hooks');
        file_put_contents($this->root . '/old-hooks/pre-push', "#!/bin/sh\nexit 0\n");
        chmod($this->root . '/old-hooks/pre-push', 0o755);

        $result = $this->runGitHooksSync(['--hooks-dir=custom-hooks']);

        self::assertSame(1, $result['exit'], $result['output']);
        self::assertSame('old-hooks', $this->gitConfig('core.hooksPath'));
        self::assertStringContainsString('git config core.hooksPath custom-hooks', $result['output']);
        self::assertStringContainsString('setup sync-githooks --hooks-dir=custom-hooks', $result['output']);
    }

    public function testRepointsAHooksPathThatRunsNothing(): void
    {
        // A missing directory runs no hooks, so pointing Git at agent-loop's hooks disables nothing.
        exec('git -C ' . escapeshellarg($this->root) . ' config core.hooksPath gone-hooks');

        $result = $this->runGitHooksSync([]);

        self::assertSame(0, $result['exit'], $result['output']);
        self::assertSame('.githooks', $this->gitConfig('core.hooksPath'));
    }

    public function testSaysWhenTheWrittenHooksAreAlreadyLive(): void
    {
        self::assertSame(0, $this->runGitHooksSync([])['exit']);

        foreach ([[], ['--skip-git-config']] as $tokens) {
            $result = $this->runGitHooksSync($tokens);
            self::assertSame(0, $result['exit'], $result['output']);
            self::assertStringContainsString('core.hooksPath already points to .githooks, so these files are the hooks Git runs', $result['output']);
        }
    }

    public function testCustomHooksDirectoryIsUsedForFilesAndGitConfig(): void
    {
        $result = $this->runGitHooksSync(['--hooks-dir=tools/githooks']);

        self::assertSame(0, $result['exit'], $result['output']);
        self::assertFileExists($this->root . '/tools/githooks/post-merge');
        self::assertSame('tools/githooks', $this->gitConfig('core.hooksPath'));
    }

    public function testHooksDirectoryOutsideTheRepositoryIsRejected(): void
    {
        // The rejection is an argument error, so it goes to STDERR like every other
        // argument error in this CLI; what matters here is that nothing was written.
        $result = $this->runGitHooksSync(['--hooks-dir=../elsewhere']);

        self::assertSame(1, $result['exit']);
        self::assertDirectoryDoesNotExist(dirname($this->root) . '/elsewhere');
        self::assertSame('', $this->gitConfig('core.hooksPath'));
    }

    public function testRefusesToWriteThroughASymlinkedHookTarget(): void
    {
        mkdir($this->root . '/.githooks', 0o775, true);
        $escape = sys_get_temp_dir() . '/agent-loop-githooks-escape-' . bin2hex(random_bytes(6));
        symlink($escape, $this->root . '/.githooks/post-merge');

        try {
            $this->expectException(InvalidArgumentException::class);
            $this->expectExceptionMessage('Refusing to write through a symlink');

            ob_start();
            try {
                (new InitSyncGitHooksCommand($this->root))->run([]);
            } finally {
                ob_end_clean();
            }
        } finally {
            self::assertFileDoesNotExist($escape);
            @unlink($this->root . '/.githooks/post-merge');
        }
    }

    /**
     * @param list<string> $tokens
     * @return array{exit: int, output: string}
     */
    private function runGitHooksSync(array $tokens): array
    {
        ob_start();
        $exit = (new InitSyncGitHooksCommand($this->root))->run($tokens);
        $output = (string) ob_get_clean();

        return ['exit' => $exit, 'output' => $output];
    }

    /** @param array<string, string> $container */
    private function declareRuntimeContainer(array $container): void
    {
        mkdir($this->root . '/.agent-loop', 0o775, true);
        file_put_contents(
            $this->root . '/.agent-loop/init.json',
            json_encode(['runtime' => ['container' => $container]], JSON_THROW_ON_ERROR),
        );
    }

    private function environment(): string
    {
        return (string) file_get_contents($this->root . '/.githooks/lib/agent-loop-hooks.env');
    }

    private function gitConfig(string $key): string
    {
        $output = [];
        exec('git -C ' . escapeshellarg($this->root) . ' config --get ' . escapeshellarg($key) . ' 2>/dev/null', $output);

        return trim(implode('', $output));
    }

    private function removeDirectory(string $path): void
    {
        if (!is_dir($path)) {
            return;
        }

        foreach ((array) scandir($path) as $entry) {
            if ($entry === '.' || $entry === '..' || !is_string($entry)) {
                continue;
            }

            $child = $path . '/' . $entry;
            if (is_dir($child)) {
                $this->removeDirectory($child);

                continue;
            }

            unlink($child);
        }

        rmdir($path);
    }
}
