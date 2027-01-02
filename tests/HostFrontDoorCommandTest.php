<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use voku\AgentLearning\RunLearningDecisionStatus;
use voku\AgentLearning\RunLearningDecisionStore;
use voku\AgentLoop\Run\GovernedRunStore;
use voku\AgentLoop\Run\RunVerificationReceiptStore;
use voku\AgentLoop\Workflow\HumanReviewDiffCollector;
use voku\AgentLoop\Workflow\AcceptanceCriteriaPrompt;
use voku\AgentLoop\Workflow\HostFrontDoorCommand;
use voku\AgentLoop\Workflow\ImplementationSnapshot;
use voku\AgentLoop\Workflow\PostExecutionEvidenceBoundary;
use voku\AgentLoop\Workflow\ReviewAcknowledgementStore;
use voku\AgentLoop\Workflow\TaskContractStore;
use voku\AgentLoop\Workflow\WorkflowDecisionTerminalRenderer;
use voku\AgentLoop\Workflow\WorkflowPlanCommand;
use voku\AgentLoop\Workflow\WorkflowReviewReportReader;
use voku\AgentRecallCompiler\OperatingPromptCatalog;
use voku\AgentRecallCompiler\OperatingPromptRequest;
use voku\AgentSession\Session;
use voku\AgentSession\SessionStatus;
use voku\AgentSession\SessionStore;
use voku\AgentSession\ValidationEvidenceStore;
use voku\AgentSession\ValidationStatus;
use voku\AgentLoop\Tests\Support\ManualProfileLifecycleFixture;

final class HostFrontDoorCommandTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/agent-loop-host-front-door-' . bin2hex(random_bytes(4));
        if (!mkdir($this->root, 0o775, true) && !is_dir($this->root)) {
            throw new RuntimeException('Unable to create test root: ' . $this->root);
        }
    }

    protected function tearDown(): void
    {
        $this->removeTree($this->root);
    }

    public function testEnterMissingWorkflowIsReadOnlyAndPointsToCanonicalPlanAction(): void
    {
        $before = $this->snapshotFiles();
        $result = $this->runBinary(['enter', 'ABC-123', '--details', '--format=json']);

        self::assertSame(1, $result['exit'], $result['stderr']);
        $payload = $this->json($result['stdout']);
        self::assertSame('enter', $payload['command']);
        self::assertFalse($payload['mutation_ready']);
        self::assertSame('unplanned', $payload['manifest']['mode']);
        self::assertStringContainsString('workflow plan ABC-123', $payload['next_action']);
        self::assertSame([
            'executable' => 'agent-loop',
            'arguments' => [
                'workflow',
                'plan',
                'ABC-123',
                '--by',
                '<actor>',
                '--file',
                '<path>',
                '--goal',
                '<goal>',
                '--validation',
                '<validation>',
            ],
            'template' => true,
        ], $payload['next_action_invocation']);
        self::assertSame($payload['manifest']['next_action_invocation'], $payload['next_action_invocation']);
        self::assertSame($before, $this->snapshotFiles(), 'enter must not create or modify workflow state.');
    }

    public function testEnterOffersTheAcceptanceCriteriaRecipeOnlyWithAPlanTemplate(): void
    {
        $recipe = OperatingPromptCatalog::bundled()->preview(new OperatingPromptRequest(AcceptanceCriteriaPrompt::RECIPE));
        self::assertTrue($recipe->validation->valid, implode('; ', $recipe->validation->errors));
        self::assertIsString($recipe->content);
        $expected = [
            'owner' => 'agent-recall-compiler',
            'recipe' => 'acceptance-criteria',
            'authority' => 'none',
            'level' => $recipe->level,
            'content' => $recipe->content,
            'template_sha256' => $recipe->templateSha256,
            'error' => null,
        ];
        $contentLines = explode("\n", $recipe->content);
        self::assertGreaterThan(1, count($contentLines));
        $textBlock = "agent-recall-compiler recipe acceptance-criteria (authority none):\n";
        foreach ($contentLines as $line) {
            $textBlock .= ($line === '' ? '' : '  ' . $line) . "\n";
        }

        // No Contract yet: the next action is the plan template, and the recipe comes with it.
        $missing = $this->json($this->runBinary(['enter', 'CRIT-1', '--format=json'])['stdout']);
        self::assertSame(['workflow', 'plan', 'CRIT-1', '--by'], array_slice($missing['next_action_invocation']['arguments'], 0, 4));
        self::assertTrue($missing['next_action_invocation']['template']);
        self::assertSame($expected, $missing['references']['acceptance_criteria_prompt']);
        self::assertStringContainsString($textBlock, $this->runBinary(['enter', 'CRIT-1'])['stdout']);

        // A planned Contract waits for its approval: another next action, so the recipe is absent.
        (new TaskContractStore($this->root))->create('CRIT-1', 'Change Foo.', ['src/Foo.php'], [], ['vendor/bin/phpunit'], 'fixture-planner');
        $planned = $this->json($this->runBinary(['enter', 'CRIT-1', '--format=json'])['stdout']);
        self::assertSame('decision_required', $planned['next_action_kind']);
        self::assertArrayNotHasKey('acceptance_criteria_prompt', $planned['references'] ?? []);
        self::assertStringNotContainsString('recipe acceptance-criteria', $this->runBinary(['enter', 'CRIT-1'])['stdout']);

        // A change request asks for a revised plan: the supersede template brings the recipe back.
        $requested = $this->runBinary(['workflow', 'request-changes', 'CRIT-1', '--revision', '1', '--by', 'lars', '--reason', 'Name the checked output.']);
        self::assertSame(0, $requested['exit'], $requested['stderr']);
        $changeRequested = $this->json($this->runBinary(['enter', 'CRIT-1', '--format=json'])['stdout']);
        self::assertSame(['workflow', 'plan', 'CRIT-1', '--supersede'], array_slice($changeRequested['next_action_invocation']['arguments'], 0, 4));
        self::assertSame($expected, $changeRequested['references']['acceptance_criteria_prompt']);
        self::assertSame(['revision' => 1, 'requested_by' => 'lars', 'reason_in_own_words' => 'Name the checked output.'], $changeRequested['change_request']);
        $text = $this->runBinary(['enter', 'CRIT-1'])['stdout'];
        self::assertStringContainsString($textBlock, $text);
        self::assertStringContainsString("\nChanges requested by lars on revision 1, in the person's own words: Name the checked output.\n", $text);
    }

    public function testWorkflowStatusProjectsTypedNextActionInvocationAlongsideLegacyAction(): void
    {
        $result = $this->runBinary(['workflow', 'status', 'ABC-123', '--details', '--format=json']);

        self::assertSame(0, $result['exit'], $result['stderr']);
        $payload = $this->json($result['stdout']);
        self::assertSame([
            'arguments' => [
                'workflow',
                'plan',
                'ABC-123',
                '--by',
                '<actor>',
                '--file',
                '<path>',
                '--goal',
                '<goal>',
                '--validation',
                '<validation>',
            ],
            'executable' => 'agent-loop',
            'template' => true,
        ], $payload['policy']['next_action_invocation']);
        self::assertSame(
            $payload['policy']['next_action_invocation'],
            $payload['manifest']['next_action_invocation'],
        );
    }

    public function testOnATerminalThePendingDecisionIsTheLastThingEnterAndFinishPrint(): void
    {
        // A Run whose Contract is revised waits for the approval of revision 2. Enter then prints a row after the
        // decision (the manifest's disagreement), and so does finish (a LearningNote that Recall withheld).
        $this->prepareGovernedRun();
        file_put_contents($this->root . '/.agent-loop/recall/ABC-123/facts.json', json_encode([
            'schema_version' => '1.0',
            'bundle_sha256' => str_repeat('a', 64),
            'facts' => [[
                'type' => 'learning_precedent',
                'source_ref' => 'agent-learning:learning-note.2026-09-10.170d09',
                'scope' => ['./src'],
                'payload' => ['note_id' => 'learning-note.2026-09-10.170d09', 'pattern_key' => 'roles.desired_state', 'evidence_state' => 'review_needed', 'matching_task_files' => ['src/Foo.php'], 'matching_note_scope' => ['./src'], 'render' => false],
            ]],
        ], JSON_THROW_ON_ERROR));
        $run = function (string $command, WorkflowDecisionTerminalRenderer|false|null $terminal, string ...$options): string {
            ob_start();
            try {
                (new HostFrontDoorCommand($this->root, terminal: $terminal))->run($command, ['ABC-123', ...array_values($options)]);
            } finally {
                $output = (string) ob_get_clean();
            }

            return $output;
        };
        ob_start();
        (new WorkflowPlanCommand($this->root))->run(['ABC-123', '--by', 'lars', '--supersede', '--file', 'src/Foo.php', '--goal', 'Exercise the host front door again.', '--validation', 'vendor/bin/phpunit']);
        ob_end_clean();
        $terminal = new WorkflowDecisionTerminalRenderer(80, 60, false);

        foreach (['enter' => "\nDisagreements: 1\n", 'finish' => "\nLearning maintenance (advisory): "] as $command => $row) {
            // Not a terminal: the decision first, the command's other rows after it, as before.
            $plain = $run($command, null);
            self::assertStringContainsString("\n\nDecision: Approve Contract ABC-123 revision 2?\n", $plain, $command);
            self::assertGreaterThan(strpos($plain, "\nCommands:\n"), strpos($plain, $row), $plain);
            self::assertSame($plain, $run($command, false), $command);

            // A terminal: the same rows, the decision last.
            $text = $run($command, $terminal);
            self::assertMatchesRegularExpression('/\n  Full card +agent-loop enter ABC-123 --details\n$/', $text, $command);
            self::assertLessThan(strpos($text, "\n\n? Approve Contract ABC-123 revision 2?\n"), strpos($text, $row), $text);
            self::assertSame(1, substr_count($text, '? Approve Contract ABC-123 revision 2?'), $command);

            // --details asks for everything: the full card follows the brief, and the order stays as it is.
            $details = $run($command, $terminal, '--details');
            self::assertGreaterThan(strpos($details, "\n\n? Approve Contract ABC-123 revision 2?\n"), strpos($details, $row), $details);
        }
    }

    public function testEnterTextShowsTheDecisionAndApprovalBoundaryBeforeNextAction(): void
    {
        $goal = 'Show this complete goal before an approver is asked to decide.';
        (new TaskContractStore($this->root))->create(
            'TEXT-1',
            $goal,
            ['src/Foo.php'],
            [],
            ['vendor/bin/phpunit'],
            'fixture-planner',
        );

        // Default text: the brief states the goal, the scope and the approval boundary before the choices'
        // commands, and each command prints once.
        $short = $this->runBinary(['enter', 'TEXT-1']);
        self::assertSame(2, $short['exit'], $short['stderr']);
        $approve = 'agent-loop workflow approve TEXT-1 --revision 1 --by <named-actor>' . ApprovalCommandDigest::suffix($this->root, 'TEXT-1');
        self::assertStringStartsWith("agent-loop enter TEXT-1\nRun: task:TEXT-1:planned\nState: incomplete\n\nDecision: Approve Contract TEXT-1 revision 1?\n\nAbout this change: not written for the current state yet.", $short['stdout']);
        self::assertStringContainsString("\n\nGoal: " . $goal . "\nMay change: src/Foo.php\n", $short['stdout']);
        $shortAuthority = strpos($short['stdout'], "What approval authorizes: work only within the Contract scope. It does not approve the\n  implementation, validation results, or Learning.");
        $shortNext = strpos($short['stdout'], "\nFull card: agent-loop enter TEXT-1 --details\n\nCommands:\n  Approve: " . $approve . "\n");
        self::assertNotFalse($shortAuthority, $short['stdout']);
        self::assertNotFalse($shortNext, $short['stdout']);
        self::assertLessThan($shortNext, $shortAuthority, $short['stdout']);
        self::assertSame(1, substr_count($short['stdout'], $approve), $short['stdout']);
        // The brief names the choices; their effects are in the full card.
        self::assertStringContainsString("\nChoices: Approve · Request changes · ", $short['stdout']);
        foreach (['Decision required:', "\nDetails:\n", 'Contract details:', "\nContext:\n", 'Next: agent-loop workflow approve'] as $detail) {
            self::assertStringNotContainsString($detail, $short['stdout']);
        }

        // --details: the full card follows the brief, before the Next action.
        $result = $this->runBinary(['enter', 'TEXT-1', '--details']);

        self::assertSame(2, $result['exit'], $result['stderr']);
        $goalOffset = strpos($result['stdout'], "Decision required: Contract approval\nTask: TEXT-1\nRevision: 1\nGoal:\n  " . $goal);
        $scopeOffset = strpos($result['stdout'], "May change:\n  - src/Foo.php");
        $authorityOffset = strpos($result['stdout'], 'What approval authorizes: work only within the Contract scope. It does not approve the implementation, validation results, or Learning.');
        $nextOffset = strpos($result['stdout'], 'Next: agent-loop workflow approve TEXT-1 --revision 1 --by <named-actor>');
        self::assertNotFalse($goalOffset, $result['stdout']);
        self::assertNotFalse($scopeOffset, $result['stdout']);
        self::assertNotFalse($authorityOffset, $result['stdout']);
        self::assertNotFalse($nextOffset, $result['stdout']);
        self::assertLessThan($nextOffset, $scopeOffset, $result['stdout']);
        self::assertLessThan($nextOffset, $authorityOffset, $result['stdout']);
        self::assertLessThan($nextOffset, $goalOffset, $result['stdout']);
        self::assertStringContainsString('Request changes: Describe what must change.', $result['stdout']);
        self::assertStringContainsString('Reject: Record a rejection and reason.', $result['stdout']);
    }

    public function testEnterPresentsConflictingAttributionBeforeApprovalAction(): void
    {
        if (!mkdir($this->root . '/src', 0o775, true) && !is_dir($this->root . '/src')) {
            throw new RuntimeException('Unable to create source directory.');
        }
        file_put_contents($this->root . '/src/Foo.php', "<?php\nfinal class Foo {}\n");

        $contracts = new TaskContractStore($this->root);
        $contracts->create(
            'CARD-CONFLICT',
            'Keep the prior behavior declaration visible.',
            ['src/Foo.php'],
            [],
            ['vendor/bin/phpunit'],
            'planner',
            acceptanceCriteria: ['While listening, the camera stops and the view closes after RECOGNISE_IDLE_MS without a hand seen; a hand seen restarts the wait'],
        );
        $contracts->approve('CARD-CONFLICT', 'project-owner', 1);
        $contracts->revise(
            'CARD-CONFLICT',
            'Present the current candidate.',
            ['src/Foo.php'],
            [],
            ['vendor/bin/phpunit'],
            "Lars Moelleken (owner decisions in session, 2026-11-25: tiles stay on idle, board's voice lines)",
            acceptanceCriteria: ['While listening, the camera stops and the view closes after RECOGNISE_IDLE_MS without a hand seen; a hand seen restarts the wait'],
        );

        $result = $this->runBinary(['enter', 'CARD-CONFLICT', '--details']);

        self::assertSame(2, $result['exit'], $result['stderr']);
        $previous = strpos($result['stdout'], 'Previous acceptance criteria:');
        $ownerNote = strpos($result['stdout'], 'Contract attribution text (self-asserted; identity and intent are not authenticated):');
        $clarification = strpos($result['stdout'], 'Clarification before approval:');
        $approval = strpos($result['stdout'], 'Approval action: agent-loop workflow approve CARD-CONFLICT --revision 2 --by <named-actor>');
        self::assertNotFalse($previous, $result['stdout']);
        self::assertNotFalse($ownerNote, $result['stdout']);
        self::assertNotFalse($clarification, $result['stdout']);
        self::assertNotFalse($approval, $result['stdout']);
        self::assertLessThan($ownerNote, $previous);
        self::assertLessThan($clarification, $ownerNote);
        self::assertLessThan($approval, $clarification);
        self::assertStringContainsString('While listening, the camera stops and the view closes after RECOGNISE_IDLE_MS without a hand seen; a hand seen restarts the wait', $result['stdout']);
        self::assertStringContainsString("Lars Moelleken (owner decisions in session, 2026-11-25: tiles stay on idle, board's voice lines)", $result['stdout']);
        self::assertStringContainsString('pause before approval and ask what behavior is intended', $result['stdout']);
    }

    public function testEnterJsonRemainsOneDocumentWhileRecallIsPrepared(): void
    {
        $docsDirectory = $this->root . '/docs';
        if (!mkdir($docsDirectory, 0o775, true) && !is_dir($docsDirectory)) {
            throw new RuntimeException('Unable to create docs directory.');
        }
        file_put_contents($docsDirectory . '/note.txt', "current\n");
        if (!mkdir($this->root . '/.agent-loop/learning', 0o775, true) && !is_dir($this->root . '/.agent-loop/learning')) {
            throw new RuntimeException('Unable to create learning root.');
        }

        $contracts = new TaskContractStore($this->root);
        $contracts->create(
            'JSON-1',
            'Prepare one bounded text change.',
            ['docs/note.txt'],
            [],
            ['php -r "exit(0);"'],
            'lars',
        );
        $contracts->approve('JSON-1', 'lars', $contracts->load('JSON-1')->revision);

        $result = $this->runBinary(['enter', 'JSON-1', '--details', '--format=json']);

        self::assertSame(0, $result['exit'], $result['stderr']);
        $payload = $this->json($result['stdout']);
        self::assertSame('enter', $payload['command']);
        self::assertSame('JSON-1', $payload['task_id']);
        self::assertTrue($payload['mutation_ready']);
        self::assertSame('compiled', $payload['manifest']['references']['recall']['state']);
        self::assertFileExists($this->root . '/.agent-loop/recall/JSON-1/meta.json');
    }

    public function testEnterReportsMutationReadyFromExistingGovernedOwnerArtifacts(): void
    {
        $this->prepareGovernedRun();
        $before = $this->snapshotFiles();

        $result = $this->runBinary(['enter', 'ABC-123', '--details', '--format=json', '--max-lines=40', '--max-bytes=4096']);

        self::assertSame(0, $result['exit'], $result['stderr']);
        $payload = $this->json($result['stdout']);
        self::assertTrue($payload['mutation_ready']);
        self::assertSame('governed', $payload['manifest']['mode']);
        self::assertSame('approved', $payload['manifest']['references']['contract']['state']);
        self::assertSame('current', $payload['manifest']['references']['approval']['state']);
        self::assertSame('active', $payload['manifest']['references']['session']['state']);
        self::assertSame('compiled', $payload['manifest']['references']['recall']['state']);
        self::assertSame('not_required', $payload['manifest']['references']['execution_contract']['state']);
        self::assertSame($payload['manifest']['next_action'], $payload['next_action']);
        self::assertSame('ABC-123', $payload['context']['task_id']);
        self::assertLessThanOrEqual(40, count($payload['context']['lines']));
        self::assertSame($before, $this->snapshotFiles(), 'enter must not modify governed workflow artifacts.');
    }

    public function testOpenLineNotesOfTheTaskAreNamedAndChangeNothingElse(): void
    {
        $this->prepareGovernedRun(withCloseEvidence: true);
        $plain = $this->json($this->runBinary(['enter', 'ABC-123', '--format=json'])['stdout']);
        self::assertStringNotContainsString('line_notes', json_encode($plain, JSON_THROW_ON_ERROR));
        file_put_contents($this->root . '/noted.txt', "one\n");
        foreach (['ABC-123', 'OTHER-1'] as $task) {
            self::assertSame(0, $this->runBinary(['line-notes', 'add', '--file=noted.txt', '--line=1', '--text=Why?', '--by=Lars', '--task=' . $task])['exit']);
        }
        unlink($this->root . '/noted.txt');

        $enter = $this->json($this->runBinary(['enter', 'ABC-123', '--format=json'])['stdout']);
        $warnings = array_values(array_filter($enter['warnings'], static fn (array $warning): bool => $warning['code'] === 'enter.line_notes_open'));
        self::assertCount(1, $warnings);
        self::assertStringContainsString('1 open note(s)', $warnings[0]['message']);
        self::assertSame($plain['next_action'], $enter['next_action']);

        $finish = $this->json($this->runBinary(['finish', 'ABC-123', '--format=json'])['stdout']);
        self::assertTrue($finish['complete']);
        self::assertSame(['finish.line_notes_open'], array_column($finish['warnings'], 'code'));
        self::assertStringContainsString('[WARN] The developer left 1 open note(s)', $this->runBinary(['finish', 'ABC-123'])['stdout']);
    }

    public function testReadyToCloseCannotReopenMutationAndFinishClosesOrdinaryRun(): void
    {
        [, $session] = $this->prepareGovernedRun(withCloseEvidence: true);
        $before = $this->snapshotFiles();

        $entry = $this->runBinary(['enter', 'ABC-123', '--details', '--format=json']);

        self::assertSame(0, $entry['exit'], $entry['stderr']);
        $entryPayload = $this->json($entry['stdout']);
        self::assertFalse($entryPayload['mutation_ready']);
        self::assertSame('ready_to_close', $entryPayload['manifest']['state']);
        self::assertSame($before, $this->snapshotFiles(), 'enter must stay read-only and must not reopen mutation after verification.');

        $ready = $this->runBinary(['finish', 'ABC-123', '--details', '--format=json']);

        self::assertSame(0, $ready['exit'], $ready['stderr']);
        $readyPayload = $this->json($ready['stdout']);
        self::assertTrue($readyPayload['complete']);
        self::assertSame('complete', $readyPayload['manifest']['state']);
        self::assertSame('none', $readyPayload['next_action']);
        self::assertSame('none', $readyPayload['next_action_kind']);
        // An optional human prompt must not appear as a machine-contract step.
        self::assertArrayNotHasKey('human_finding_capture', $readyPayload);
        self::assertSame(
            SessionStatus::DONE,
            (new SessionStore())->load($this->root . '/.agent-loop/sessions', $session->id)->status,
        );
        self::assertNotNull((new RunVerificationReceiptStore($this->root))->find('ABC-123'));

        $afterClose = $this->snapshotFiles();
        $complete = $this->runBinary(['finish', 'ABC-123', '--details', '--format=json']);

        self::assertSame(0, $complete['exit'], $complete['stderr']);
        $completePayload = $this->json($complete['stdout']);
        self::assertTrue($completePayload['complete']);
        self::assertSame('complete', $completePayload['manifest']['state']);
        self::assertSame('none', $completePayload['next_action']);
        self::assertSame('none', $completePayload['next_action_kind']);
        self::assertArrayNotHasKey('human_finding_capture', $completePayload);

        $text = $this->runBinary(['finish', 'ABC-123']);
        self::assertSame(0, $text['exit'], $text['stderr']);
        self::assertStringContainsString('Optional: if this run exposed a reusable lesson, record a Finding:', $text['stdout']);
        self::assertStringContainsString('agent-loop learn capture --task ABC-123 --by <actor>', $text['stdout']);
        self::assertSame($afterClose, $this->snapshotFiles(), 'finish must be read-only after completion.');
    }

    public function testFinishSurfacesEvidenceSuppressedPrecedentsWithoutChangingLifecycle(): void
    {
        $this->prepareGovernedRun(withCloseEvidence: true);
        $precedent = static fn (string $noteId, string $state, bool $render): array => [
            'type' => 'learning_precedent',
            'source_ref' => 'agent-learning:' . $noteId,
            'scope' => ['./src', 'docs/roles.md'],
            'payload' => [
                'note_id' => $noteId,
                'pattern_key' => 'roles.desired_state',
                'title' => 'Store member-scoped rights as desired state',
                'evidence_state' => $state,
                'matching_task_files' => ['src/Foo.php'],
                'matching_note_scope' => ['./src'],
                'render' => $render,
            ],
        ];
        file_put_contents($this->root . '/.agent-loop/recall/ABC-123/facts.json', json_encode([
            'schema_version' => '1.0',
            'bundle_sha256' => str_repeat('a', 64),
            'facts' => [
                $precedent('learning-note.2026-09-10.170d09', 'review_needed', false),
                $precedent('learning-note.2026-09-19.4d79e6', 'current', true),
            ],
        ], JSON_THROW_ON_ERROR));

        $json = $this->runBinary(['finish', 'ABC-123', '--details', '--format=json']);

        self::assertSame(0, $json['exit'], $json['stderr']);
        $payload = $this->json($json['stdout']);
        self::assertTrue($payload['complete']);
        self::assertSame('complete', $payload['manifest']['state']);
        self::assertSame('none', $payload['next_action']);
        self::assertArrayNotHasKey('blockers', $payload);
        self::assertSame(
            [[
                'note_id' => 'learning-note.2026-09-10.170d09',
                'pattern_key' => 'roles.desired_state',
                'evidence_state' => 'review_needed',
                'matching_task_files' => ['src/Foo.php'],
                'note_scope' => ['./src', 'docs/roles.md'],
                'matching_note_scope' => ['./src'],
                'message' => 'LearningNote learning-note.2026-09-10.170d09 matched src/Foo.php but was withheld from Recall (review_needed). If you know whether its lesson still holds after this change, republish it with current evidence or retire it through the Learning owner.',
                'review_command' => 'agent-learning-note review learning-note.2026-09-10.170d09',
            ]],
            $payload['learning_maintenance'],
        );

        $before = $this->snapshotFiles();
        $text = $this->runBinary(['finish', 'ABC-123']);

        self::assertSame(0, $text['exit'], $text['stderr']);
        self::assertStringContainsString('Learning maintenance (advisory): LearningNote learning-note.2026-09-10.170d09 matched src/Foo.php', $text['stdout']);
        self::assertStringContainsString('agent-learning-note review learning-note.2026-09-10.170d09', $text['stdout']);
        self::assertStringNotContainsString('4d79e6', $text['stdout']);
        self::assertSame($before, $this->snapshotFiles(), 'the maintenance hint must not mutate anything.');
    }

    public function testFinishOmitsLearningMaintenanceWhenNothingWasSuppressed(): void
    {
        $this->prepareGovernedRun(withCloseEvidence: true);

        $result = $this->runBinary(['finish', 'ABC-123', '--format=json']);

        self::assertSame(0, $result['exit'], $result['stderr']);
        self::assertArrayNotHasKey('learning_maintenance', $this->json($result['stdout']));
    }

    public function testQuickRequiresGoalAndFile(): void
    {
        $result = $this->runBinary(['quick']);
        self::assertSame(1, $result['exit']);
        self::assertStringContainsString('requires a goal description', $result['stderr']);

        $resultNoFile = $this->runBinary(['quick', 'Fix a typo']);
        self::assertSame(1, $resultNoFile['exit']);
        self::assertStringContainsString('requires at least one --file', $resultNoFile['stderr']);
    }

    public function testEnterFinishAndQuickTreatHelpAnywhereAsHelp(): void
    {
        foreach ([
            ['enter', 'ABC-123', '--help'],
            ['finish', '--help'],
            ['finish', 'ABC-123', '-h'],
            ['quick', '--help'],
            ['quick', 'Fix a typo', '--file=src/Foo.php', '--help'],
        ] as $args) {
            $result = $this->runBinary($args);
            self::assertSame(0, $result['exit'], implode(' ', $args) . "\n" . $result['stderr']);
            self::assertStringContainsString('Usage: agent-loop ' . $args[0], $result['stdout'], implode(' ', $args));
            self::assertStringNotContainsString('Unknown option: --help', $result['stderr'] . $result['stdout']);
        }

        $enter = $this->runBinary(['enter', 'ABC-123', '--help']);
        self::assertStringContainsString('Example: agent-loop enter ABC-123 --format=json', $enter['stdout']);
        $finish = $this->runBinary(['finish', 'ABC-123', '--help']);
        self::assertStringContainsString('Example: agent-loop finish ABC-123 --format=json', $finish['stdout']);
    }

    /** An agent reads this instead of a skill, so it holds the rules, the way out and nothing else. */
    public function testQuickHelpStatesWhenItFitsAndTheWayOut(): void
    {
        $result = $this->runBinary(['quick', '--help']);

        self::assertSame(0, $result['exit'], $result['stderr']);
        self::assertLessThan(1200, strlen($result['stdout']));
        foreach ([
            'that the developer asked for in this conversation. Nobody approves or reviews it.',
            'Only if all this holds, else use agent-loop workflow plan:',
            'at most 2 existing files and the CHANGELOG (added for you), 60 lines added plus removed',
            'nothing left to decide',
            'no change, even if requested, to a public interface (names, parameters, types), dependency,',
            'If a point above does not hold or is unclear, do not edit:',
            'before you read the code',
            'agent-loop workflow plan <task-id> --supersede',
            'agent-loop finish <task-id>',
            '--verify',
            '--details',
            'leave it out: nobody approved',
        ] as $rule) {
            self::assertStringContainsString($rule, $result['stdout']);
        }
        self::assertDirectoryDoesNotExist($this->root . '/.agent-loop/contracts');
    }

    /**
     * An unchanged signature alone does not keep a public contract, so both places that state the rule say what else
     * stays. "unrelated" stands only before results, exceptions and side effects, because the request may correct those;
     * security and compatibility requirements stay without an exception. Two wordings failed with real agents: "beyond
     * the requested correction: signatures, ..." let one change a requested signature, and "documented behavior ...
     * stay" stopped plain corrections.
     */
    public function testTheHelpAndTheSkillStateTheSameBoundaryForACorrectionInAPublicInterface(): void
    {
        $help = $this->runBinary(['quick', '--help'])['stdout'];
        $skill = file_get_contents(dirname(__DIR__) . '/resources/skills/agent-loop-task-start/SKILL.md');
        self::assertIsString($skill);

        foreach ([
            'no change, even if requested, to a public interface (names, parameters, types), dependency, persisted data '
                . 'or what a safeguard enforces',
            'the fix keeps security, compatibility requirements and unrelated results, exceptions and side effects',
        ] as $rule) {
            self::assertStringContainsString($rule, (string) preg_replace('/\s+/', ' ', $help));
            self::assertStringContainsString($rule, $skill);
        }
    }

    public function testQuickCreatesApprovedContractPreparesRunAndEnters(): void
    {
        $sourceDirectory = $this->root . '/src';
        if (!mkdir($sourceDirectory, 0o775, true) && !is_dir($sourceDirectory)) {
            throw new RuntimeException('Unable to create source directory.');
        }
        file_put_contents($sourceDirectory . '/QuickTarget.php', "<?php\nfinal class QuickTarget {}\n");
        if (!mkdir($this->root . '/.agent-loop/learning', 0o775, true) && !is_dir($this->root . '/.agent-loop/learning')) {
            throw new RuntimeException('Unable to create learning directory.');
        }
        exec('cd ' . escapeshellarg($this->root) . ' && git init -q -b main && git add -A && git -c user.name=Test -c user.email=test@example.com commit -qm base', result_code: $git);
        self::assertSame(0, $git);

        $result = $this->runBinary([
            'quick',
            'QUICK-1',
            'Fix typo in QuickTarget',
            '--file=src/QuickTarget.php',
            '--verify=php -l src/QuickTarget.php',
            '--format=json',
        ]);

        self::assertSame(0, $result['exit'], $result['stderr']);
        $payload = $this->json($result['stdout']);
        self::assertSame('quick', $payload['command']);
        self::assertSame('QUICK-1', $payload['task_id']);
        self::assertTrue($payload['mutation_ready']);
        self::assertSame(['src/QuickTarget.php'], $payload['scope']);
        self::assertContains('fast_path', (new TaskContractStore($this->root))->load('QUICK-1')->tags);
    }

    public function testQuickFinishAutoClosesCleanFastPath(): void
    {
        $sourceDirectory = $this->root . '/src';
        if (!mkdir($sourceDirectory, 0o775, true) && !is_dir($sourceDirectory)) {
            throw new RuntimeException('Unable to create source directory.');
        }
        file_put_contents($sourceDirectory . '/QuickTarget.php', "<?php\nfinal class QuickTarget {}\n");
        if (!mkdir($this->root . '/.agent-loop/learning', 0o775, true) && !is_dir($this->root . '/.agent-loop/learning')) {
            throw new RuntimeException('Unable to create learning directory.');
        }

        exec('git -C ' . escapeshellarg($this->root) . ' init -b main 2>&1');
        exec('git -C ' . escapeshellarg($this->root) . ' config user.name "Test" 2>&1');
        exec('git -C ' . escapeshellarg($this->root) . ' config user.email "test@example.com" 2>&1');
        exec('git -C ' . escapeshellarg($this->root) . ' add src/QuickTarget.php 2>&1');
        exec('git -C ' . escapeshellarg($this->root) . ' commit -m "Initial commit" 2>&1');

        $quickResult = $this->runBinary([
            'quick',
            'QUICK-FINISH-1',
            'Fix docblock in QuickTarget',
            '--file=src/QuickTarget.php',
            '--verify=php -r "exit(0);"',
            '--details', '--format=json',
        ]);
        self::assertSame(0, $quickResult['exit'], $quickResult['stderr']);

        $finishResult = $this->runBinary(['finish', 'QUICK-FINISH-1', '--details', '--format=json']);
        self::assertSame(0, $finishResult['exit'], $finishResult['stderr']);
        $finishPayload = $this->json($finishResult['stdout']);
        self::assertTrue($finishPayload['complete'], $finishResult['stdout']);
        self::assertSame('complete', $finishPayload['manifest']['state']);
        self::assertSame('none', $finishPayload['next_action']);

        // The reason stands below the warning, so nobody searches the report for a review that quick never planned.
        $summary = $finishPayload['review_presentation']['summary'];
        self::assertSame('warn', $summary['audit_status']);
        $audit = array_search('Blind-spot audit: warn', $summary['lines'], true);
        self::assertIsInt($audit, $finishResult['stdout']);
        self::assertSame([
            '  missing_review_checkpoint: this Run plans no review stage.',
            'The acknowledged digest covers the blind-spot audit only, not the reviewer results.',
        ], array_slice($summary['lines'], $audit + 1, 2));

        // "approved by …" and "Review: warn" alone read like a decision and a review.
        self::assertStringStartsWith('No person and no other agent reviewed this change', $finishPayload['not_reviewed']);
        self::assertStringContainsString("\n" . $finishPayload['not_reviewed'] . "\n", $this->runBinary(['finish', 'QUICK-FINISH-1'])['stdout']);
        $report = $this->runBinary(['workflow', 'report', 'QUICK-FINISH-1'])['stdout'];
        self::assertStringContainsString('approved by fast-path-preapproval (quick, no human approval)', $report);
        self::assertStringContainsString("\nReview: warn (quick, nobody reviewed the change)\n", $report);
    }

    public function testQuickFinishDoesNotAutoCloseWithoutDiffEvidence(): void
    {
        // quick needs a commit. When Git is gone afterwards, the fast-path
        // scope and line ceilings cannot be verified. Unverifiable evidence
        // must not be treated as a clean micro-task.
        $sourceDirectory = $this->root . '/src';
        if (!mkdir($sourceDirectory, 0o775, true) && !is_dir($sourceDirectory)) {
            throw new RuntimeException('Unable to create source directory.');
        }
        file_put_contents($sourceDirectory . '/QuickTarget.php', "<?php\nfinal class QuickTarget {}\n");
        if (!mkdir($this->root . '/.agent-loop/learning', 0o775, true) && !is_dir($this->root . '/.agent-loop/learning')) {
            throw new RuntimeException('Unable to create learning directory.');
        }
        exec('cd ' . escapeshellarg($this->root) . ' && git init -q -b main && git add -A && git -c user.name=Test -c user.email=test@example.com commit -qm base', result_code: $git);
        self::assertSame(0, $git);

        $quickResult = $this->runBinary([
            'quick',
            'QUICK-NODIFF-1',
            'Fix docblock in QuickTarget',
            '--file=src/QuickTarget.php',
            '--verify=php -r "exit(0);"',
            '--format=json',
        ]);
        self::assertSame(0, $quickResult['exit'], $quickResult['stderr']);
        rename($this->root . '/.git', $this->root . '/git-is-gone');

        // An out-of-scope change the fast path would refuse if it could see it.
        file_put_contents($sourceDirectory . '/Undeclared.php', "<?php\nfinal class Undeclared {}\n");

        $finishResult = $this->runBinary(['finish', 'QUICK-NODIFF-1', '--format=json']);
        $finishPayload = $this->json($finishResult['stdout']);
        self::assertFalse($finishPayload['complete'], $finishResult['stdout']);
        self::assertSame(1, $finishResult['exit'], $finishResult['stdout']);
    }

    public function testQuickFinishIgnoresUnchangedPreexistingOutOfScopeChanges(): void
    {
        $sourceDirectory = $this->root . '/src';
        if (!mkdir($sourceDirectory, 0o775, true) && !is_dir($sourceDirectory)) {
            throw new RuntimeException('Unable to create source directory.');
        }
        file_put_contents($sourceDirectory . '/QuickTarget.php', "<?php\nfinal class QuickTarget {}\n");
        if (!mkdir($this->root . '/.agent-loop/learning', 0o775, true) && !is_dir($this->root . '/.agent-loop/learning')) {
            throw new RuntimeException('Unable to create learning directory.');
        }

        exec('git -C ' . escapeshellarg($this->root) . ' init -b main 2>&1');
        exec('git -C ' . escapeshellarg($this->root) . ' config user.name "Test" 2>&1');
        exec('git -C ' . escapeshellarg($this->root) . ' config user.email "test@example.com" 2>&1');
        exec('git -C ' . escapeshellarg($this->root) . ' add src/QuickTarget.php 2>&1');
        exec('git -C ' . escapeshellarg($this->root) . ' commit -m "Initial commit" 2>&1');

        file_put_contents($sourceDirectory . '/Preexisting.php', "<?php\nfinal class Preexisting {}\n");

        $quickResult = $this->runBinary([
            'quick',
            'QUICK-DIRTY-1',
            'Fix docblock in QuickTarget',
            '--file=src/QuickTarget.php',
            '--verify=php -r "exit(0);"',
            '--format=json',
        ]);
        self::assertSame(0, $quickResult['exit'], $quickResult['stderr']);

        file_put_contents($sourceDirectory . '/QuickTarget.php', "<?php\n/** Fixed. */\nfinal class QuickTarget {}\n");

        $finishResult = $this->runBinary(['finish', 'QUICK-DIRTY-1', '--format=json']);
        self::assertSame(0, $finishResult['exit'], $finishResult['stderr']);
        self::assertTrue($this->json($finishResult['stdout'])['complete']);
    }

    public function testQuickFinishFailsClosedWhenScopeViolated(): void
    {
        $sourceDirectory = $this->root . '/src';
        if (!mkdir($sourceDirectory, 0o775, true) && !is_dir($sourceDirectory)) {
            throw new RuntimeException('Unable to create source directory.');
        }
        file_put_contents($sourceDirectory . '/QuickTarget.php', "<?php\nfinal class QuickTarget {}\n");
        if (!mkdir($this->root . '/.agent-loop/learning', 0o775, true) && !is_dir($this->root . '/.agent-loop/learning')) {
            throw new RuntimeException('Unable to create learning directory.');
        }

        exec('git -C ' . escapeshellarg($this->root) . ' init -b main 2>&1');
        exec('git -C ' . escapeshellarg($this->root) . ' config user.name "Test" 2>&1');
        exec('git -C ' . escapeshellarg($this->root) . ' config user.email "test@example.com" 2>&1');
        exec('git -C ' . escapeshellarg($this->root) . ' add src/QuickTarget.php 2>&1');
        exec('git -C ' . escapeshellarg($this->root) . ' commit -m "Initial commit" 2>&1');

        $quickResult = $this->runBinary([
            'quick',
            'QUICK-FAIL-1',
            'Fix docblock in QuickTarget',
            '--file=src/QuickTarget.php',
            '--verify=php -r "exit(0);"',
            '--format=json',
        ]);
        self::assertSame(0, $quickResult['exit'], $quickResult['stderr']);

        file_put_contents($sourceDirectory . '/Undeclared.php', "<?php\nfinal class Undeclared {}\n");

        $finishResult = $this->runBinary(['finish', 'QUICK-FAIL-1', '--format=json']);
        self::assertSame(1, $finishResult['exit']);
        $finishPayload = $this->json($finishResult['stdout']);
        self::assertFalse($finishPayload['complete']);
        self::assertArrayNotHasKey('human_finding_capture', $finishPayload);
        self::assertStringContainsString('Fast-path scope violated: modified undeclared file(s): src/Undeclared.php', $finishResult['stdout']);
    }

    public function testQuickFinishSeesACommittedChangeThatTheWorkingTreeNoLongerShows(): void
    {
        mkdir($this->root . '/src', 0o775, true);
        mkdir($this->root . '/.agent-loop/learning', 0o775, true);
        foreach (['Target', 'Other'] as $class) {
            file_put_contents($this->root . "/src/{$class}.php", "<?php\nfinal class {$class} {}\n");
        }
        exec('cd ' . escapeshellarg($this->root) . ' && git init -q -b main && git config user.name Test && git config user.email test@example.com && git add src && git commit -qm base', result_code: $exit);
        self::assertSame(0, $exit);
        $quick = $this->runBinary(['quick', 'QUICK-HIDDEN', 'Change Target', '--file=src/Target.php', '--verify=php -r "exit(0);"', '--format=json']);
        self::assertSame(0, $quick['exit'], $quick['stdout'] . $quick['stderr']);

        exec('cd ' . escapeshellarg($this->root) . ' && echo "// more" >> src/Other.php && git commit -qam change && git show HEAD~1:src/Other.php > src/Other.php', result_code: $exit);
        self::assertSame(0, $exit);
        $finish = $this->runBinary(['finish', 'QUICK-HIDDEN', '--format=json']);

        self::assertSame(1, $finish['exit']);
        self::assertStringContainsString('Fast-path scope violated: modified undeclared file(s): src/Other.php.', $finish['stdout']);
    }

    /** It said to undo the files of the merge, which takes the other branch's work out of the result. */
    public function testQuickFinishDoesNotAskToUndoWhatAMergeBrought(): void
    {
        $theirs = $this->quickWithMerge();

        $finish = $this->runBinary(['finish', 'QUICK-MERGE', '--format=json']);

        self::assertSame(1, $finish['exit']);
        self::assertStringContainsString('what came from another branch since then (undeclared: src/Other.php). Do not undo that.', $finish['stdout']);
        self::assertStringNotContainsString('Undo your change there', $finish['stdout']);
        self::assertStringContainsString('--base-commit ' . $theirs, $finish['stdout']);
        $plan = $this->runBinary(['workflow', 'plan', 'QUICK-MERGE', '--supersede', '--by', 'lars', '--goal', 'Change Target', '--file', 'src/Target.php', '--validation', 'php -r "exit(0);"', '--base-commit', $theirs]);
        self::assertSame(0, $plan['exit'], $plan['stdout'] . $plan['stderr']);
        $contract = (new TaskContractStore($this->root))->load('QUICK-MERGE');
        self::assertSame($theirs, $contract->baseCommit);
        self::assertSame(['src/Target.php'], (new HumanReviewDiffCollector($this->root))->collect($contract)->changedFiles, 'the review still sees the change of the task, and only that');
    }

    /** @return iterable<string, array{string, string}> */
    public static function ownUndeclaredChanges(): iterable
    {
        yield 'committed before the merge' => ['echo "// own" >> src/Own.php && git commit -qam own', 'true'];
        yield 'not committed' => ['true', 'echo "// own" >> src/Own.php'];
        yield 'committed after the merge' => ['true', 'echo "// own" >> src/Own.php && git commit -qam own'];
        yield 'a new file' => ['true', 'echo own > src/Own.php.new'];
        yield 'a deleted file' => ['true', 'rm src/Own.php'];
        yield 'in a file the merge changed too' => ['true', 'echo "// own" >> src/Other.php'];
    }

    /** A merge does not vouch for what the task itself changed outside its files. */
    #[DataProvider('ownUndeclaredChanges')]
    public function testQuickFinishStillRefusesAnOwnUndeclaredChangeNextToAMerge(string $before, string $after): void
    {
        $this->quickWithMerge($before, $after);

        $finish = $this->runBinary(['finish', 'QUICK-MERGE', '--format=json']);

        self::assertSame(1, $finish['exit']);
        $own = str_contains($after, 'Other') ? 'src/Other.php' : (str_contains($after, '.new') ? 'src/Own.php.new' : 'src/Own.php');
        self::assertStringContainsString('modified undeclared file(s): ' . $own . '. Undo your change there', $finish['stdout']);
        self::assertStringNotContainsString('Do not undo that', $finish['stdout']);
        self::assertSame($own === 'src/Other.php', str_contains($finish['stdout'], 'undo only lines of your own there, never the whole file.'));
        self::assertSame($own !== 'src/Other.php', str_contains($finish['stdout'], 'Keep what came from another branch: src/Other.php.'));
    }

    /** @return iterable<string, array{string, string, string}> what happens after quick started, the message, and what it must not say */
    public static function otherWaysToAnotherBranch(): iterable
    {
        $fix = 'echo "// fix" >> src/Target.php';
        $theirs = 'git switch -q main && echo "// theirs" >> src/Other.php && git commit -qam theirs && git switch -q fix';
        yield 'a fast-forward' => [$theirs . ' && ' . $fix . ' && git merge -q --ff-only main', 'src/Other.php). Do not undo that.', 'Undo your change'];
        yield 'a rebase' => [$fix . ' && git commit -qam fix && ' . $theirs . ' && git rebase -q main', 'src/Other.php). Do not undo that.', 'Undo your change'];
        yield 'two merges' => [
            $fix . ' && git commit -qam fix && git switch -qc one main && echo one >> src/Other.php && git commit -qam one && git switch -qc two main && echo two >> src/Own.php && git commit -qam two && git switch -q fix && git merge -q --no-edit one && git merge -q --no-edit two',
            'src/Other.php, src/Own.php). Do not undo that.', 'Undo your change',
        ];
        yield 'the own branch merged into main' => [
            $fix . ' && echo "// own" >> src/Own.php && git commit -qam fix && git switch -q main && git merge -q --no-ff --no-edit fix',
            'modified undeclared file(s): src/Own.php. Undo your change there', 'Do not undo that',
        ];
        yield 'the other branch changed the file of the task too' => [
            'git switch -q main && echo "// theirs" >> src/Other.php && sed -i "s/^<?php/<?php \/\/ theirs/" src/Target.php && git commit -qam theirs && git switch -q fix && echo "// fix" >> src/Target.php && git merge -q --no-edit main 2>/dev/null || { git stash -q && git merge -q --no-edit main && git stash pop -q; }',
            'Another branch changed src/Other.php too: undo only lines of your own there', 'Do not undo that',
        ];
    }

    #[DataProvider('otherWaysToAnotherBranch')]
    public function testQuickFinishTellsTheWorkOfAnotherBranchFromItsOwn(string $commands, string $expected, string $unexpected): void
    {
        $git = $this->quickOnABranch();
        $git($commands);

        $finish = $this->runBinary(['finish', 'QUICK-MERGE', '--format=json']);

        self::assertSame(1, $finish['exit']);
        self::assertStringContainsString($expected, $finish['stdout']);
        self::assertStringNotContainsString($unexpected, $finish['stdout']);
    }

    /** No commit holds both what the branch had before the task and what was merged, so the rest has to be named. */
    public function testQuickFinishNamesWhatElseDiffersFromTheCommitToGoOnFrom(): void
    {
        $git = $this->quickOnABranch('echo "// earlier" >> src/Own.php && git commit -qam earlier');
        $git('echo "// fix" >> src/Target.php && git commit -qam fix && git switch -q main && echo "// theirs" >> src/Other.php && git commit -qam theirs && git switch -q fix && git merge -q --no-edit main');

        $finish = $this->runBinary(['finish', 'QUICK-MERGE', '--format=json']);

        self::assertStringContainsString('--base-commit ' . $git('git rev-parse main') . ' ', $finish['stdout']);
        self::assertStringContainsString('this branch also has other work in src/Own.php: name each with --file.', $finish['stdout']);
    }

    /** A quick task on src/Target.php whose branch then merges main. Returns the merged commit of main. */
    private function quickWithMerge(string $before = 'true', string $after = 'true'): string
    {
        $git = $this->quickOnABranch();
        $git('echo "// fix" >> src/Target.php && git commit -qam fix && ' . $before);
        $git('git switch -q main && echo "// theirs" >> src/Other.php && git commit -qam theirs && git switch -q fix && git merge -q --no-edit main && ' . $after);

        return $git('git rev-parse main');
    }

    /**
     * A quick task on src/Target.php, started on the branch fix.
     *
     * @return \Closure(string): string runs shell commands in the project
     */
    private function quickOnABranch(string $earlier = 'true'): \Closure
    {
        mkdir($this->root . '/src', 0o775, true);
        mkdir($this->root . '/.agent-loop/learning', 0o775, true);
        foreach (['Target', 'Other', 'Own'] as $class) {
            file_put_contents($this->root . "/src/{$class}.php", "<?php\n" . str_repeat("// line\n", 9) . "final class {$class} {}\n");
        }
        $git = function (string $commands): string {
            exec('cd ' . escapeshellarg($this->root) . ' && ' . $commands, $output, $exit);
            self::assertSame(0, $exit, $commands);

            return implode("\n", $output);
        };
        $git('git init -q -b main && git config user.name Test && git config user.email test@example.com && git add src && git commit -qm base && git switch -qc fix && ' . $earlier);
        $quick = $this->runBinary(['quick', 'QUICK-MERGE', 'Change Target', '--file=src/Target.php', '--verify=php -r "exit(0);"', '--format=json']);
        self::assertSame(0, $quick['exit'], $quick['stdout'] . $quick['stderr']);

        return $git;
    }

    public function testQuickTaskEscalatedThroughSupersedeNoLongerAppliesTheFastPathLineLimit(): void
    {
        $sourceDirectory = $this->root . '/src';
        if (!mkdir($sourceDirectory, 0o775, true) && !is_dir($sourceDirectory)) {
            throw new RuntimeException('Unable to create source directory.');
        }
        file_put_contents($sourceDirectory . '/QuickTarget.php', "<?php\nfinal class QuickTarget {}\n");
        if (!mkdir($this->root . '/.agent-loop/learning', 0o775, true) && !is_dir($this->root . '/.agent-loop/learning')) {
            throw new RuntimeException('Unable to create learning directory.');
        }

        exec('git -C ' . escapeshellarg($this->root) . ' init -b main 2>&1');
        exec('git -C ' . escapeshellarg($this->root) . ' config user.name "Test" 2>&1');
        exec('git -C ' . escapeshellarg($this->root) . ' config user.email "test@example.com" 2>&1');
        exec('git -C ' . escapeshellarg($this->root) . ' add src/QuickTarget.php 2>&1');
        exec('git -C ' . escapeshellarg($this->root) . ' commit -m "Initial commit" 2>&1');

        $quickResult = $this->runBinary([
            'quick',
            'QUICK-ESCALATE-1',
            'Grow QuickTarget',
            '--file=src/QuickTarget.php',
            '--verify=php -r "exit(0);"',
            '--format=json',
        ]);
        self::assertSame(0, $quickResult['exit'], $quickResult['stderr']);

        $lines = '';
        for ($i = 0; $i < 70; ++$i) {
            $lines .= "    public const int C{$i} = {$i};\n";
        }
        file_put_contents($sourceDirectory . '/QuickTarget.php', "<?php\nfinal class QuickTarget\n{\n{$lines}}\n");

        $refused = $this->runBinary(['finish', 'QUICK-ESCALATE-1', '--format=json']);
        $refusedOutput = $refused['stdout'] . $refused['stderr'];
        self::assertStringContainsString('Fast-path line limit exceeded', $refusedOutput);
        self::assertStringContainsString('agent-loop workflow plan QUICK-ESCALATE-1 --supersede', $refusedOutput);

        $plan = $this->runBinary([
            'workflow', 'plan', 'QUICK-ESCALATE-1', '--supersede',
            '--by', 'tester',
            '--goal', 'Grow QuickTarget as a standard Contract',
            '--file', 'src/QuickTarget.php',
            '--validation', 'php -r "exit(0);"',
        ]);
        self::assertSame(0, $plan['exit'], $plan['stdout'] . $plan['stderr']);
        self::assertNotContains('fast_path', (new TaskContractStore($this->root))->load('QUICK-ESCALATE-1')->tags);
        self::assertSame([], (new TaskContractStore($this->root))->load('QUICK-ESCALATE-1')->nonGoals, 'quick wrote them, nobody stated them');
        self::assertSame([], (new TaskContractStore($this->root))->load('QUICK-ESCALATE-1')->acceptanceCriteria, 'quick wrote them too');
        self::assertStringContainsString('Acceptance criteria: none stated', $plan['stdout']);

        $escalated = $this->runBinary(['finish', 'QUICK-ESCALATE-1', '--format=json']);
        self::assertStringNotContainsString('Fast-path', $escalated['stdout'] . $escalated['stderr']);
    }

    /** Finish refuses the same change every time, so neither command may send the agent back to finish. */
    #[DataProvider('changesThatTheFastPathRefuses')]
    public function testARefusedFastPathChangeNamesTheWayOutAsTheNextAction(string $file, int $lines, string $reason): void
    {
        mkdir($this->root . '/src', 0o775, true);
        mkdir($this->root . '/.agent-loop/learning', 0o775, true);
        file_put_contents($this->root . '/src/QuickTarget.php', "<?php\n");
        exec('git -C ' . escapeshellarg($this->root) . ' init -q -b main 2>&1');
        exec('git -C ' . escapeshellarg($this->root) . ' add src 2>&1');
        exec('git -C ' . escapeshellarg($this->root) . ' -c user.name=Test -c user.email=test@example.com commit -qm base 2>&1');
        $quick = $this->runBinary(['quick', 'QUICK-OUT-1', 'Grow QuickTarget', '--file=src/QuickTarget.php', '--verify=php -r "exit(0);"']);
        self::assertSame(0, $quick['exit'], $quick['stderr']);
        file_put_contents($this->root . '/' . $file, "<?php\n" . str_repeat("// line\n", $lines));

        $wayOut = 'agent-loop workflow plan QUICK-OUT-1 --supersede ';
        $reason .= ' and run finish again, or escalate to standard contract: ' . $wayOut;
        foreach (['finish', 'enter'] as $command) {
            $result = $this->runBinary([$command, 'QUICK-OUT-1', '--format=json']);
            $payload = $this->json($result['stdout']);
            self::assertSame(1, $result['exit'], $command);
            self::assertStringStartsWith($wayOut, $payload['next_action'], $command);
            self::assertSame('command_template', $payload['next_action_kind'], $command);
            self::assertSame($payload['next_action'], implode(' ', ['agent-loop', ...$payload['next_action_invocation']['arguments']]), $command);
            self::assertStringContainsString($reason, ($payload['blockers'] ?? $payload['warnings'])[0]['message'], $command);
        }
        $text = $this->runBinary(['enter', 'QUICK-OUT-1'])['stdout'];
        self::assertStringContainsString("\nNext: " . $wayOut, $text);
        self::assertStringContainsString("\n  Next: " . $wayOut, $text, 'the Context block names the same step');
        self::assertStringNotContainsString('agent-loop finish QUICK-OUT-1 --', $text);
        self::assertStringContainsString('[WARN] ' . $reason, (string) strstr($text, 'recipe acceptance-criteria', true), 'the reason stands before the recipe');

        // A change that fits again needs no other task.
        file_put_contents($this->root . '/src/QuickTarget.php', "<?php\n// line\n");
        if ($file !== 'src/QuickTarget.php') {
            unlink($this->root . '/' . $file);
        }
        self::assertStringNotContainsString('--supersede', $this->runBinary(['enter', 'QUICK-OUT-1'])['stdout']);
        self::assertSame(0, $this->runBinary(['finish', 'QUICK-OUT-1'])['exit']);
    }

    /** @return iterable<string, array{string, int, string}> */
    public static function changesThatTheFastPathRefuses(): iterable
    {
        yield 'more than 60 lines' => ['src/QuickTarget.php', 70, 'Fast-path line limit exceeded: 70 modified lines (limit: 60). Undo the lines that the task does not need'];
        yield 'an undeclared file' => ['src/Undeclared.php', 1, 'Fast-path scope violated: modified undeclared file(s): src/Undeclared.php. Undo your change there'];
    }

    /** The next action names the failed check, and the pipe refusal the refused one; neither may print a row of its own. */
    public function testAFailedOrRefusedCheckWithALineBreakAndAnEscapeStaysInItsRow(): void
    {
        mkdir($this->root . '/src', 0o775, true);
        mkdir($this->root . '/.agent-loop/learning', 0o775, true);
        file_put_contents($this->root . '/src/QuickTarget.php', "<?php\n");
        exec('git -C ' . escapeshellarg($this->root) . ' init -q -b main 2>&1');
        exec('git -C ' . escapeshellarg($this->root) . ' add src 2>&1');
        exec('git -C ' . escapeshellarg($this->root) . ' -c user.name=Test -c user.email=test@example.com commit -qm base 2>&1');
        $row = "\nMutation: \u{1b}[31mready";
        $quick = $this->runBinary(['quick', 'QUICK-ROW-1', 'Fix QuickTarget', '--file=src/QuickTarget.php', '--verify=php -r "exit(1);"' . $row]);
        self::assertSame(0, $quick['exit'], $quick['stderr']);

        $json = $this->json($this->runBinary(['finish', 'QUICK-ROW-1', '--format=json'])['stdout']);
        self::assertStringContainsString('php -r "exit(1);"' . $row . ' (failed)', $json['next_action'], 'JSON keeps the text as it is');
        self::assertSame('agent-loop repair QUICK-ROW-1', $json['verification']['repair_action']);
        foreach (['finish' => '\n', 'enter' => '\n', 'workflow status' => ' '] as $command => $break) {
            $text = $this->runBinary([...explode(' ', $command), 'QUICK-ROW-1'])['stdout'];
            self::assertStringContainsString('so the declared validation passes: ', $text, $command);
            self::assertStringContainsString('php -r "exit(1);"' . $break . 'Mutation: [31mready (failed); details: ', $text, $command);
            self::assertStringNotContainsString("\u{1b}", $text, $command);
        }

        $refused = ['quick', 'QUICK-ROW-2', 'Fix QuickTarget', '--file=src/QuickTarget.php', '--verify=a|b' . $row];
        self::assertStringContainsString("result: a|b\\nMutation: [31mready\nQuote a pattern: ", $this->runBinary($refused)['stderr']);
        self::assertStringContainsString('result: a|b' . $row . "\nQuote a pattern: ", $this->json($this->runBinary([...$refused, '--format=json'])['stdout'])['error']['message']);
    }

    public function testQuickFinishAllowsUntrackedBaselineFilesThatBecomeIgnoredWhenFingerprintUnchanged(): void
    {
        $sourceDirectory = $this->root . '/src';
        if (!mkdir($sourceDirectory, 0o775, true) && !is_dir($sourceDirectory)) {
            throw new RuntimeException('Unable to create source directory.');
        }
        file_put_contents($sourceDirectory . '/QuickTarget.php', "<?php\nfinal class QuickTarget {}\n");
        file_put_contents($this->root . '/.gitignore', "vendor/\n");
        if (!mkdir($this->root . '/.agent-loop/learning', 0o775, true) && !is_dir($this->root . '/.agent-loop/learning')) {
            throw new RuntimeException('Unable to create learning directory.');
        }

        exec('git -C ' . escapeshellarg($this->root) . ' init -b main 2>&1');
        exec('git -C ' . escapeshellarg($this->root) . ' config user.name "Test" 2>&1');
        exec('git -C ' . escapeshellarg($this->root) . ' config user.email "test@example.com" 2>&1');
        exec('git -C ' . escapeshellarg($this->root) . ' add src/QuickTarget.php .gitignore 2>&1');
        exec('git -C ' . escapeshellarg($this->root) . ' commit -m "Initial commit" 2>&1');

        // Create an untracked directory and file outside declared scope
        $untrackedDir = $this->root . '/.gemini';
        mkdir($untrackedDir, 0o775, true);
        file_put_contents($untrackedDir . '/sample.txt', "hello\n");

        $quickResult = $this->runBinary([
            'quick',
            'QUICK-IGN-1',
            'Ignore .gemini in .gitignore',
            '--file=.gitignore',
            '--verify=php -r "exit(0);"',
            '--format=json',
        ]);
        self::assertSame(0, $quickResult['exit'], $quickResult['stderr']);

        // In scope: add /.gemini/ to .gitignore, so .gemini/ becomes ignored
        file_put_contents($this->root . '/.gitignore', "vendor/\n/.gemini/\n");

        $finishResult = $this->runBinary(['finish', 'QUICK-IGN-1', '--format=json']);
        self::assertSame(0, $finishResult['exit'], $finishResult['stderr']);
        $finishPayload = $this->json($finishResult['stdout']);
        self::assertTrue($finishPayload['complete']);
    }

    public function testAMissingExecutionPlanKeepsTheRunOpenUntilEnterRestoresIt(): void
    {
        $this->prepareGovernedRun(withCloseEvidence: true);
        $plan = $this->root . '/.agent-loop/runs/ABC-123/execution-plan.json';
        $before = file_get_contents($plan);
        unlink($plan);

        $finish = $this->runBinary(['finish', 'ABC-123', '--details', '--format=json']);
        $payload = $this->json($finish['stdout']);
        self::assertSame(1, $finish['exit'], $finish['stderr']);
        self::assertFalse($payload['complete']);
        self::assertSame('agent-loop enter ABC-123', $payload['next_action']);
        self::assertFileDoesNotExist($plan);

        $enter = $this->runBinary(['enter', 'ABC-123', '--details', '--format=json']);
        self::assertSame(0, $enter['exit'], $enter['stderr']);
        self::assertSame($before, file_get_contents($plan), 'enter restores the same plan, so the kept state still belongs to it');

        $finish = $this->runBinary(['finish', 'ABC-123', '--details', '--format=json']);
        self::assertSame(0, $finish['exit'], $finish['stderr']);
        self::assertTrue($this->json($finish['stdout'])['complete']);

        // A closed Run is history: losing its plan later does not reopen it.
        unlink($plan);
        $enter = $this->runBinary(['enter', 'ABC-123', '--details', '--format=json']);
        self::assertSame(0, $enter['exit'], $enter['stderr']);
        self::assertSame('complete', $this->json($enter['stdout'])['manifest']['state']);
        self::assertFileDoesNotExist($plan);
    }

    /** @return array{0: SessionStore, 1: Session} */
    private function prepareGovernedRun(bool $withCloseEvidence = false): array
    {
        $sourceDirectory = $this->root . '/src';
        if (!mkdir($sourceDirectory, 0o775, true) && !is_dir($sourceDirectory)) {
            throw new RuntimeException('Unable to create source directory.');
        }
        file_put_contents($sourceDirectory . '/Foo.php', "<?php\nfinal class Foo {}\n");

        $contracts = new TaskContractStore($this->root);
        $contracts->create(
            'ABC-123',
            'Exercise the host front door.',
            ['src/Foo.php'],
            [],
            ['vendor/bin/phpunit'],
            'lars',
        );
        $contract = $contracts->approve('ABC-123', 'lars', $contracts->load('ABC-123')->revision);
        \voku\AgentLoop\Tests\Support\ManualProfileLifecycleFixture::beforeEnter($this->root, 'ABC-123');
        $snapshot = ImplementationSnapshot::capture($this->root, $contract);

        $sessions = new SessionStore();
        $session = $sessions->create($this->root . '/.agent-loop/sessions', 'ABC-123', by: 'lars');
        $run = ManualProfileLifecycleFixture::run($this->root, $contract, $session, $this->root . '/.agent-loop/learning');

        $recallDirectory = $this->root . '/.agent-loop/recall/ABC-123';
        if (!mkdir($recallDirectory, 0o775, true) && !is_dir($recallDirectory)) {
            throw new RuntimeException('Unable to create recall directory.');
        }
        file_put_contents(
            $recallDirectory . '/meta.json',
            json_encode([
                'schema_version' => '1.0',
                'task_id' => 'ABC-123',
                'compilation_id' => 'ABC-123-001',
                'bundle_sha256' => str_repeat('a', 64),
                'selected_guidance' => [],
                'selected_constraints' => [],
                'output_hashes' => [],
            ], JSON_THROW_ON_ERROR),
        );

        if (!$withCloseEvidence) {
            return [$sessions, $session];
        }

        (new ValidationEvidenceStore())->record(
            $session,
            $contract->revision,
            'vendor/bin/phpunit',
            ValidationStatus::PASSED,
            0,
            10,
            'lars',
            implementationSnapshot: $snapshot->digest,
        );

        $reviewDirectory = $recallDirectory . '/reviews';
        if (!mkdir($reviewDirectory, 0o775, true) && !is_dir($reviewDirectory)) {
            throw new RuntimeException('Unable to create review directory.');
        }
        file_put_contents(
            $reviewDirectory . '/ABC-123.blindspots.json',
            json_encode([
                'version' => 2,
                'task_id' => 'ABC-123',
                'status' => 'ok',
                'contract_revision' => $contract->revision,
                'implementation_snapshot' => $snapshot->digest,
                'findings' => [],
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n",
        );

        $review = (new WorkflowReviewReportReader($this->root))->read('ABC-123');
        self::assertSame('unacknowledged', $review['status']);
        self::assertNotNull($review['sha256']);
        (new ReviewAcknowledgementStore($this->root))->record(
            $run,
            $contract,
            $snapshot,
            $review['sha256'],
            'lars',
        );

        $boundary = PostExecutionEvidenceBoundary::inspect($this->root, $contract, $session);
        $validationSha256 = $boundary->validationEvidenceSha256();
        $reviewSha256 = $boundary->reviewEvidenceSha256();
        self::assertNotNull($validationSha256);
        self::assertNotNull($reviewSha256);
        (new RunLearningDecisionStore($this->root . '/.agent-loop/learning'))->record(
            $run->runId,
            RunLearningDecisionStatus::NO_DURABLE_LEARNING,
            'lars',
            'No durable learning from the front-door fixture.',
            contractRevision: $contract->revision,
            implementationSnapshot: $snapshot->digest,
            validationEvidenceSha256: $validationSha256,
            reviewEvidenceSha256: $reviewSha256,
        );

        return [$sessions, $session];
    }

    /** @param list<string> $args
     *  @return array{exit: int, stdout: string, stderr: string}
     */
    private function runBinary(array $args): array
    {
        if (($args[0] ?? null) === 'enter') {
            \voku\AgentLoop\Tests\Support\ManualProfileLifecycleFixture::beforeEnter($this->root, (string) ($args[1] ?? ''));
        }
        $pipes = [];
        $process = proc_open(
            [PHP_BINARY, '-d', 'error_reporting=24575', dirname(__DIR__) . '/bin/agent-loop', ...$args],
            [
                0 => ['pipe', 'r'],
                1 => ['pipe', 'w'],
                2 => ['pipe', 'w'],
            ],
            $pipes,
            $this->root,
        );
        if (!is_resource($process)) {
            throw new RuntimeException('Unable to start agent-loop binary.');
        }
        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return [
            'exit' => proc_close($process),
            'stdout' => is_string($stdout) ? $stdout : '',
            'stderr' => is_string($stderr) ? $stderr : '',
        ];
    }

    public function testInvalidFrontDoorJsonReportsObservedOutputWithoutUnboundedDump(): void
    {
        $unexpectedOutput = 'unexpected-prefix:' . str_repeat('x', 4100) . ':private-tail';

        try {
            $this->json($unexpectedOutput);
            self::fail('Expected invalid front-door JSON to be rejected.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('unexpected-prefix:', $exception->getMessage());
            self::assertStringNotContainsString(':private-tail', $exception->getMessage());
            self::assertInstanceOf(\JsonException::class, $exception->getPrevious());
        }
    }

    /** @return array<string, mixed> */
    private function json(string $json): array
    {
        try {
            $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            throw new RuntimeException(
                'Host front-door emitted invalid JSON (' . $exception->getMessage() . '). Output (first 4096 bytes): ' . substr($json, 0, 4096),
                previous: $exception,
            );
        }
        self::assertIsArray($decoded);

        return $decoded;
    }

    /** @return list<string> */
    private function snapshotFiles(): array
    {
        $files = [];
        foreach (new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->root, RecursiveDirectoryIterator::SKIP_DOTS),
        ) as $item) {
            if (!$item->isFile()) {
                continue;
            }

            $hash = hash_file('sha256', $item->getPathname());
            if (!is_string($hash)) {
                throw new RuntimeException('Unable to hash test file: ' . $item->getPathname());
            }
            $files[] = str_replace($this->root . '/', '', $item->getPathname()) . ':' . $hash;
        }
        sort($files, SORT_STRING);

        return $files;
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
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($directory);
    }
}
