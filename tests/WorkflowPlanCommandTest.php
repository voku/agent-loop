<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use voku\AgentLoop\Workflow\ImplementationSnapshot;
use voku\AgentLoop\RecallOutputRoot;
use voku\AgentLoop\Run\GovernedRunStore;
use voku\AgentLoop\Workflow\HostFrontDoorApplication;
use voku\AgentLoop\Workflow\HostFrontDoorCommand;
use voku\AgentLoop\Workflow\TaskContract;
use voku\AgentLoop\Workflow\TaskContractStore;
use voku\AgentLoop\Workflow\WorkflowApproveCommand;
use voku\AgentLoop\Workflow\WorkflowDecisionTerminalRenderer;
use voku\AgentLoop\Workflow\WorkflowPlanCommand;
use voku\AgentMap\Index\AgentMapIndex;
use voku\AgentMap\Index\AnalysisFingerprint;
use voku\AgentMap\Index\IndexWriter;
use voku\AgentMap\Search\ChunkPolicy;
use voku\AgentRecallCompiler\CompileRequest;
use voku\AgentRecallCompiler\CompileResult;
use voku\AgentSession\SessionStore;

/**
 * @SuppressWarnings("PHPMD.StaticAccess")
 */
final class WorkflowPlanCommandTest extends TestCase
{
    public function testPlanPersistsCandidateContractWithoutSession(): void
    {
        $root = $this->root('plan');

        try {
            ob_start();
            $exit = (new WorkflowPlanCommand($root))->run([
                'ABC-123',
                '--by', 'lars',
                '--file', 'src/Foo.php',
                '--goal', 'Keep scope reviewable.',
                '--scope', 'src/Foo.php',
                '--non-goal', 'No new memory layer.',
                '--validation', 'vendor/bin/phpunit tests/FooTest.php',
                '--tag', 'identity',
                '--behavior-anchor', 'POST request -> FooAction -> persisted state',
                '--base-commit', 'abc123',
            ]);
            $output = (string) ob_get_clean();

            self::assertSame(0, $exit);
            self::assertSame([], (new SessionStore())->all($root . '/.agent-loop/sessions'));

            $contract = (new TaskContractStore($root))->load('ABC-123');
            self::assertSame(TaskContract::CANDIDATE, $contract->status);
            self::assertSame('Keep scope reviewable.', $contract->goal);
            self::assertSame(['src/Foo.php'], $contract->scope);
            self::assertSame(['No new memory layer.'], $contract->nonGoals);
            self::assertSame(['vendor/bin/phpunit tests/FooTest.php'], $contract->validation);
            self::assertSame(['identity'], $contract->tags);
            self::assertSame(['POST request -> FooAction -> persisted state'], $contract->behaviorAnchors);
            self::assertSame('lars', $contract->plannedBy);
            self::assertSame('abc123', $contract->baseCommit);
            self::assertStringContainsString('candidate Contract created', $output);
        } finally {
            $this->removeDirectory($root);
        }
    }

    public function testPlanUsesFilesAsDefaultScopeAndRejectsEphemeralWorkflowPlans(): void
    {
        $root = $this->root('scope');

        try {
            ob_start();
            $exit = (new WorkflowPlanCommand($root))->run([
                'ABC-123', '--by', 'lars',
                '--file', 'src/Foo.php', '--file', 'tests/FooTest.php',
                '--goal', 'Keep scope reviewable.', '--validation', 'vendor/bin/phpunit',
            ]);
            ob_end_clean();

            self::assertSame(0, $exit);
            self::assertSame(
                ['src/Foo.php', 'tests/FooTest.php'],
                (new TaskContractStore($root))->load('ABC-123')->scope,
            );
            self::assertSame([], (new SessionStore())->all($root . '/.agent-loop/sessions'));

            ob_start();
            $ephemeralExit = (new WorkflowPlanCommand($root))->run([
                'EXP-1', '--by', 'lars',
                '--file', 'src/Foo.php', '--goal', 'Experiment.', '--validation', 'vendor/bin/phpunit', '--ephemeral',
            ]);
            ob_end_clean();
            self::assertSame(1, $ephemeralExit);
            self::assertNull((new TaskContractStore($root))->find('EXP-1'));
        } finally {
            $this->removeDirectory($root);
        }
    }

    public function testPlanValidatesRequiredInputsBeforeWriting(): void
    {
        $root = $this->root('invalid');

        try {
            ob_start();
            $exit = (new WorkflowPlanCommand($root))->run([
                'ABC-123', '--by', 'lars',
                '--file', 'src/Foo.php', '--goal', 'Goal',
            ]);
            ob_end_clean();

            self::assertSame(1, $exit);
            self::assertNull((new TaskContractStore($root))->find('ABC-123'));
            self::assertSame([], (new SessionStore())->all($root . '/.agent-loop/sessions'));
        } finally {
            $this->removeDirectory($root);
        }
    }

    /** @return iterable<string, array{list<string>}> */
    public static function placeholderValidations(): iterable
    {
        yield 'goal placeholder' => [['<goal>']];
        yield 'validation placeholder after trimming' => [[' <validation> ']];
        yield 'legacy ellipsis' => [['...']];
        yield 'l2-context skill placeholder' => [['<cmd>']];
        yield 'placeholder in a mixed list' => [['composer ci', '<validation>']];
    }

    /** @param list<string> $validation */
    #[DataProvider('placeholderValidations')]
    public function testPlanRejectsAPlaceholderValidationWithoutWritingANewContract(array $validation): void
    {
        $root = $this->root('placeholder-new');
        $arguments = ['ABC-123', '--by', 'lars', '--file', 'src/Foo.php', '--goal', 'Goal'];
        foreach ($validation as $command) {
            $arguments[] = '--validation';
            $arguments[] = $command;
        }

        try {
            ob_start();
            $exit = (new WorkflowPlanCommand($root))->run($arguments);
            ob_end_clean();

            self::assertSame(1, $exit);
            self::assertNull((new TaskContractStore($root))->find('ABC-123'));

            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('not the template placeholder');
            (new TaskContractStore($root))->create('ABC-123', 'Goal', ['src/Foo.php'], [], $validation, 'lars');
        } finally {
            $this->removeDirectory($root);
        }
    }

    public function testPlanRejectsAPlaceholderRevisionAndKeepsTheApprovedRevision(): void
    {
        $root = $this->root('placeholder-revise');
        $contracts = new TaskContractStore($root);
        $contracts->create('ABC-123', 'Initial scope.', ['src/Foo.php'], [], ['vendor/bin/phpunit'], 'lars');
        $contracts->approve('ABC-123', 'lars', $contracts->load('ABC-123')->revision);
        $approved = (string) file_get_contents($root . '/.agent-loop/contracts/ABC-123/contract.json');

        try {
            ob_start();
            $exit = (new WorkflowPlanCommand($root))->run([
                'ABC-123', '--by', 'lars', '--file', 'src/Foo.php',
                '--goal', 'Expanded scope.', '--validation', '<validation>',
            ]);
            ob_end_clean();

            self::assertSame(1, $exit);
            self::assertSame($approved, file_get_contents($root . '/.agent-loop/contracts/ABC-123/contract.json'));
            self::assertSame(TaskContract::APPROVED, $contracts->load('ABC-123')->status);
        } finally {
            $this->removeDirectory($root);
        }
    }

    public function testPlanKeepsACommandThatOnlyContainsAPlaceholder(): void
    {
        $root = $this->root('placeholder-literal');

        try {
            ob_start();
            $exit = (new WorkflowPlanCommand($root))->run([
                'ABC-123', '--by', 'lars', '--file', 'src/Foo.php', '--goal', 'Goal',
                '--validation', 'echo "<validation>"', '--validation', 'vendor/bin/phpunit --filter ...Test',
            ]);
            ob_end_clean();

            self::assertSame(0, $exit);
            self::assertSame(['echo "<validation>"', 'vendor/bin/phpunit --filter ...Test'], (new TaskContractStore($root))->load('ABC-123')->validation);
        } finally {
            $this->removeDirectory($root);
        }
    }

    public function testPlanRevisionInvalidatesApprovalWithoutStartingSession(): void
    {
        $root = $this->root('revise');
        $contracts = new TaskContractStore($root);
        $contracts->create('ABC-123', 'Initial scope.', ['src/Foo.php'], [], ['vendor/bin/phpunit'], 'lars');
        $contracts->approve('ABC-123', 'lars', $contracts->load('ABC-123')->revision);

        try {
            ob_start();
            $exit = (new WorkflowPlanCommand($root))->run([
                'ABC-123', '--by', 'lars',
                '--file', 'src/Foo.php', '--file', 'tests/FooTest.php',
                '--goal', 'Expanded scope.', '--validation', 'vendor/bin/phpunit tests/FooTest.php',
            ]);
            $output = (string) ob_get_clean();

            self::assertSame(0, $exit);
            self::assertSame([], (new SessionStore())->all($root . '/.agent-loop/sessions'));
            $contract = $contracts->load('ABC-123');
            self::assertSame(2, $contract->revision);
            self::assertSame(TaskContract::CANDIDATE, $contract->status);
            self::assertSame(['src/Foo.php', 'tests/FooTest.php'], $contract->scope);
            self::assertNull($contract->approvedBy);
            self::assertFileExists($root . '/.agent-loop/contracts/ABC-123/history/contract.001.json');
            self::assertStringContainsString('candidate Contract revised', $output);
        } finally {
            $this->removeDirectory($root);
        }
    }

    public function testEnterCreatesRunAndSessionWithoutSessionOwnedContractCopy(): void
    {
        $root = $this->root('enter');
        $contracts = new TaskContractStore($root);
        $contracts->create('ABC-123', 'Keep scope reviewable.', ['src/Foo.php'], [], ['vendor/bin/phpunit'], 'planner');
        /** @var list<CompileRequest> $recallCalls */
        $recallCalls = [];

        try {
            self::assertSame(0, $this->approve($root));
            $this->assertNoPreparedRunState($root);

            $exit = $this->enter(
                $root,
                function (CompileRequest $request) use (&$recallCalls, $root): CompileResult {
                    $recallCalls[] = $request;

                    return $this->compileRecallFixture($root, $request);
                },
            );

            self::assertSame(0, $exit);
            $contract = $contracts->load('ABC-123');
            self::assertSame(TaskContract::APPROVED, $contract->status);
            self::assertSame('lars', $contract->approvedBy);

            $sessions = (new SessionStore())->all($root . '/.agent-loop/sessions');
            self::assertCount(1, $sessions);
            self::assertFileDoesNotExist($sessions[0]->path . '/work-brief.json');
            self::assertFileDoesNotExist($sessions[0]->path . '/approval.json');

            $run = (new GovernedRunStore($root))->find('ABC-123');
            self::assertNotNull($run);
            self::assertSame($sessions[0]->id, $run->sessionId);
            self::assertSame(1, $run->contractRevision);
            $recallInput = $root . '/.agent-loop/runs/ABC-123/recall-input.json';
            self::assertFileExists($recallInput);
            self::assertCount(1, $recallCalls);
            self::assertSame($root . '/.agent-loop/learning', $recallCalls[0]->learningRoot);
            self::assertSame($recallInput, $recallCalls[0]->taskBrief);
            self::assertSame(RecallOutputRoot::resolve($root) . '/ABC-123', $recallCalls[0]->outputDirectory);
        } finally {
            $this->removeDirectory($root);
        }
    }

    public function testEnterBuildsRecallInputFromOwnedArtifacts(): void
    {
        $root = $this->root('recall-input');
        $learningRoot = $root . '/.agent-loop/learning';
        mkdir($root . '/.agent-loop/todo/cards', 0o775, true);
        mkdir($root . '/.agent-loop/map', 0o775, true);
        mkdir($root . '/docs', 0o775, true);
        mkdir($learningRoot, 0o775, true);
        file_put_contents($root . '/.agent-loop/init.json', json_encode([
            'version' => 1,
            'recall' => ['document_manifests' => ['docs/recall-documents.json']],
        ], JSON_THROW_ON_ERROR));
        file_put_contents($root . '/docs/recall-documents.json', json_encode([
            'schema_version' => '1.0',
            'documents' => [],
        ], JSON_THROW_ON_ERROR));
        file_put_contents($root . '/.agent-loop/todo/kanban.config.json', json_encode(['projectPrefix' => 'ABC'], JSON_THROW_ON_ERROR));
        file_put_contents(
            $root . '/.agent-loop/todo/cards/ABC-123.md',
            <<<'CARD'
# ABC-123: Keep the view reviewable

- **Ticket:** ABC-123
- **Lane:** READY
- **Status:** Selected
- **Summary:** Preserve the existing view boundary.
- **Next:** Approve and compile the task context.
- **Validation:** vendor/bin/phpunit tests/FooTest.php
- **Priority:** 1

## Agent Task Brief

Keep the view reviewable through the existing view factory seam.

## Handoff / Context
Use the existing view factory seam.
CARD,
        );
        $this->writeReadyMapAndSearch($root, 'sha256:current');

        $contracts = new TaskContractStore($root);
        $contracts->create('ABC-123', 'Keep scope reviewable.', ['src/Foo.php'], [], ['vendor/bin/phpunit'], 'lars');
        /** @var list<CompileRequest> $recallCalls */
        $recallCalls = [];

        try {
            self::assertSame(0, $this->approve($root));
            self::assertSame(0, $this->enter(
                $root,
                function (CompileRequest $request) use (&$recallCalls, $root): CompileResult {
                    $recallCalls[] = $request;

                    return $this->compileRecallFixture($root, $request);
                },
            ));

            $sessions = (new SessionStore())->all($root . '/.agent-loop/sessions');
            self::assertCount(1, $sessions);
            self::assertFileDoesNotExist($sessions[0]->path . '/kanban-context.json');
            $recallInput = $root . '/.agent-loop/runs/ABC-123/recall-input.json';
            self::assertFileExists($recallInput);
            self::assertCount(1, $recallCalls);
            $request = $recallCalls[0];
            $kanbanContext = $request->kanbanContextProjection?->toArray();
            self::assertIsArray($kanbanContext);
            self::assertSame('ABC-123', $kanbanContext['task_id']);
            self::assertSame('todo/cards/ABC-123.md', $kanbanContext['source']['path']);
            self::assertSame(
                ['title', 'lane', 'status', 'priority', 'next_action'],
                array_keys($kanbanContext['card']),
            );
            self::assertSame($learningRoot, $request->learningRoot);
            self::assertSame($recallInput, $request->taskBrief);
            self::assertSame([$root . '/docs/recall-documents.json'], $request->documentManifests);
            self::assertSame($root . '/.agent-loop/map/php-symbols.json', $request->mapIndex);
            self::assertSame($root, $request->mapRoot);
            self::assertSame($root . '/.agent-loop/map/search.sqlite', $request->mapSearchIndex);
        } finally {
            $this->removeDirectory($root);
        }
    }

    public function testEnterCanResumeRecallAfterCompilationFailureWithoutRecreatingRun(): void
    {
        $root = $this->root('resume');
        $contracts = new TaskContractStore($root);
        $contracts->create('ABC-123', 'Keep scope reviewable.', ['src/Foo.php'], [], ['vendor/bin/phpunit'], 'lars');

        try {
            self::assertSame(0, $this->approve($root));
            self::assertSame(1, $this->enter(
                $root,
                static fn (CompileRequest $request): CompileResult => throw new RuntimeException('Recall compilation refused by fixture.'),
            ));
            self::assertSame(TaskContract::APPROVED, $contracts->load('ABC-123')->status);
            $sessions = (new SessionStore())->all($root . '/.agent-loop/sessions');
            self::assertCount(1, $sessions);
            $firstRun = (new GovernedRunStore($root))->find('ABC-123');
            self::assertNotNull($firstRun);

            self::assertSame(0, $this->enter(
                $root,
                fn (CompileRequest $request): CompileResult => $this->compileRecallFixture($root, $request),
            ));

            self::assertSame($firstRun->runId, (new GovernedRunStore($root))->find('ABC-123')?->runId);
            self::assertCount(1, (new SessionStore())->all($root . '/.agent-loop/sessions'));
        } finally {
            $this->removeDirectory($root);
        }
    }

    public function testEnterRejectsMissingConfiguredRecallDocumentManifestBeforeCompilation(): void
    {
        $root = $this->root('missing-project-policy');
        mkdir($root . '/.agent-loop', 0o775, true);
        file_put_contents($root . '/.agent-loop/init.json', json_encode([
            'version' => 1,
            'recall' => ['document_manifests' => ['docs/missing.json']],
        ], JSON_THROW_ON_ERROR));
        (new TaskContractStore($root))->create(
            'ABC-123',
            'Reject silently missing review policy.',
            ['src/Foo.php'],
            [],
            ['vendor/bin/phpunit'],
            'lars',
        );
        $recallCalled = false;

        try {
            self::assertSame(0, $this->approve($root));
            self::assertSame(1, $this->enter(
                $root,
                static function (CompileRequest $request) use (&$recallCalled): CompileResult {
                    $recallCalled = true;

                    throw new RuntimeException('Typed Recall compilation must not run when document policy is invalid.');
                },
            ));
            self::assertFalse($recallCalled);
        } finally {
            $this->removeDirectory($root);
        }
    }

    private function assertNoPreparedRunState(string $root): void
    {
        self::assertSame([], (new SessionStore())->all($root . '/.agent-loop/sessions'));
        self::assertNull((new GovernedRunStore($root))->find('ABC-123'));
    }

    private function approve(string $root): int
    {
        ob_start();
        try {
            $revision = (new TaskContractStore($root))->load('ABC-123')->revision;
            return (new WorkflowApproveCommand($root))->run(['ABC-123', '--revision', (string) $revision, '--by', 'lars']);
        } finally {
            ob_end_clean();
        }
    }

    /** @param callable(CompileRequest): CompileResult $compiler */
    private function enter(string $root, callable $compiler): int
    {
        \voku\AgentLoop\Tests\Support\ManualProfileLifecycleFixture::beforeEnter($root, 'ABC-123');
        ob_start();
        try {
            return (new HostFrontDoorCommand($root, recallCompiler: $compiler))
                ->run('enter', ['ABC-123', '--format=json']);
        } finally {
            ob_end_clean();
        }
    }

    private function compileRecallFixture(string $root, CompileRequest $request): CompileResult
    {
        $this->writeRecallMeta($root);

        return new CompileResult(
            $request->outputDirectory,
            'ABC-123-001',
            str_repeat('a', 64),
        );
    }

    private function writeRecallMeta(string $root): void
    {
        $directory = RecallOutputRoot::resolve($root) . '/ABC-123';
        if (!is_dir($directory) && !mkdir($directory, 0o775, true) && !is_dir($directory)) {
            throw new RuntimeException('Unable to create Recall fixture directory.');
        }
        file_put_contents(
            $directory . '/meta.json',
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
    }

    private function writeReadyMapAndSearch(string $root, string $snapshot): void
    {
        (new IndexWriter())->write(
            new AgentMapIndex(
                schemaVersion: '2.0',
                root: $root,
                backend: 'test',
                files: [],
                fingerprint: new AnalysisFingerprint(
                    '2.2.0',
                    'sha256:config',
                    'sha256:lock',
                    $snapshot,
                ),
            ),
            $root . '/.agent-loop/map/php-symbols.json',
        );

        $pdo = new PDO(
            'sqlite:' . $root . '/.agent-loop/map/search.sqlite',
            null,
            null,
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
        );
        $pdo->exec('CREATE TABLE search_meta (key TEXT PRIMARY KEY, value TEXT NOT NULL)');
        $statement = $pdo->prepare('INSERT INTO search_meta (key, value) VALUES (:key, :value)');
        $statement->execute(['key' => 'map_snapshot', 'value' => $snapshot]);
        $statement->execute(['key' => 'chunk_policy_version', 'value' => (string) ChunkPolicy::VERSION]);
        $pdo->exec('CREATE TABLE code_chunks (chunk_id TEXT PRIMARY KEY)');
    }

    public function testPlanFailsClosedIfCandidateRevisionChangesBeforePresentation(): void
    {
        $root = $this->root('plan-concurrent-revision');
        $taskId = 'TASK-PLAN-CONCURRENT-REVISION';
        $revised = false;
        $output = '';

        try {
            ob_start();
            ob_start(
                static function (string $chunk) use ($root, $taskId, &$revised): string {
                    if (!$revised && str_contains($chunk, 'candidate Contract created')) {
                        (new TaskContractStore($root))->revise(
                            $taskId,
                            'Revised by another process.',
                            ['src/New.php'],
                            [],
                            ['vendor/bin/phpunit'],
                            'second-planner',
                        );
                        $revised = true;
                    }

                    return $chunk;
                },
                1,
            );

            try {
                $exit = (new WorkflowPlanCommand($root))->run([
                    $taskId,
                    '--by', 'first-planner',
                    '--file', 'src/Foo.php',
                    '--goal', 'Original scoped intent.',
                    '--validation', 'vendor/bin/phpunit',
                ]);
            } finally {
                ob_end_flush();
                $output = (string) ob_get_clean();
            }

            self::assertTrue($revised);
            self::assertSame(1, $exit);
            $actual = (new TaskContractStore($root))->load($taskId);
            self::assertSame(2, $actual->revision);
            self::assertSame(TaskContract::CANDIDATE, $actual->status);
            self::assertSame(['src/New.php'], $actual->scope);
            self::assertStringNotContainsString('Next:', $output);
            self::assertStringNotContainsString('agent-loop workflow approve ', $output);
            self::assertSame([], (new SessionStore())->all($root . '/.agent-loop/sessions'));
        } finally {
            $this->removeDirectory($root);
        }
    }

    public function testPlanFailsClosedIfAnotherProcessApprovesBeforePresentation(): void
    {
        $root = $this->root('plan-concurrent-approval');
        $taskId = 'TASK-PLAN-CONCURRENT-1003';
        $approvedDuringPlan = false;
        $output = '';

        try {
            ob_start();
            ob_start(
                static function (string $chunk) use ($root, $taskId, &$approvedDuringPlan): string {
                    if (!$approvedDuringPlan && str_contains($chunk, 'candidate Contract created')) {
                        $contracts = new TaskContractStore($root);
                        $contracts->approve($taskId, 'another-human', $contracts->load($taskId)->revision);
                        $approvedDuringPlan = true;
                    }

                    return $chunk;
                },
                1,
            );

            try {
                $exit = (new WorkflowPlanCommand($root))->run([
                    $taskId,
                    '--by', 'planner',
                    '--file', 'src/Foo.php',
                    '--goal', 'Expose a precise human approval subject.',
                    '--validation', 'vendor/bin/phpunit',
                ]);
            } finally {
                ob_end_flush();
                $output = (string) ob_get_clean();
            }

            self::assertTrue($approvedDuringPlan);
            self::assertSame(1, $exit);
            self::assertSame(TaskContract::APPROVED, (new TaskContractStore($root))->load($taskId)->status);
            self::assertStringNotContainsString('Next:', $output);
            self::assertStringNotContainsString('agent-loop workflow approve ', $output);
            self::assertSame([], (new SessionStore())->all($root . '/.agent-loop/sessions'));
        } finally {
            $this->removeDirectory($root);
        }
    }

    public function testPlanImmediatelyPresentsTheExactHumanApprovalSubject(): void
    {
        $root = $this->root('plan-decision-subject');

        try {
            ob_start();
            $exit = (new WorkflowPlanCommand($root))->run([
                'TASK-PLAN-SUBJECT-1003',
                '--by', 'codex',
                '--file', 'src/Example/ConsumerRequest.php',
                '--goal', 'Capture input facts and prefill eligible forms.',
                '--non-goal', 'Do not change request submission behavior.',
                '--acceptance', 'Unsupported facts never receive unsafe defaults.',
                '--validation', 'vendor/bin/phpunit tests/ConsumerRequestTest.php',
            ]);
            $output = (string) ob_get_clean();

            self::assertSame(0, $exit);
            self::assertStringContainsString('candidate Contract created', $output);
            self::assertStringContainsString("\n\nDecision: Approve Contract TASK-PLAN-SUBJECT-1003 revision 1?\n", $output);
            self::assertStringContainsString('TASK-PLAN-SUBJECT-1003', $output);
            self::assertStringContainsString('Capture input facts and prefill eligible forms.', $output);
            self::assertStringContainsString('Do not change request submission behavior.', $output);
            self::assertStringContainsString('Unsupported facts never receive unsafe defaults.', $output);
            self::assertStringContainsString('vendor/bin/phpunit tests/ConsumerRequestTest.php', $output);
            self::assertStringContainsString('What approval authorizes:', $output);
            self::assertStringContainsString('Request changes:', $output);
            self::assertStringContainsString('Reject: agent-loop workflow reject TASK-PLAN-SUBJECT-1003', $output);

            $approve = 'agent-loop workflow approve TASK-PLAN-SUBJECT-1003 --revision 1 --by <named-actor>' . ApprovalCommandDigest::suffix($root, 'TASK-PLAN-SUBJECT-1003');
            $subjectPosition = strpos($output, 'Decision: Approve Contract TASK-PLAN-SUBJECT-1003 revision 1?');
            $nextPosition = strpos($output, "Full card: agent-loop enter TASK-PLAN-SUBJECT-1003 --details\n\nCommands:\n  Approve: " . $approve . "\n");
            self::assertIsInt($subjectPosition);
            self::assertIsInt($nextPosition);
            self::assertLessThan($nextPosition, $subjectPosition, 'The developer must see the decision before its approval command.');
            self::assertSame(1, substr_count($output, $approve), 'each command prints once');
            foreach (['Decision required: Contract approval', "\nDetails:\n", 'Contract details:', "Next:\n"] as $detail) {
                self::assertStringNotContainsString($detail, $output, 'the default text is the brief; the card needs --details');
            }

            // --details: the full card follows the brief, still before the approval command.
            ob_start();
            $exit = (new WorkflowPlanCommand($root))->run([
                'TASK-PLAN-SUBJECT-1003',
                '--by', 'codex',
                '--supersede',
                '--file', 'src/Example/ConsumerRequest.php',
                '--goal', 'Capture input facts and prefill eligible forms.',
                '--validation', 'vendor/bin/phpunit tests/ConsumerRequestTest.php',
                '--details',
            ]);
            $details = (string) ob_get_clean();
            self::assertSame(0, $exit, $details);
            $briefPosition = strpos($details, 'Decision: Approve Contract TASK-PLAN-SUBJECT-1003 revision 2?');
            $cardPosition = strpos($details, 'Decision required: Contract approval');
            $nextPosition = strpos($details, "Next:\n  agent-loop workflow approve TASK-PLAN-SUBJECT-1003 --revision 2 --by <named-actor>" . ApprovalCommandDigest::suffix($root, 'TASK-PLAN-SUBJECT-1003') . "\n");
            self::assertIsInt($briefPosition);
            self::assertIsInt($cardPosition);
            self::assertIsInt($nextPosition);
            self::assertLessThan($cardPosition, $briefPosition);
            self::assertLessThan($nextPosition, $cardPosition, 'The developer must see the decision before its approval command.');
            self::assertSame(TaskContract::CANDIDATE, (new TaskContractStore($root))->load('TASK-PLAN-SUBJECT-1003')->status);
            self::assertSame([], (new SessionStore())->all($root . '/.agent-loop/sessions'));
        } finally {
            $this->removeDirectory($root);
        }
    }

    public function testOnATerminalTheApprovalDecisionIsTheLastThingPlanPrints(): void
    {
        $root = $this->root('plan-decision-last');

        try {
            // A LearningNote whose scope the task matches: plan names it as a precedent beside the decision.
            mkdir($root . '/src', 0o775, true);
            file_put_contents($root . '/src/CloseGate.php', "<?php\n\nfinal class CloseGate\n{\n}\n");
            $write = static function (string $relative, array $data) use ($root): void {
                mkdir(dirname($root . '/' . $relative), 0o775, true);
                file_put_contents($root . '/' . $relative, json_encode($data, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n");
            };
            $write('.agent-loop/learning/findings/validated/finding.2026-09-16.5c4992.json', [
                'id' => 'finding.2026-09-16.5c4992', 'task_id' => 'GATE-0', 'session' => 'gate-0', 'created_at' => '2026-09-16T05:07:47+00:00', 'created_by' => 'tester', 'scope' => [],
                'observation' => 'A multi-plan task could not close although every bundle passed.', 'hypothesis' => 'The gate resolves one bundle per task.', 'validated_conclusion' => 'Confirmed: sibling bundles are invisible to the gate.',
                'confidence' => 'high', 'validation_status' => 'validated', 'status' => 'validated', 'sensitivity' => 'internal', 'evidence' => [['type' => 'runtime_observation', 'summary' => 'Three bundles passed; close failed.']],
            ]);
            $write('.agent-loop/learning/notes/active/learning-note.2026-09-17.c1e5c4.json', [
                'schema_version' => '1.0', 'id' => 'learning-note.2026-09-17.c1e5c4', 'pattern_key' => 'workflow.close_gate.multi_plan_bundles', 'status' => 'active', 'scope' => ['src/CloseGate.php'], 'tags' => [],
                'source_findings' => ['finding.2026-09-16.5c4992'], 'source_proposals' => [],
                'validation_case' => ['given' => 'a multi-plan task', 'when' => 'close runs', 'then' => 'every bundle is checked'],
                'repository_evidence' => [['source_ref' => 'src/CloseGate.php', 'sha256' => hash_file('sha256', $root . '/src/CloseGate.php')]],
                'content' => [
                    'title' => 'The close gate must see every edit bundle', 'context' => 'One bundle per applied plan.', 'guidance' => 'Enumerate every per-plan bundle of the task.', 'why_it_works' => 'The gate judges the real applied plans.',
                    'when_to_apply' => 'When changing the edit-verification gate.', 'when_not_to_apply' => 'For tasks without edit plans.', 'verification' => 'Regression tests with several bundles.', 'failed_approaches' => [], 'examples' => [],
                ],
                'created_at' => '2026-09-17T00:00:00+00:00', 'updated_at' => '2026-09-17T00:00:00+00:00', 'retired_reason' => null,
            ]);
            $plan = static function (WorkflowDecisionTerminalRenderer|false|null $terminal, string ...$extra) use ($root): string {
                ob_start();
                try {
                    (new WorkflowPlanCommand($root, $terminal))->run(['GATE-1', '--by', 'tester', '--file', 'src/CloseGate.php', '--goal', 'Fix the close gate.', '--validation', 'php -l src/CloseGate.php', ...array_values($extra)]);
                } finally {
                    $output = (string) ob_get_clean();
                }

                return $output;
            };
            $precedent = "\nLearning precedent (candidate contract): ";

            // Not a terminal: the decision, then the precedent, as before.
            foreach ([null, false] as $notATerminal) {
                $plain = $plan($notATerminal);
                self::assertStringContainsString("\n\nDecision: Approve Contract GATE-1 revision ", $plain);
                self::assertGreaterThan(strpos($plain, "\nCommands:\n"), strpos($plain, $precedent), $plain);
            }

            // A terminal: the precedent first, the decision last.
            $text = $plan(new WorkflowDecisionTerminalRenderer(80, 60, false));
            self::assertLessThan(strpos($text, "\n\n? Approve Contract GATE-1 revision "), strpos($text, $precedent), $text);
            self::assertMatchesRegularExpression('/\n  Full card +agent-loop enter GATE-1 --details\n$/', $text);

            // --details asks for everything: the full card follows the brief, and the precedent stays below both.
            $details = $plan(new WorkflowDecisionTerminalRenderer(80, 60, false), '--details');
            self::assertGreaterThan(strpos($details, "\n\n? Approve Contract GATE-1 revision "), strpos($details, $precedent), $details);
        } finally {
            $this->removeDirectory($root);
        }
    }

    public function testPlanWithJsonFlagOutputsStructuredJson(): void
    {
        $root = $this->root('plan-json');

        try {
            ob_start();
            $exit = (new WorkflowPlanCommand($root))->run([
                'ABC-JSON',
                '--by', 'lars',
                '--file', 'src/Foo.php',
                '--goal', 'Structured plan test.',
                '--non-goal', 'Do not auto-approve this revision.',
                '--acceptance', 'Show the exact request before approval.',
                '--validation', 'vendor/bin/phpunit',
                '--json',
            ]);
            $output = (string) ob_get_clean();

            self::assertSame(0, $exit);
            $decoded = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
            self::assertSame('1.0', $decoded['schema_version']);
            self::assertSame('workflow plan', $decoded['command']);
            self::assertSame('ABC-JSON', $decoded['task_id']);
            self::assertSame('created', $decoded['action']);
            self::assertSame('Structured plan test.', $decoded['goal']);
            self::assertSame('decision_required', $decoded['next_action_kind']);
            self::assertSame('agent-loop workflow approve ABC-JSON --revision 1 --by <named-actor>' . ApprovalCommandDigest::suffix($root, 'ABC-JSON'), $decoded['next_action']);
            self::assertSame('contract_approval', $decoded['human_decision']['type']);
            self::assertSame('human_required', $decoded['human_decision']['authority']);
            self::assertSame('Structured plan test.', $decoded['human_decision']['subject']['goal']);
            self::assertSame(['src/Foo.php'], $decoded['human_decision']['subject']['scope']);
            self::assertSame(['Do not auto-approve this revision.'], $decoded['human_decision']['subject']['non_goals']);
            self::assertSame(['Show the exact request before approval.'], $decoded['human_decision']['subject']['acceptance_criteria']);
            self::assertSame(['vendor/bin/phpunit'], $decoded['human_decision']['subject']['validation']);

            ob_start();
            $enterExit = (new HostFrontDoorApplication($root))->run('enter', ['ABC-JSON', '--format=json']);
            $enterOutput = (string) ob_get_clean();
            self::assertSame(2, $enterExit, $enterOutput);
            $enter = json_decode($enterOutput, true, 512, JSON_THROW_ON_ERROR);
            self::assertSame($enter['human_decision'], $decoded['human_decision'], 'PLAN and ENTER must present the same owner decision.');
            self::assertSame(TaskContract::CANDIDATE, (new TaskContractStore($root))->load('ABC-JSON')->status);
        } finally {
            $this->removeDirectory($root);
        }
    }

    public function testPlanDefaultsBaseCommitToCurrentGitHeadWhenUnspecified(): void
    {
        $root = $this->root('plan-git-head');
        mkdir($root . '/src', 0o775, true);
        file_put_contents($root . '/src/Foo.php', "<?php\nfinal class Foo {}\n");

        if (self::runGit($root, 'init', '--quiet', '--initial-branch=main') === null) {
            $this->removeDirectory($root);
            self::markTestSkipped('git init is not available.');
        }
        self::runGit($root, 'config', 'user.email', 'dev@test.local');
        self::runGit($root, 'config', 'user.name', 'Dev');
        self::runGit($root, 'config', 'commit.gpgsign', 'false');
        self::runGit($root, 'add', '.');
        self::runGit($root, 'commit', '--quiet', '--no-gpg-sign', '-m', 'initial');

        $head = self::runGit($root, 'rev-parse', '--verify', 'HEAD');
        self::assertNotNull($head);

        try {
            ob_start();
            $exit = (new WorkflowPlanCommand($root))->run([
                'TASK-GIT-1',
                '--by', 'developer',
                '--file', 'src/Foo.php',
                '--goal', 'Test git head auto-detection.',
                '--validation', 'vendor/bin/phpunit',
            ]);
            ob_end_clean();

            self::assertSame(0, $exit);
            $contract = (new TaskContractStore($root))->load('TASK-GIT-1');
            self::assertSame($head, $contract->baseCommit, 'Contract baseCommit must automatically bind to current Git HEAD when unspecified.');

            // Explicit --base-commit overrides auto-detection
            ob_start();
            $exitExplicit = (new WorkflowPlanCommand($root))->run([
                'TASK-GIT-2',
                '--by', 'developer',
                '--file', 'src/Foo.php',
                '--goal', 'Test explicit base commit override.',
                '--validation', 'vendor/bin/phpunit',
                '--base-commit', 'explicit-sha-1234',
            ]);
            ob_end_clean();

            // An explicit base that is not a commit is refused at plan time: storing it
            // would only produce a Contract that execution later cannot enter.
            self::assertSame(1, $exitExplicit);
            self::assertNull((new TaskContractStore($root))->find('TASK-GIT-2'));
        } finally {
            $this->removeDirectory($root);
        }
    }

    public function testPlannedTrackedFileDeletionRemainsVerifiable(): void
    {
        $root = $this->gitRoot('planned-deletion');

        try {
            ob_start();
            $exit = (new WorkflowPlanCommand($root))->run([
                'TASK-GIT-DELETED',
                '--by', 'planner',
                '--file', 'src/Foo.php',
                '--goal', 'Delete obsolete PHP implementation.',
                '--validation', 'vendor/bin/phpunit',
            ]);
            ob_end_clean();

            self::assertSame(0, $exit);
            $store = new TaskContractStore($root);
            $contract = $store->load('TASK-GIT-DELETED');
            self::assertSame(self::runGit($root, 'rev-parse', '--verify', 'HEAD'), $contract->baseCommit);

            unlink($root . '/src/Foo.php');
            $snapshot = ImplementationSnapshot::capture($root, $contract);
            self::assertSame(['src/Foo.php'], $snapshot->deleted);
            self::assertSame([], $snapshot->files);
            self::assertSame(1, $store->load('TASK-GIT-DELETED')->revision);
        } finally {
            $this->removeDirectory($root);
        }
    }

    public function testLegacySupersessionCapturesGitHeadWithoutGrantingApproval(): void
    {
        $root = $this->gitRoot('legacy-head');

        try {
            $store = new TaskContractStore($root);
            $old = $store->create('TASK-GIT-LEGACY', 'Original intent.', ['src/Foo.php'], [], ['vendor/bin/phpunit'], 'planner');
            self::assertNull($old->baseCommit);
            $store->approve('TASK-GIT-LEGACY', 'reviewer', $old->revision);

            ob_start();
            $exit = (new WorkflowPlanCommand($root))->run([
                'TASK-GIT-LEGACY',
                '--by', 'planner',
                '--supersede',
                '--file', 'src/Foo.php',
                '--goal', 'Original intent.',
                '--validation', 'vendor/bin/phpunit',
            ]);
            ob_end_clean();

            self::assertSame(0, $exit);
            $candidate = $store->load('TASK-GIT-LEGACY');
            self::assertSame(2, $candidate->revision);
            self::assertSame(TaskContract::CANDIDATE, $candidate->status);
            self::assertSame(self::runGit($root, 'rev-parse', '--verify', 'HEAD'), $candidate->baseCommit);
            self::assertNull($candidate->approvedBy);
            self::assertSame([], (new SessionStore())->all($root . '/.agent-loop/sessions'));
        } finally {
            $this->removeDirectory($root);
        }
    }

    public function testPlainRevisionPreservesBaseAcrossCommittedDeletionAndScopeAddition(): void
    {
        $root = $this->gitRoot('plain-revision-deletion');

        try {
            $store = new TaskContractStore($root);
            ob_start();
            $initialExit = (new WorkflowPlanCommand($root))->run([
                'TASK-GIT-REVISE',
                '--by', 'planner',
                '--file', 'src/Foo.php',
                '--goal', 'Modernize legacy implementation.',
                '--validation', 'vendor/bin/phpunit',
            ]);
            ob_end_clean();
            self::assertSame(0, $initialExit);
            $baseCommit = $store->load('TASK-GIT-REVISE')->baseCommit;
            self::assertNotNull($baseCommit);
            $store->approve('TASK-GIT-REVISE', 'reviewer', 1);

            unlink($root . '/src/Foo.php');
            file_put_contents($root . '/src/Bar.php', "<?php\nfinal class Bar {}\n");
            self::assertNotNull(self::runGit($root, 'add', '-u'));
            self::assertNotNull(self::runGit($root, 'commit', '--quiet', '--no-gpg-sign', '-m', 'remove Foo'));
            self::assertNotSame($baseCommit, self::runGit($root, 'rev-parse', '--verify', 'HEAD'));

            ob_start();
            $revisionExit = (new WorkflowPlanCommand($root))->run([
                'TASK-GIT-REVISE',
                '--by', 'planner',
                '--file', 'src/Foo.php',
                '--file', 'src/Bar.php',
                '--goal', 'Replace the legacy implementation.',
                '--validation', 'vendor/bin/phpunit',
            ]);
            ob_end_clean();
            self::assertSame(0, $revisionExit);

            $candidate = $store->load('TASK-GIT-REVISE');
            self::assertSame(2, $candidate->revision);
            self::assertSame(TaskContract::CANDIDATE, $candidate->status);
            self::assertSame($baseCommit, $candidate->baseCommit);
            $snapshot = ImplementationSnapshot::capture($root, $candidate);
            self::assertSame(['src/Foo.php'], $snapshot->deleted);
            self::assertCount(1, $snapshot->files);
            self::assertSame('src/Bar.php', $snapshot->files[0]['path']);
        } finally {
            $this->removeDirectory($root);
        }
    }

    public function testPlanWithoutGitPreservesNullBaseCommit(): void
    {
        $root = $this->root('plan-no-git');

        try {
            ob_start();
            $exit = (new WorkflowPlanCommand($root))->run([
                'TASK-NON-GIT-1',
                '--by', 'planner',
                '--file', 'src/Foo.php',
                '--goal', 'Plan safely outside a Git worktree.',
                '--validation', 'vendor/bin/phpunit',
            ]);
            ob_end_clean();

            self::assertSame(0, $exit);
            $contract = (new TaskContractStore($root))->load('TASK-NON-GIT-1');
            self::assertSame(TaskContract::CANDIDATE, $contract->status);
            self::assertNull($contract->baseCommit);
            self::assertSame([], (new SessionStore())->all($root . '/.agent-loop/sessions'));
        } finally {
            $this->removeDirectory($root);
        }
    }

    private function gitRoot(string $suffix): string
    {
        $root = $this->root($suffix);
        mkdir($root . '/src', 0o775, true);
        file_put_contents($root . '/src/Foo.php', "<?php\nfinal class Foo {}\n");

        if (self::runGit($root, 'init', '--quiet', '--initial-branch=main') === null) {
            $this->removeDirectory($root);
            self::markTestSkipped('git init is not available.');
        }
        self::runGit($root, 'config', 'user.email', 'dev@test.local');
        self::runGit($root, 'config', 'user.name', 'Dev');
        self::runGit($root, 'config', 'commit.gpgsign', 'false');
        self::runGit($root, 'add', '.');
        self::assertNotNull(self::runGit($root, 'commit', '--quiet', '--no-gpg-sign', '-m', 'initial'));

        return $root;
    }

    private static function runGit(string $directory, string ...$arguments): ?string
    {
        $command = ['git', '-C', $directory];
        foreach ($arguments as $argument) {
            $command[] = $argument;
        }

        $process = proc_open(
            $command,
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        if (!is_resource($process)) {
            return null;
        }

        $stdout = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return proc_close($process) === 0 && is_string($stdout) ? trim($stdout) : null;
    }

    private function root(string $suffix): string
    {
        return sys_get_temp_dir() . '/agent-loop-' . $suffix . '-' . bin2hex(random_bytes(6));
    }

    private function removeDirectory(string $path): void
    {
        if (!is_dir($path)) {
            return;
        }

        foreach (scandir($path) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $full = $path . '/' . $entry;
            is_dir($full) ? $this->removeDirectory($full) : unlink($full);
        }
        rmdir($path);
    }
}
