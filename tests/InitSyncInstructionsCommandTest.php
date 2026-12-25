<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use voku\AgentLoop\Init\InitInstallAssetsCommand;
use voku\AgentLoop\Init\InitSyncInstructionsCommand;

/** @internal */
final class InitSyncInstructionsCommandTest extends TestCase
{
    private string $root;

    /** @var array<string, string|false> */
    private array $environment = [];

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/agent-loop-sync-instructions-' . bin2hex(random_bytes(6));
        mkdir($this->root, 0o775, true);

        foreach (['CODEX_HOME', 'CODEX_SKILLS_DIR', 'CODEX_AGENTS_DIR'] as $name) {
            $this->environment[$name] = getenv($name);
            putenv($name);
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->environment as $name => $value) {
            $value === false ? putenv($name) : putenv($name . '=' . $value);
        }
        $this->removeDirectory($this->root);
    }

    public function testCodexCreatesTheSharedAlwaysOnRouter(): void
    {
        $result = $this->runCommand(['--agent=codex']);

        self::assertSame(0, $result['exit'], $result['output']);
        $agents = (string) file_get_contents($this->root . '/AGENTS.md');
        self::assertStringContainsString(InitSyncInstructionsCommand::BEGIN_MARKER, $agents);
        self::assertStringContainsString('agent-loop workflow router', $agents);
        self::assertStringContainsString('agent-loop enter <task-id>', $agents);
        self::assertStringContainsString('agent-loop finish <task-id>', $agents);
        // The router routes on the canonical contract rather than restating
        // lifecycle vocabulary. Mutation: ready / Complete: yes were the old
        // wording; a router quoting kernel output is host-owned choreography.
        self::assertStringContainsString('next_action_kind', $agents);
        foreach (['command', 'command_template', 'decision_required', 'host_work', 'none'] as $kind) {
            self::assertStringContainsString($kind, $agents, 'router must name the ' . $kind . ' step kind');
        }
        self::assertStringContainsString('genuine human-authority decision', $agents);
        self::assertStringContainsString('exact current decision subject', $agents);
        // The host explains the owner's brief in its own words, loses nothing that decides, and labels its advice as its own.
        self::assertStringContainsString('is context for you, and `brief.rewrite` is the developer\'s reply to it. Do what that reply says, with the `developer-communication` skill when it is installed (where they differ, the reply and this paragraph win), and never cut a limit, warning or open question that could change the answer.', $agents);
        self::assertStringContainsString('Relay the brief itself unchanged only when asked.', $agents);
        self::assertStringContainsString("After your version add one line that starts `My advice (not agent-loop's):` and names its evidence, or says `none`;", $agents);
        // Agent work is recorded under the agent's name, not the developer's.
        self::assertStringContainsString('A review acknowledgement or Learning disposition returned as `command_template` is your work: record it with `--by <your own actor name>`, then tell the developer what you recorded.', $agents);
        // An open decision closes every message, so the developer (and a host's reply suggestion) sees what an
        // answer would decide even when the message reports other work.
        self::assertStringContainsString('While a decision stays open, end each message to the developer with the question of every open decision (its first brief line joined with that line\'s indented rows), one line each, in a final paragraph of its own; leave out only a decision that this same message explains last.', $agents);
        self::assertStringContainsString('Do not pre-build Map/Search', $agents);
        self::assertStringContainsString('map plan-capabilities', $agents);
        self::assertStringContainsString('edit refactor <plan>', $agents);
        // A refactor the developer asked for directly runs through the same
        // facade under a local label; only governed work carries the gate (#1709).
        self::assertStringContainsString('In a governed task, `<id>` is its task id and its Contract gates the edit', $agents);
        self::assertStringContainsString('`<id>` is a short local label and needs no card or Contract', $agents);
        self::assertStringContainsString("Never move a governed task's work to a local label.", $agents);
        self::assertStringContainsString('run `map refresh`, then `edit refactor verify --bundle=<path>` with the bundle path apply printed.', $agents);
        // The bundle lives under the configured state root, so the router never rebuilds it from the task id (#1710).
        self::assertStringNotContainsString('.agent-loop/edit/', $agents);
        self::assertStringContainsString('never override a `blocked` or `review_required` plan', $agents);
        // #1724: the one narrow publication a waiting remote acceptance allows, and nothing beyond it.
        self::assertStringContainsString('While its `status` is `publish_candidate_only` (`remote_acceptance_publication`), you may do exactly one thing: commit exactly the candidate tree with the named base as its parent and push that commit fast-forward (no force) to the branch you are authorized to push; it grants no other commit, push, PR, merge, approval or repair.', $agents);
        self::assertStringContainsString('vendor/bin/agent-loop setup status', $agents);
        self::assertStringContainsString('setup install-assets --agent=<host> --dry-run', $agents);
        self::assertStringContainsString('voku/agent-learning', $agents);
        self::assertStringContainsString('agent-learning-consumer', $agents);
        self::assertStringNotContainsString('agent-map', $agents);
        self::assertStringNotContainsString('agent-recall-compiler', $agents);
        self::assertFileDoesNotExist($this->root . '/CLAUDE.md');
        self::assertFileDoesNotExist($this->root . '/GEMINI.md');
    }

    public function testBothHostInstallsRoutePendingDecisionsToTheVisual(): void
    {
        foreach (['codex', 'claude'] as $host) {
            ob_start();
            $exit = (new InitInstallAssetsCommand($this->root))->run(['--agent=' . $host]);
            $output = (string) ob_get_clean();
            self::assertSame(0, $exit, $output);
            $workflow = (string) file_get_contents($this->root . '/.' . $host . '/skills/agent-loop-workflow/SKILL.md');
            $taskStart = (string) file_get_contents($this->root . '/.' . $host . '/skills/agent-loop-task-start/SKILL.md');
            self::assertStringContainsString('Prefer `decision_visual.url` when present', $workflow);
            self::assertStringContainsString('do not open it in a source preview or print it', $workflow);
            self::assertStringContainsString('convert the resolved path with `wslpath -w`', $workflow);
            self::assertStringContainsString('Never reuse an earlier `decision_visual.url` for newly generated output', $workflow);
            self::assertStringContainsString('use the path printed by this invocation', $workflow);
            self::assertStringContainsString('deliver that invocation\'s output using the generated-explanation rule above', $workflow);
            self::assertStringNotContainsString('Hand over the HTML page as described above in every session', $workflow);
            self::assertStringContainsString('follow the decision presentation guidance in `agent-loop-workflow`', $taskStart);
            self::assertStringNotContainsString('decision_visual.path', $taskStart);
        }
        $router = (string) file_get_contents($this->root . '/AGENTS.md');
        self::assertStringContainsString('read the installed `agent-loop-workflow` skill', $router);
        self::assertStringNotContainsString('decision_visual.path', $router);
        self::assertStringContainsString('@AGENTS.md', (string) file_get_contents($this->root . '/CLAUDE.md'));
    }

    public function testInstallAssetsAlsoCreatesTheAlwaysOnRouter(): void
    {
        ob_start();
        $exit = (new InitInstallAssetsCommand($this->root))->run(['--agent=codex']);
        $output = (string) ob_get_clean();

        self::assertSame(0, $exit, $output);
        self::assertFileExists($this->root . '/AGENTS.md');
        $router = (string) file_get_contents($this->root . '/AGENTS.md');
        self::assertStringContainsString('agent-loop workflow router', $router);
        self::assertStringContainsString('agent-loop enter <task-id>', $router);
        self::assertStringContainsString('agent-loop finish <task-id>', $router);
        self::assertStringContainsString('Before presenting a `decision_required` choice', $router);
        self::assertStringContainsString('read the installed `agent-loop-workflow` skill', $router);
        self::assertStringContainsString('interaction.human_explanations', $router);
        self::assertStringContainsString('When a complete `finish` reports `isolated_workspace`, its reviewed change is still uncommitted in that Run worktree: perform its `host_work` (integrate the change, then remove the worktree).', $router);
        self::assertStringContainsString('[OK] sync instructions: updated AGENTS.md.', $output);
    }

    public function testClaudeAndGeminiUseThinImportsInsteadOfDuplicatingTheRouter(): void
    {
        $result = $this->runCommand(['--agent=all']);

        self::assertSame(0, $result['exit'], $result['output']);
        $agents = (string) file_get_contents($this->root . '/AGENTS.md');
        $claude = (string) file_get_contents($this->root . '/CLAUDE.md');
        $gemini = (string) file_get_contents($this->root . '/GEMINI.md');

        self::assertStringContainsString('agent-loop enter <task-id>', $agents);
        self::assertStringContainsString('agent-loop finish <task-id>', $agents);
        self::assertStringContainsString('@AGENTS.md', $claude);
        self::assertStringNotContainsString('agent-loop workflow router', $claude);
        self::assertStringContainsString('@./AGENTS.md', $gemini);
        self::assertStringNotContainsString('agent-loop workflow router', $gemini);
    }

    public function testRerunReplacesOnlyTheManagedBlockAndPreservesProjectText(): void
    {
        $existing = "# Project rules\n\nKeep this human-owned text.\n\n"
            . InitSyncInstructionsCommand::BEGIN_MARKER . "\nold generated text\n"
            . InitSyncInstructionsCommand::END_MARKER . "\n\n# More project rules\nStill human-owned.\n";
        file_put_contents($this->root . '/AGENTS.md', $existing);

        $result = $this->runCommand(['--agent=codex']);

        self::assertSame(0, $result['exit'], $result['output']);
        $updated = (string) file_get_contents($this->root . '/AGENTS.md');
        self::assertStringContainsString("# Project rules\n\nKeep this human-owned text.", $updated);
        self::assertStringContainsString("# More project rules\nStill human-owned.", $updated);
        self::assertStringNotContainsString('old generated text', $updated);
        self::assertStringContainsString('agent-loop enter <task-id>', $updated);
        self::assertStringContainsString('agent-loop finish <task-id>', $updated);
        self::assertSame(1, substr_count($updated, InitSyncInstructionsCommand::BEGIN_MARKER));
        self::assertSame(1, substr_count($updated, InitSyncInstructionsCommand::END_MARKER));
    }

    public function testExistingClaudeImportIsRecognizedWithoutClaimingOwnership(): void
    {
        $claude = "# Claude-specific rules\n\n@AGENTS.md\n\nKeep plan mode here.\n";
        file_put_contents($this->root . '/CLAUDE.md', $claude);

        $result = $this->runCommand(['--agent=claude']);

        self::assertSame(0, $result['exit'], $result['output']);
        self::assertSame($claude, file_get_contents($this->root . '/CLAUDE.md'));
        self::assertStringContainsString('already imports AGENTS.md', $result['output']);
    }

    public function testMalformedMarkersFailWithoutRewritingTheFile(): void
    {
        $existing = "# Project\n\n" . InitSyncInstructionsCommand::BEGIN_MARKER . "\nbroken\n";
        file_put_contents($this->root . '/AGENTS.md', $existing);

        $result = $this->runCommand(['--agent=codex']);

        self::assertSame(1, $result['exit'], $result['output']);
        self::assertSame($existing, file_get_contents($this->root . '/AGENTS.md'));
    }

    public function testDryRunReportsChangesWithoutWriting(): void
    {
        $result = $this->runCommand(['--agent=all', '--dry-run']);

        self::assertSame(0, $result['exit'], $result['output']);
        self::assertStringContainsString('[DRY-RUN] sync instructions: update AGENTS.md', $result['output']);
        self::assertFileDoesNotExist($this->root . '/AGENTS.md');
        self::assertFileDoesNotExist($this->root . '/CLAUDE.md');
        self::assertFileDoesNotExist($this->root . '/GEMINI.md');
    }

    public function testRouterNamesACliPathThatExistsInTheProjectedRepository(): void
    {
        file_put_contents(
            $this->root . '/composer.json',
            json_encode(['name' => 'acme/app'], \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES),
        );

        self::assertSame(0, $this->runCommand(['--agent=codex'])['exit']);

        $consumerRouter = (string) file_get_contents($this->root . '/AGENTS.md');
        // The invariant is that the router names a CLI path that exists in the
        // projected repository, not the exact flags after the command.
        self::assertStringContainsString('`vendor/bin/agent-loop enter <task-id>', $consumerRouter);
        self::assertStringContainsString('`vendor/bin/agent-loop finish <task-id>', $consumerRouter);
        self::assertStringNotContainsString('{{agent_loop_cli}}', $consumerRouter);
        // Without --agent, several coding hosts on PATH end in a decision the reading agent can answer itself.
        self::assertStringContainsString('`vendor/bin/agent-loop setup host-status --agent=<host> --format=json`', $consumerRouter);

        file_put_contents(
            $this->root . '/composer.json',
            json_encode(['name' => 'voku/agent-loop'], \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES),
        );

        self::assertSame(0, $this->runCommand(['--agent=codex'])['exit']);

        $packageRouter = (string) file_get_contents($this->root . '/AGENTS.md');
        self::assertStringContainsString('`bin/agent-loop enter <task-id>', $packageRouter);
        self::assertStringContainsString('`bin/agent-loop finish <task-id>', $packageRouter);
        self::assertStringNotContainsString('`vendor/bin/agent-loop', $packageRouter);
    }

    public function testSymlinkedImportFileDoesNotOverwriteTheRouter(): void
    {
        // Reproduces the real breakage: CLAUDE.md is a symlink to AGENTS.md, so
        // projecting "@AGENTS.md" onto it followed the link, replaced the router
        // block with an import of itself and destroyed the instructions.
        $first = $this->runCommand(['--agent=claude']);
        self::assertSame(0, $first['exit'], $first['output']);

        $router = (string) file_get_contents($this->root . '/AGENTS.md');
        self::assertStringContainsString('agent-loop workflow router', $router);

        unlink($this->root . '/CLAUDE.md');
        symlink('AGENTS.md', $this->root . '/CLAUDE.md');

        $second = $this->runCommand(['--agent=claude']);

        self::assertSame(0, $second['exit'], $second['output']);
        self::assertTrue(is_link($this->root . '/CLAUDE.md'), 'the symlink must be left alone');
        self::assertSame(
            $router,
            file_get_contents($this->root . '/AGENTS.md'),
            'AGENTS.md must keep its router block',
        );
        self::assertStringNotContainsString(
            "\n@AGENTS.md\n",
            (string) file_get_contents($this->root . '/AGENTS.md'),
            'AGENTS.md must not end up importing itself',
        );
        self::assertStringContainsString('is a symlink to AGENTS.md', $second['output']);
    }

    public function testSymlinkedImportFileIsNotReportedAsPermanentlyStale(): void
    {
        self::assertSame(0, $this->runCommand(['--agent=claude'])['exit']);
        unlink($this->root . '/CLAUDE.md');
        symlink('AGENTS.md', $this->root . '/CLAUDE.md');

        // Otherwise `setup host-status` keeps demanding the same destructive write.
        self::assertTrue((new InitSyncInstructionsCommand($this->root))->isCurrentFor('claude'));
    }

    public function testAPlainImportFileIsStillProjected(): void
    {
        $result = $this->runCommand(['--agent=claude']);

        self::assertSame(0, $result['exit'], $result['output']);
        self::assertFalse(is_link($this->root . '/CLAUDE.md'));
        self::assertStringContainsString('@AGENTS.md', (string) file_get_contents($this->root . '/CLAUDE.md'));
    }

    /**
     * @param list<string> $tokens
     * @return array{exit: int, output: string}
     */
    private function runCommand(array $tokens): array
    {
        ob_start();
        $exit = (new InitInstallAssetsCommand($this->root))->run([...$tokens, '--skip-git-config']);
        $output = (string) ob_get_clean();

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
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($path);
    }
}
