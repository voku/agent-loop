<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

/** What a project lacks is said at its first command, not by enter or finish after the work and the approval. */
final class MissingPrerequisitesTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/agent-loop-missing-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/src', 0o775, true);
        file_put_contents($this->root . '/src/Total.php', "<?php\n\nreturn 1;\n");
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->root);
    }

    public function testQuickRefusesBeforeTheWorkWithoutACommit(): void
    {
        $quick = ['quick', 'Return two', '--file=src/Total.php', '--verify=true'];

        $withoutGit = $this->agentLoop($quick);
        self::assertSame(1, $withoutGit->getExitCode());
        self::assertStringContainsString('is not in a Git repository. Run git init, then make a first commit.', $withoutGit->getErrorOutput());

        $this->git('init', '-q');
        $withoutCommit = $this->agentLoop($quick);
        self::assertSame(1, $withoutCommit->getExitCode());
        self::assertStringContainsString('this repository has none yet. Make a first commit. quick created no Contract', $withoutCommit->getErrorOutput());

        $this->commit();
        $ready = $this->agentLoop($quick);
        self::assertSame(0, $ready->getExitCode(), $ready->getErrorOutput());
    }

    public function testSetupAndPlanSayThatACommitIsMissing(): void
    {
        $this->git('init', '-q');
        $this->setUpHost();

        [$kind, $action] = $this->nextSetupAction();
        self::assertSame('host_work', $kind);
        self::assertStringContainsString('Make a first commit. Commit only if the developer already authorized commits', $action);

        $plan = ['workflow', 'plan', 'TASK-1', '--by', 'agent', '--goal', 'Return two', '--file', 'src/Total.php', '--validation', 'true', '--acceptance', 'It returns two'];
        self::assertStringContainsString('Make a first commit. Only the manual profile', $this->agentLoop($plan)->getOutput());
        $matched = preg_match('/--contract-sha256 (sha256:[0-9a-f]{64})/', $this->agentLoop(['enter', 'TASK-1'])->getOutput(), $shown);
        self::assertSame(1, $matched);
        self::assertArrayHasKey(1, $shown);
        $approved = $this->agentLoop(['workflow', 'approve', 'TASK-1', '--revision', '1', '--by', 'Developer', '--contract-sha256', $shown[1]]);
        self::assertSame(0, $approved->getExitCode(), $approved->getErrorOutput());
        $enter = $this->agentLoop(['enter', 'TASK-1']);
        self::assertSame(1, $enter->getExitCode());
        self::assertStringContainsString('this repository has none yet. Make a first commit.', $enter->getErrorOutput() . $enter->getOutput());
        self::assertStringNotContainsString('--base-commit', $enter->getErrorOutput() . $enter->getOutput());

        $this->commit();
        self::assertStringNotContainsString('first commit', $this->nextSetupAction()[1]);
        self::assertSame(0, $this->agentLoop(['enter', 'TASK-1'])->getExitCode());
    }

    public function testABoardCommandWithoutABoardNamesTheCommandThatAddsOne(): void
    {
        $this->git('init', '-q');
        file_put_contents($this->root . '/composer.json', '{"name": "acme/shop"}');
        $this->agentLoop(['setup', 'scaffold']);

        $refused = $this->agentLoop(['board', 'card', 'create', 'SHOP-1', '--title=Total']);
        self::assertNotSame(0, $refused->getExitCode());
        self::assertStringEndsWith("This project has no board yet. Run: vendor/bin/agent-loop setup scaffold --prefix=SHOP\n", $refused->getErrorOutput());

        $this->agentLoop(['setup', 'scaffold', '--prefix=SHOP']);
        $created = $this->agentLoop(['board', 'card', 'create', 'SHOP-1', '--title=Total']);
        self::assertSame(0, $created->getExitCode(), $created->getErrorOutput());
        self::assertStringNotContainsString('no board yet', $this->agentLoop(['board', 'card', 'show', 'SHOP-9'])->getErrorOutput());

        // The command would make a board that is not looked for there.
        mkdir($this->root . '/todo');
        $elsewhere = $this->agentLoop(['board', 'verify']);
        self::assertNotSame(0, $elsewhere->getExitCode());
        self::assertStringNotContainsString('no board yet', $elsewhere->getErrorOutput());
    }

    public function testHostHooksAreNotInstalledWithoutThePhpThatRunsThem(): void
    {
        $this->git('init', '-q');
        $process = new Process([PHP_BINARY, dirname(__DIR__) . '/bin/agent-loop', 'setup', 'install-assets', '--agent=claude', '--with-hooks'], $this->root, ['PATH' => $this->root]);
        $process->run();

        self::assertSame(1, $process->getExitCode());
        self::assertStringContainsString('there is no php on PATH', $process->getOutput());
        self::assertDirectoryDoesNotExist($this->root . '/.claude');
    }

    private function setUpHost(): void
    {
        $this->agentLoop(['setup', 'scaffold', '--prefix=TASK', '--agent=claude']);
        $this->agentLoop(['setup', 'install-assets', '--agent=claude']);
        $this->agentLoop(['setup', 'sync-policy', '--agent=claude']);
        $this->agentLoop(['board', 'card', 'create', 'TASK-1', '--title=Total']);
    }

    /** @return array{string, string} */
    private function nextSetupAction(): array
    {
        $status = json_decode($this->agentLoop(['setup', 'host-status', '--agent=claude', '--format=json'])->getOutput(), true);
        self::assertIsArray($status);
        self::assertIsString($status['next_action_kind'] ?? null);
        $action = $status['next_action'] ?? '';
        self::assertIsString($action);

        return [$status['next_action_kind'], $action];
    }

    private function commit(): void
    {
        $this->git('add', '-A');
        $this->git('-c', 'user.name=Developer', '-c', 'user.email=developer@example.com', 'commit', '-qm', 'First');
    }

    private function git(string ...$arguments): void
    {
        (new Process(['git', ...array_values($arguments)], $this->root))->mustRun();
    }

    /** @param list<string> $arguments */
    private function agentLoop(array $arguments): Process
    {
        $process = new Process([PHP_BINARY, dirname(__DIR__) . '/bin/agent-loop', ...$arguments], $this->root);
        $process->run();

        return $process;
    }
}
