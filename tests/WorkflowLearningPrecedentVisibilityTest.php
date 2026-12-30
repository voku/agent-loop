<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;
use voku\AgentLoop\Tests\Support\ManualProfileLifecycleFixture;
use voku\AgentLoop\Workflow\WorkflowLearningPrecedentProjector;

/**
 * A matching LearningNote must reach the planner and the approver while the
 * design is still a candidate, and the agent again once the briefing is compiled.
 *
 * Regression for agent-loop#1091: in the round-2 learning-effect experiment all
 * three governed agents fixed their design in the candidate Contract, Recall
 * compiled the precedent only after approval, and nothing the host returned
 * named it, so no agent saw it.
 */
#[Group('slow')]
final class WorkflowLearningPrecedentVisibilityTest extends TestCase
{
    private const string NOTE_ID = 'learning-note.2026-09-17.c1e5c4';
    private const string FINDING_ID = 'finding.2026-09-16.5c4992';

    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/agent-loop-precedent-visibility-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/src', 0o775, true);
        file_put_contents($this->root . '/src/CloseGate.php', "<?php\n\nfinal class CloseGate\n{\n}\n");
        file_put_contents($this->root . '/src/Unrelated.php', "<?php\n\nfinal class Unrelated\n{\n}\n");
        $this->writeFinding();
    }

    protected function tearDown(): void
    {
        $this->removeTree($this->root);
    }

    public function testPrecedentIsNamedBeforeApprovalAndAgainInTheCompiledBriefing(): void
    {
        $this->writeNote(['src/CloseGate.php'], 'src/CloseGate.php');

        $plan = $this->json($this->agentLoop(['workflow', 'plan', 'GATE-1', '--by', 'tester', '--file', 'src/CloseGate.php', '--goal', 'Fix the close gate.', '--validation', 'php -l src/CloseGate.php', '--format=json']));
        self::assertSame('decision_required', $plan['next_action_kind']);
        $this->assertNamesPrecedent($plan, 'candidate_contract');

        $pending = $this->json($this->agentLoop(['enter', 'GATE-1', '--format=json'], expectSuccess: false));
        self::assertSame('decision_required', $pending['next_action_kind']);
        $this->assertNamesPrecedent($pending, 'candidate_contract');

        $text = $this->agentLoop(['enter', 'GATE-1'], expectSuccess: false);
        self::assertStringContainsString('Learning precedent (candidate contract):', $text);
        self::assertStringContainsString('Enumerate every per-plan bundle of the task.', $text);
        self::assertStringContainsString('Root cause in the earlier case: The gate inspects one bundle.', $text);
        self::assertStringNotContainsString("The earlier case's scope also named", $text, 'a note whose scope the task matches wholly has no historical rest');

        $this->agentLoop(['workflow', 'approve', 'GATE-1', '--revision', '1', '--by', 'tester']);
        $approved = $this->json($this->agentLoop(['enter', 'GATE-1', '--format=json']));
        self::assertSame('host_work', $approved['next_action_kind']);
        $this->assertNamesPrecedent($approved, 'compiled_recall');

        // `workflow context --explain` says why it is there.
        $why = $this->json($this->agentLoop(['workflow', 'context', 'GATE-1', '--explain', '--format=json']));
        self::assertSame(['1.0', 'workflow context --explain', 'GATE-1', 'available', null], [$why['schema_version'], $why['command'], $why['task'], $why['recall'], $why['problem']]);
        $precedents = array_values(array_filter($why['facts'], static fn (array $fact): bool => $fact['kind'] === 'learning_precedent'));
        self::assertCount(1, $precedents);
        self::assertTrue($precedents[0]['selected']);
        self::assertNotSame('', $precedents[0]['why']);
        self::assertStringContainsString('[in]  ' . $precedents[0]['what'], $this->agentLoop(['workflow', 'context', 'GATE-1', '--explain']));

        // What was compiled for revision 1 does not explain the context of revision 2.
        $this->agentLoop(['workflow', 'propose', 'GATE-1', '--replaces', '1', '--by', 'tester', '--goal', 'Fix the close gate for good.', '--scope', 'src/CloseGate.php', '--validation', 'php -l src/CloseGate.php']);
        $why = $this->json($this->agentLoop(['workflow', 'context', 'GATE-1', '--explain', '--format=json']));
        self::assertSame(['outdated', null], [$why['recall'], $why['problem']]);
        self::assertStringContainsString('another revision of the Contract', $this->agentLoop(['workflow', 'context', 'GATE-1', '--explain']));

        // Damaged output is no answer: never "nothing was relevant".
        file_put_contents($this->root . '/.agent-loop/recall/GATE-1/recall.bundle.json', '{}');
        $why = $this->json($this->agentLoop(['workflow', 'context', 'GATE-1', '--explain', '--format=json']));
        self::assertSame(['invalid', []], [$why['recall'], $why['facts']]);
        self::assertNotNull($why['problem']);
    }

    public function testNoteScopeBeyondTheTaskIsShownAsHistoricalEvidence(): void
    {
        $this->writeNote(['src/CloseGate.php', 'src/Unrelated.php'], 'src/CloseGate.php');

        $plan = $this->json($this->agentLoop(['workflow', 'plan', 'GATE-6', '--by', 'tester', '--file', 'src/CloseGate.php', '--goal', 'Fix the close gate.', '--validation', 'php -l src/CloseGate.php', '--format=json']));
        $this->assertNamesPrecedent($plan, 'candidate_contract', noteScope: ['src/CloseGate.php', 'src/Unrelated.php']);
        self::assertSame(['src/CloseGate.php'], $plan['scope'], 'the note scope must not expand the Contract');

        $text = $this->agentLoop(['enter', 'GATE-6'], expectSuccess: false);
        self::assertStringContainsString("  The earlier case's scope also named (historical evidence, not by themselves required changes): src/Unrelated.php\n", $text);

        $this->agentLoop(['workflow', 'approve', 'GATE-6', '--revision', '1', '--by', 'tester']);
        $approved = $this->json($this->agentLoop(['enter', 'GATE-6', '--format=json']));
        $this->assertNamesPrecedent($approved, 'compiled_recall', noteScope: ['src/CloseGate.php', 'src/Unrelated.php']);
    }

    public function testAMatchedDirectoryEntryIsNotShownAsHistorical(): void
    {
        $this->writeNote(['./src', 'docs/old-design.md'], 'src/CloseGate.php');

        $plan = $this->json($this->agentLoop(['workflow', 'plan', 'GATE-7', '--by', 'tester', '--file', 'src/CloseGate.php', '--goal', 'Fix the close gate.', '--validation', 'php -l src/CloseGate.php', '--format=json']));
        $this->assertNamesPrecedent($plan, 'candidate_contract', noteScope: ['./src', 'docs/old-design.md'], matchingNoteScope: ['./src']);

        $text = $this->agentLoop(['enter', 'GATE-7'], expectSuccess: false);
        self::assertStringContainsString("  The earlier case's scope also named (historical evidence, not by themselves required changes): docs/old-design.md\n", $text);
    }

    public function testANoteWithoutRootCauseNamesNone(): void
    {
        $this->writeNote(['src/CloseGate.php'], 'src/CloseGate.php', ['root_cause' => null]);

        $plan = $this->json($this->agentLoop(['workflow', 'plan', 'GATE-4', '--by', 'tester', '--file', 'src/CloseGate.php', '--goal', 'Fix the close gate.', '--validation', 'php -l src/CloseGate.php', '--format=json']));
        $this->assertNamesPrecedent($plan, 'candidate_contract', rootCause: null);

        $text = $this->agentLoop(['enter', 'GATE-4'], expectSuccess: false);
        self::assertStringContainsString('Enumerate every per-plan bundle of the task.', $text);
        self::assertStringNotContainsString('Root cause in the earlier case:', $text);
    }

    public function testMultiLineGuidanceAndRootCauseStayInsideThePrecedentBlock(): void
    {
        $this->writeNote(['src/CloseGate.php'], 'src/CloseGate.php', [
            'title' => "The close gate\nmust see every bundle",
            'guidance' => "Enumerate every per-plan bundle.\n\nCheck each one.\n",
            'root_cause' => "The gate inspects one bundle.\r\nSiblings stay invisible.\u{2028}Plans hide.\u{2029}Bundles drift.\u{0085}Close passes.\n\n",
        ]);
        $expected = "- The close gate must see every bundle [" . self::NOTE_ID . "]\n"
            . "  Enumerate every per-plan bundle.\n\n  Check each one.\n"
            . "  Root cause in the earlier case: The gate inspects one bundle.\n  Siblings stay invisible.\n  Plans hide.\n  Bundles drift.\n  Close passes.\n";

        $plan = $this->agentLoop(['workflow', 'plan', 'GATE-5', '--by', 'tester', '--file', 'src/CloseGate.php', '--goal', 'Fix the close gate.', '--validation', 'php -l src/CloseGate.php']);
        self::assertStringContainsString($expected, $plan);

        self::assertStringContainsString($expected, $this->agentLoop(['enter', 'GATE-5'], expectSuccess: false));
    }

    public function testBlankEdgesAndWhitespaceOnlyLinesAddNoStrayLinesOrIndent(): void
    {
        $text = (new WorkflowLearningPrecedentProjector($this->root))->renderText([
            'source' => 'candidate_contract',
            'status' => 'selected',
            'use' => 'historical_precedent_not_instruction',
            'message' => 'Read them.',
            'precedents' => [
                [
                    'note_id' => "learning-note.a\nb",
                    'pattern_key' => null,
                    'title' => "\n \r\n",
                    'guidance' => "\n\nFirst line.\n \t\nSecond line.\n\n",
                    'root_cause' => " \n\t\n",
                    'matching_task_files' => [],
                    'note_scope' => [" \n "],
                    'matching_note_scope' => [],
                ],
                [
                    'note_id' => 'learning-note.b',
                    'pattern_key' => null,
                    'title' => 'Compiled before matching_note_scope',
                    'guidance' => null,
                    'root_cause' => null,
                    'matching_task_files' => ['src/Old.php'],
                    'note_scope' => ['src/Old.php', 'docs/old.md'],
                    'matching_note_scope' => [],
                ],
                [
                    'note_id' => 'learning-note.c',
                    'pattern_key' => null,
                    'title' => "  Two\n  lines  ",
                    'guidance' => "\r\n",
                    'root_cause' => "Cause.\n",
                    'matching_task_files' => ['src/A.php'],
                    'note_scope' => ['./src/A.php', "src/B\n.php", 'src/C.php', 'src/C.php'],
                    'matching_note_scope' => ['./src/A.php'],
                ],
            ],
        ]);

        self::assertSame(
            "\nLearning precedent (candidate contract): Read them.\n"
            . "- learning-note.a b [learning-note.a b]\n"
            . "  First line.\n"
            . "\n"
            . "  Second line.\n"
            . "- Compiled before matching_note_scope [learning-note.b]\n"
            . "  The earlier case's scope also named (historical evidence, not by themselves required changes): docs/old.md\n"
            . "- Two lines [learning-note.c]\n"
            . "  Root cause in the earlier case: Cause.\n"
            . "  The earlier case's scope also named (historical evidence, not by themselves required changes): src/B .php, src/C.php\n",
            $text,
        );
    }

    public function testCompiledBriefingWithoutFinalSelectionIsReportedAsEligibleNotRendered(): void
    {
        $this->writeNote(['src/CloseGate.php'], 'src/CloseGate.php');
        $this->agentLoop(['workflow', 'plan', 'GATE-3', '--by', 'tester', '--file', 'src/CloseGate.php', '--goal', 'Fix the close gate.', '--validation', 'php -l src/CloseGate.php']);
        $this->agentLoop(['workflow', 'approve', 'GATE-3', '--revision', '1', '--by', 'tester']);
        $compiled = $this->json($this->agentLoop(['enter', 'GATE-3', '--format=json']));
        $projection = $compiled['learning_precedents'] ?? null;
        self::assertIsArray($projection);
        self::assertSame('selected', $projection['status']);

        $report = $this->root . '/.agent-loop/recall/GATE-3/selection-report.json';
        self::assertFileExists($report);
        unlink($report);

        $payload = $this->json($this->agentLoop(['enter', 'GATE-3', '--format=json'], expectSuccess: false));
        $projection = $payload['learning_precedents'] ?? null;
        self::assertIsArray($projection);
        self::assertSame('compiled_recall', $projection['source']);
        self::assertSame('eligible', $projection['status'], 'without the final selection a note must not be reported as rendered');
        self::assertIsString($projection['message']);
        self::assertStringContainsString('final selection is unavailable', $projection['message']);
    }

    public function testUnrelatedScopeNamesNoPrecedent(): void
    {
        $this->writeNote(['src/CloseGate.php'], 'src/CloseGate.php');

        $plan = $this->json($this->agentLoop(['workflow', 'plan', 'OTHER-1', '--by', 'tester', '--file', 'src/Unrelated.php', '--goal', 'Touch something else.', '--validation', 'php -l src/Unrelated.php', '--format=json']));

        self::assertArrayNotHasKey('learning_precedents', $plan);
        self::assertArrayNotHasKey('learning_precedents', $this->json($this->agentLoop(['enter', 'OTHER-1', '--format=json'], expectSuccess: false)));
    }

    public function testMissingNoteEvidenceIsReportedBeforeApprovalInsteadOfAtCompilation(): void
    {
        $this->writeNote(['src/CloseGate.php'], 'src/Deleted.php');

        $plan = $this->json($this->agentLoop(['workflow', 'plan', 'GATE-2', '--by', 'tester', '--file', 'src/CloseGate.php', '--goal', 'Fix the close gate.', '--validation', 'php -l src/CloseGate.php', '--format=json']));

        $precedents = $plan['learning_precedents'] ?? null;
        self::assertIsArray($precedents);
        self::assertSame('blocked', $precedents['status']);
        self::assertSame([], $precedents['precedents']);
        self::assertIsString($precedents['message']);
        self::assertStringContainsString(self::NOTE_ID, $precedents['message']);
    }

    /**
     * @param array<string, mixed> $payload
     * @param list<string> $noteScope
     * @param list<string> $matchingNoteScope
     */
    private function assertNamesPrecedent(array $payload, string $source, ?string $rootCause = 'The gate inspects one bundle.', array $noteScope = ['src/CloseGate.php'], array $matchingNoteScope = ['src/CloseGate.php']): void
    {
        $projection = $payload['learning_precedents'] ?? null;
        self::assertIsArray($projection);
        self::assertSame($source, $projection['source']);
        self::assertSame('selected', $projection['status']);
        self::assertSame('historical_precedent_not_instruction', $projection['use']);
        self::assertSame([[
            'note_id' => self::NOTE_ID,
            'pattern_key' => 'workflow.close_gate.multi_plan_bundles',
            'title' => 'The close gate must see every edit bundle a multi-plan task produced',
            'guidance' => 'Enumerate every per-plan bundle of the task.',
            'root_cause' => $rootCause,
            'matching_task_files' => ['src/CloseGate.php'],
            'note_scope' => $noteScope,
            'matching_note_scope' => $matchingNoteScope,
        ]], $projection['precedents']);
    }

    /**
     * @param list<string> $scope
     * @param array<string, string|null> $content overrides of the note's content fields; null removes one
     */
    private function writeNote(array $scope, string $evidencePath, array $content = []): void
    {
        $evidence = $this->root . '/' . $evidencePath;
        $note = [
            'schema_version' => '1.0',
            'id' => self::NOTE_ID,
            'pattern_key' => 'workflow.close_gate.multi_plan_bundles',
            'status' => 'active',
            'scope' => $scope,
            'tags' => [],
            'source_findings' => [self::FINDING_ID],
            'source_proposals' => [],
            'validation_case' => ['given' => 'a multi-plan task', 'when' => 'close runs', 'then' => 'every bundle is checked'],
            'repository_evidence' => [[
                'source_ref' => $evidencePath,
                'sha256' => is_file($evidence) ? hash_file('sha256', $evidence) : str_repeat('0', 64),
            ]],
            'content' => [
                'title' => 'The close gate must see every edit bundle a multi-plan task produced',
                'context' => 'One bundle per applied plan.',
                'guidance' => 'Enumerate every per-plan bundle of the task.',
                'why_it_works' => 'The gate judges the real applied plans.',
                'when_to_apply' => 'When changing the edit-verification gate.',
                'when_not_to_apply' => 'For tasks without edit plans.',
                'verification' => 'Regression tests with several bundles.',
                'symptoms' => 'A failed plan closes.',
                'failed_approaches' => [],
                'root_cause' => 'The gate inspects one bundle.',
                'examples' => [],
            ],
            'created_at' => '2026-09-17T00:00:00+00:00',
            'updated_at' => '2026-09-17T00:00:00+00:00',
            'retired_reason' => null,
        ];
        $note['content'] = array_filter(array_replace($note['content'], $content), static fn (mixed $value): bool => $value !== null);
        $this->writeJson('.agent-loop/learning/notes/active/' . self::NOTE_ID . '.json', $note);
    }

    private function writeFinding(): void
    {
        $this->writeJson('.agent-loop/learning/findings/validated/' . self::FINDING_ID . '.json', [
            'id' => self::FINDING_ID,
            'task_id' => 'GATE-0',
            'session' => 'gate-0',
            'created_at' => '2026-09-16T05:07:47+00:00',
            'created_by' => 'tester',
            'scope' => [],
            'observation' => 'A multi-plan task could not close although every bundle passed.',
            'hypothesis' => 'The gate resolves one bundle per task.',
            'validated_conclusion' => 'Confirmed: sibling bundles are invisible to the gate.',
            'confidence' => 'high',
            'validation_status' => 'validated',
            'status' => 'validated',
            'sensitivity' => 'internal',
            'evidence' => [['type' => 'runtime_observation', 'summary' => 'Three bundles passed; close failed.']],
        ]);
    }

    /** @param array<string, mixed> $data */
    private function writeJson(string $relative, array $data): void
    {
        $path = $this->root . '/' . $relative;
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0o775, true);
        }
        file_put_contents($path, json_encode($data, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n");
    }

    /** @param list<string> $args */
    private function agentLoop(array $args, bool $expectSuccess = true): string
    {
        if ($args[0] === 'enter') {
            ManualProfileLifecycleFixture::beforeEnter($this->root, $args[1]);
        }
        $pipes = [];
        $process = proc_open(
            [PHP_BINARY, '-d', 'error_reporting=24575', dirname(__DIR__) . '/bin/agent-loop', ...$args],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $this->root,
        );
        if (!is_resource($process)) {
            throw new RuntimeException('Unable to start agent-loop.');
        }
        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        self::assertIsString($stdout);
        self::assertIsString($stderr);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit = proc_close($process);
        if ($expectSuccess) {
            self::assertSame(0, $exit, implode(' ', $args) . "\n" . $stdout . $stderr);
        }

        return $stdout;
    }

    /** @return array<string, mixed> */
    private function json(string $output): array
    {
        $decoded = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);
        $payload = [];
        foreach ($decoded as $key => $value) {
            self::assertIsString($key);
            $payload[$key] = $value;
        }

        return $payload;
    }

    private function removeTree(string $directory): void
    {
        if (!is_dir($directory)) {
            return;
        }
        foreach (new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($directory, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        ) as $item) {
            if (!$item instanceof SplFileInfo) {
                continue;
            }
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($directory);
    }
}
