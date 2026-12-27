<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use voku\AgentLoop\Execution\AcceptedStageResult;
use voku\AgentLoop\Execution\AttentionKind;
use voku\AgentLoop\Execution\AttentionRequest;
use voku\AgentLoop\Execution\ExecutionProfileName;
use voku\AgentLoop\Execution\ExecutionProfileSelectionStore;
use voku\AgentLoop\Execution\ExecutionState;
use voku\AgentLoop\Execution\ExecutionStateStore;
use voku\AgentLoop\Execution\StageOutcome;
use voku\AgentLoop\Execution\StageResult;
use voku\AgentLoop\Presentation\MessageCatalog;
use voku\AgentLoop\ProjectLayout;
use voku\AgentLoop\Run\GovernedRun;
use voku\AgentLoop\Run\GovernedRunStore;
use voku\AgentLoop\Workflow\TaskContract;
use voku\AgentLoop\Workflow\TaskContractStore;
use voku\AgentLoop\Workflow\Transparency\ContractBoundary;
use voku\AgentLoop\Workflow\WorkflowContextCard;
use voku\AgentLoop\Workflow\WorkflowPlanCommand;
use voku\AgentSession\SessionStore;

/**
 * #1518, finding.2026-11-29.f8fae5, UI-242: a `workflow plan --supersede` that only moves the base commit forward,
 * with no approved scope path changed in between, keeps the human approval and starts a new Run on the new base.
 * Any other change still writes a candidate that needs `workflow approve`.
 */
final class ContractBaseRefreshCarryTest extends TestCase
{
    private const string TASK = 'REFRESH-1';
    private const string GOAL = 'Original approved intent.';

    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/agent-loop-base-refresh-' . bin2hex(random_bytes(5));
        if (!mkdir($this->root . '/src', 0o775, true) && !is_dir($this->root . '/src')) {
            throw new RuntimeException('Unable to create base-refresh fixture root.');
        }
        $this->git('init', '-q');
        $this->git('config', 'user.email', 'fixture@example.invalid');
        $this->git('config', 'user.name', 'fixture');
        file_put_contents($this->root . '/src/Foo.php', "<?php\n");
        file_put_contents($this->root . '/README.md', "readme\n");
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->root);
    }

    /**
     * UI-242: main moved by unrelated commits after the approval. Before, the refresh needed a second human
     * approval; now it carries the first one, records the refresh and replaces the Run of the old base.
     */
    public function testABaseOnlyRefreshCarriesTheHumanApprovalAndStartsANewRun(): void
    {
        $base = $this->commit('base');
        $contracts = $this->approvedContract($base);
        $approved = $contracts->load(self::TASK);
        $run = $this->preparedRun($contracts);
        $newBase = $this->commitFile('README.md', "changed upstream\n");

        $result = $this->plan($newBase);

        self::assertSame('command', $result['next_action_kind']);
        self::assertSame('agent-loop enter ' . self::TASK, $result['next_action']);
        self::assertSame([
            'state' => 'carried',
            'carried_from_revision' => 1,
            'approved_by' => 'lars',
            'approved_at' => $approved->approvedAt,
            'scope_extension' => [
                'kind' => TaskContract::SCOPE_EXTENSION_BASE_REFRESH,
                'from_base_commit' => $base,
                'to_base_commit' => $newBase,
                'refreshed_by' => 'claude',
            ],
            'new_human_approval' => false,
        ], $result['approval']);

        $carried = $contracts->load(self::TASK);
        self::assertSame(2, $carried->revision);
        self::assertSame(TaskContract::APPROVED, $carried->status);
        self::assertSame($newBase, $carried->baseCommit);
        self::assertSame(1, $carried->approvalCarriedFromRevision);
        self::assertSame('lars', $carried->approvedBy);
        self::assertSame($approved->goal, $carried->goal);
        self::assertSame($approved->scope, $carried->scope);
        self::assertSame($approved->acceptanceCriteria, $carried->acceptanceCriteria);

        $sessions = new SessionStore();
        $sessionsRoot = (new ProjectLayout($this->root))->sessionsRoot();
        self::assertNull($sessions->activeForTask($sessionsRoot, self::TASK), 'the refresh drops the Session of the old Run');
        $successor = (new GovernedRunStore($this->root))->prepare($carried, $sessions->create($sessionsRoot, self::TASK, by: 'agent'), $this->root . '/.agent-loop/learning');
        self::assertNotSame($run->runId, $successor->runId);
        self::assertSame(2, $successor->contractRevision);
        self::assertSame([], $successor->carriedRevisions);
    }

    public function testAChainedRefreshKeepsNamingTheApprovedBase(): void
    {
        $base = $this->commit('base');
        $contracts = $this->approvedContract($base);
        $this->plan($this->commitFile('README.md', "one\n"));
        $latest = $this->commitFile('README.md', "two\n");

        $result = $this->plan($latest);

        self::assertSame('command', $result['next_action_kind']);
        $carried = $contracts->load(self::TASK);
        self::assertSame(3, $carried->revision);
        self::assertSame(1, $carried->approvalCarriedFromRevision);
        self::assertSame([
            'kind' => TaskContract::SCOPE_EXTENSION_BASE_REFRESH,
            'from_base_commit' => $base,
            'to_base_commit' => $latest,
            'refreshed_by' => 'claude',
        ], $carried->scopeExtension);
        self::assertSame(TaskContract::SCOPE_EXTENSION_BASE_REFRESH, $carried->approvalCarryKind());
        self::assertSame(TaskContract::SCOPE_EXTENSION_BASE_REFRESH, ContractBoundary::fromContract($carried)->toArray()['approval_carry_kind']);
        self::assertStringEndsWith(
            ', carried from revision 1 across a base refresh',
            (new WorkflowContextCard(MessageCatalog::forLanguage('en')))->approval(['by' => 'lars', 'approval_carried_from_revision' => 1, 'approval_carry_kind' => $carried->approvalCarryKind()]),
        );
    }

    /** #1593: one unreadable archived revision degrades the refresh to an ordinary candidate instead of erroring out. */
    public function testAnUnreadableArchivedRevisionDegradesToACandidateWithAWarning(): void
    {
        $base = $this->commit('base');
        $contracts = $this->approvedContract($base);
        $this->plan($this->commitFile('README.md', "one\n"));
        $archives = glob((new ProjectLayout($this->root))->contractHistoryRoot(self::TASK) . '/contract.*.json') ?: [];
        self::assertNotSame([], $archives);
        file_put_contents($archives[0], '{not json');

        $warnings = [];
        $carried = $contracts->carryApprovalForBaseRefresh(self::TASK, 2, $this->commitFile('README.md', "two\n"), 'claude', $warnings);

        self::assertNull($carried);
        self::assertStringContainsString('an archived Contract revision cannot be read', implode("\n", $warnings));
    }

    /**
     * #1593: a focused-test `--add-scope` on a base-refresh revision before `enter` carries nothing; the Run still
     * belongs to the old base, so the extension becomes an ordinary candidate. Pinned as observed; whether that is
     * intended stays open on #1593.
     */
    public function testAFocusedTestExtensionOfABaseRefreshBeforeEnterNeedsAHumanApproval(): void
    {
        mkdir($this->root . '/.agent-loop', 0o775, true);
        file_put_contents($this->root . '/.agent-loop/init.json', json_encode(['contract' => ['focused_test_paths' => ['tests/**/*Test.php']]], JSON_THROW_ON_ERROR));
        $base = $this->commit('base');
        $contracts = $this->approvedContract($base);
        $this->preparedRun($contracts);
        $this->plan($this->commitFile('README.md', "changed upstream\n"));
        self::assertSame(TaskContract::SCOPE_EXTENSION_BASE_REFRESH, $contracts->load(self::TASK)->approvalCarryKind());

        $warnings = [];
        $carried = $contracts->carryApprovalForFocusedTests(self::TASK, 2, ['tests/FooTest.php'], 'claude', $warnings);

        self::assertNull($carried, implode("\n", $warnings));
    }

    /** @return iterable<string, array{0: callable(self, string): string, 1: string}> */
    public static function ineligibleRefreshes(): iterable
    {
        yield 'a scoped file changed upstream' => [
            static fn (self $test, string $base): string => $test->commitFile('src/Foo.php', "<?php\n// upstream\n"),
            'an approved scope path or .agent-loop/init.json changed',
        ];
        yield 'the committed config changed upstream' => [
            static fn (self $test, string $base): string => $test->commitFile(ProjectLayout::CONFIG_RELATIVE, '{"contract":{}}'),
            'an approved scope path or .agent-loop/init.json changed',
        ];
        yield 'an empty commit' => [
            static function (self $test, string $base): string {
                // Nothing staged: the commit holds exactly the tree of the approved base.
                $test->git('commit', '-q', '--allow-empty', '-m', 'empty');
                $commit = $test->gitOutput('rev-parse', 'HEAD');
                $test->git('update-ref', 'refs/remotes/origin/main', $commit);

                return $commit;
            },
            'holds the same tree as the approved base',
        ];
        yield 'a commit only this checkout holds' => [
            static fn (self $test, string $base): string => $test->commitFile('README.md', "local only\n", publish: false),
            'no remote-tracking branch contains the new base',
        ];
        yield 'the new base does not descend from the approved one' => [
            static function (self $test, string $base): string {
                $test->git('checkout', '-q', '--orphan', 'other');
                $test->git('rm', '-q', '-r', '--cached', '.');

                return $test->commit('unrelated history');
            },
            'does not descend from the approved base',
        ];
    }

    /** @param callable(self, string): string $moveBase */
    #[DataProvider('ineligibleRefreshes')]
    public function testAnIneligibleRefreshNeedsAHumanApproval(callable $moveBase, string $warning): void
    {
        $base = $this->commit('base');
        $contracts = $this->approvedContract($base);
        $this->preparedRun($contracts);

        $result = $this->plan($moveBase($this, $base));

        self::assertSame('decision_required', $result['next_action_kind']);
        self::assertArrayNotHasKey('approval', $result);
        $candidate = $contracts->load(self::TASK);
        self::assertSame(TaskContract::CANDIDATE, $candidate->status);
        self::assertFalse($candidate->hasCarriedApproval());
        self::assertStringContainsString($warning, implode("\n", $this->warnings($result)));
    }

    /**
     * A new Run starts with fresh repair and review budgets, so a base refresh must never take a pending Attention, a
     * review that already requested changes, a failed verify or a blocked or clarification result away from the human.
     *
     * @return iterable<string, array{0: non-empty-list<array{0: string, 1: StageOutcome}>, 1: bool, 2: string}>
     */
    public static function runStatesThatStayWithTheHuman(): iterable
    {
        yield 'a pending Attention' => [[['pre-review-validation', StageOutcome::FAILED]], true, 'is waiting for Attention attention:fixture'];
        yield 'a review that requested changes' => [[['correctness-review', StageOutcome::CHANGES_REQUIRED]], false, 'already requested changes'];
        yield 'a failed verify' => [[['verify', StageOutcome::FAILED]], false, 'stage verify failed'];
        yield 'a blocked verify' => [[['verify', StageOutcome::BLOCKED]], false, 'stage verify of governed Run'];
        yield 'a clarification request' => [[['build', StageOutcome::NEEDS_CLARIFICATION]], false, 'ended needs_clarification'];
    }

    /** @param non-empty-list<array{0: string, 1: StageOutcome}> $results */
    #[DataProvider('runStatesThatStayWithTheHuman')]
    public function testARunStateThatAwaitsAHumanKeepsTheRefreshFromCarryingTheApproval(array $results, bool $attention, string $warning): void
    {
        $contracts = $this->approvedContract($this->commit('base'));
        $run = $this->preparedRun($contracts);
        $this->writeExecutionState($run, $results, $attention);

        $result = $this->plan($this->commitFile('README.md', "changed upstream\n"));

        self::assertSame('decision_required', $result['next_action_kind']);
        self::assertSame(TaskContract::CANDIDATE, $contracts->load(self::TASK)->status);
        self::assertStringContainsString($warning, implode("\n", $this->warnings($result)));
    }

    /**
     * The reproduced budget-reset attack: two identical pre-review validation failures, then a refresh to start a new
     * Run with a fresh failure streak. One refresh after failures is allowed and recorded on the revision; the next
     * one after failures, in the new Run, needs a human.
     */
    public function testOnlyOneRefreshAfterValidationFailuresEvenAcrossNewRuns(): void
    {
        $contracts = $this->approvedContract($this->commit('base'));
        $first = $this->preparedRun($contracts);
        $this->writeExecutionState($first, [['pre-review-validation', StageOutcome::FAILED], ['build', StageOutcome::COMPLETED], ['pre-review-validation', StageOutcome::FAILED]]);

        $refreshed = $this->plan($this->commitFile('README.md', "fix upstream\n"));

        self::assertSame('command', $refreshed['next_action_kind']);
        self::assertTrue($contracts->load(self::TASK)->scopeExtension['after_validation_failures'] ?? false);
        $second = $this->newRun($contracts);
        self::assertNotSame($first->runId, $second->runId);
        $this->writeExecutionState($second, [['pre-review-validation', StageOutcome::FAILED], ['build', StageOutcome::COMPLETED], ['pre-review-validation', StageOutcome::FAILED]]);

        $result = $this->plan($this->commitFile('README.md', "again upstream\n"));

        self::assertSame('decision_required', $result['next_action_kind']);
        self::assertSame(TaskContract::CANDIDATE, $contracts->load(self::TASK)->status);
        self::assertStringContainsString('revision 2 already carried the approval across a base refresh after pre-review validation failures', implode("\n", $this->warnings($result)));
    }

    public function testRefreshesAcrossSeveralRunsShareOneBound(): void
    {
        $contracts = $this->approvedContract($this->commit('base'));
        $this->preparedRun($contracts);
        // A clean refresh, then one after failures, then another clean one: three in all, each in a new Run.
        self::assertSame('command', $this->plan($this->commitFile('README.md', "1\n"))['next_action_kind']);
        $this->writeExecutionState($this->newRun($contracts), [['pre-review-validation', StageOutcome::FAILED]]);
        self::assertSame('command', $this->plan($this->commitFile('README.md', "2\n"))['next_action_kind']);
        $this->newRun($contracts);
        self::assertSame('command', $this->plan($this->commitFile('README.md', "3\n"))['next_action_kind']);
        $this->newRun($contracts);

        $result = $this->plan($this->commitFile('README.md', "4\n"));

        self::assertSame('decision_required', $result['next_action_kind']);
        self::assertStringContainsString('already carried 3 base refreshes', implode("\n", $this->warnings($result)));
        $history = array_map(
            static fn (TaskContract $revision): bool => ($revision->scopeExtension['after_validation_failures'] ?? false) === true,
            $contracts->supersededRevisions(self::TASK),
        );
        self::assertSame([false, false, true, false], $history, 'only the refresh after failures is marked');
    }

    public function testOneHumanApprovalCarriesABoundedNumberOfRefreshes(): void
    {
        $contracts = $this->approvedContract($this->commit('base'));
        for ($refresh = 1; $refresh <= TaskContractStore::MAX_BASE_REFRESH_CARRIES; ++$refresh) {
            self::assertSame('command', $this->plan($this->commitFile('README.md', $refresh . "\n"))['next_action_kind'], 'refresh ' . $refresh);
        }

        $result = $this->plan($this->commitFile('README.md', "one too many\n"));

        self::assertSame('decision_required', $result['next_action_kind']);
        self::assertSame(TaskContract::CANDIDATE, $contracts->load(self::TASK)->status);
        self::assertStringContainsString('already carried 3 base refreshes', implode("\n", $this->warnings($result)));
    }

    public function testAnotherChangedFieldWithTheNewBaseNeedsAHumanApproval(): void
    {
        $base = $this->commit('base');
        $contracts = $this->approvedContract($base);
        $newBase = $this->commitFile('README.md', "changed upstream\n");

        $result = $this->plan($newBase, goal: 'A changed intent.');

        self::assertSame('decision_required', $result['next_action_kind']);
        $candidate = $contracts->load(self::TASK);
        self::assertSame(TaskContract::CANDIDATE, $candidate->status);
        self::assertFalse($candidate->hasCarriedApproval());
        self::assertStringContainsString('it changes goal, not only the base commit', implode("\n", $this->warnings($result)));
    }

    public function testAHumanSelectedProfileNeedsAHumanApprovalAndSaysWhy(): void
    {
        $contracts = $this->approvedContract($this->commit('base'));
        (new ExecutionProfileSelectionStore($this->root))->select(self::TASK, ExecutionProfileName::HARDENED, 'lars');

        $result = $this->plan($this->commitFile('README.md', "changed upstream\n"));

        self::assertSame('decision_required', $result['next_action_kind']);
        self::assertSame(TaskContract::CANDIDATE, $contracts->load(self::TASK)->status);
        self::assertStringContainsString('a human selected an execution profile or reviewers for revision 1', implode("\n", $this->warnings($result)));
    }

    /** A delegated approval keeps its label across a base refresh while HEAD still commits `delegated`. */
    public function testABaseRefreshCarriesADelegatedApprovalWithItsLabel(): void
    {
        $base = $this->commitFile(ProjectLayout::CONFIG_RELATIVE, '{"contract":{"approval":"delegated"}}');
        $contracts = $this->candidateContract($base);
        $contracts->approve(self::TASK, 'claude', 1, delegated: true);

        $result = $this->plan($this->commitFile('README.md', "changed upstream\n"));

        self::assertSame('command', $result['next_action_kind']);
        self::assertSame('delegated', $result['approval']['approval_policy']);
        $carried = $contracts->load(self::TASK);
        self::assertSame(1, $carried->approvalCarriedFromRevision);
        self::assertTrue($carried->isDelegatedApproval());
        self::assertTrue($contracts->supersededRevisions(self::TASK)[0]->isDelegatedApproval());
    }

    /** Once HEAD no longer commits `delegated`, a delegated approval is not carried; a human approves the refresh. */
    public function testABaseRefreshDoesNotCarryADelegatedApprovalOnceHeadSaysHuman(): void
    {
        $base = $this->commitFile(ProjectLayout::CONFIG_RELATIVE, '{"contract":{"approval":"delegated"}}');
        $contracts = $this->candidateContract($base);
        $contracts->approve(self::TASK, 'claude', 1, delegated: true);

        // The refreshed base still says delegated (a config change between bases never carries); HEAD does not.
        $refreshed = $this->commitFile('README.md', "changed upstream\n");
        $this->commitFile(ProjectLayout::CONFIG_RELATIVE, '{}');
        $result = $this->plan($refreshed);

        self::assertSame('decision_required', $result['next_action_kind']);
        self::assertStringContainsString('approval was not carried, so this revision needs a human approval', implode("\n", $this->warnings($result)));
        self::assertFalse($contracts->load(self::TASK)->hasCarriedApproval());
        self::assertNull($contracts->load(self::TASK)->approvalPolicy);
    }

    public function testARefreshOfACandidateCarriesNothing(): void
    {
        $base = $this->commit('base');
        $contracts = $this->candidateContract($base);

        $result = $this->plan($this->commitFile('README.md', "changed upstream\n"));

        self::assertSame('decision_required', $result['next_action_kind']);
        self::assertFalse($contracts->load(self::TASK)->hasCarriedApproval());
    }

    /** @return iterable<string, array{0: callable(array<string, mixed>): array<string, mixed>, 1: string}> */
    public static function tamperedRefreshes(): iterable
    {
        yield 'refreshed base is not the revision base' => [
            static function (array $data): array {
                $data['scope_extension']['to_base_commit'] = str_repeat('a', 40);

                return $data;
            },
            'the newer one being base_commit',
        ];
        yield 'from and to are the same commit' => [
            static function (array $data): array {
                $data['scope_extension']['from_base_commit'] = $data['base_commit'];

                return $data;
            },
            'two different full commit ids',
        ];
        yield 'reserved actor refreshed the base' => [
            static function (array $data): array {
                $data['scope_extension']['refreshed_by'] = 'standing:autonomy';

                return $data;
            },
            'non-reserved actor',
        ];
        yield 'a false failure marker' => [
            static function (array $data): array {
                $data['scope_extension']['after_validation_failures'] = false;

                return $data;
            },
            'recorded only as true',
        ];
        yield 'an unexpected key' => [
            static function (array $data): array {
                $data['scope_extension']['paths'] = ['src/Foo.php'];

                return $data;
            },
            'holds exactly kind',
        ];
    }

    /** @param callable(array<string, mixed>): array<string, mixed> $tamper */
    #[DataProvider('tamperedRefreshes')]
    public function testATamperedBaseRefreshFailsClosed(callable $tamper, string $message): void
    {
        $contracts = $this->approvedContract($this->commit('base'));
        $this->plan($this->commitFile('README.md', "changed upstream\n"));
        $path = $contracts->path(self::TASK);
        $data = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($data);
        file_put_contents($path, json_encode($tamper($data), JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage($message);
        $contracts->load(self::TASK);
    }

    /** Commit everything and, unless told otherwise, publish it as the upstream state on a remote-tracking branch. */
    public function commit(string $message, bool $publish = true): string
    {
        $this->git('add', '-A');
        $this->git('commit', '-q', '--allow-empty', '-m', $message);
        $commit = $this->gitOutput('rev-parse', 'HEAD');
        if ($publish) {
            $this->git('update-ref', 'refs/remotes/origin/main', $commit);
        }

        return $commit;
    }

    public function commitFile(string $relativePath, string $content, bool $publish = true): string
    {
        $path = $this->root . '/' . $relativePath;
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0o775, true);
        }
        file_put_contents($path, $content);

        return $this->commit('change ' . $relativePath, $publish);
    }

    public function git(string ...$arguments): void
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

    /**
     * @param array<string, mixed> $result
     * @return list<string>
     */
    private function warnings(array $result): array
    {
        $warnings = $result['warnings'] ?? [];
        self::assertIsArray($warnings);

        return array_values(array_map(strval(...), $warnings));
    }

    /**
     * Persist the execution state of `$run` with one accepted result per entry.
     *
     * @param non-empty-list<array{0: string, 1: StageOutcome}> $results
     */
    private function writeExecutionState(GovernedRun $run, array $results, bool $attention = false): void
    {
        $digest = 'sha256:' . str_repeat('a', 64);
        $history = [];
        foreach ($results as $index => [$stageId, $outcome]) {
            $history[] = new AcceptedStageResult(
                new StageResult('fixture-' . $index, self::TASK, $run->runId, $run->contractRevision, $digest, $stageId, $index + 1, $outcome, 'fixture-candidate', [], [], 'Fixture stage result.', 'ctx:fixture-' . $index),
                null,
                '2026-12-07T00:00:00+00:00',
            );
        }
        $lastStage = $results[array_key_last($results)][0];
        $state = new ExecutionState(
            self::TASK,
            $run->runId,
            $run->contractRevision,
            $digest,
            $attention ? $lastStage : 'build',
            1,
            'fixture-candidate',
            $attention ? new AttentionRequest('attention:fixture', self::TASK, $run->runId, AttentionKind::VALIDATION_CONFLICT, 'Fixture Attention.', $lastStage, '2026-12-07T00:00:00+00:00') : null,
            $history,
        );
        $path = (new ExecutionStateStore($this->root))->path(self::TASK);
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0o775, true);
        }
        file_put_contents($path, json_encode($state->toArray(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }

    /** What enter does after a carried refresh: a new Session, and a new Run for the refreshed revision. */
    private function newRun(TaskContractStore $contracts): GovernedRun
    {
        $session = (new SessionStore())->create((new ProjectLayout($this->root))->sessionsRoot(), self::TASK, by: 'agent');

        return (new GovernedRunStore($this->root))->prepare($contracts->load(self::TASK), $session, $this->root . '/.agent-loop/learning');
    }

    private function approvedContract(string $base): TaskContractStore
    {
        $contracts = $this->candidateContract($base);
        $contracts->approve(self::TASK, 'lars', 1);

        return $contracts;
    }

    private function candidateContract(string $base): TaskContractStore
    {
        $contracts = new TaskContractStore($this->root);
        $contracts->create(
            self::TASK,
            self::GOAL,
            ['src/Foo.php'],
            [],
            ['composer ci'],
            'planner',
            baseCommit: $base,
            acceptanceCriteria: ['Foo keeps its behaviour.'],
        );

        return $contracts;
    }

    private function preparedRun(TaskContractStore $contracts): GovernedRun
    {
        $session = (new SessionStore())->create((new ProjectLayout($this->root))->sessionsRoot(), self::TASK, by: 'lars');

        return (new GovernedRunStore($this->root))->prepare($contracts->load(self::TASK), $session, $this->root . '/.agent-loop/learning');
    }

    /** @return array<string, mixed> */
    private function plan(string $base, string $goal = self::GOAL): array
    {
        ob_start();
        try {
            $exit = (new WorkflowPlanCommand($this->root))->run([
                self::TASK, '--by', 'claude', '--supersede',
                '--goal', $goal, '--file', 'src/Foo.php', '--validation', 'composer ci',
                '--base-commit', $base, '--format=json',
            ]);
            $output = (string) ob_get_contents();
        } finally {
            ob_end_clean();
        }
        self::assertSame(0, $exit, $output);
        $result = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($result);

        /** @var array<string, mixed> $result */
        return $result;
    }

    public function gitOutput(string ...$arguments): string
    {
        $process = proc_open(['git', ...array_values($arguments)], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $this->root);
        if (!is_resource($process)) {
            throw new RuntimeException('Unable to run git in the fixture.');
        }
        $stdout = (string) stream_get_contents($pipes[1]);
        stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        if (proc_close($process) !== 0) {
            throw new RuntimeException('git ' . implode(' ', $arguments) . ' failed.');
        }

        return trim($stdout);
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
