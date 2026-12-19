<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use voku\AgentLoop\Init\HostRuntimeProbe;
use voku\AgentLoop\Init\InitInstallAssetsCommand;
use voku\AgentLoop\Init\RepositorySetupProjection;
use voku\AgentLoop\Init\RepositorySetupService;
use voku\AgentLoop\RecallOutputRoot;
use voku\AgentLoop\Workflow\HostFrontDoorCommand;
use voku\AgentLoop\Workflow\TaskContractStore;
use voku\AgentLoop\Workflow\WorkflowApproveCommand;
use voku\AgentRecallCompiler\CompileRequest;
use voku\AgentRecallCompiler\CompileResult;

/**
 * After an agent-loop upgrade the desired skill set can grow while a project keeps its old projection;
 * enter reports that with the same check and command `setup host-status` uses, without blocking (#1427).
 *
 * @internal
 */
final class EnterHostSetupDriftTest extends TestCase
{
    /** Target-root overrides that would point the check at the developer's own host directories. */
    private const array TARGET_ROOT_ENV = [
        'CODEX_HOME', 'CODEX_SKILLS_DIR', 'CODEX_AGENTS_DIR', 'CLAUDE_SKILLS_DIR', 'CLAUDE_AGENTS_DIR',
        'OPENCODE_SKILLS_DIR', 'OPENCODE_AGENTS_DIR', 'COPILOT_SKILLS_DIR', 'COPILOT_AGENTS_DIR',
        'GEMINI_SKILLS_DIR', 'GEMINI_AGENTS_DIR', 'ANTIGRAVITY_SKILLS_DIR', 'ANTIGRAVITY_AGENTS_DIR',
        'CURSOR_SKILLS_DIR', 'CURSOR_AGENTS_DIR',
    ];

    private string $root;

    /** @var array<string, string|false> */
    private array $envBackup = [];

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/agent-loop-enter-host-drift-' . bin2hex(random_bytes(6));
        mkdir($this->root, 0o775, true);
        foreach (self::TARGET_ROOT_ENV as $name) {
            $this->envBackup[$name] = getenv($name);
            putenv($name);
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->envBackup as $name => $value) {
            putenv($value === false ? $name : $name . '=' . $value);
        }
        $this->rm($this->root);
    }

    public function testAProjectThatNeverProjectedAHostHasNoDrift(): void
    {
        self::assertSame([], (new RepositorySetupService($this->root))->projectedHostDrift());
    }

    public function testAnUpToDateProjectionHasNoDrift(): void
    {
        $this->installAssets('opencode');

        self::assertSame([], (new RepositorySetupService($this->root))->projectedHostDrift());
    }

    public function testDriftNamesTheHostTheKindAndTheHostStatusCommand(): void
    {
        $this->installAssets('opencode');
        $this->dropManagedSkill('opencode', '.opencode/skills');

        $drift = (new RepositorySetupService($this->root))->projectedHostDrift();

        $hostStatus = (new RepositorySetupService($this->root, new HostRuntimeProbe($this->root . '/no-bin', '')))->overview('opencode');
        self::assertSame([[
            'host' => 'opencode',
            'kinds' => ['skills'],
            'action' => $hostStatus->nextAction,
            'overwrites' => [],
            'unmanaged' => [],
            'unverified' => false,
            'error' => null,
        ]], $drift);
        self::assertSame('vendor/bin/agent-loop setup install-assets --agent=opencode', $hostStatus->nextAction);
    }

    /** An agent-skills export copied by hand (`cp -r` / `npx skills add`) before Loop projected it (#1429). */
    public function testAnUnmanagedCopyOfADesiredSkillIsAdoptedInsteadOfPlainlyReinstalled(): void
    {
        $this->installAssets('opencode');
        $this->dropManagedSkill('opencode', '.opencode/skills', 'coding-simplicity', keepTarget: true);

        $drift = (new RepositorySetupService($this->root))->projectedHostDrift();
        $hostStatus = $this->hostStatus();

        self::assertCount(1, $drift);
        self::assertSame(['skills/coding-simplicity'], $drift[0]['unmanaged']);
        self::assertSame('vendor/bin/agent-loop setup install-assets --agent=opencode --adopt-existing', $drift[0]['action']);
        self::assertSame($drift[0]['action'], $hostStatus->nextAction);

        $this->approvedContract();
        $warnings = $this->warnings($this->enter()['payload'], 'enter.host_setup_drift');
        self::assertCount(1, $warnings);
        self::assertSame(
            'Projected opencode skills do not match the installed agent-loop guidance; `vendor/bin/agent-loop setup install-assets --agent=opencode --adopt-existing` records the unmanaged existing skills/coding-simplicity without touching their content (install-assets stops at them without `--adopt-existing`; a later install-assets replaces them); run `vendor/bin/agent-loop setup install-assets --agent=opencode --adopt-existing`.',
            $warnings[0]['message'],
        );
        self::assertStringNotContainsString('--force', $warnings[0]['message']);
    }

    public function testTheAdviceForAnUnmanagedCopyIsAOneStepFix(): void
    {
        mkdir($this->root . '/.opencode/skills/coding-simplicity', 0o775, true);
        file_put_contents($this->root . '/.opencode/skills/coding-simplicity/SKILL.md', "# Copied by hand\n");

        $before = $this->hostStatus()->nextAction;
        self::assertSame('vendor/bin/agent-loop setup install-assets --agent=opencode --adopt-existing', $before, 'also without any manifest yet');
        self::assertNotSame(0, $this->runInstallAssets(['--agent=opencode']), 'the plain command refuses the unmanaged copy');
        self::assertSame(0, $this->runInstallAssets(['--agent=opencode', '--adopt-existing']));

        self::assertSame("# Copied by hand\n", file_get_contents($this->root . '/.opencode/skills/coding-simplicity/SKILL.md'));
        self::assertNotSame($before, $this->hostStatus()->nextAction);
        self::assertSame([], (new RepositorySetupService($this->root))->projectedHostDrift());
    }

    public function testQuickReportsHostSetupDriftWithoutBlocking(): void
    {
        $this->installAssets('opencode');
        $this->dropManagedSkill('opencode', '.opencode/skills');
        mkdir($this->root . '/src', 0o775, true);
        file_put_contents($this->root . '/src/Foo.php', "<?php\nfinal class Foo {}\n");
        file_put_contents($this->root . '/.gitignore', "/.agent-loop/\n/.opencode/\n");
        foreach ([['init', '-q'], ['config', 'user.email', 'x@y.test'], ['config', 'user.name', 'X'], ['add', '.'], ['commit', '-qm', 'base']] as $arguments) {
            exec('git -C ' . escapeshellarg($this->root) . ' ' . implode(' ', array_map('escapeshellarg', $arguments)) . ' 2>&1', $gitOutput, $gitExit);
            self::assertSame(0, $gitExit, implode("\n", $gitOutput));
        }
        $compiler = function (CompileRequest $request): CompileResult {
            $this->writeRecallMeta();

            return new CompileResult($request->outputDirectory, 'ABC-123-001', str_repeat('a', 64));
        };

        ob_start();
        try {
            $exit = (new HostFrontDoorCommand($this->root, recallCompiler: $compiler))
                ->run('quick', ['ABC-123', 'Edit Foo', '--file=src/Foo.php', '--actor=lars', '--format=json']);
            $output = (string) ob_get_contents();
        } finally {
            ob_end_clean();
        }

        self::assertSame(0, $exit, $output);
        $payload = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($payload);
        self::assertTrue($payload['mutation_ready'] ?? false, 'Drift must not take mutation authority away.');
        self::assertSame([], $this->warnings($payload, 'enter.host_setup_drift'));
        $drift = $this->warnings($payload, 'quick.host_setup_drift');
        self::assertCount(1, $drift);
        self::assertSame(
            'Projected opencode skills do not match the installed agent-loop guidance; run `vendor/bin/agent-loop setup install-assets --agent=opencode`.',
            $drift[0]['message'],
        );
    }

    public function testAManifestAnotherHostWroteIntoASharedRootDoesNotCountAsProjected(): void
    {
        mkdir($this->root . '/.cursor/skills', 0o775, true);
        file_put_contents(
            $this->root . '/.cursor/skills/.agent-loop-manifest.json',
            json_encode(['version' => 3, 'kind' => 'skills', 'agent' => 'claude', 'entries' => []], JSON_THROW_ON_ERROR),
        );

        self::assertSame([], (new RepositorySetupService($this->root))->projectedHostDrift());
    }

    public function testEnterReportsDriftWithoutBlocking(): void
    {
        $this->installAssets('opencode');
        $this->dropManagedSkill('opencode', '.opencode/skills');
        $this->approvedContract();

        $result = $this->enter();

        self::assertSame(0, $result['exit']);
        self::assertTrue($result['payload']['mutation_ready'] ?? false, 'Drift must not take mutation authority away.');
        $drift = $this->warnings($result['payload'], 'enter.host_setup_drift');
        self::assertCount(1, $drift);
        self::assertSame('agent-loop', $drift[0]['owner']);
        self::assertSame(
            'Projected opencode skills do not match the installed agent-loop guidance; run `vendor/bin/agent-loop setup install-assets --agent=opencode`.',
            $drift[0]['message'],
        );
    }

    /** #1868: the file is as an older agent-loop rendered it; enter names the install command as for any drift. */
    public function testAProjectionOnlyAnOlderAgentLoopRenderedIsReportedWithoutBlocking(): void
    {
        $this->installAssets('claude');
        Support\InstalledProjectionFixture::withoutClaudeToolsLine($this->root . '/.claude/agents', 'agent-loop-code-reviewer.md');
        $this->approvedContract();

        $result = $this->enter();

        self::assertSame(0, $result['exit']);
        self::assertTrue($result['payload']['mutation_ready'] ?? false);
        self::assertSame(
            ['Projected claude subagents do not match the installed agent-loop guidance; run `vendor/bin/agent-loop setup install-assets --agent=claude`.'],
            array_column($this->warnings($result['payload'], 'enter.host_setup_drift'), 'message'),
        );
    }

    public function testALocallyEditedSkillIsNamedBecauseInstallAssetsOverwritesIt(): void
    {
        $this->installAssets('opencode');
        file_put_contents($this->root . '/.opencode/skills/agent-loop-discipline/SKILL.md', "\nlocal note\n", FILE_APPEND);
        $this->approvedContract();

        $drift = $this->warnings($this->enter()['payload'], 'enter.host_setup_drift');

        self::assertCount(1, $drift);
        self::assertSame(
            'Projected opencode skills do not match the installed agent-loop guidance; `vendor/bin/agent-loop setup install-assets --agent=opencode` replaces or deletes the local content of skills/agent-loop-discipline; keep what you need elsewhere first and preview with `vendor/bin/agent-loop setup install-assets --agent=opencode --dry-run`.',
            $drift[0]['message'],
        );
    }

    public function testAnEditedSkillThatLeftTheDesiredSetIsNamedBecauseInstallAssetsDeletesIt(): void
    {
        mkdir($this->root . '/.agent-loop', 0o775, true);
        file_put_contents($this->root . '/.agent-loop/init.json', json_encode(['version' => 1, 'agent_skills' => ['linux-strace']], JSON_THROW_ON_ERROR));
        $this->installAssets('opencode');
        file_put_contents($this->root . '/.opencode/skills/linux-strace/SKILL.md', "\nlocal note\n", FILE_APPEND);
        file_put_contents($this->root . '/.agent-loop/init.json', json_encode(['version' => 1], JSON_THROW_ON_ERROR));

        $drift = (new RepositorySetupService($this->root))->projectedHostDrift();

        self::assertCount(1, $drift);
        self::assertSame(['skills'], $drift[0]['kinds']);
        self::assertSame(['skills/linux-strace'], $drift[0]['overwrites']);
    }

    public function testAnAdoptedSkillIsNamedBecauseInstallAssetsReplacesIt(): void
    {
        mkdir($this->root . '/.opencode/skills/agent-loop-discipline', 0o775, true);
        file_put_contents($this->root . '/.opencode/skills/agent-loop-discipline/SKILL.md', "# Project owned\n");
        ob_start();
        try {
            $exit = (new InitInstallAssetsCommand($this->root))->run(['--agent=opencode', '--adopt-existing']);
        } finally {
            ob_end_clean();
        }
        self::assertSame(0, $exit);
        $this->dropManagedSkill('opencode', '.opencode/skills', 'agent-loop-investigate');

        $drift = (new RepositorySetupService($this->root))->projectedHostDrift();

        self::assertCount(1, $drift);
        self::assertSame(['skills/agent-loop-discipline'], $drift[0]['overwrites']);
    }

    public function testAnUnverifiableEntryIsNotPresentedAsAPlainFix(): void
    {
        $this->installAssets('opencode');
        $path = $this->root . '/.opencode/skills/.agent-loop-manifest.json';
        $manifest = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($manifest);
        // The owner package is gone, so the entry's local state cannot be compared with its source.
        $manifest['entries'][0]['semantic_owner'] = 'example/removed-package';
        file_put_contents($path, json_encode($manifest, JSON_THROW_ON_ERROR));
        $this->approvedContract();

        $drift = $this->warnings($this->enter()['payload'], 'enter.host_setup_drift');

        self::assertCount(1, $drift);
        self::assertSame(
            'Projected opencode skills do not match the installed agent-loop guidance; local edits cannot be verified for this projection, so preview with `vendor/bin/agent-loop setup install-assets --agent=opencode --dry-run` before running `vendor/bin/agent-loop setup install-assets --agent=opencode`.',
            $drift[0]['message'],
        );
    }

    public function testOneUninspectableHostDoesNotHideDriftOnAnother(): void
    {
        $this->installAssets('opencode');
        $this->installAssets('claude');
        $this->dropManagedSkill('opencode', '.opencode/skills');
        $manifest = $this->root . '/.claude/skills/.agent-loop-manifest.json';
        $decoded = json_decode((string) file_get_contents($manifest), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);
        $decoded['version'] = 99;
        file_put_contents($manifest, json_encode($decoded, JSON_THROW_ON_ERROR));
        $this->approvedContract();

        $payload = $this->enter()['payload'];

        $unverifiable = $this->warnings($payload, 'enter.host_setup_unverifiable');
        self::assertCount(1, $unverifiable);
        self::assertStringStartsWith('Projected claude setup could not be checked: Unsupported sync manifest version', $unverifiable[0]['message']);
        $drift = $this->warnings($payload, 'enter.host_setup_drift');
        self::assertCount(1, $drift);
        self::assertStringStartsWith('Projected opencode skills ', $drift[0]['message']);
    }

    public function testTextOutputPrintsTheDriftWarning(): void
    {
        $this->installAssets('opencode');
        $this->dropManagedSkill('opencode', '.opencode/skills');
        $this->approvedContract();

        $output = $this->enterText();

        self::assertStringContainsString(
            "[WARN] Projected opencode skills do not match the installed agent-loop guidance; run `vendor/bin/agent-loop setup install-assets --agent=opencode`.\n",
            $output,
        );
    }

    /** The short text of a pending decision drops the card detail and the context, never a warning. */
    public function testTheDriftWarningSurvivesTheShortTextOfAPendingDecision(): void
    {
        $this->installAssets('opencode');
        $this->dropManagedSkill('opencode', '.opencode/skills');
        (new TaskContractStore($this->root))->create('ABC-123', 'Keep scope reviewable.', ['src/Foo.php'], [], ['vendor/bin/phpunit'], 'lars');

        ob_start();
        try {
            $exit = (new HostFrontDoorCommand($this->root))->run('enter', ['ABC-123']);
            $output = (string) ob_get_contents();
        } finally {
            ob_end_clean();
        }

        self::assertSame(2, $exit, $output);
        self::assertStringContainsString("\nDecision: Approve Contract ABC-123 revision 1?\n", $output);
        self::assertStringNotContainsString("\nContext:\n", $output);
        self::assertStringEndsWith(
            "  Reject: agent-loop workflow reject ABC-123 --revision 1 --by <actor> --reason <reason>\n"
            . "  Abandon: agent-loop workflow retire ABC-123 --revision 1 --status abandoned --reason <reason> --by <named-human>\n"
            . "[WARN] Projected opencode skills do not match the installed agent-loop guidance; run `vendor/bin/agent-loop setup install-assets --agent=opencode`.\n",
            $output,
        );
    }

    public function testEnterStaysQuietWhenTheProjectionIsCurrent(): void
    {
        $this->installAssets('opencode');
        $this->approvedContract();

        $result = $this->enter();

        self::assertSame(0, $result['exit']);
        self::assertSame([], $this->warnings($result['payload'], 'enter.host_setup_drift'));
        self::assertSame([], $this->warnings($result['payload'], 'enter.host_setup_unverifiable'));
    }

    public function testAnUninspectableProjectionIsReportedInsteadOfFailingEnter(): void
    {
        $this->installAssets('opencode');
        file_put_contents($this->root . '/.opencode/skills/.agent-loop-manifest.json', "{not-json\n");
        $this->approvedContract();

        $result = $this->enter();

        self::assertSame(0, $result['exit']);
        self::assertTrue($result['payload']['mutation_ready'] ?? false);
        $unverifiable = $this->warnings($result['payload'], 'enter.host_setup_unverifiable');
        self::assertCount(1, $unverifiable);
        self::assertStringStartsWith('Projected opencode setup could not be checked: Invalid sync manifest JSON', $unverifiable[0]['message']);
    }

    private function installAssets(string $agent): void
    {
        ob_start();
        try {
            $exit = (new InitInstallAssetsCommand($this->root))->run(['--agent=' . $agent]);
            $output = (string) ob_get_contents();
        } finally {
            ob_end_clean();
        }
        self::assertSame(0, $exit, $output);
    }

    /**
     * Stands in for a skill a newer agent-loop adds to the desired set: the old manifest does not manage it and its
     * target does not exist. With $keepTarget the target stays, as an unmanaged copy placed by hand.
     */
    private function dropManagedSkill(string $agent, string $relativeRoot, string $skill = 'agent-loop-discipline', bool $keepTarget = false): void
    {
        $path = $this->root . '/' . $relativeRoot . '/.agent-loop-manifest.json';
        $manifest = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($manifest);
        self::assertSame($agent, $manifest['agent']);
        $before = count($manifest['entries']);
        $manifest['entries'] = array_values(array_filter(
            $manifest['entries'],
            static fn (array $entry): bool => ($entry['target'] ?? null) !== $skill,
        ));
        self::assertSame($before - 1, count($manifest['entries']), 'The fixture must drop exactly one managed skill.');
        file_put_contents($path, json_encode($manifest, JSON_THROW_ON_ERROR));
        if (!$keepTarget) {
            $this->rm($this->root . '/' . $relativeRoot . '/' . $skill);
        }
    }

    private function hostStatus(): RepositorySetupProjection
    {
        return (new RepositorySetupService($this->root, new HostRuntimeProbe($this->root . '/no-bin', '')))->overview('opencode');
    }

    /** @param list<string> $arguments */
    private function runInstallAssets(array $arguments): int
    {
        ob_start();
        try {
            return (new InitInstallAssetsCommand($this->root))->run($arguments);
        } finally {
            ob_end_clean();
        }
    }

    private function approvedContract(): void
    {
        (new TaskContractStore($this->root))->create('ABC-123', 'Keep scope reviewable.', ['src/Foo.php'], [], ['vendor/bin/phpunit'], 'lars');
        ob_start();
        try {
            $revision = (new TaskContractStore($this->root))->load('ABC-123')->revision;
            $exit = (new WorkflowApproveCommand($this->root))->run(['ABC-123', '--revision', (string) $revision, '--by', 'lars']);
        } finally {
            ob_end_clean();
        }
        self::assertSame(0, $exit);
    }

    /**
     * @param array<string, mixed> $payload
     *
     * @return list<array{code: string, owner: string, message: string}>
     */
    private function warnings(array $payload, string $code): array
    {
        $warnings = is_array($payload['warnings'] ?? null) ? $payload['warnings'] : [];

        /** @var list<array{code: string, owner: string, message: string}> */
        return array_values(array_filter($warnings, static fn (mixed $warning): bool => is_array($warning) && ($warning['code'] ?? null) === $code));
    }

    /** @return array{exit: int, payload: array<string, mixed>} */
    private function enter(): array
    {
        Support\ManualProfileLifecycleFixture::beforeEnter($this->root, 'ABC-123');
        $compiler = function (CompileRequest $request): CompileResult {
            $this->writeRecallMeta();

            return new CompileResult($request->outputDirectory, 'ABC-123-001', str_repeat('a', 64));
        };

        ob_start();
        try {
            $exit = (new HostFrontDoorCommand($this->root, recallCompiler: $compiler))->run('enter', ['ABC-123', '--format=json']);
            $output = (string) ob_get_contents();
        } finally {
            ob_end_clean();
        }

        $payload = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($payload)) {
            throw new RuntimeException('Enter did not return a JSON object.');
        }
        /** @var array<string, mixed> $payload */

        return ['exit' => $exit, 'payload' => $payload];
    }

    private function enterText(): string
    {
        Support\ManualProfileLifecycleFixture::beforeEnter($this->root, 'ABC-123');
        $compiler = function (CompileRequest $request): CompileResult {
            $this->writeRecallMeta();

            return new CompileResult($request->outputDirectory, 'ABC-123-001', str_repeat('a', 64));
        };

        ob_start();
        try {
            $exit = (new HostFrontDoorCommand($this->root, recallCompiler: $compiler))->run('enter', ['ABC-123']);
            $output = (string) ob_get_contents();
        } finally {
            ob_end_clean();
        }
        self::assertSame(0, $exit, $output);

        return $output;
    }

    private function writeRecallMeta(): void
    {
        $directory = RecallOutputRoot::resolve($this->root) . '/ABC-123';
        if (!is_dir($directory) && !mkdir($directory, 0o775, true) && !is_dir($directory)) {
            throw new RuntimeException('Unable to create Recall fixture directory.');
        }
        file_put_contents($directory . '/meta.json', json_encode([
            'schema_version' => '1.0',
            'task_id' => 'ABC-123',
            'compilation_id' => 'ABC-123-001',
            'bundle_sha256' => str_repeat('a', 64),
            'selected_guidance' => [],
            'selected_constraints' => [],
            'output_hashes' => [],
        ], JSON_THROW_ON_ERROR));
    }

    private function rm(string $path): void
    {
        if (!is_dir($path)) {
            return;
        }
        $items = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($path, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($items as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($path);
    }
}
