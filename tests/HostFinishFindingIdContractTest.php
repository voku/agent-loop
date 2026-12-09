<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use voku\AgentLearning\FindingCreator;
use voku\AgentLearning\RunLearningDecisionStore;
use voku\AgentLoop\Run\GovernedRun;
use voku\AgentLoop\Run\GovernedRunStore;
use voku\AgentLoop\Run\RunManifestProjector;
use voku\AgentLoop\Workflow\HostFrontDoorApplication;
use voku\AgentLoop\Workflow\ReviewAcknowledgementStore;
use voku\AgentLoop\Workflow\TaskContractStore;
use voku\AgentLoop\Workflow\WorkflowHumanDecisionService;
use voku\AgentLoop\Workflow\WorkflowReviewReportReader;
use voku\AgentSession\Session;
use voku\AgentSession\SessionStore;

final class HostFinishFindingIdContractTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/agent-loop-finish-existing-finding-' . bin2hex(random_bytes(5));
        mkdir($this->root . '/src', 0o775, true);
        mkdir($this->root . '/.agent-loop/learning', 0o775, true);
        file_put_contents($this->root . '/src/Foo.php', "<?php\nreturn 'current';\n");
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->root);
    }

    public function testJsonFinishRecordsMultipleExistingFindingIds(): void
    {
        [$run, $session, $reviewSha256] = $this->prepareReview('FINISH-318');
        $findingIds = $this->createFindings($run, $session, 2);

        $result = $this->finishJson('FINISH-318', [
            '--reviewed-report-sha256', $reviewSha256,
            '--learning', 'findings_recorded',
            '--learning-reason', 'Two existing durable findings explain the close-out.',
            '--by', 'fixture-reviewer',
            '--finding', $findingIds[0],
            '--finding', $findingIds[1],
        ]);

        self::assertSame(0, $result['exit'], json_encode($result['payload'], JSON_THROW_ON_ERROR));
        self::assertTrue($result['payload']['complete'] ?? false);
        self::assertSame('accepted', $result['payload']['mutation_status'] ?? null);

        $decision = (new RunLearningDecisionStore($this->root . '/.agent-loop/learning'))->find($run->runId);
        self::assertNotNull($decision);
        self::assertSame($findingIds, $decision->findingIds);
    }

    public function testTextFinishRecordsMultipleExistingFindingIds(): void
    {
        [$run, $session, $reviewSha256] = $this->prepareReview('FINISH-319');
        $findingIds = $this->createFindings($run, $session, 2);

        ob_start();
        try {
            $exit = (new HostFrontDoorApplication($this->root))->run('finish', [
                'FINISH-319',
                '--reviewed-report-sha256', $reviewSha256,
                '--learning', 'findings_recorded',
                '--learning-reason', 'The text front door must preserve existing finding ids too.',
                '--by', 'fixture-reviewer',
                '--finding', $findingIds[0],
                '--finding', $findingIds[1],
            ]);
            $stdout = (string) ob_get_contents();
        } finally {
            ob_end_clean();
        }

        self::assertSame(0, $exit, $stdout);
        self::assertStringContainsString('Complete: yes', $stdout);

        $decision = (new RunLearningDecisionStore($this->root . '/.agent-loop/learning'))->find($run->runId);
        self::assertNotNull($decision);
        self::assertSame($findingIds, $decision->findingIds);
    }

    public function testJsonFinishMakesRefusedFindingsRecordedMutationExplicit(): void
    {
        [, , $reviewSha256] = $this->prepareReview('FINISH-320');

        $result = $this->finishJson('FINISH-320', [
            '--reviewed-report-sha256', $reviewSha256,
            '--learning', 'findings_recorded',
            '--learning-reason', 'This intentionally omits the required finding id.',
            '--by', 'fixture-reviewer',
        ]);

        self::assertSame(1, $result['exit']);
        self::assertFalse($result['payload']['complete'] ?? true);
        self::assertSame('refused', $result['payload']['mutation_status'] ?? null);
        self::assertSame('finish.closeout_failed', $result['payload']['error']['code'] ?? null);
        self::assertStringContainsString('finding id', (string) ($result['payload']['error']['message'] ?? ''));
    }

    public function testFindingIdFinishRefusesReservedStandingActorWithoutWritingAcknowledgement(): void
    {
        [$run, $session, $reviewSha256] = $this->prepareReview('FINISH-879-FINDING');
        $findingId = $this->createFindings($run, $session, 1)[0];

        $result = $this->finishJson('FINISH-879-FINDING', [
            '--reviewed-report-sha256', $reviewSha256,
            '--by', 'standing:spoofed',
            '--finding', $findingId,
        ]);

        self::assertSame(1, $result['exit']);
        self::assertSame('refused', $result['payload']['mutation_status'] ?? null);
        self::assertStringContainsString('standing:', (string) ($result['payload']['error']['message'] ?? ''));
        self::assertNull((new ReviewAcknowledgementStore($this->root))->find('FINISH-879-FINDING'));
        self::assertNull((new RunLearningDecisionStore($this->root . '/.agent-loop/learning'))->find($run->runId));
    }

    public function testLegacyReservedContractDoesNotOfferHumanReviewAction(): void
    {
        $taskId = 'FINISH-879-LEGACY-ACTION';
        [$run] = $this->prepareReview($taskId);
        $contracts = new TaskContractStore($this->root);
        $contract = $contracts->load($taskId);
        $contractData = json_decode((string) file_get_contents($contract->path), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($contractData);
        $contractData['approved_by'] = 'standing:legacy-spoof';
        self::assertNotFalse(file_put_contents(
            $contract->path,
            json_encode($contractData, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT) . "\n",
        ));

        $contractDigest = hash_file('sha256', $contract->path);
        self::assertIsString($contractDigest);
        $runData = json_decode((string) file_get_contents($run->path), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($runData);
        self::assertIsArray($runData['contract_source'] ?? null);
        $runData['contract_source']['sha256'] = 'sha256:' . $contractDigest;
        self::assertNotFalse(file_put_contents(
            $run->path,
            json_encode($runData, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT) . "\n",
        ));

        $manifest = (new RunManifestProjector($this->root))->project($taskId);
        self::assertSame('warn', $manifest->references['review']['state']);
        $review = (new WorkflowReviewReportReader($this->root))->read($taskId);
        self::assertTrue($review['exists']);
        self::assertSame('warn', $review['report_status']);
        self::assertSame('warn', $review['status']);
        self::assertSame([], (new WorkflowHumanDecisionService($this->root))->availableActions($taskId)->actions);
    }

    public function testLearningDispositionRefusesReservedStandingActorAfterOrdinaryReviewAck(): void
    {
        [$run, , $reviewSha256] = $this->prepareReview('FINISH-879-LEARNING');

        $ack = $this->finishJson('FINISH-879-LEARNING', [
            '--reviewed-report-sha256', $reviewSha256,
            '--by', 'fixture-reviewer',
        ]);
        self::assertSame(1, $ack['exit']);
        $acknowledgement = (new ReviewAcknowledgementStore($this->root))->find('FINISH-879-LEARNING');
        self::assertNotNull($acknowledgement);
        self::assertSame('fixture-reviewer', $acknowledgement->acknowledgedBy);

        $result = $this->finishJson('FINISH-879-LEARNING', [
            '--by', 'standing:spoofed',
            '--learning', 'no_durable_learning',
        ]);
        self::assertSame(1, $result['exit']);
        self::assertSame('refused', $result['payload']['mutation_status'] ?? null);
        self::assertStringContainsString('standing:', (string) ($result['payload']['error']['message'] ?? ''));
        self::assertNull((new RunLearningDecisionStore($this->root . '/.agent-loop/learning'))->find($run->runId));
    }

    public function testJsonFinishRefusesMissingFindingId(): void
    {
        [, , $reviewSha256] = $this->prepareReview('FINISH-321');

        $result = $this->finishJson('FINISH-321', [
            '--reviewed-report-sha256', $reviewSha256,
            '--learning', 'findings_recorded',
            '--learning-reason', 'A missing Finding must never become durable run lineage.',
            '--by', 'fixture-reviewer',
            '--finding', 'finding.2026-08-27.abcdef',
        ]);

        self::assertSame(1, $result['exit']);
        self::assertSame('refused', $result['payload']['mutation_status'] ?? null);
        self::assertStringContainsString(
            'not a validated Finding in the active Learning root',
            (string) ($result['payload']['error']['message'] ?? ''),
        );
    }

    public function testJsonFinishRefusesForeignFindingLineage(): void
    {
        [$run, $session, $reviewSha256] = $this->prepareReview('FINISH-322');
        $foreignFindingId = $this->createFindings($run, $session, 1, 'FOREIGN-999')[0];

        $result = $this->finishJson('FINISH-322', [
            '--reviewed-report-sha256', $reviewSha256,
            '--learning', 'findings_recorded',
            '--learning-reason', 'A Finding from another task must not attach to this Run.',
            '--by', 'fixture-reviewer',
            '--finding', $foreignFindingId,
        ]);

        self::assertSame(1, $result['exit']);
        self::assertSame('refused', $result['payload']['mutation_status'] ?? null);
        self::assertStringContainsString(
            'does not belong to the governed task/session lineage',
            (string) ($result['payload']['error']['message'] ?? ''),
        );
    }


    /**
     * #1535: the agent-loop-learning-boundary capture example omitted --session, so the
     * Finding got a manual:<id> session that finish refused (GH-1497). Runs the documented
     * commands through the binary; the lineage check itself stays strict.
     */
    public function testDocumentedCaptureWithRunSessionCanBeRecordedAndCaptureWithoutItIsRefused(): void
    {
        [$run, $session, $reviewSha256] = $this->prepareReview('FINISH-1535');
        // The Learning CLI resolves a root only once it has the layout `init` scaffolds.
        if (!is_dir($this->root . '/.agent-loop/learning/findings')) {
            mkdir($this->root . '/.agent-loop/learning/findings', 0o775, true);
        }

        $status = $this->runBinary(['workflow', 'status', 'FINISH-1535', '--format=json']);
        $sessionId = json_decode($status['stdout'], true, 512, JSON_THROW_ON_ERROR)['manifest']['references']['session']['session_id'] ?? null;
        self::assertSame($session->id, $sessionId, $status['stdout'] . $status['stderr']);

        $withoutSession = $this->captureAndValidate([]);
        $refused = $this->finishJson('FINISH-1535', [
            '--reviewed-report-sha256', $reviewSha256,
            '--learning', 'findings_recorded',
            '--by', 'fixture-reviewer',
            '--finding', $withoutSession,
        ]);
        self::assertSame(1, $refused['exit']);
        self::assertSame('refused', $refused['payload']['mutation_status'] ?? null);
        self::assertStringContainsString(
            'does not belong to the governed task/session lineage',
            (string) ($refused['payload']['error']['message'] ?? ''),
        );

        $withSession = $this->captureAndValidate(['--session', $sessionId]);
        $recorded = $this->finishJson('FINISH-1535', [
            '--reviewed-report-sha256', $reviewSha256,
            '--learning', 'findings_recorded',
            '--by', 'fixture-reviewer',
            '--finding', $withSession,
        ]);
        self::assertSame(0, $recorded['exit'], json_encode($recorded['payload'], JSON_THROW_ON_ERROR));
        self::assertTrue($recorded['payload']['complete'] ?? false);

        $decision = (new RunLearningDecisionStore($this->root . '/.agent-loop/learning'))->find($run->runId);
        self::assertNotNull($decision);
        self::assertSame('findings_recorded', $decision->decision->value);
        self::assertSame([$withSession], $decision->findingIds);
    }

    /**
     * #1483: `workflow learn --finding` recorded any Finding id without the task/session lineage check
     * that `finish` enforces. Both entry points now share one check.
     */
    public function testWorkflowLearnEnforcesTheSameFindingLineageAsFinish(): void
    {
        [$run, $session, $reviewSha256] = $this->prepareReview('FINISH-1535');
        // workflow learn records through the same recorder as finish, so it needs the same acknowledgement first.
        $acknowledged = $this->finishJson('FINISH-1535', ['--reviewed-report-sha256', $reviewSha256, '--by', 'fixture-reviewer']);
        self::assertNotNull((new ReviewAcknowledgementStore($this->root))->find('FINISH-1535'), json_encode($acknowledged['payload'], JSON_THROW_ON_ERROR));
        if (!is_dir($this->root . '/.agent-loop/learning/findings')) {
            mkdir($this->root . '/.agent-loop/learning/findings', 0o775, true);
        }
        $decisions = new RunLearningDecisionStore($this->root . '/.agent-loop/learning');

        $foreign = $this->createFindings($run, $session, 1, 'FOREIGN-1483')[0];
        foreach (['missing' => 'finding.2026-01-01.000000', 'manual session' => $this->captureAndValidate([]), 'foreign task' => $foreign] as $case => $findingId) {
            $refused = $this->runBinary(['workflow', 'learn', 'FINISH-1535', '--finding', $findingId, '--by', 'fixture-reviewer']);
            self::assertSame(1, $refused['exit'], $case . ': ' . $refused['stdout']);
            self::assertMatchesRegularExpression(
                '/not a validated Finding in the active Learning root|does not belong to the governed task\/session lineage/',
                $refused['stderr'],
                $case,
            );
            self::assertNull($decisions->find($run->runId), $case . ' must record no decision');
        }

        $own = $this->captureAndValidate(['--session', $session->id]);
        $recorded = $this->runBinary(['workflow', 'learn', 'FINISH-1535', '--finding', $own, '--by', 'fixture-reviewer']);
        self::assertSame(0, $recorded['exit'], $recorded['stdout'] . $recorded['stderr']);
        $decision = (new RunLearningDecisionStore($this->root . '/.agent-loop/learning'))->find($run->runId);
        self::assertNotNull($decision);
        self::assertSame([$own], $decision->findingIds);
    }

    /**
     * T10 run R7 (#1123): Loop accepted the task id OBS-5E1F07, but the Learning
     * owner refused its Finding at the final decision ("missing task references").
     */
    public function testFindingCanBeRecordedForEveryGovernedTaskIdShape(): void
    {
        [$run, , $reviewSha256] = $this->prepareReview('OBS-5E1F07');

        $result = $this->finishJson('OBS-5E1F07', [
            '--reviewed-report-sha256', $reviewSha256,
            '--by', 'fixture-reviewer',
            '--finding-observation', 'Ephemeral Sessions counted as active for the one-Session invariant.',
            '--finding-hypothesis', 'The invariant predates ephemeral Sessions.',
            '--finding-conclusion', 'Verified by a regression test; the Session owner already excludes them.',
            '--finding-confidence', 'high',
            '--finding-sensitivity', 'public',
        ]);

        self::assertSame(0, $result['exit'], json_encode($result['payload'], JSON_THROW_ON_ERROR));
        $decision = (new RunLearningDecisionStore($this->root . '/.agent-loop/learning'))->find($run->runId);
        self::assertNotNull($decision);
        self::assertSame('findings_recorded', $decision->decision->value);
        self::assertCount(1, $decision->findingIds);
    }

    /** @return array{0: GovernedRun, 1: Session, 2: string} */
    private function prepareReview(string $taskId): array
    {
        $contracts = new TaskContractStore($this->root);
        $contracts->create(
            $taskId,
            'Exercise the host finish Learning contract.',
            ['src/Foo.php'],
            [],
            ['php -r "exit(0);"'],
            'fixture-planner',
        );
        $contract = $contracts->approve($taskId, 'fixture-approver', $contracts->load($taskId)->revision);
        $session = (new SessionStore())->create($this->root . '/.agent-loop/sessions', $taskId, by: 'fixture-agent');
        $run = (new GovernedRunStore($this->root))->prepare($contract, $session, $this->root . '/.agent-loop/learning');

        $recall = $this->root . '/.agent-loop/recall/' . $taskId;
        mkdir($recall, 0o775, true);
        file_put_contents($recall . '/meta.json', json_encode([
            'schema_version' => '1.0',
            'task_id' => $taskId,
            'compilation_id' => strtolower($taskId) . '-fixture',
            'bundle_sha256' => str_repeat('a', 64),
            'selected_guidance' => [],
            'selected_constraints' => [],
            'output_hashes' => [],
        ], JSON_THROW_ON_ERROR));
        file_put_contents($recall . '/validation-plan.md', "# Validation\n\nRun the approved command.\n");

        $prepared = $this->finishJson($taskId);
        self::assertSame(1, $prepared['exit']);

        $review = (new WorkflowReviewReportReader($this->root))->read($taskId);
        self::assertSame('unacknowledged', $review['status']);
        self::assertIsString($review['sha256']);

        return [$run, $session, $review['sha256']];
    }

    /**
     * @return list<string>
     */
    private function createFindings(
        GovernedRun $run,
        Session $session,
        int $count,
        ?string $taskId = null,
    ): array {
        $creator = new FindingCreator();
        $root = $this->root . '/.agent-loop/learning';
        $ids = [];
        for ($index = 1; $index <= $count; ++$index) {
            $created = $creator->createValidated(
                root: $root,
                taskId: $taskId ?? $run->taskId,
                session: $session->id,
                createdBy: 'fixture-agent',
                scope: ['src/Foo.php'],
                observation: 'Existing durable finding observation ' . $index . '.',
                evidence: [[
                    'type' => 'runtime_observation',
                    'summary' => 'Fixture evidence ' . $index . '.',
                ]],
                hypothesis: 'Existing finding ids should remain reusable.',
                validatedConclusion: 'finish must forward existing finding id ' . $index . '.',
                confidence: 'high',
                sensitivity: 'public',
            );
            $ids[] = $created->finding->id;
        }
        sort($ids, SORT_STRING);

        return $ids;
    }

    /** @param list<string> $sessionOption */
    private function captureAndValidate(array $sessionOption): string
    {
        $capture = $this->runBinary([
            'learn', 'capture',
            '--task', 'FINISH-1535',
            ...$sessionOption,
            '--by', 'fixture-agent',
            '--observation', 'A reusable lesson surfaced during the Run.',
            '--hypothesis', 'It will recur in later Runs.',
            '--evidence', 'Observed in the fixture Run.',
        ]);
        self::assertSame(0, $capture['exit'], $capture['stdout'] . $capture['stderr']);
        $id = json_decode($capture['stdout'], true, 512, JSON_THROW_ON_ERROR)['id'] ?? null;
        self::assertIsString($id);

        $validate = $this->runBinary([
            'learn', 'finding-transition', $id, 'validated',
            '--by', 'fixture-human',
            '--conclusion', 'The lesson is confirmed by the fixture Run.',
        ]);
        self::assertSame(0, $validate['exit'], $validate['stdout'] . $validate['stderr']);

        return $id;
    }

    /**
     * @param list<string> $args
     * @return array{exit: int, stdout: string, stderr: string}
     */
    private function runBinary(array $args): array
    {
        $pipes = [];
        $process = proc_open(
            [PHP_BINARY, '-d', 'error_reporting=24575', dirname(__DIR__) . '/bin/agent-loop', ...$args],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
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

    /**
     * @param list<string> $options
     * @return array{exit: int, payload: array<string, mixed>}
     */
    private function finishJson(string $taskId, array $options = []): array
    {
        ob_start();
        try {
            $exit = (new HostFrontDoorApplication($this->root))->run(
                'finish',
                [$taskId, '--format=json', ...$options],
            );
            $stdout = (string) ob_get_contents();
        } finally {
            ob_end_clean();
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
