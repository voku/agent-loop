<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use voku\AgentLoop\Dispatcher;
use voku\AgentLoop\Workflow\HostFrontDoorCommand;

final class InitCliTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/agent-loop-init-cli-' . bin2hex(random_bytes(6));
        mkdir($this->root, 0o775, true);
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->root);
    }

    public function testInitHelpAndDoctorExposeSupportedSetupSurface(): void
    {
        $help = $this->dispatch(['agent-loop', 'init', 'help']);
        self::assertSame(0, $help['exit']);
        self::assertStringContainsString('agent-loop init doctor', $help['output']);
        self::assertStringContainsString('agent-loop init host-status', $help['output']);
        self::assertStringContainsString('agent-loop init install-plan', $help['output']);
        self::assertStringContainsString('agent-loop init install-assets', $help['output']);
        self::assertStringContainsString('agent-loop init recommend', $help['output']);
        self::assertStringContainsString('agent-loop init plan', $help['output']);
        self::assertStringContainsString('agent-loop init apply', $help['output']);
        self::assertStringContainsString('agent-loop init sync-policy', $help['output']);
        self::assertStringContainsString('--agent=<codex|claude|opencode|cursor|all>', $help['output']);
        self::assertStringContainsString('agent-loop init sync-instructions', $help['output']);
        self::assertStringContainsString('init scaffold [--agent=<agent|all>] [--prefix=<PROJECT>|--demo]', $help['output']);
        self::assertStringContainsString('init status', $help['output']);
        self::assertStringNotContainsString('rtk', strtolower($help['output']));
        self::assertStringContainsString('Every subcommand accepts help, --help, and -h.', $help['output']);

        $doctor = $this->dispatch(['agent-loop', 'init', 'doctor']);
        self::assertSame(0, $doctor['exit']);
        self::assertStringContainsString('agent-loop setup doctor', $doctor['output']);

        $status = $this->dispatch(['agent-loop', 'init', 'status']);
        self::assertSame(0, $status['exit']);
        self::assertStringContainsString('agent-loop setup status', $status['output']);
    }

    public function testSetupIsTheCanonicalNameAndInitAnIdenticalAlias(): void
    {
        $setup = $this->dispatch(['agent-loop', 'setup', 'help']);
        $init = $this->dispatch(['agent-loop', 'init', 'help']);

        self::assertSame([0, 0], [$setup['exit'], $init['exit']]);
        self::assertStringContainsString('agent-loop setup wizard [--answers=<file.json>]', $setup['output']);
        self::assertStringContainsString('agent-loop setup apply --language=<BCP47>', $setup['output']);
        self::assertStringNotContainsString('agent-loop init ', $setup['output']);
        self::assertStringNotContainsString('init subcommand', $setup['output']);
        self::assertStringNotContainsString('init help', $setup['output']);
        self::assertStringContainsString('`agent-loop setup` is the canonical, rerunnable name for these commands; `agent-loop init` remains a compatible alias', $init['output']);
        self::assertSame($init['output'], str_replace('agent-loop setup ', 'agent-loop init ', $setup['output']));

        $wizardHelp = $this->dispatch(['agent-loop', 'setup', 'wizard', '--help']);
        self::assertSame(0, $wizardHelp['exit']);
        self::assertStringContainsString('agent-loop setup wizard [--answers=<file.json>] [--format=json] [--help|-h]', $wizardHelp['output']);
        self::assertSame(
            $this->dispatch(['agent-loop', 'init', 'paths', '--format=json'])['output'],
            $this->dispatch(['agent-loop', 'setup', 'paths', '--format=json'])['output'],
        );
    }

    public function testEveryInitSubcommandHasSideEffectFreeHelpAliases(): void
    {
        $commands = [
            'doctor',
            'status',
            'host-status',
            'paths',
            'tools',
            'validate',
            'install-plan',
            'install-assets',
            'uninstall-assets',
            'sync-skills',
            'sync-subagents',
            'sync-hooks',
            'sync-policy',
            'sync-githooks',
            'sync-instructions',
            'sync-tools',
            'scaffold',
            'recommend',
            'plan',
            'apply',
        ];

        foreach ($commands as $command) {
            foreach (['help', '--help', '-h'] as $alias) {
                $result = $this->dispatch(['agent-loop', 'init', $command, $alias]);

                self::assertSame(0, $result['exit'], $command . ' ' . $alias . ' should succeed');
                self::assertStringContainsString('agent-loop init ' . $command, $result['output']);
                self::assertStringContainsString('Aliases: help, --help, -h', $result['output']);
            }
        }

        self::assertDirectoryDoesNotExist($this->root . '/.agent-loop');
        self::assertFileDoesNotExist($this->root . '/AGENTS.md');
        self::assertFileDoesNotExist($this->root . '/.git/config');
    }

    public function testSyncInstructionsHelpExplainsManagedBoundary(): void
    {
        $result = $this->dispatch(['agent-loop', 'init', 'sync-instructions', '--help']);

        self::assertSame(0, $result['exit']);
        self::assertStringContainsString('--agent=<agent|all>', $result['output']);
        self::assertStringContainsString('managed marker blocks', $result['output']);
        self::assertStringContainsString('project-owned text outside them is preserved', $result['output']);
        self::assertStringContainsString('built-in agents-md fallback', $result['output']);
        self::assertStringContainsString('CLAUDE.md @AGENTS.md import remains the deterministic repository-level entrypoint', $result['output']);
    }

    public function testHelpWordUsedAsAnOptionValueIsNotTreatedAsAHelpRequest(): void
    {
        $result = $this->dispatch(['agent-loop', 'init', 'sync-instructions', '--agent', 'help']);

        self::assertSame(1, $result['exit']);
        self::assertStringNotContainsString('Aliases: help, --help, -h', $result['output']);
    }

    public function testInitValidationCoversSkillsSubagentsAndHooks(): void
    {
        mkdir($this->root . '/resources/skills/demo-skill', 0o775, true);
        mkdir($this->root . '/resources/subagents', 0o775, true);
        mkdir($this->root . '/resources/hooks/codex/hooks', 0o775, true);
        file_put_contents($this->root . '/resources/skills/demo-skill/SKILL.md', "# Demo\n");
        file_put_contents(
            $this->root . '/resources/subagents/reviewer.md',
            "---\nname: reviewer\ndescription: Review things\n---\n\n# Reviewer\n",
        );
        file_put_contents($this->root . '/resources/hooks/codex/hooks.json', json_encode([
            'hooks' => [
                'SessionStart' => [['hooks' => [[
                    'type' => 'command',
                    'command' => 'php $(git rev-parse --show-toplevel)/.codex/hooks/session_context.php',
                ]]]],
                'SubagentStart' => [['hooks' => [[
                    'type' => 'command',
                    'command' => 'php $(git rev-parse --show-toplevel)/.codex/hooks/subagent_context.php',
                ]]]],
                'PreToolUse' => [['hooks' => [[
                    'type' => 'command',
                    'command' => 'php $(git rev-parse --show-toplevel)/.codex/hooks/pre_tool_use_policy.php',
                ]]]],
            ],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        file_put_contents($this->root . '/resources/hooks/codex/hooks/session_context.php', "<?php\nreturn;\n");
        file_put_contents($this->root . '/resources/hooks/codex/hooks/subagent_context.php', "<?php\nreturn;\n");
        file_put_contents($this->root . '/resources/hooks/codex/hooks/pre_tool_use_policy.php', "<?php\nreturn;\n");

        $result = $this->dispatch(['agent-loop', 'init', 'validate', '--kind=all']);

        self::assertSame(0, $result['exit'], $result['output']);
        self::assertStringContainsString('[OK] validate skills: 1 skill file(s) valid', $result['output']);
        self::assertStringContainsString('[OK] validate subagents: 1 subagent file(s) valid', $result['output']);
        self::assertStringContainsString('[OK] validate hooks: hooks.json and 3 hook file(s) valid', $result['output']);
    }

    public function testSyncProjectsPackageOwnedAssetsWithoutInventingUnsupportedCapabilities(): void
    {
        mkdir($this->root . '/resources/skills/demo-skill', 0o775, true);
        mkdir($this->root . '/resources/subagents', 0o775, true);
        file_put_contents($this->root . '/resources/skills/demo-skill/SKILL.md', "# Demo\n");
        file_put_contents(
            $this->root . '/resources/subagents/reviewer.md',
            "---\nname: reviewer\ndescription: Review things\n---\n\n# Reviewer\n",
        );

        $skills = $this->dispatch(['agent-loop', 'init', 'sync-skills', '--agent=codex']);
        self::assertSame(0, $skills['exit'], $skills['output']);
        self::assertStringContainsString('synced 1 skill file(s) for codex', $skills['output']);

        $subagents = $this->dispatch(['agent-loop', 'init', 'sync-subagents', '--agent=copilot']);
        self::assertSame(0, $subagents['exit'], $subagents['output']);
        self::assertStringContainsString('synced 1 subagent file(s) for copilot', $subagents['output']);
    }

    public function testScaffoldCreatesFirstTaskAndCompletesGovernedWorkflow(): void
    {
        file_put_contents($this->root . '/composer.json', "{\"name\": \"demo/project\"}\n");

        $scaffold = $this->dispatch(['agent-loop', 'init', 'scaffold', '--demo']);
        self::assertSame(0, $scaffold['exit'], $scaffold['output']);
        self::assertStringContainsString('[WARN] Host assets were not projected because --agent was not provided.', $scaffold['output']);
        self::assertStringContainsString('setup host-status --format=json', $scaffold['output']);
        self::assertStringContainsString('decision_required/next_action', $scaffold['output']);
        self::assertStringNotContainsString('install-assets --agent=<', $scaffold['output']);
        self::assertFileExists($this->root . '/.agent-loop/init.json');
        self::assertFileExists($this->root . '/.agent-loop/todo/cards/DEMO-1.md');
        self::assertFileExists($this->root . '/.agent-loop/tasks/DEMO-1.md');
        self::assertDirectoryExists($this->root . '/.agent-loop/sessions');
        self::assertDirectoryExists($this->root . '/.agent-loop/learning/findings');
        self::assertFileDoesNotExist(
            $this->root . '/.agent-loop/todo/board.md',
            'Loop must not duplicate agent-kanban metadata beside owner configuration.',
        );

        $plan = $this->dispatch([
            'agent-loop', 'workflow', 'plan', 'DEMO-1', '--by', 'tester',
            '--file', 'composer.json',
            '--goal', 'Add a small validated change.',
            '--validation', 'composer test',
        ]);
        self::assertSame(0, $plan['exit'], $plan['output']);

        $approve = $this->dispatch(['agent-loop', 'workflow', 'approve', 'DEMO-1', '--revision', '1', '--by', 'tester']);
        self::assertSame(0, $approve['exit'], $approve['output']);
        self::assertFileExists($this->root . '/.agent-loop/contracts/DEMO-1/contract.json');
        self::assertFileDoesNotExist($this->root . '/.agent-loop/runs/DEMO-1/run.json');

        $enter = $this->dispatch(['agent-loop', 'enter', 'DEMO-1']);
        self::assertSame(0, $enter['exit'], $enter['output']);
        self::assertFileExists($this->root . '/.agent-loop/runs/DEMO-1/run.json');

        $context = $this->dispatch(['agent-loop', 'workflow', 'context', 'DEMO-1']);
        self::assertSame(0, $context['exit'], $context['output']);
        self::assertStringContainsString('Add a small validated change.', $context['output']);
        self::assertStringContainsString('Contract: revision 1', $context['output']);

        $validation = $this->dispatch([
            'agent-loop', 'session', 'validation', 'record', 'DEMO-1',
            '--contract-revision', '1',
            '--command', 'composer test',
            '--status', 'passed',
            '--exit-code', '0',
            '--duration-ms', '0',
            '--by', 'tester',
        ]);
        self::assertSame(0, $validation['exit'], $validation['output']);

        $review = $this->dispatch(['agent-loop', 'review', 'blindspots', 'DEMO-1']);
        self::assertSame(0, $review['exit'], $review['output']);
        self::assertFileExists($this->root . '/.agent-loop/recall/DEMO-1/reviews/DEMO-1.blindspots.json');

        $checkpoint = $this->dispatch([
            'agent-loop', 'session', 'checkpoint', 'DEMO-1',
            '--title', 'Review',
            '--body', 'review blindspots DEMO-1 was checked.',
        ]);
        self::assertSame(0, $checkpoint['exit'], $checkpoint['output']);
        self::assertSame(0, $this->dispatch(['agent-loop', 'review', 'blindspots', 'DEMO-1'])['exit']);

        $verify = $this->dispatch(['agent-loop', 'verify', '--task-id=DEMO-1']);
        self::assertSame(0, $verify['exit'], $verify['output']);

        $pending = $this->dispatch(['agent-loop', 'finish', 'DEMO-1']);
        self::assertSame(1, $pending['exit'], $pending['output']);
        self::assertSame(
            1,
            preg_match('/--reviewed-report-sha256 (sha256:[a-f0-9]{64})/', $pending['output'], $matches),
            'finish must advertise the exact review report identity it requires: ' . $pending['output'],
        );
        $reviewDigest = $matches[1] ?? null;
        self::assertIsString($reviewDigest);

        // workflow learn records through the same recorder as finish, so the review is acknowledged first (#1483).
        $acknowledge = $this->dispatch([
            'agent-loop', 'finish', 'DEMO-1',
            '--reviewed-report-sha256', $reviewDigest,
            '--by', 'tester',
        ]);
        self::assertFileExists($this->root . '/.agent-loop/runs/DEMO-1/review-acknowledgement.json', $acknowledge['output']);

        $learning = $this->dispatch([
            'agent-loop', 'workflow', 'learn', 'DEMO-1',
            '--status', 'no_durable_learning',
            '--by', 'tester',
            '--reason', 'The scaffold proof produced no reusable guidance.',
        ]);
        self::assertSame(0, $learning['exit'], $learning['output']);

        $close = $this->dispatch(['agent-loop', 'finish', 'DEMO-1']);
        self::assertSame(0, $close['exit'], $close['output']);
        self::assertFileExists($this->root . '/.agent-loop/runs/DEMO-1/verification.json');
    }

    public function testFreshScaffoldIsAnOwnerValidLearningRootBeforeFirstFinding(): void
    {
        $scaffold = $this->dispatch(['agent-loop', 'init', 'scaffold']);
        self::assertSame(0, $scaffold['exit'], $scaffold['output']);

        $findingsRoot = $this->root . '/.agent-loop/learning/findings';
        self::assertDirectoryExists($findingsRoot);
        self::assertSame([], glob($findingsRoot . '/*') ?: [], 'Scaffolding must not invent Finding records or status directories.');

        $emptyValidation = $this->dispatch(['agent-loop', 'learn', 'validate']);
        self::assertSame(0, $emptyValidation['exit'], $emptyValidation['output']);

        $findingId = 'finding.2026-10-11.abc123';
        $capture = $this->dispatch([
            'agent-loop', 'learn', 'capture',
            '--id', $findingId,
            '--task', 'TEST-1',
            '--by', 'tester',
            '--scope', 'src/',
            '--observation', 'Fresh scaffold now passes Learning validation.',
            '--hypothesis', 'Initializing the recognized root avoids the first-run bootstrap failure.',
            '--evidence', 'Observed during a fresh project scaffold and owner validation.',
        ]);
        self::assertSame(0, $capture['exit'], $capture['output']);
        self::assertFileExists($findingsRoot . '/candidate/' . $findingId . '.json');

        $populatedValidation = $this->dispatch(['agent-loop', 'learn', 'validate']);
        self::assertSame(0, $populatedValidation['exit'], $populatedValidation['output']);

        $again = $this->dispatch(['agent-loop', 'init', 'scaffold']);
        self::assertSame(0, $again['exit'], $again['output']);
        self::assertStringContainsString('[SKIP] .agent-loop/learning/findings/ already exists', $again['output']);
        self::assertStringNotContainsString('agent-map before workflow approve', $again['output']);
        self::assertFileExists($findingsRoot . '/candidate/' . $findingId . '.json');
    }

    public function testScaffoldCanProjectHostAssetsBeforeTheNextAgentSession(): void
    {
        file_put_contents($this->root . '/composer.json', "{\"name\": \"demo/project\"}\n");

        $scaffold = $this->dispatch(['agent-loop', 'init', 'scaffold', '--agent=codex']);

        self::assertSame(0, $scaffold['exit'], $scaffold['output']);
        self::assertFileExists($this->root . '/AGENTS.md');
        self::assertFileExists($this->root . '/.codex/skills/.agent-loop-manifest.json');
        self::assertStringContainsString('local workflow structure and host assets are ready for repository convergence', $scaffold['output']);
        self::assertStringContainsString('setup host-status --agent=codex --format=json', $scaffold['output']);
        self::assertStringContainsString('next_action_kind=none', $scaffold['output']);
        // Governed preparation names a missing map as its own repair action; scaffold must not pre-empt it.
        self::assertStringNotContainsString('map build', $scaffold['output']);
        self::assertStringNotContainsString('map search-index build', $scaffold['output']);
    }

    public function testScaffoldDryRunDoesNotWriteAndExistingFilesAreNotOverwritten(): void
    {
        $dry = $this->dispatch(['agent-loop', 'init', 'scaffold', '--agent=codex', '--dry-run']);
        self::assertSame(0, $dry['exit']);
        self::assertStringContainsString('[DRY-RUN] would create .agent-loop/', $dry['output']);
        self::assertDirectoryDoesNotExist($this->root . '/.agent-loop');
        self::assertFileDoesNotExist($this->root . '/AGENTS.md');

        mkdir($this->root . '/.agent-loop', 0o775, true);
        file_put_contents($this->root . '/.agent-loop/init.json', "{\"version\": 99}\n");
        $scaffold = $this->dispatch(['agent-loop', 'init', 'scaffold']);
        self::assertSame(0, $scaffold['exit'], $scaffold['output']);
        self::assertSame("{\"version\": 99}\n", file_get_contents($this->root . '/.agent-loop/init.json'));
        self::assertStringContainsString('[SKIP] .agent-loop/init.json already exists', $scaffold['output']);
    }

    public function testUnknownCommandsAndUnsupportedOptionsFail(): void
    {
        self::assertSame(1, $this->dispatch(['agent-loop', 'init', 'unknown'])['exit']);
        self::assertSame(1, $this->dispatch(['agent-loop', 'init', 'validate'])['exit']);
        self::assertSame(1, $this->dispatch(['agent-loop', 'init', 'scaffold', '--profile=wsl2'])['exit']);
        self::assertSame(1, $this->dispatch(['agent-loop', 'init', 'scaffold', '--agent=nope'])['exit']);
        self::assertSame(1, $this->dispatch(['agent-loop', 'init', 'install-plan', '--profile=wsl2', '--agent=nope'])['exit']);
    }

    /**
     * @param list<string> $argv
     * @return array{exit: int, output: string}
     */
    private function dispatch(array $argv): array
    {
        $dispatcher = new Dispatcher($this->root);

        ob_start();
        try {
            $frontDoor = $argv[1] ?? null;
            if ($frontDoor === 'enter') {
                \voku\AgentLoop\Tests\Support\ManualProfileLifecycleFixture::beforeEnter($this->root, (string) ($argv[2] ?? ''));
            }
            if (in_array($frontDoor, ['enter', 'finish'], true)) {
                $exit = (new HostFrontDoorCommand($this->root))->run($frontDoor, array_slice($argv, 2));
            } else {
                $exit = $dispatcher->run($argv);
            }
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
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }

        rmdir($path);
    }
}
