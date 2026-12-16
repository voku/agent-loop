<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use JsonException;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use voku\AgentLoop\Dogfood\ProcessRunner;
use voku\AgentLoop\Init\HostRuntimeProbe;
use voku\AgentLoop\Init\InitHostStatusCommand;
use voku\AgentLoop\Init\InitInstallAssetsCommand;
use voku\AgentLoop\Init\InitScaffoldCommand;
use voku\AgentLoop\Init\InitSyncPolicyCommand;

final class RepositorySetupFirstUseTest extends TestCase
{
    private string $base;

    private string $binRoot;

    private string $root;

    private ProcessRunner $git;

    protected function setUp(): void
    {
        $this->base = sys_get_temp_dir() . '/agent-loop-first-use-' . bin2hex(random_bytes(6));
        $this->binRoot = $this->base . '/bin';
        if (!mkdir($this->binRoot, 0o775, true) && !is_dir($this->binRoot)) {
            throw new RuntimeException('Unable to create first-use fixture root.');
        }
        $executable = $this->binRoot . DIRECTORY_SEPARATOR . (DIRECTORY_SEPARATOR === '\\' ? 'opencode.EXE' : 'opencode');
        file_put_contents($executable, "#!/bin/sh\nexit 0\n");
        if (DIRECTORY_SEPARATOR === '/') {
            chmod($executable, 0o755);
        }
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->base);
    }

    public function testANeverScaffoldedRepositoryGetsScaffoldWithThePrefixOfItsComposerName(): void
    {
        $this->convergedRepository('checkout', ['composer.json' => '{"name": "acme/php-shop"}' . "\n"]);

        $status = $this->hostStatus();

        self::assertSame('command', $status['next_action_kind']);
        self::assertSame('vendor/bin/agent-loop setup scaffold --prefix=PHPSHOP --agent=opencode', $status['next_action']);
    }

    public function testWithoutAComposerNameThePrefixComesFromTheDirectoryName(): void
    {
        $this->convergedRepository('my-shop', ['composer.json' => "{}\n"]);

        $status = $this->hostStatus();

        self::assertSame('command', $status['next_action_kind']);
        self::assertSame('vendor/bin/agent-loop setup scaffold --prefix=MYSHOP --agent=opencode', $status['next_action']);
    }

    public function testWithoutAValidPrefixTheDeveloperIsAskedOnce(): void
    {
        $this->convergedRepository('2024', ['composer.json' => '{"name": "acme/42"}' . "\n"]);

        $status = $this->hostStatus();

        self::assertSame('decision_required', $status['next_action_kind']);
        self::assertSame(
            'Ask the developer once for a board prefix (uppercase letters and digits, starting with a letter), then run '
            . 'vendor/bin/agent-loop setup scaffold --prefix=<PREFIX> --agent=opencode.',
            $status['next_action'],
        );
    }

    public function testTheUncommittedSetupIsCommittedOnlyWithTheDevelopersAuthorization(): void
    {
        $this->convergedRepository('checkout', ['.gitignore' => "*.log\n"]);
        $scaffold = $this->capture(fn (): int => (new InitScaffoldCommand($this->root))->run(['--prefix=SHOP', '--agent=opencode']));
        self::assertSame(0, $scaffold['exit'], $scaffold['output']);
        // An ignored file is not a change the commit has to account for.
        file_put_contents($this->root . '/debug.log', "noise\n");

        $setupOnly = $this->hostStatus();

        self::assertSame('host_work', $setupOnly['next_action_kind']);
        $action = (string) $setupOnly['next_action'];
        self::assertStringStartsWith('Commit the Agent Loop setup so a Contract\'s base commit contains it: commit only .agent-loop, AGENTS.md, ', $action);
        self::assertStringContainsString('only if the developer already authorized commits; otherwise ask the developer once whether you may.', $action);
        self::assertStringContainsString('A setup default never authorizes a commit.', $action);
        self::assertStringContainsString('In the same question, ask how agents may commit in this project from now on (git_actions.commit: permitted = commit finished work without asking, ask = ask each time, denied = never) and store the answer in .agent-loop/init.json before the setup commit.', $action);
        self::assertStringNotContainsString('debug.log', $action);

        file_put_contents($this->root . '/notes.txt', "mine\n");
        $mixed = $this->hostStatus();

        self::assertSame('decision_required', $mixed['next_action_kind']);
        $question = (string) $mixed['next_action'];
        self::assertStringStartsWith('Ask the developer once how to commit the Agent Loop setup: .agent-loop, AGENTS.md, ', $question);
        self::assertStringContainsString('are uncommitted together with other changes (notes.txt).', $question);
        self::assertStringContainsString('a setup default never authorizes a commit.', $question);
        self::assertStringContainsString('In the same question, ask how agents may commit in this project from now on (git_actions.commit:', $question);

        unlink($this->root . '/notes.txt');
        $this->git->mustRun(['git', 'add', '--all']);
        $this->git->mustRun(['git', 'commit', '--quiet', '-m', 'Add the Agent Loop setup']);

        $committed = $this->hostStatus();

        self::assertSame('none', $committed['next_action_kind']);
        self::assertNull($committed['next_action']);
    }

    public function testAStoredCommitPolicyIsNotAskedAgain(): void
    {
        $this->convergedRepository('checkout', []);
        $scaffold = $this->capture(fn (): int => (new InitScaffoldCommand($this->root))->run(['--prefix=SHOP', '--agent=opencode']));
        self::assertSame(0, $scaffold['exit'], $scaffold['output']);
        $configPath = $this->root . '/.agent-loop/init.json';
        $config = json_decode((string) file_get_contents($configPath), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($config);
        $config['git_actions'] = ['commit' => 'ask'];
        file_put_contents($configPath, json_encode($config, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT) . "\n");

        $setupOnly = $this->hostStatus();
        self::assertSame('host_work', $setupOnly['next_action_kind']);
        self::assertStringContainsString('A setup default never authorizes a commit.', (string) $setupOnly['next_action']);
        self::assertStringNotContainsString('ask how agents may commit', (string) $setupOnly['next_action']);

        file_put_contents($this->root . '/notes.txt', "mine\n");
        $mixed = $this->hostStatus();
        self::assertSame('decision_required', $mixed['next_action_kind']);
        self::assertStringEndsWith('a setup default never authorizes a commit.', (string) $mixed['next_action']);
    }

    public function testTheCursorAuthorityHookScriptBelongsToTheSetup(): void
    {
        $this->convergedRepository('checkout', [], '', 'cursor');
        $scaffold = $this->capture(fn (): int => (new InitScaffoldCommand($this->root))->run(['--prefix=SHOP', '--agent=cursor']));
        self::assertSame(0, $scaffold['exit'], $scaffold['output']);

        $status = $this->hostStatus('cursor');

        self::assertSame('host_work', $status['next_action_kind']);
        self::assertStringContainsString('.cursor/hooks.json, .cursor/hooks/authority_policy.php', (string) $status['next_action']);
    }

    public function testAProjectInARepositorySubdirectoryComparesProjectPaths(): void
    {
        $this->convergedRepository('checkout', ['composer.json' => '{"name": "acme/php-shop"}' . "\n"], 'app');
        $scaffold = $this->capture(fn (): int => (new InitScaffoldCommand($this->root))->run(['--prefix=SHOP', '--agent=opencode']));
        self::assertSame(0, $scaffold['exit'], $scaffold['output']);

        $setupOnly = $this->hostStatus();

        self::assertSame('host_work', $setupOnly['next_action_kind']);
        self::assertStringContainsString('commit only .agent-loop, AGENTS.md, ', (string) $setupOnly['next_action']);

        $this->git->mustRun(['git', 'add', '--all']);
        $this->git->mustRun(['git', 'commit', '--quiet', '-m', 'Add the Agent Loop setup']);
        // Work in progress after the setup commit is not a setup step.
        file_put_contents($this->base . '/checkout/notes.txt', "mine\n");

        $committed = $this->hostStatus();

        self::assertSame('none', $committed['next_action_kind']);
    }

    /**
     * A Git checkout named $directory with one commit holding $files in its $project subdirectory (the checkout root
     * when empty), and the $host setup converged there.
     *
     * @param array<string, string> $files
     */
    private function convergedRepository(string $directory, array $files, string $project = '', string $host = 'opencode'): void
    {
        $checkout = $this->base . '/' . $directory;
        $this->root = $project === '' ? $checkout : $checkout . '/' . $project;
        if (!mkdir($this->root, 0o775, true) && !is_dir($this->root)) {
            throw new RuntimeException('Unable to create first-use checkout.');
        }
        $this->git = new ProcessRunner($checkout);
        if ($this->git->run(['git', '--version'])['exit_code'] !== 0) {
            self::markTestSkipped('git is not available.');
        }
        $this->git->mustRun(['git', 'init', '--quiet']);
        $this->git->mustRun(['git', 'config', 'user.name', 'Test']);
        $this->git->mustRun(['git', 'config', 'user.email', 'test@example.invalid']);
        $this->git->mustRun(['git', 'config', 'commit.gpgsign', 'false']);
        file_put_contents($checkout . '/README.md', "# Fixture\n");
        foreach ($files as $path => $content) {
            file_put_contents($this->root . '/' . $path, $content);
        }
        $this->git->mustRun(['git', 'add', '--all']);
        $this->git->mustRun(['git', 'commit', '--quiet', '-m', 'Initial commit']);

        $install = $this->capture(fn (): int => (new InitInstallAssetsCommand($this->root))->run(['--agent=' . $host]));
        self::assertSame(0, $install['exit'], $install['output']);
        $policy = $this->capture(fn (): int => (new InitSyncPolicyCommand($this->root))->run(['--agent=' . $host]));
        self::assertSame(0, $policy['exit'], $policy['output']);
    }

    /** @return array{next_action_kind: string, next_action: string|null} */
    private function hostStatus(string $host = 'opencode'): array
    {
        $probe = new HostRuntimeProbe($this->binRoot, DIRECTORY_SEPARATOR === '\\' ? '.EXE' : null);
        $result = $this->capture(fn (): int => (new InitHostStatusCommand($this->root, $probe))->run(['--agent=' . $host, '--format=json']));
        self::assertSame(0, $result['exit'], $result['output']);

        try {
            $decoded = json_decode($result['output'], true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            self::fail('Host status did not return valid JSON: ' . $exception->getMessage() . "\n" . $result['output']);
        }
        self::assertIsArray($decoded);
        self::assertIsString($decoded['next_action_kind'] ?? null);

        /** @var array{next_action_kind: string, next_action: string|null} $decoded */
        return $decoded;
    }

    /** @return array{exit: int, output: string} */
    private function capture(callable $callback): array
    {
        ob_start();
        try {
            $exit = $callback();
            $output = (string) ob_get_contents();
        } finally {
            ob_end_clean();
        }

        return ['exit' => $exit, 'output' => $output];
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
            if ($item->isDir() && !$item->isLink()) {
                rmdir($item->getPathname());
            } else {
                unlink($item->getPathname());
            }
        }
        rmdir($path);
    }
}
