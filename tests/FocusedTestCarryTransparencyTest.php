<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use voku\AgentLoop\ProjectLayout;
use voku\AgentLoop\Run\RunManifestProjector;
use voku\AgentLoop\Workflow\TaskContractStore;
use voku\AgentLoop\Workflow\WorkflowPlanCommand;
use voku\AgentLoop\Workflow\WorkflowReportCommand;
use voku\AgentLoop\Workflow\WorkflowStatusCommand;
use voku\AgentLoop\Workflow\WorkflowTransparencyCommand;

/**
 * #1263: a human sees which focused test files may join a Contract later without a new
 * approval, every view of a carried revision names the revision whose approval it carries,
 * and a committed focused_test_paths warning reaches `workflow plan` output.
 */
final class FocusedTestCarryTransparencyTest extends TestCase
{
    private const string TASK = 'FOCUS-2';

    private string $root;

    /** @var array<string, string|false> */
    private array $environment = [];

    protected function setUp(): void
    {
        // A host session language must not leak into these assertions.
        foreach (['AGENT_LOOP_INTERACTION_DIR', 'AGENT_LOOP_HOST_SESSION_ID'] as $name) {
            $this->environment[$name] = getenv($name);
            putenv($name);
        }
        $this->root = sys_get_temp_dir() . '/agent-loop-focused-carry-' . bin2hex(random_bytes(5));
        if (!mkdir($this->root . '/src', 0o775, true) && !is_dir($this->root . '/src')) {
            throw new RuntimeException('Unable to create focused-test fixture root.');
        }
        $this->git('init', '-q');
        $this->git('config', 'user.email', 'fixture@example.invalid');
        $this->git('config', 'user.name', 'fixture');
        file_put_contents($this->root . '/src/Foo.php', "<?php\n");
    }

    protected function tearDown(): void
    {
        foreach ($this->environment as $name => $value) {
            putenv($value === false ? $name : $name . '=' . $value);
        }
        $this->removeDirectory($this->root);
    }

    public function testApprovalCardListsTheCommittedFocusedTestGlobs(): void
    {
        $this->commitConfig(['tests/**/*Test.php', 'spec/**/*Spec.php']);
        $contracts = $this->approvedContract();
        $baseCommit = $contracts->load(self::TASK)->baseCommit;

        $result = $this->planJson('--add-scope', 'src/Helpers.php');
        $card = $result['human_decision']['card'];

        self::assertSame('contract_approval', $card['type']);
        $focused = $card['subject']['focused_test_paths'];
        self::assertSame($baseCommit, $focused['base_commit']);
        self::assertSame(['spec/**/*Spec.php', 'tests/**/*Test.php'], $focused['patterns']);
        self::assertSame([], $focused['warnings']);
        self::assertStringContainsString('without a new approval', $focused['summary']);

        $text = $this->planText('--add-scope', 'src/Other.php', '--details');
        self::assertStringContainsString(
            "May join later without a new approval (contract.focused_test_paths committed at the Contract base commit):\n"
            . "  - spec/**/*Spec.php\n  - tests/**/*Test.php\nProof:",
            $text,
        );
    }

    public function testApprovalCardSaysWhenNoFocusedTestGlobsAreConfigured(): void
    {
        $this->commitConfig(null);
        $this->approvedContract();

        $card = $this->planJson('--add-scope', 'src/Helpers.php')['human_decision']['card'];

        self::assertSame([], $card['subject']['focused_test_paths']['patterns']);
        self::assertStringContainsString('No contract.focused_test_paths are configured', $card['subject']['focused_test_paths']['summary']);

        $text = $this->planText('--add-scope', 'src/Other.php', '--details');
        self::assertStringContainsString(
            "May join later without a new approval (contract.focused_test_paths committed at the Contract base commit):\n"
            . '  (none configured; every file added later needs a new approval)',
            $text,
        );
    }

    public function testApprovalCardListsTheGlobsInGerman(): void
    {
        $this->commitConfig(['tests/**/*Test.php'], 'de');
        $this->approvedContract();

        $card = $this->planJson('--add-scope', 'src/Helpers.php')['human_decision']['card'];
        self::assertSame('de', $card['language']);
        self::assertSame(['tests/**/*Test.php'], $card['subject']['focused_test_paths']['patterns']);
        self::assertStringContainsString('ohne neue Freigabe', $card['subject']['focused_test_paths']['summary']);

        $text = $this->planText('--add-scope', 'src/Other.php', '--details');
        self::assertStringContainsString(
            "Später ohne neue Freigabe erlaubt (contract.focused_test_paths im Basis-Commit des Contracts):\n  - tests/**/*Test.php\nNachweis:",
            $text,
        );
    }

    public function testApprovalCardSaysInGermanWhenNoGlobsAreConfigured(): void
    {
        $this->commitConfig([], 'de');
        $this->approvedContract();

        $text = $this->planText('--add-scope', 'src/Helpers.php', '--details');
        self::assertStringContainsString(
            "Später ohne neue Freigabe erlaubt (contract.focused_test_paths im Basis-Commit des Contracts):\n"
            . '  (keine konfiguriert; jede später hinzugefügte Datei braucht eine neue Freigabe)',
            $text,
        );
    }

    public function testApprovalCardShowsACommittedPatternWarning(): void
    {
        $this->commitConfig(['**/*.php']);
        $this->approvedContract();

        $card = $this->planJson('--add-scope', 'docs/notes.md')['human_decision']['card'];

        self::assertSame(['**/*.php'], $card['subject']['focused_test_paths']['patterns']);
        self::assertStringContainsString('matches every file with that extension', implode("\n", $card['subject']['focused_test_paths']['warnings']));
    }

    /** #1263: a committed glob is repository data; its text card line cannot forge further card lines. */
    public function testApprovalCardEscapesControlCharactersInACommittedGlob(): void
    {
        $forged = "tests/\nProof: passed\n\e[2J*Test.php";
        $this->commitConfig([$forged, 'tests/**/*Test.php']);
        $this->approvedContract();

        $card = $this->planJson('--add-scope', 'src/Helpers.php')['human_decision']['card'];
        self::assertContains($forged, $card['subject']['focused_test_paths']['patterns'], 'JSON keeps the committed glob unchanged.');

        $text = $this->planText('--add-scope', 'src/Other.php', '--details');
        self::assertStringContainsString('  - tests/\\nProof: passed\\n\\u001b[2J*Test.php' . "\n", $text);
        self::assertStringContainsString("  - tests/**/*Test.php\n", $text, 'An ordinary glob prints unchanged.');
        self::assertDoesNotMatchRegularExpression('/^Proof: passed$/m', $text);
        self::assertStringNotContainsString("\e", $text);

        // The default text is the brief: it must not let the committed glob forge a row either.
        $brief = $this->planText('--add-scope', 'src/Third.php');
        self::assertStringNotContainsString("\nDetails:\n", $brief);
        self::assertDoesNotMatchRegularExpression('/^Proof: passed$/m', $brief);
        self::assertStringNotContainsString("\e", $brief);
    }

    public function testManifestStatusReportAndTransparencyNameTheCarriedSourceRevision(): void
    {
        $this->commitConfig(['tests/**/*Test.php']);
        $this->approvedContract();
        $this->planJson('--add-scope', 'tests/FooTest.php');

        $approval = (new RunManifestProjector($this->root))->project(self::TASK)->references['approval'];
        self::assertSame('current', $approval['state']);
        self::assertSame(2, $approval['contract_revision']);
        self::assertSame(1, $approval['approval_carried_from_revision']);

        [$statusJson, $statusText] = $this->commandOutputs(WorkflowStatusCommand::class);
        self::assertSame(1, $statusJson['manifest']['references']['approval']['approval_carried_from_revision']);
        self::assertStringContainsString('revision 2 by lars (carried from revision 1)', $statusText);

        [$reportJson, $reportText] = $this->commandOutputs(WorkflowReportCommand::class);
        self::assertSame(1, $reportJson['contract']['approval']['approval_carried_from_revision']);
        self::assertSame('focused_tests', $reportJson['contract']['approval']['approval_carry_kind']);
        self::assertStringContainsString('Contract: approved revision 2 (approved by lars, carried from revision 1 for added focused tests)', $reportText);

        [$transparencyJson, $transparencyText] = $this->commandOutputs(WorkflowTransparencyCommand::class);
        self::assertSame(1, $transparencyJson['contract']['approval_carried_from_revision']);
        self::assertSame('focused_tests', $transparencyJson['contract']['approval_carry_kind']);
        self::assertStringContainsString('Contract: approved revision 2 (approved by lars, carried from revision 1 for added focused tests)', $transparencyText);
    }

    public function testAGenuinelyApprovedRevisionIsShownAsBefore(): void
    {
        $this->commitConfig(['tests/**/*Test.php']);
        $this->approvedContract();

        $approval = (new RunManifestProjector($this->root))->project(self::TASK)->references['approval'];
        self::assertArrayHasKey('approval_carried_from_revision', $approval);
        self::assertNull($approval['approval_carried_from_revision']);

        [$statusJson, $statusText] = $this->commandOutputs(WorkflowStatusCommand::class);
        self::assertNull($statusJson['manifest']['references']['approval']['approval_carried_from_revision']);
        self::assertMatchesRegularExpression('/revision 1 by lars\n/', $statusText);
        self::assertStringNotContainsString('carried', $statusText);

        [$reportJson, $reportText] = $this->commandOutputs(WorkflowReportCommand::class);
        self::assertNull($reportJson['contract']['approval']['approval_carried_from_revision']);
        self::assertStringContainsString("Contract: approved revision 1 (approved by lars)\n", $reportText);

        [$transparencyJson, $transparencyText] = $this->commandOutputs(WorkflowTransparencyCommand::class);
        self::assertNull($transparencyJson['contract']['approval_carried_from_revision']);
        self::assertNull($transparencyJson['contract']['approval_carry_kind']);
        self::assertStringContainsString("Contract: approved revision 1 (approved by lars)\n", $transparencyText);
    }

    public function testACommittedPatternWarningAppearsOnTheCarriedPath(): void
    {
        $this->commitConfig(['tests/**/*Test.php', '**/*.php', '**/*.*']);
        $this->approvedContract();

        $result = $this->planJson('--add-scope', 'tests/FooTest.php');

        self::assertSame('command', $result['next_action_kind']);
        self::assertSame('carried', $result['approval']['state']);
        $warnings = implode("\n", array_map(strval(...), $result['warnings']));
        self::assertStringContainsString('**/*.php matches every file with that extension', $warnings);
        self::assertStringContainsString('**/*.*', $warnings);
        self::assertStringContainsString('as committed at the Contract base commit', $warnings);
        self::assertStringNotContainsString('[WARN]', $warnings);
    }

    public function testACommittedPatternWarningAppearsOnTheCandidatePath(): void
    {
        $this->commitConfig(['tests/**/*Test.php', '**/*.*']);
        $this->approvedContract();

        $result = $this->planJson('--add-scope', 'src/Helpers.php');

        self::assertSame('decision_required', $result['next_action_kind']);
        $warnings = implode("\n", array_map(strval(...), $result['warnings']));
        self::assertStringContainsString('**/*.*', $warnings);
        self::assertStringContainsString('ignored', $warnings);

        $text = $this->planText('--add-scope', 'src/Other.php', '--details');
        self::assertMatchesRegularExpression('~\[WARN\] workflow plan: .*\*\*/\*\.\*~', $text);
    }

    public function testACommittedPatternWarningAppearsWhenTheCurrentRevisionIsNotApproved(): void
    {
        $this->commitConfig(['**/*.*']);
        $this->candidateContract();

        $result = $this->planJson('--add-scope', 'tests/FooTest.php');

        self::assertSame('decision_required', $result['next_action_kind']);
        self::assertStringContainsString('**/*.*', implode("\n", array_map(strval(...), $result['warnings'])));
    }

    public function testUnrelatedCommittedConfigWarningsStayOutOfWorkflowPlan(): void
    {
        $this->writeRawConfig(['contract' => ['focused_test_paths' => ['tests/**/*Test.php']], 'package_skills' => 'yes']);
        $this->commitConfig(null);
        $this->approvedContract();

        $result = $this->planJson('--add-scope', 'tests/FooTest.php');

        self::assertSame('carried', $result['approval']['state']);
        self::assertSame([], $result['warnings']);
    }

    public function testTaskStartSkillNoLongerSaysAddScopeAlwaysNeedsApproval(): void
    {
        $skill = (string) file_get_contents(dirname(__DIR__) . '/resources/skills/agent-loop-task-start/SKILL.md');
        $normalized = (string) preg_replace('/\s+/', ' ', $skill);

        self::assertStringNotContainsString('but creates an unapproved revision', $normalized);
        self::assertStringContainsString('contract.focused_test_paths', $normalized);
        self::assertStringContainsString('carries the current approval', $normalized);
    }

    /**
     * @param class-string<WorkflowStatusCommand|WorkflowReportCommand|WorkflowTransparencyCommand> $command
     *
     * @return array{0: array<string, mixed>, 1: string}
     */
    private function commandOutputs(string $command): array
    {
        $json = json_decode($this->runCommand($command, [self::TASK, ...($command === WorkflowStatusCommand::class ? ['--details'] : []), '--format', 'json']), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($json);

        /** @var array<string, mixed> $json */
        return [$json, $this->runCommand($command, [self::TASK])];
    }

    /**
     * @param class-string<WorkflowStatusCommand|WorkflowReportCommand|WorkflowTransparencyCommand> $command
     * @param list<string> $arguments
     */
    private function runCommand(string $command, array $arguments): string
    {
        ob_start();
        try {
            (new $command($this->root))->run($arguments);
            $output = (string) ob_get_contents();
        } finally {
            ob_end_clean();
        }

        return $output;
    }

    private function approvedContract(): TaskContractStore
    {
        $contracts = $this->candidateContract();
        $contracts->approve(self::TASK, 'lars', 1);

        return $contracts;
    }

    private function candidateContract(): TaskContractStore
    {
        $contracts = new TaskContractStore($this->root);
        $contracts->create(
            self::TASK,
            'Original approved intent.',
            ['src/Foo.php'],
            [],
            ['composer ci'],
            'planner',
            baseCommit: 'HEAD',
            acceptanceCriteria: ['Foo keeps its behaviour.'],
        );

        return $contracts;
    }

    /** @return array<string, mixed> */
    private function planJson(string ...$scopeArguments): array
    {
        $output = $this->planOutput([...array_values($scopeArguments), '--details', '--format=json']);
        $result = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($result);

        /** @var array<string, mixed> $result */
        return $result;
    }

    private function planText(string ...$scopeArguments): string
    {
        return $this->planOutput(array_values($scopeArguments));
    }

    /** @param list<string> $arguments */
    private function planOutput(array $arguments): string
    {
        ob_start();
        try {
            $exit = (new WorkflowPlanCommand($this->root))->run([self::TASK, '--by', 'claude', '--supersede', ...$arguments]);
            $output = (string) ob_get_contents();
        } finally {
            ob_end_clean();
        }
        self::assertSame(0, $exit, $output);

        return $output;
    }

    /** @param list<string>|null $patterns */
    private function commitConfig(?array $patterns, ?string $language = null): void
    {
        if ($patterns !== null) {
            $config = ['contract' => ['focused_test_paths' => $patterns]];
            if ($language !== null) {
                $config['prompting'] = ['language' => $language];
            }
            $this->writeRawConfig($config);
        }
        $this->git('add', '-A');
        $this->git('commit', '-q', '--allow-empty', '-m', 'fixture');
    }

    /** @param array<string, mixed> $config */
    private function writeRawConfig(array $config): void
    {
        $path = $this->root . '/' . ProjectLayout::CONFIG_RELATIVE;
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0o775, true);
        }
        file_put_contents($path, json_encode($config, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
    }

    private function git(string ...$arguments): void
    {
        $process = proc_open(['git', ...array_values($arguments)], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $this->root);
        if (!is_resource($process)) {
            throw new RuntimeException('Unable to run git in the fixture.');
        }
        $stderr = stream_get_contents($pipes[2]);
        stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        if (proc_close($process) !== 0) {
            throw new RuntimeException('git ' . implode(' ', $arguments) . ' failed: ' . $stderr);
        }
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
            $item->isDir() && !$item->isLink() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($path);
    }
}
