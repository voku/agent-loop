<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use voku\AgentLearning\FindingCreator;
use voku\AgentLearning\FindingRepository;
use voku\AgentLearning\RunLearningDecisionStatus;
use voku\AgentLearning\RunLearningDecisionStore;
use voku\AgentLoop\Run\GovernedRun;
use voku\AgentLoop\Run\GovernedRunStore;
use voku\AgentLoop\Workflow\HostFinishFindingIdAdapter;
use voku\AgentLoop\Workflow\HostFrontDoorCommand;
use voku\AgentLoop\Workflow\ReviewAcknowledgementStore;
use voku\AgentLoop\Workflow\TaskContractStore;
use voku\AgentLoop\Workflow\WorkflowCloseReadinessInspector;
use voku\AgentLoop\Workflow\WorkflowHumanDecisionProjection;
use voku\AgentLoop\Workflow\WorkflowHumanDecisionService;
use voku\AgentLoop\Workflow\WorkflowLearningRoot;
use voku\AgentLoop\Workflow\WorkflowReviewReportReader;
use voku\AgentSession\Session;
use voku\AgentSession\SessionStore;
use voku\AgentLoop\Tests\Support\ManualProfileLifecycleFixture;

final class WorkflowFinishFindingTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/agent-loop-finish-finding-' . bin2hex(random_bytes(5));
        mkdir($this->root . '/src', 0o775, true);
        mkdir($this->root . '/.agent-loop/learning', 0o775, true);
        file_put_contents($this->root . '/src/Foo.php', "<?php\nreturn 'current';\n");
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->root);
    }

    public function testFinishBindsAValidatedFindingToAnAdHocWorkflowTaskWithoutHandWrittenJson(): void
    {
        $taskId = 'ad-hoc-learning-lineage-001';
        [$run, $session, $review] = $this->reviewedTask($taskId);

        $closed = $this->finish($taskId, [
            '--format=json',
            '--reviewed-report-sha256', $review,
            // Finding input already records findings_recorded; no status or
            // reason has to be restated.
            '--by', 'fixture-reviewer',
            '--finding-observation', 'Ordinary close-out previously required hand-authored Finding JSON.',
            '--finding-hypothesis', 'Finding persistence should stay behind the Learning owner boundary.',
            '--finding-conclusion', 'finish can create a validated Finding through FindingCreator.',
            '--finding-confidence', 'high',
            '--finding-sensitivity', 'public',
        ]);

        self::assertSame(0, $closed['exit'], json_encode($closed['payload'], JSON_THROW_ON_ERROR));
        self::assertTrue($closed['payload']['complete'] ?? false);

        $learningRoot = WorkflowLearningRoot::forRun($this->root, $run);
        $decision = (new RunLearningDecisionStore($learningRoot))->find($run->runId);
        self::assertNotNull($decision);
        self::assertSame(RunLearningDecisionStatus::FINDINGS_RECORDED, $decision->decision);
        self::assertCount(1, $decision->findingIds);

        $findings = (new FindingRepository())->loadValidated($learningRoot);
        $finding = $findings[$decision->findingIds[0]] ?? null;
        self::assertNotNull($finding);
        self::assertSame($taskId, $finding->taskId);
        self::assertSame($session->id, $finding->session);
        self::assertSame(['src/Foo.php'], $finding->scope);
        self::assertSame('finish can create a validated Finding through FindingCreator.', $finding->validatedConclusion);
        self::assertNotSame([], $finding->evidence);
    }

    /** The decision service records only a pending acknowledgement; finish answers its own rerun of one. */
    public function testFinishRerunKeepsTheRecordedAcknowledgementAndRefusesAnotherActorOrRecorder(): void
    {
        $taskId = 'ad-hoc-acknowledgement-rerun-001';
        [, , $review] = $this->reviewedTask($taskId);
        $acknowledge = ['--format=json', '--reviewed-report-sha256', $review, '--by', 'fixture-reviewer', '--recorded-by', 'fixture-host'];

        $first = $this->finish($taskId, $acknowledge);
        self::assertContains($first['payload']['manifest']['references']['review']['state'] ?? null, ['ok', 'warn'], json_encode($first['payload'], JSON_THROW_ON_ERROR));
        self::assertFalse($first['payload']['complete'] ?? true, 'The Learning decision is still pending.');
        $acknowledgement = (new ReviewAcknowledgementStore($this->root))->path($taskId);
        $recorded = file_get_contents($acknowledgement);

        $rerun = $this->finish($taskId, $acknowledge);
        self::assertSame([], $this->closeoutFailures($rerun), 'The identical acknowledgement is answered without writing.');
        self::assertSame($recorded, file_get_contents($acknowledgement));

        foreach ([
            'The current review report is already acknowledged by fixture-reviewer.' => ['--by', 'another-reviewer', '--recorded-by', 'fixture-host'],
            'The current review report is already acknowledged with a different recorder; the existing record is kept unchanged.' => ['--by', 'fixture-reviewer', '--recorded-by', 'another-host'],
        ] as $message => $actors) {
            $refused = $this->finish($taskId, ['--format=json', '--reviewed-report-sha256', $review, ...$actors]);
            self::assertSame([$message], $this->closeoutFailures($refused));
            self::assertSame($recorded, file_get_contents($acknowledgement), 'A refused rerun keeps the recorded acknowledgement.');
        }
        self::assertDirectoryDoesNotExist(dirname($acknowledgement) . '/history', 'Nothing is archived.');
    }

    /**
     * The decision service records only a pending Learning decision; finish answers its own rerun of one. Inline
     * Finding input after the decision is recorded is refused before any Finding is created.
     */
    public function testFinishRerunKeepsTheRecordedLearningDecisionAndRefusesADifferentOneWithoutCreatingFindings(): void
    {
        $taskId = 'ad-hoc-learning-rerun-001';
        [$run, , $review] = $this->reviewedTask($taskId);
        // A broken cross-package verifier refuses the ordinary close, so the Run stays open for the reruns.
        mkdir($this->root . '/.agent-loop/tasks', 0o775, true);
        file_put_contents($this->root . '/.agent-loop/tasks/' . $taskId . '.md', '');
        $decide = ['--format=json', '--reviewed-report-sha256', $review, '--by', 'fixture-reviewer', '--learning', 'no_durable_learning', '--learning-reason', 'Nothing reusable.'];

        $first = $this->finish($taskId, $decide);
        self::assertSame('decided', $first['payload']['manifest']['references']['learning']['state'] ?? null, json_encode($first['payload'], JSON_THROW_ON_ERROR));
        self::assertFalse($first['payload']['complete'] ?? true, 'The close is refused.');
        $closeFailure = $this->closeoutFailures($first);
        $learningRoot = WorkflowLearningRoot::forRun($this->root, $run);
        $recorded = $this->learningDigests($learningRoot);
        self::assertNotNull((new RunLearningDecisionStore($learningRoot))->find($run->runId));

        $rerun = $this->finish($taskId, $decide);
        self::assertSame($closeFailure, $this->closeoutFailures($rerun), 'The identical decision is answered without writing; only the close is refused again.');
        self::assertSame($recorded, $this->learningDigests($learningRoot));

        $different = 'Run ' . $run->runId . ' already has a different durable learning decision.';
        foreach ([
            ['--learning', 'no_durable_learning', '--learning-reason', 'Another reason.'],
            ['--learning', 'follow_up_required', '--follow-up-ref', 'GH-1'],
            [
                '--finding-observation', 'A rerun carries inline Finding input after the decision is recorded.',
                '--finding-hypothesis', 'finish answers the rerun before the Learning recorder creates Findings.',
                '--finding-conclusion', 'No Finding is created for a refused rerun.',
                '--finding-confidence', 'high',
                '--finding-sensitivity', 'public',
            ],
        ] as $learning) {
            $refused = $this->finish($taskId, ['--format=json', '--reviewed-report-sha256', $review, '--by', 'fixture-reviewer', ...$learning]);
            self::assertSame([$different], $this->closeoutFailures($refused));
            self::assertSame($recorded, $this->learningDigests($learningRoot), 'A refused rerun writes no decision and no Finding.');
        }
        self::assertSame([], (new FindingRepository())->loadValidated($learningRoot));

        $finding = $this->finish($taskId, ['--format=json', '--finding', 'finding.2026-01-01.000000', '--by', 'fixture-reviewer']);
        self::assertSame([$different], $this->closeoutFailures($finding), 'finish --finding answers its rerun the same way.');
        self::assertSame($recorded, $this->learningDigests($learningRoot));
    }

    /** finish --finding answers its own identical rerun without writing. */
    public function testFindingIdFinishRerunKeepsTheRecordedDecision(): void
    {
        $taskId = 'ad-hoc-finding-rerun-001';
        [$run, $session, $review] = $this->reviewedTask($taskId);
        mkdir($this->root . '/.agent-loop/tasks', 0o775, true);
        file_put_contents($this->root . '/.agent-loop/tasks/' . $taskId . '.md', '');
        $learningRoot = WorkflowLearningRoot::forRun($this->root, $run);
        $id = (new FindingCreator())->createValidated(
            root: $learningRoot,
            taskId: $taskId,
            session: $session->id,
            createdBy: 'fixture-reviewer',
            scope: ['src/Foo.php'],
            observation: 'An existing Finding of this Run.',
            evidence: [['type' => 'runtime_observation', 'summary' => 'Fixture evidence.']],
            hypothesis: 'finish --finding reruns are answered by finish.',
            validatedConclusion: 'An identical rerun writes nothing.',
            confidence: 'high',
            sensitivity: 'public',
        )->finding->id;
        self::assertSame([], $this->closeoutFailures($this->finish($taskId, ['--format=json', '--reviewed-report-sha256', $review, '--by', 'fixture-reviewer'])));

        $first = $this->finish($taskId, ['--format=json', '--finding', $id, '--by', 'fixture-reviewer']);
        self::assertSame('decided', $first['payload']['manifest']['references']['learning']['state'] ?? null, json_encode($first['payload'], JSON_THROW_ON_ERROR));
        self::assertFalse($first['payload']['complete'] ?? true, 'The close is refused.');
        $recorded = $this->learningDigests($learningRoot);

        $rerun = $this->finish($taskId, ['--format=json', '--finding', $id, '--by', 'fixture-reviewer']);
        self::assertSame($this->closeoutFailures($first), $this->closeoutFailures($rerun), 'The identical decision is answered without writing.');
        self::assertSame($recorded, $this->learningDigests($learningRoot));

        $refused = $this->finish($taskId, ['--format=json', '--finding', $id, '--by', 'another-reviewer']);
        self::assertSame(['Run ' . $run->runId . ' already has a different durable learning decision.'], $this->closeoutFailures($refused));
        self::assertSame($recorded, $this->learningDigests($learningRoot));
    }

    /**
     * A legacy Learning decision recorded without its evidence binding (before GH-1252) is projected as decided, and
     * close readiness refuses it as stale and names `finish --learning ... --by <actor>`. That command records a
     * decision bound to the current evidence, the store archives the legacy record, and the Run closes.
     */
    public function testFinishLearningReplacesALegacyUnboundDecisionAndCloses(): void
    {
        $taskId = 'ad-hoc-legacy-learning-001';
        [$run, $session, $review] = $this->reviewedTask($taskId);
        self::assertSame([], $this->closeoutFailures($this->finish($taskId, ['--format=json', '--reviewed-report-sha256', $review, '--by', 'fixture-reviewer'])));
        $store = new RunLearningDecisionStore(WorkflowLearningRoot::forRun($this->root, $run));
        $legacy = $store->record($run->runId, RunLearningDecisionStatus::NO_DURABLE_LEARNING, 'lars', 'Decision recorded before evidence binding.');
        self::assertNull($legacy->contractRevision);
        self::assertNull($legacy->implementationSnapshot);

        $readiness = (new WorkflowCloseReadinessInspector($this->root))->inspect((new TaskContractStore($this->root))->load($taskId), $run, $session);
        self::assertTrue($readiness->firstFailureIsStaleLearningBinding());
        self::assertTrue((new WorkflowHumanDecisionService($this->root))->availableActions($taskId)->allows(WorkflowHumanDecisionProjection::RECORD_LEARNING));

        $closed = $this->finish($taskId, ['--format=json', '--learning', 'no_durable_learning', '--by', 'lars']);
        self::assertSame(0, $closed['exit'], json_encode($closed['payload'], JSON_THROW_ON_ERROR));
        self::assertTrue($closed['payload']['complete'] ?? false, 'Close readiness no longer reports a stale Learning binding.');

        $decision = $store->find($run->runId);
        self::assertNotNull($decision);
        self::assertSame(RunLearningDecisionStatus::NO_DURABLE_LEARNING, $decision->decision);
        self::assertSame('lars', $decision->decidedBy);
        self::assertNull($decision->reason);
        self::assertSame($run->contractRevision, $decision->contractRevision);
        self::assertNotNull($decision->implementationSnapshot);
        $archive = glob(dirname($decision->path) . '/archive/' . hash('sha256', $run->runId) . '/*.json');
        self::assertIsArray($archive);
        self::assertCount(1, $archive, 'The store archives the legacy decision.');
        $archived = json_decode((string) file_get_contents($archive[0]), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($archived);
        self::assertSame('Decision recorded before evidence binding.', $archived['reason'] ?? null);
    }

    /** A legacy unbound decision whose fields equal the rerun's is not a rerun: it is replaced and the Run closes. */
    public function testFinishLearningReplacesAnIdenticalLegacyUnboundDecision(): void
    {
        $taskId = 'ad-hoc-legacy-identical-001';
        [$run, , $review] = $this->reviewedTask($taskId);
        self::assertSame([], $this->closeoutFailures($this->finish($taskId, ['--format=json', '--reviewed-report-sha256', $review, '--by', 'fixture-reviewer'])));
        $store = new RunLearningDecisionStore(WorkflowLearningRoot::forRun($this->root, $run));
        self::assertNull($store->record($run->runId, RunLearningDecisionStatus::NO_DURABLE_LEARNING, 'lars')->implementationSnapshot);

        $closed = $this->finish($taskId, ['--format=json', '--learning', 'no_durable_learning', '--by', 'lars']);
        self::assertSame(0, $closed['exit'], json_encode($closed['payload'], JSON_THROW_ON_ERROR));
        self::assertTrue($closed['payload']['complete'] ?? false);

        $decision = $store->find($run->runId);
        self::assertNotNull($decision);
        self::assertSame($run->contractRevision, $decision->contractRevision);
        self::assertNotNull($decision->implementationSnapshot);
        self::assertCount(1, glob(dirname($decision->path) . '/archive/' . hash('sha256', $run->runId) . '/*.json') ?: []);
    }

    /** `finish --finding` replaces a legacy unbound Learning decision the same way. */
    public function testFindingIdFinishReplacesALegacyUnboundDecision(): void
    {
        $taskId = 'ad-hoc-legacy-finding-001';
        [$run, $session, $review] = $this->reviewedTask($taskId);
        $learningRoot = WorkflowLearningRoot::forRun($this->root, $run);
        $id = (new FindingCreator())->createValidated(
            root: $learningRoot,
            taskId: $taskId,
            session: $session->id,
            createdBy: 'fixture-reviewer',
            scope: ['src/Foo.php'],
            observation: 'An existing Finding of this Run.',
            evidence: [['type' => 'runtime_observation', 'summary' => 'Fixture evidence.']],
            hypothesis: 'finish --finding replaces a legacy unbound decision.',
            validatedConclusion: 'The legacy decision is archived and a bound one recorded.',
            confidence: 'high',
            sensitivity: 'public',
        )->finding->id;
        self::assertSame([], $this->closeoutFailures($this->finish($taskId, ['--format=json', '--reviewed-report-sha256', $review, '--by', 'fixture-reviewer'])));
        $store = new RunLearningDecisionStore($learningRoot);
        self::assertNull($store->record($run->runId, RunLearningDecisionStatus::NO_DURABLE_LEARNING, 'lars')->contractRevision);

        $closed = $this->finish($taskId, ['--format=json', '--finding', $id, '--by', 'lars']);
        self::assertSame(0, $closed['exit'], json_encode($closed['payload'], JSON_THROW_ON_ERROR));
        self::assertTrue($closed['payload']['complete'] ?? false);

        $decision = $store->find($run->runId);
        self::assertNotNull($decision);
        self::assertSame(RunLearningDecisionStatus::FINDINGS_RECORDED, $decision->decision);
        self::assertSame([$id], $decision->findingIds);
        self::assertSame($run->contractRevision, $decision->contractRevision);
        self::assertNotNull($decision->implementationSnapshot);
        self::assertCount(1, glob(dirname($decision->path) . '/archive/' . hash('sha256', $run->runId) . '/*.json') ?: []);
    }

    /**
     * @param array{exit: int, payload: array<string, mixed>} $result
     * @return list<string>
     */
    private function closeoutFailures(array $result): array
    {
        $messages = [];
        $blockers = $result['payload']['blockers'] ?? [];
        foreach (is_array($blockers) ? $blockers : [] as $blocker) {
            if (is_array($blocker) && ($blocker['code'] ?? null) === 'finish.closeout_failed') {
                $messages[] = (string) ($blocker['message'] ?? '');
            }
        }

        return $messages;
    }

    /** @return array<string, string> */
    private function learningDigests(string $learningRoot): array
    {
        $digests = [];
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($learningRoot, RecursiveDirectoryIterator::SKIP_DOTS)) as $file) {
            $digests[(string) $file] = (string) hash_file('sha256', (string) $file);
        }
        ksort($digests);

        return $digests;
    }

    /**
     * An approved ad-hoc task whose first finish ran validation and prepared the review report.
     *
     * @return array{GovernedRun, Session, string}
     */
    private function reviewedTask(string $taskId): array
    {
        $contracts = new TaskContractStore($this->root);
        $contracts->create(
            $taskId,
            'Create durable Learning through the owner API.',
            ['src/Foo.php'],
            [],
            ['php -r "exit(0);"'],
            'fixture-planner',
        );
        $contract = $contracts->approve($taskId, 'fixture-approver', $contracts->load($taskId)->revision);
        $session = (new SessionStore())->create($this->root . '/.agent-loop/sessions', $taskId, by: 'fixture-agent');
        $run = ManualProfileLifecycleFixture::run($this->root, $contract, $session, $this->root . '/.agent-loop/learning');

        $recall = $this->root . '/.agent-loop/recall/' . $taskId;
        mkdir($recall, 0o775, true);
        file_put_contents($recall . '/meta.json', json_encode([
            'schema_version' => '1.0',
            'task_id' => $taskId,
            'compilation_id' => $taskId . '-fixture',
            'bundle_sha256' => str_repeat('a', 64),
            'selected_guidance' => [],
            'selected_constraints' => [],
            'output_hashes' => [],
        ], JSON_THROW_ON_ERROR));
        file_put_contents($recall . '/validation-plan.md', "# Validation\n\nRun the approved command.\n");

        $prepared = $this->finish($taskId, ['--format=json']);
        self::assertSame(1, $prepared['exit']);

        $review = (new WorkflowReviewReportReader($this->root))->read($taskId);
        self::assertSame('unacknowledged', $review['status']);
        self::assertIsString($review['sha256']);

        return [$run, $session, $review['sha256']];
    }

    /**
     * @param list<string> $options
     * @return array{exit: int, payload: array<string, mixed>}
     */
    private function finish(string $taskId, array $options): array
    {
        ob_start();
        try {
            // The front door routes `finish --finding` to its adapter.
            $exit = in_array('--finding', $options, true)
                ? (new HostFinishFindingIdAdapter($this->root))->run([$taskId, ...$options])
                : (new HostFrontDoorCommand($this->root))->run('finish', [$taskId, ...$options]);
            $stdout = ob_get_contents();
        } finally {
            ob_end_clean();
        }
        if (!is_string($stdout)) {
            throw new RuntimeException('Unable to capture finish JSON.');
        }
        $payload = json_decode($stdout, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($payload)) {
            throw new RuntimeException('Finish JSON did not decode to an object.');
        }

        return ['exit' => $exit, 'payload' => $payload];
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
