<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use voku\AgentLearning\RunLearningDecisionStatus;
use voku\AgentLearning\RunLearningDecisionStore;
use voku\AgentLoop\Run\GovernedRunStore;
use voku\AgentLoop\Workflow\HostLearningNoteFollowUpProjector;
use voku\AgentLoop\Workflow\TaskContractStore;
use voku\AgentLoop\Workflow\WorkflowLearningRoot;
use voku\AgentSession\SessionStore;

final class HostLearningNoteFollowUpProjectorTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/agent-loop-learning-note-follow-up-' . bin2hex(random_bytes(5));
        mkdir($this->root . '/src', 0o775, true);
        mkdir($this->root . '/.agent-loop/learning/findings/validated', 0o775, true);
        file_put_contents($this->root . '/src/Foo.php', "<?php\nreturn 'current';\n");
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->root);
    }

    public function testProjectsOnlyExplicitAddLearningNoteFindingsFromTheCurrentRunDecision(): void
    {
        $contracts = new TaskContractStore($this->root);
        $contracts->create(
            'LEARN-349',
            'Expose optional LearningNote authoring without making it a close gate.',
            ['src/Foo.php'],
            [],
            ['php -r "exit(0);"'],
            'fixture-planner',
        );
        $contract = $contracts->approve('LEARN-349', 'fixture-approver', $contracts->load('LEARN-349')->revision);
        $session = (new SessionStore())->create(
            $this->root . '/.agent-loop/sessions',
            'LEARN-349',
            by: 'fixture-agent',
        );
        $run = (new GovernedRunStore($this->root))->prepare(
            $contract,
            $session,
            $this->root . '/.agent-loop/learning',
        );
        $learningRoot = WorkflowLearningRoot::forRun($this->root, $run);

        $noteFinding = 'finding.2026-09-02.001';
        $skillFinding = 'finding.2026-09-02.002';
        $this->writeFinding($learningRoot, $noteFinding, 'ADD_LEARNING_NOTE', 'workflow.optional_precedent');
        $this->writeFinding($learningRoot, $skillFinding, 'UPDATE_SKILL', 'workflow.existing_skill');

        (new RunLearningDecisionStore($learningRoot))->record(
            $run->runId,
            RunLearningDecisionStatus::FINDINGS_RECORDED,
            'fixture-agent',
            'Two validated findings were recorded.',
            [$skillFinding, $noteFinding],
        );

        self::assertSame([[
            'kind' => 'learning_note',
            'finding_ids' => [$noteFinding],
            'skill' => 'agent-learning-note',
        ]], (new HostLearningNoteFollowUpProjector($this->root))->project('LEARN-349'));
    }

    public function testNoExplicitLearningNoteClassificationMeansNoOptionalFollowUp(): void
    {
        $contracts = new TaskContractStore($this->root);
        $contracts->create(
            'LEARN-349-NONE',
            'Do not invent LearningNote work.',
            ['src/Foo.php'],
            [],
            ['php -r "exit(0);"'],
            'fixture-planner',
        );
        $contract = $contracts->approve('LEARN-349-NONE', 'fixture-approver', $contracts->load('LEARN-349-NONE')->revision);
        $session = (new SessionStore())->create(
            $this->root . '/.agent-loop/sessions',
            'LEARN-349-NONE',
            by: 'fixture-agent',
        );
        $run = (new GovernedRunStore($this->root))->prepare(
            $contract,
            $session,
            $this->root . '/.agent-loop/learning',
        );
        $learningRoot = WorkflowLearningRoot::forRun($this->root, $run);
        $findingId = 'finding.2026-09-02.003';
        $this->writeFinding($learningRoot, $findingId, 'IGNORE', 'workflow.task_local');
        (new RunLearningDecisionStore($learningRoot))->record(
            $run->runId,
            RunLearningDecisionStatus::FINDINGS_RECORDED,
            'fixture-agent',
            'The finding is not a LearningNote candidate.',
            [$findingId],
        );

        self::assertSame([], (new HostLearningNoteFollowUpProjector($this->root))->project('LEARN-349-NONE'));
    }

    private function writeFinding(string $learningRoot, string $id, ?string $classification, ?string $patternKey, ?string $taskId = null): void
    {
        $path = $learningRoot . '/findings/validated/' . $id . '.json';
        $data = [
            'id' => $id,
            'task_id' => $taskId ?? (str_contains($id, '.003') ? 'LEARN-349-NONE' : 'LEARN-349'),
            'session' => 'fixture-session',
            'created_at' => '2026-09-02T00:00:00+00:00',
            'created_by' => 'fixture-agent',
            'scope' => ['src/Foo.php'],
            'observation' => 'A bounded validated observation.',
            'evidence' => [[
                'type' => 'manual_verification',
                'summary' => 'Verified in the focused fixture.',
            ]],
            'hypothesis' => 'The finding may be reusable.',
            'validated_conclusion' => 'The owner classification decides the durable route.',
            'confidence' => 'high',
            'validation_status' => 'validated',
            'status' => 'validated',
            'sensitivity' => 'public',
            'classification' => $classification,
            'pattern_key' => $patternKey,
            'validation_case' => [
                'given' => 'A completed governed run with a validated Finding.',
                'when' => 'The host projects optional post-close Learning work.',
                'then' => 'Only explicit ADD_LEARNING_NOTE findings are surfaced.',
            ],
        ];
        if ($classification === null) {
            // A validated Finding Learning has not classified yet carries no promotion metadata.
            unset($data['classification'], $data['pattern_key'], $data['validation_case']);
        }
        file_put_contents($path, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");
    }

    /** @return array{0: string, 1: string} the Learning root and the Run id of a fresh approved Run of $taskId */
    private function prepareRun(string $taskId, string $learningRoot = '.agent-loop/learning'): array
    {
        $contracts = new TaskContractStore($this->root);
        $contracts->create($taskId, 'Project post-close Learning follow-ups.', ['src/Foo.php'], [], ['php -r "exit(0);"'], 'fixture-planner');
        $contract = $contracts->approve($taskId, 'fixture-approver', $contracts->load($taskId)->revision);
        $session = (new SessionStore())->create($this->root . '/.agent-loop/sessions', $taskId, by: 'fixture-agent');
        $run = (new GovernedRunStore($this->root))->prepare($contract, $session, $this->root . '/' . $learningRoot);

        return [WorkflowLearningRoot::forRun($this->root, $run), $run->runId];
    }

    /** #457: an unclassified Finding names Learning's classify step, taken from its intake projection. */
    public function testAnUnclassifiedFindingNamesTheClassifyStep(): void
    {
        [$learningRoot, $runId] = $this->prepareRun('LEARN-457');
        $this->writeFinding($learningRoot, 'finding.2026-12-02.011', null, null, 'LEARN-457');
        (new RunLearningDecisionStore($learningRoot))->record($runId, RunLearningDecisionStatus::FINDINGS_RECORDED, 'fixture-agent', 'One new Finding.', ['finding.2026-12-02.011']);

        self::assertSame([[
            'kind' => 'finding_classify',
            'finding_ids' => ['finding.2026-12-02.011'],
            'requires' => ['classification'],
            'command_template' => 'agent-loop learn finding-classify <finding-id> <classification> [--pattern-key KEY --given TEXT --when TEXT --then TEXT | --from-proposal ID]',
            'skill' => 'agent-learning-consumer',
        ]], (new HostLearningNoteFollowUpProjector($this->root))->project('LEARN-457'));
    }

    /** A Run frozen with a non-default Learning root gets a classify command that targets that root, not the configured one. */
    public function testTheClassifyStepTargetsTheRunsOwnLearningRoot(): void
    {
        mkdir($this->root . '/custom learning/findings/validated', 0o775, true);
        [$learningRoot, $runId] = $this->prepareRun('LEARN-457-ROOT', 'custom learning');
        self::assertSame($this->root . '/custom learning', $learningRoot);
        $this->writeFinding($learningRoot, 'finding.2026-12-02.041', null, null, 'LEARN-457-ROOT');
        (new RunLearningDecisionStore($learningRoot))->record($runId, RunLearningDecisionStatus::FINDINGS_RECORDED, 'fixture-agent', 'One new Finding.', ['finding.2026-12-02.041']);

        $followUps = (new HostLearningNoteFollowUpProjector($this->root))->project('LEARN-457-ROOT');

        self::assertSame(
            "agent-loop learn finding-classify <finding-id> <classification> [--pattern-key KEY --given TEXT --when TEXT --then TEXT | --from-proposal ID] --root 'custom learning'",
            $followUps[0]['command_template'] ?? null,
        );
    }

    /** A mixed decision: unclassified Findings to classify, ADD_LEARNING_NOTE to a note, other classifications to neither. */
    public function testAMixedDecisionNamesEachFindingsOwnNextStep(): void
    {
        [$learningRoot, $runId] = $this->prepareRun('LEARN-457-MIX');
        $this->writeFinding($learningRoot, 'finding.2026-12-02.022', null, null, 'LEARN-457-MIX');
        $this->writeFinding($learningRoot, 'finding.2026-12-02.021', null, null, 'LEARN-457-MIX');
        $this->writeFinding($learningRoot, 'finding.2026-12-02.023', 'ADD_LEARNING_NOTE', 'workflow.note', 'LEARN-457-MIX');
        $this->writeFinding($learningRoot, 'finding.2026-12-02.024', 'UPDATE_SKILL', 'workflow.skill', 'LEARN-457-MIX');
        $this->writeFinding($learningRoot, 'finding.2026-12-02.025', 'IGNORE', 'workflow.local', 'LEARN-457-MIX');
        (new RunLearningDecisionStore($learningRoot))->record($runId, RunLearningDecisionStatus::FINDINGS_RECORDED, 'fixture-agent', 'Five Findings.', [
            'finding.2026-12-02.025', 'finding.2026-12-02.024', 'finding.2026-12-02.023', 'finding.2026-12-02.022', 'finding.2026-12-02.021',
        ]);

        self::assertSame([
            [
                'kind' => 'finding_classify',
                'finding_ids' => ['finding.2026-12-02.021', 'finding.2026-12-02.022'],
                'requires' => ['classification'],
                'command_template' => 'agent-loop learn finding-classify <finding-id> <classification> [--pattern-key KEY --given TEXT --when TEXT --then TEXT | --from-proposal ID]',
                'skill' => 'agent-learning-consumer',
            ],
            [
                'kind' => 'learning_note',
                'finding_ids' => ['finding.2026-12-02.023'],
                'skill' => 'agent-learning-note',
            ],
        ], (new HostLearningNoteFollowUpProjector($this->root))->project('LEARN-457-MIX'));
    }

    /** Other decisions name no Finding follow-up, even with an unclassified Finding in the Learning root. */
    public function testOtherDecisionsNameNoFindingFollowUp(): void
    {
        foreach ([RunLearningDecisionStatus::NO_DURABLE_LEARNING, RunLearningDecisionStatus::FOLLOW_UP_REQUIRED] as $index => $status) {
            $taskId = 'LEARN-457-OTHER-' . $index;
            [$learningRoot, $runId] = $this->prepareRun($taskId);
            $this->writeFinding($learningRoot, 'finding.2026-12-02.03' . $index, null, null, $taskId);
            $status === RunLearningDecisionStatus::FOLLOW_UP_REQUIRED
                ? (new RunLearningDecisionStore($learningRoot))->record($runId, $status, 'fixture-agent', 'Tracked elsewhere.', [], 'voku/agent-loop#457')
                : (new RunLearningDecisionStore($learningRoot))->record($runId, $status, 'fixture-agent', 'Nothing durable.');

            self::assertSame([], (new HostLearningNoteFollowUpProjector($this->root))->project($taskId), $status->value);
        }
    }

    private function removeDirectory(string $path): void
    {
        if (!is_dir($path)) {
            return;
        }
        foreach (new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($path, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        ) as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($path);
    }
}
