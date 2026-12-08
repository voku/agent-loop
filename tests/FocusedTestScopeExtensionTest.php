<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use voku\AgentLoop\Execution\ExecutionProfileName;
use voku\AgentLoop\Execution\ExecutionProfileSelectionStore;
use voku\AgentLoop\ProjectLayout;
use voku\AgentLoop\Run\GovernedRun;
use voku\AgentLoop\Run\GovernedRunStore;
use voku\AgentLoop\Run\RunRetirementStore;
use voku\AgentLoop\Run\RunVerificationReceiptStore;
use voku\AgentLoop\Run\RunPolicyEvaluation;
use voku\AgentLoop\Workflow\ImplementationSnapshot;
use voku\AgentLoop\Workflow\WorkflowHumanDecisionProjector;
use voku\AgentLoop\Workflow\TaskContract;
use voku\AgentLoop\Workflow\TaskContractStore;
use voku\AgentLoop\Workflow\WorkflowApproveCommand;
use voku\AgentLoop\Workflow\WorkflowPlanCommand;
use voku\AgentLoop\Workflow\WorkflowRunPreparer;
use voku\AgentMap\Inspect\MapReadiness;
use voku\AgentSession\SessionStatus;
use voku\AgentSession\SessionStore;

/**
 * #1223: `--add-scope` with only focused test files carries the earlier human approval,
 * using globs from `.agent-loop/init.json` as committed at the Contract base commit.
 */
final class FocusedTestScopeExtensionTest extends TestCase
{
    private const string TASK = 'FOCUS-1';

    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/agent-loop-focused-tests-' . bin2hex(random_bytes(5));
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
        $this->removeDirectory($this->root);
    }

    public function testWithoutConfiguredPatternsAddScopeStillNeedsApproval(): void
    {
        $this->commitConfig(null);
        $contracts = $this->approvedContract();

        $result = $this->planJson('--add-scope', 'tests/FooTest.php');

        self::assertSame('decision_required', $result['next_action_kind']);
        self::assertArrayNotHasKey('approval', $result);
        $candidate = $contracts->load(self::TASK);
        self::assertSame(TaskContract::CANDIDATE, $candidate->status);
        self::assertFalse($candidate->hasCarriedApproval());
    }

    public function testFocusedTestFilesCarryTheEarlierHumanApproval(): void
    {
        $this->commitConfig(['tests/**/*Test.php', 'src/**/*UnitCest.php']);
        $contracts = $this->approvedContract();
        $approved = $contracts->load(self::TASK);

        $result = $this->planJson('--add-scope', 'tests/Unit/FooTest.php', '--add-scope', 'src/Billing/InvoiceUnitCest.php');

        self::assertSame('command', $result['next_action_kind']);
        self::assertSame('agent-loop enter ' . self::TASK, $result['next_action']);
        self::assertArrayNotHasKey('human_decision', $result);
        self::assertSame([
            'state' => 'carried',
            'carried_from_revision' => 1,
            'approved_by' => 'lars',
            'approved_at' => $approved->approvedAt,
            'scope_extension' => [
                'kind' => TaskContract::SCOPE_EXTENSION_FOCUSED_TESTS,
                'paths' => ['tests/Unit/FooTest.php', 'src/Billing/InvoiceUnitCest.php'],
                'patterns' => ['src/**/*UnitCest.php', 'tests/**/*Test.php'],
                'added_by' => 'claude',
            ],
            'new_human_approval' => false,
        ], $result['approval']);

        $carried = $contracts->load(self::TASK);
        self::assertSame(2, $carried->revision);
        self::assertSame(TaskContract::APPROVED, $carried->status);
        self::assertTrue($carried->hasNonReservedApproval());
        self::assertSame(1, $carried->approvalCarriedFromRevision);
        self::assertSame('lars', $carried->approvedBy);
        self::assertSame($approved->approvedAt, $carried->approvedAt);
        self::assertSame('claude', $carried->plannedBy);
        self::assertSame(['src/Foo.php', 'tests/Unit/FooTest.php', 'src/Billing/InvoiceUnitCest.php'], $carried->scope);
        self::assertSame($approved->goal, $carried->goal);
        self::assertSame($approved->acceptanceCriteria, $carried->acceptanceCriteria);
        self::assertSame($approved->baseCommit, $carried->baseCommit);

        $history = $contracts->supersededRevisions(self::TASK);
        self::assertSame([1], array_map(static fn (TaskContract $revision): int => $revision->revision, $history));
        self::assertFalse($history[0]->hasCarriedApproval());
    }

    public function testTextOutputSaysNoNewHumanApprovalWasRecorded(): void
    {
        $this->commitConfig(['tests/**/*Test.php']);
        $this->approvedContract();

        ob_start();
        $exit = (new WorkflowPlanCommand($this->root))->run([self::TASK, '--by', 'claude', '--supersede', '--add-scope', 'tests/FooTest.php']);
        $output = (string) ob_get_clean();

        self::assertSame(0, $exit);
        self::assertStringContainsString('approval carried from revision 1 (approved by lars', $output);
        self::assertStringContainsString('no new human approval was recorded', $output);
        self::assertStringContainsString('tests/FooTest.php (matching tests/**/*Test.php from the committed .agent-loop/init.json)', $output);
        self::assertStringContainsString("Next:\n  agent-loop enter " . self::TASK, $output);
        self::assertStringNotContainsString('workflow approve', $output);
    }

    public function testChainedCarryKeepsNamingTheHumanDecisionAndArchivesTheExtension(): void
    {
        $this->commitConfig(['tests/**/*Test.php']);
        $contracts = $this->approvedContract();

        $this->planJson('--add-scope', 'tests/ATest.php');
        $this->planJson('--add-scope', 'tests/BTest.php');

        $current = $contracts->load(self::TASK);
        self::assertSame(3, $current->revision);
        self::assertSame(TaskContract::APPROVED, $current->status);
        self::assertSame(1, $current->approvalCarriedFromRevision);
        // Every file added since the human approval stays a single-file entry.
        self::assertSame(['tests/ATest.php', 'tests/BTest.php'], $current->focusedTestFilePaths());

        $history = $contracts->supersededRevisions(self::TASK);
        self::assertSame(2, $history[1]->revision);
        self::assertSame(1, $history[1]->approvalCarriedFromRevision);
        self::assertSame(['tests/ATest.php'], $history[1]->focusedTestFilePaths());
    }

    public function testSnapshotRefusesADirectoryCreatedLaterAtACarriedFocusedTestPath(): void
    {
        $this->commitConfig(['tests/**/*Test.php']);
        $contracts = $this->approvedContract();
        $this->planJson('--add-scope', 'tests/FooTest.php');
        mkdir($this->root . '/tests/FooTest.php', 0o775, true);
        file_put_contents($this->root . '/tests/FooTest.php/Helper.php', "<?php\n");

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('refuses a directory at focused test file tests/FooTest.php');
        ImplementationSnapshot::capture($this->root, $contracts->load(self::TASK));
    }

    public function testSnapshotAcceptsTheCarriedFocusedTestFile(): void
    {
        $this->commitConfig(['tests/**/*Test.php']);
        $contracts = $this->approvedContract();
        $this->planJson('--add-scope', 'tests/FooTest.php');
        mkdir($this->root . '/tests', 0o775, true);
        file_put_contents($this->root . '/tests/FooTest.php', "<?php\n");

        $snapshot = ImplementationSnapshot::capture($this->root, $contracts->load(self::TASK));

        self::assertSame(['src/Foo.php', 'tests/FooTest.php'], array_map(static fn (array $file): string => $file['path'], $snapshot->files));
    }

    public function testNextHumanApprovalComparesWithTheLastHumanApprovalNotTheCarriedRevision(): void
    {
        $this->commitConfig(['tests/**/*Test.php']);
        $this->approvedContract();
        $this->planJson('--add-scope', 'tests/FooTest.php');
        $this->planJson('--add-scope', 'src/Helpers.php');

        $presentation = (new WorkflowHumanDecisionProjector($this->root))->projectContractApprovalPresentation(
            self::TASK,
            'agent-loop workflow approve ' . self::TASK . ' --revision 3 --by <named-actor>',
            RunPolicyEvaluation::KIND_DECISION_REQUIRED,
        );

        self::assertNotNull($presentation);
        self::assertSame(3, $presentation->contract->revision);
        // The human never saw tests/FooTest.php, so the card must compare with revision 1.
        self::assertSame(1, $presentation->previousRevision?->revision);
    }

    public function testAProjectInARepositorySubdirectoryReadsItsOwnCommittedConfig(): void
    {
        $this->commitConfig(['spec/**/*Spec.php']);
        $project = $this->root . '/packages/app';
        mkdir($project . '/src', 0o775, true);
        mkdir($project . '/.agent-loop', 0o775, true);
        file_put_contents($project . '/src/Foo.php', "<?php\n");
        file_put_contents($project . '/' . ProjectLayout::CONFIG_RELATIVE, json_encode(['contract' => ['focused_test_paths' => ['tests/**/*Test.php']]], JSON_THROW_ON_ERROR));
        $this->git('add', '-A');
        $this->git('commit', '-q', '-m', 'subproject');
        $this->root = $project;
        $contracts = $this->approvedContract();

        $result = $this->planJson('--add-scope', 'tests/FooTest.php');

        self::assertSame('command', $result['next_action_kind']);
        self::assertTrue($contracts->load(self::TASK)->hasCarriedApproval());
        $this->root = dirname($project, 2);
    }

    public function testCarryIsRefusedWhenAnyAddedPathIsNotAFocusedTestFile(): void
    {
        $this->commitConfig(['tests/**/*Test.php']);
        $contracts = $this->approvedContract();

        $result = $this->planJson('--add-scope', 'tests/FooTest.php', '--add-scope', 'src/Helpers.php');

        self::assertSame('decision_required', $result['next_action_kind']);
        self::assertSame(TaskContract::CANDIDATE, $contracts->load(self::TASK)->status);
    }

    public function testCarryIsRefusedWhenThePatternExistsOnlyInTheWorkingTree(): void
    {
        $this->commitConfig(['tests/**/*Test.php']);
        $contracts = $this->approvedContract();
        $this->writeConfig(['tests/**/*Test.php', 'docs/**/*.md']);

        $result = $this->planJson('--add-scope', 'docs/guide.md');

        self::assertSame('decision_required', $result['next_action_kind']);
        self::assertSame(TaskContract::CANDIDATE, $contracts->load(self::TASK)->status);
    }

    public function testCarryIgnoresAReplaceRefForTheCommittedConfig(): void
    {
        $this->commitConfig(['tests/**/*Test.php']);
        $contracts = $this->approvedContract();
        $committed = $this->gitOutput('rev-parse', 'HEAD:' . ProjectLayout::CONFIG_RELATIVE);
        $widened = $this->root . '/widened.json';
        file_put_contents($widened, json_encode(['contract' => ['focused_test_paths' => ['src/**/*Helpers.php']]], JSON_THROW_ON_ERROR));
        $replacement = $this->gitOutput('hash-object', '-w', $widened);
        unlink($widened);
        $this->git('replace', $committed, $replacement);

        $result = $this->planJson('--add-scope', 'src/Helpers.php');

        self::assertSame('decision_required', $result['next_action_kind']);
        self::assertSame(TaskContract::CANDIDATE, $contracts->load(self::TASK)->status);
    }

    public function testCarryIsRefusedWhenTheBaseCommitHasNoConfig(): void
    {
        $this->commitConfig(null);
        $contracts = $this->approvedContract();
        $this->commitConfig(['tests/**/*Test.php']);

        $result = $this->planJson('--add-scope', 'tests/FooTest.php');

        self::assertSame('decision_required', $result['next_action_kind']);
        self::assertSame(TaskContract::CANDIDATE, $contracts->load(self::TASK)->status);
    }

    public function testCarryIsRefusedForAnExistingDirectory(): void
    {
        $this->commitConfig(['tests/**/*Test.php']);
        $contracts = $this->approvedContract();
        mkdir($this->root . '/tests/WholeTest.php', 0o775, true);

        $result = $this->planJson('--add-scope', 'tests/WholeTest.php');

        self::assertSame('decision_required', $result['next_action_kind']);
        self::assertSame(TaskContract::CANDIDATE, $contracts->load(self::TASK)->status);
    }

    public function testCarryIsRefusedWhenTheCurrentRevisionIsNotApproved(): void
    {
        $this->commitConfig(['tests/**/*Test.php']);
        $contracts = $this->candidateContract();

        $result = $this->planJson('--add-scope', 'tests/FooTest.php');

        self::assertSame('decision_required', $result['next_action_kind']);
        $current = $contracts->load(self::TASK);
        self::assertSame(TaskContract::CANDIDATE, $current->status);
        self::assertNull($current->approvedBy);
    }

    public function testCarryIsRefusedWhenAHumanSelectedAnotherExecutionProfile(): void
    {
        $this->commitConfig(['tests/**/*Test.php']);
        $contracts = $this->approvedContract();
        (new ExecutionProfileSelectionStore($this->root))->select(self::TASK, ExecutionProfileName::HARDENED, 'lars');

        $result = $this->planJson('--add-scope', 'tests/FooTest.php');

        self::assertSame('decision_required', $result['next_action_kind']);
        self::assertSame(TaskContract::CANDIDATE, $contracts->load(self::TASK)->status);
    }

    /** #1531: a task reviewer override binds to its revision, so the store alone refuses the focused-test carry too. */
    public function testTheStoreRefusesTheCarryWhenAHumanSelectedReviewers(): void
    {
        $this->commitConfig(['tests/**/*Test.php']);
        $contracts = $this->approvedContract();
        (new ExecutionProfileSelectionStore($this->root))->select(self::TASK, ExecutionProfileName::STANDARD, 'lars', ['correctness', 'blindspot']);

        self::assertNull($contracts->carryApprovalForFocusedTests(self::TASK, 1, ['tests/FooTest.php'], 'claude'));
        self::assertSame(1, $contracts->load(self::TASK)->revision);
    }

    /** @return iterable<string, array{string}> */
    public static function retirementStatuses(): iterable
    {
        yield 'abandoned' => ['abandoned'];
        yield 'superseded' => ['superseded'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('retirementStatuses')]
    public function testCarryIsRefusedAfterAHumanRetiredTheRun(string $status): void
    {
        $this->commitConfig(['tests/**/*Test.php']);
        $contracts = $this->approvedContract();
        $run = $this->preparedRun($contracts);
        (new RunRetirementStore($this->root))->record($run, $status, 'Product decided against this.', 'lars');

        $result = $this->planJson('--add-scope', 'tests/FooTest.php');

        self::assertSame('decision_required', $result['next_action_kind']);
        self::assertSame(TaskContract::CANDIDATE, $contracts->load(self::TASK)->status);
    }

    /**
     * #1482: a Session marked done is working memory, not the end of the governed Run. Without the Run's own
     * verification receipt or a retirement the Run is still open (TaskValidity::runEnded()), so the focused-test
     * extension carries the approval, and enter continues the Run in its reopened Session (#1358).
     */
    public function testASessionMarkedDoneWithoutAReceiptKeepsTheRunOpenSoTheApprovalCarriesAndEnterContinuesTheRun(): void
    {
        $this->commitConfig(['tests/**/*Test.php']);
        $contracts = $this->approvedContract();
        $run = $this->preparedRun($contracts);
        $sessions = new SessionStore();
        $sessionsRoot = (new ProjectLayout($this->root))->sessionsRoot();
        $sessions->setStatus($sessions->load($sessionsRoot, $run->sessionId), SessionStatus::DONE);
        self::assertNull((new RunVerificationReceiptStore($this->root))->find(self::TASK));

        $result = $this->planJson('--add-scope', 'tests/FooTest.php');

        self::assertSame('command', $result['next_action_kind']);
        $carried = $contracts->load(self::TASK);
        self::assertSame([TaskContract::APPROVED, 2, 1], [$carried->status, $carried->revision, $carried->approvalCarriedFromRevision]);
        self::assertTrue($carried->hasCarriedApproval());

        $successor = (new WorkflowRunPreparer($this->root))->prepare($carried, $this->missingMapReadiness())->run;
        self::assertSame($run->runId, $successor->runId, 'the Run whose Session is done continues, not replaced');
        self::assertSame($run->sessionId, $successor->sessionId);
        self::assertSame(SessionStatus::ACTIVE, $sessions->load($sessionsRoot, $run->sessionId)->status);
        self::assertSame(2, $successor->contractRevision);
    }

    public function testCarryIsRefusedAfterCloseEvenWhenTheSessionWasPruned(): void
    {
        $this->commitConfig(['tests/**/*Test.php']);
        $contracts = $this->approvedContract();
        $run = $this->preparedRun($contracts);
        $contract = $contracts->load(self::TASK);
        $sessions = new SessionStore();
        $sessionsRoot = (new ProjectLayout($this->root))->sessionsRoot();
        $session = $sessions->load($sessionsRoot, $run->sessionId);
        (new RunVerificationReceiptStore($this->root))->record(
            $run,
            $contract,
            $session,
            ImplementationSnapshot::capture($this->root, $contract)->digest,
            'satisfied',
            [[
                'command' => 'composer ci',
                'status' => 'passed',
                'exit_code' => 0,
                'executed_at' => '2026-11-29T09:00:00+00:00',
                'recorded_by' => 'fixture',
                'duration_ms' => 10,
            ]],
        );
        $sessions->setStatus($session, SessionStatus::DONE);
        $this->removeDirectory($sessionsRoot);
        self::assertFalse($sessions->exists($sessionsRoot, $run->sessionId));

        $result = $this->planJson('--add-scope', 'tests/FooTest.php');

        self::assertSame('decision_required', $result['next_action_kind']);
        self::assertSame(TaskContract::CANDIDATE, $contracts->load(self::TASK)->status);
    }

    public function testARetireAfterTheCarryStopsTheSuccessorRun(): void
    {
        $this->commitConfig(['tests/**/*Test.php']);
        $contracts = $this->approvedContract();
        $run = $this->preparedRun($contracts);
        $this->planJson('--add-scope', 'tests/FooTest.php');
        (new RunRetirementStore($this->root))->record($run, 'abandoned', 'Product decided against this.', 'lars');
        // The carry kept the open Run's Session for its continuation (#1263).
        $session = (new SessionStore())->load((new ProjectLayout($this->root))->sessionsRoot(), $run->sessionId);

        try {
            (new GovernedRunStore($this->root))->prepare($contracts->load(self::TASK), $session, $this->root . '/.agent-loop/learning');
            self::fail('a carried approval must not prepare a successor for a retired Run');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('only carries the approval of revision 1', $exception->getMessage());
            self::assertStringContainsString('has been retired', $exception->getMessage());
        }
        self::assertSame($run->runId, (new GovernedRunStore($this->root))->find(self::TASK)?->runId);
    }

    /** #1263: the open Run continues under the carried revision instead of being replaced. */
    public function testACarriedRevisionContinuesAnOpenRun(): void
    {
        $this->commitConfig(['tests/**/*Test.php']);
        $contracts = $this->approvedContract();
        $run = $this->preparedRun($contracts);
        $this->planJson('--add-scope', 'tests/FooTest.php');
        $sessions = new SessionStore();
        $session = $sessions->activeForTask((new ProjectLayout($this->root))->sessionsRoot(), self::TASK);
        self::assertNotNull($session, 'the carry keeps the Session the Run continues in');
        self::assertSame($run->sessionId, $session->id);

        $successor = (new GovernedRunStore($this->root))->prepare($contracts->load(self::TASK), $session, $this->root . '/.agent-loop/learning');

        self::assertSame($run->runId, $successor->runId);
        self::assertSame($run->sessionId, $successor->sessionId);
        self::assertSame(2, $successor->contractRevision);
        self::assertSame(1, $successor->carriedRevisions[0]['approval']['revision'] ?? null);
    }

    /** Owner choice (a): a Session an earlier plan command dropped still means a replacement Run. */
    public function testACarriedRevisionReplacesAnOpenRunWhoseSessionWasDropped(): void
    {
        $this->commitConfig(['tests/**/*Test.php']);
        $contracts = $this->approvedContract();
        $run = $this->preparedRun($contracts);
        $this->planJson('--add-scope', 'tests/FooTest.php');
        $sessions = new SessionStore();
        $sessionsRoot = (new ProjectLayout($this->root))->sessionsRoot();
        $sessions->setStatus($sessions->load($sessionsRoot, $run->sessionId), SessionStatus::DROPPED);
        $session = $sessions->create($sessionsRoot, self::TASK, by: 'agent');

        $successor = (new GovernedRunStore($this->root))->prepare($contracts->load(self::TASK), $session, $this->root . '/.agent-loop/learning');

        self::assertNotSame($run->runId, $successor->runId);
        self::assertSame(2, $successor->contractRevision);
        self::assertSame([], $successor->carriedRevisions);
    }

    public function testANumericLiteralPatternSurvivesTheCarryAndTheNextLoad(): void
    {
        $this->commitConfig(['123']);
        $contracts = $this->approvedContract();

        $result = $this->planJson('--add-scope', '123');

        self::assertSame('command', $result['next_action_kind']);
        $carried = $contracts->load(self::TASK);
        self::assertTrue($carried->hasCarriedApproval());
        self::assertSame(['123'], $carried->scopeExtension['patterns'] ?? null);
    }

    public function testCarryIsAllowedWhileTheRunIsOpen(): void
    {
        $this->commitConfig(['tests/**/*Test.php']);
        $contracts = $this->approvedContract();
        $this->preparedRun($contracts);

        $result = $this->planJson('--add-scope', 'tests/FooTest.php');

        self::assertSame('command', $result['next_action_kind']);
        self::assertTrue($contracts->load(self::TASK)->hasCarriedApproval());
    }

    public function testCarryIsRefusedForAStaleExpectedRevision(): void
    {
        $this->commitConfig(['tests/**/*Test.php']);
        $contracts = $this->approvedContract();

        self::assertNull($contracts->carryApprovalForFocusedTests(self::TASK, 7, ['tests/FooTest.php'], 'claude'));
        self::assertSame(1, $contracts->load(self::TASK)->revision);
    }

    /** @return iterable<string, array{callable(array<string, mixed>): array<string, mixed>, string}> */
    public static function tamperedRecords(): iterable
    {
        yield 'extension without carried revision' => [
            static function (array $data): array {
                unset($data['approval_carried_from_revision']);

                return $data;
            },
            'must appear together',
        ];
        yield 'carried revision not earlier' => [
            static fn (array $data): array => ['approval_carried_from_revision' => 2] + $data,
            'must name an earlier revision',
        ];
        yield 'carried on a candidate' => [
            static fn (array $data): array => ['status' => TaskContract::CANDIDATE, 'approved_by' => null, 'approved_at' => null] + $data,
            'only an approved or archived revision',
        ];
        yield 'unknown extension kind' => [
            static function (array $data): array {
                $data['scope_extension']['kind'] = 'anything';

                return $data;
            },
            'scope_extension.kind',
        ];
        yield 'extended path outside scope' => [
            static function (array $data): array {
                $data['scope_extension']['paths'] = ['tests/OtherTest.php'];

                return $data;
            },
            'exact scope entry',
        ];
        yield 'path not matching its patterns' => [
            static function (array $data): array {
                $data['scope_extension']['patterns'] = ['spec/**/*Spec.php'];

                return $data;
            },
            'matches none of its recorded patterns',
        ];
        yield 'reserved actor added the files' => [
            static function (array $data): array {
                $data['scope_extension']['added_by'] = 'standing:autonomy';

                return $data;
            },
            'non-reserved actor',
        ];
        yield 'unusable pattern after a matching one' => [
            static function (array $data): array {
                $data['scope_extension']['patterns'] = ['tests/**/*Test.php', '**'];

                return $data;
            },
            'unusable glob',
        ];
        yield 'universal pattern' => [
            static function (array $data): array {
                $data['scope_extension']['patterns'] = ['**'];

                return $data;
            },
            'unusable glob',
        ];
    }

    /** @param callable(array<string, mixed>): array<string, mixed> $tamper */
    #[\PHPUnit\Framework\Attributes\DataProvider('tamperedRecords')]
    public function testTamperedCarriedApprovalFailsClosed(callable $tamper, string $message): void
    {
        $this->commitConfig(['tests/**/*Test.php']);
        $contracts = $this->approvedContract();
        $this->planJson('--add-scope', 'tests/FooTest.php');
        $path = $contracts->path(self::TASK);
        $data = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($data);
        file_put_contents($path, json_encode($tamper($data), JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage($message);
        $contracts->load(self::TASK);
    }

    /**
     * #1225: a decode error quotes the stored value, so a tampered Contract must not be able to
     * start a forged output line or hide text with format characters through that quote.
     */
    public function testDecodeErrorsEscapeTheStoredValuesTheyQuote(): void
    {
        $this->commitConfig(['tests/**/*Test.php']);
        $contracts = $this->approvedContract();
        $this->planJson('--add-scope', 'tests/FooTest.php');
        $path = $contracts->path(self::TASK);
        $data = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($data);

        $tampered = [
            'status' => ['status' => "approved\n[OK] forged"] + $data,
            'pattern' => array_replace_recursive($data, ['scope_extension' => ['patterns' => ["**\n[OK] forged"]]]),
        ];
        foreach ($tampered as $field => $record) {
            file_put_contents($path, json_encode($record, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
            try {
                $contracts->load(self::TASK);
                self::fail('The tampered ' . $field . ' must fail closed.');
            } catch (RuntimeException $exception) {
                self::assertStringNotContainsString("\n", $exception->getMessage(), $field);
                self::assertStringContainsString('\\n[OK] forged', $exception->getMessage(), $field);
            }
        }
    }

    /** @return iterable<string, array{string}> */
    public static function endedRuns(): iterable
    {
        yield 'retired' => ['retired'];
        yield 'closed' => ['closed'];
    }

    /**
     * #1263: the refusal of a carried successor must come before enter allocates a Session, so a
     * retried enter repeats the same human-approval refusal instead of tripping over its own Session.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('endedRuns')]
    public function testARetriedEnterRepeatsTheCarriedApprovalRefusalAndLeavesNoActiveSession(string $ending): void
    {
        $this->commitConfig(['tests/**/*Test.php']);
        $contracts = $this->approvedContract();
        $run = $this->preparedRun($contracts);
        if ($ending === 'closed') {
            // Close the Run, but hide the receipt while the carry is planned: a closed Run refuses the carry itself.
            $receipt = $this->recordClosingReceipt($contracts, $run);
            rename($receipt, $receipt . '.hidden');
            $this->planJson('--add-scope', 'tests/FooTest.php');
            rename($receipt . '.hidden', $receipt);
        } else {
            $this->planJson('--add-scope', 'tests/FooTest.php');
            (new RunRetirementStore($this->root))->record($run, 'abandoned', 'Product decided against this.', 'lars');
        }
        $carried = $contracts->load(self::TASK);
        self::assertTrue($carried->hasCarriedApproval());
        $sessionsRoot = (new ProjectLayout($this->root))->sessionsRoot();

        $messages = [];
        for ($attempt = 1; $attempt <= 2; ++$attempt) {
            try {
                (new WorkflowRunPreparer($this->root))->prepare($contracts->load(self::TASK), $this->missingMapReadiness());
                self::fail('a carried approval must not prepare a successor for a ' . $ending . ' Run');
            } catch (RuntimeException $exception) {
                $messages[] = $exception->getMessage();
            }
            // The carry kept the open Run's own Session (#1263); the refused enter allocates none besides it.
            self::assertSame($run->sessionId, (new SessionStore())->activeForTask($sessionsRoot, self::TASK)?->id, 'attempt ' . $attempt . ' left another active Session');
            self::assertCount(1, glob($sessionsRoot . '/*', GLOB_ONLYDIR) ?: [], 'attempt ' . $attempt . ' created a Session');
        }

        self::assertStringContainsString('only carries the approval of revision 1', $messages[0]);
        self::assertStringContainsString('has been ' . $ending, $messages[0]);
        self::assertSame($messages[0], $messages[1]);
        self::assertSame($run->runId, (new GovernedRunStore($this->root))->find(self::TASK)?->runId);
    }

    /** @return iterable<string, array{string}> */
    public static function unnormalizedAdditions(): iterable
    {
        yield 'parent segment' => ['tests/../FooTest.php'];
        yield 'current segment' => ['tests/./FooTest.php'];
        yield 'leading current directory' => ['./tests/FooTest.php'];
        yield 'empty segment' => ['tests//FooTest.php'];
        yield 'absolute' => ['/tests/FooTest.php'];
        yield 'backslash separator' => ['tests\\FooTest.php'];
        yield 'trailing separator' => ['tests/FooTest.php/'];
    }

    /**
     * #1263: the store does not trust its caller to have normalised the additions. A malformed path is a
     * caller error, as it is for `workflow plan --scope`, so it throws InvalidArgumentException and writes
     * nothing rather than quietly falling back to a candidate revision.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('unnormalizedAdditions')]
    public function testADirectCarryRefusesAnUnnormalisedPath(string $addition): void
    {
        $this->commitConfig(['tests/**/*Test.php']);
        $contracts = $this->approvedContract();

        try {
            $contracts->carryApprovalForFocusedTests(self::TASK, 1, [$addition], 'claude');
            self::fail('an unnormalised path must not join the scope under a carried approval: ' . $addition);
        } catch (InvalidArgumentException $exception) {
            self::assertStringContainsString($addition, $exception->getMessage());
        }
        self::assertSame(1, $contracts->load(self::TASK)->revision);
        self::assertSame([], $contracts->supersededRevisions(self::TASK));
    }

    /** @return iterable<string, array{string}> */
    public static function corruptOwnerFiles(): iterable
    {
        yield 'run' => ['run'];
        yield 'retirement' => ['retirement'];
        yield 'receipt' => ['receipt'];
        yield 'execution profile' => ['execution profile'];
    }

    /** #1263: owner state the carry cannot read never carries the approval, and never breaks `workflow plan`. */
    #[\PHPUnit\Framework\Attributes\DataProvider('corruptOwnerFiles')]
    public function testACorruptOwnerFileWritesAnOrdinaryCandidateWithAWarning(string $file): void
    {
        $this->commitConfig(['tests/**/*Test.php']);
        $contracts = $this->approvedContract();
        $layout = new ProjectLayout($this->root);
        $path = match ($file) {
            'run' => (new GovernedRunStore($this->root))->path(self::TASK),
            'retirement' => $layout->runChildFile(self::TASK, 'retirement.json'),
            'receipt' => (new RunVerificationReceiptStore($this->root))->path(self::TASK),
            default => (new ExecutionProfileSelectionStore($this->root))->path(self::TASK),
        };
        if ($file === 'receipt') {
            // The receipt is read only once a Run exists that is not retired.
            $this->preparedRun($contracts);
        }
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0o775, true);
        }
        file_put_contents($path, '{not json');

        $result = $this->planJson('--add-scope', 'tests/FooTest.php');

        self::assertSame('decision_required', $result['next_action_kind']);
        self::assertArrayNotHasKey('approval', $result);
        $candidate = $contracts->load(self::TASK);
        self::assertSame(2, $candidate->revision);
        self::assertSame(TaskContract::CANDIDATE, $candidate->status);
        self::assertFalse($candidate->hasCarriedApproval());
        self::assertNull($candidate->approvedBy);
        self::assertIsArray($result['warnings']);
        $warnings = implode("\n", array_map(strval(...), $result['warnings']));
        self::assertStringContainsString('approval was not carried', $warnings);
        self::assertStringContainsString($path, $warnings);
    }

    /** #1263: the text output names the refused carry for every corrupt owner file, not only the profile file. */
    #[\PHPUnit\Framework\Attributes\DataProvider('corruptOwnerFiles')]
    public function testACorruptOwnerFileWarningAppearsInTextOutput(string $file): void
    {
        $this->commitConfig(['tests/**/*Test.php']);
        $contracts = $this->approvedContract();
        $layout = new ProjectLayout($this->root);
        $path = match ($file) {
            'run' => (new GovernedRunStore($this->root))->path(self::TASK),
            'retirement' => $layout->runChildFile(self::TASK, 'retirement.json'),
            'receipt' => (new RunVerificationReceiptStore($this->root))->path(self::TASK),
            default => (new ExecutionProfileSelectionStore($this->root))->path(self::TASK),
        };
        if ($file === 'receipt') {
            // The receipt is read only once a Run exists that is not retired.
            $this->preparedRun($contracts);
        }
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0o775, true);
        }
        file_put_contents($path, '{not json');

        ob_start();
        $exit = (new WorkflowPlanCommand($this->root))->run([self::TASK, '--by', 'claude', '--supersede', '--add-scope', 'tests/FooTest.php']);
        $output = (string) ob_get_clean();

        self::assertSame(0, $exit, $output);
        self::assertStringContainsString('[WARN] workflow plan: approval was not carried', $output);
        self::assertStringContainsString('workflow approve ' . self::TASK . ' --revision 2', $output);
    }

    /** #1263: approving a carried revision records nothing and says so, instead of calling it already approved. */
    public function testApprovingACarriedRevisionReportsTheCarriedApprovalAndWritesNothing(): void
    {
        $this->commitConfig(['tests/**/*Test.php']);
        $contracts = $this->approvedContract();
        $this->planJson('--add-scope', 'tests/FooTest.php');
        $path = $contracts->path(self::TASK);
        $before = (string) file_get_contents($path);
        $files = $this->agentLoopFiles();

        [$exit, $output] = $this->approve('--format=json');
        $result = json_decode($output, true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(0, $exit, $output);
        self::assertIsArray($result);
        self::assertSame('approval_carried', $result['status']);
        self::assertSame(2, $result['revision']);
        self::assertIsArray($result['notes']);
        self::assertStringContainsString('no approval was recorded', implode("\n", array_map(strval(...), $result['notes'])));
        self::assertSame($before, file_get_contents($path));
        self::assertSame($files, $this->agentLoopFiles());

        [$exit, $output] = $this->approve();
        self::assertSame(0, $exit, $output);
        self::assertStringContainsString('carries the approval of revision 1', $output);
        self::assertStringContainsString('no approval was recorded', $output);
        self::assertStringNotContainsString('already approved', $output);
        self::assertSame($before, file_get_contents($path));
        self::assertSame($files, $this->agentLoopFiles());
    }

    public function testApprovingAGenuinelyApprovedRevisionStillReportsAlreadyApproved(): void
    {
        $this->commitConfig(['tests/**/*Test.php']);
        $this->approvedContract();

        [$exit, $output] = $this->approve('--format=json', '--revision', '1');
        $result = json_decode($output, true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(0, $exit, $output);
        self::assertIsArray($result);
        self::assertSame('already_approved', $result['status']);
    }

    /** @return array{int, string} */
    private function approve(string ...$arguments): array
    {
        $revision = in_array('--revision', $arguments, true) ? [] : ['--revision', '2'];
        ob_start();
        try {
            $exit = (new WorkflowApproveCommand($this->root))->run([self::TASK, '--by', 'lars', ...$revision, ...array_values($arguments)]);
            $output = (string) ob_get_contents();
        } finally {
            ob_end_clean();
        }

        return [$exit, $output];
    }

    /** @return array<string, string> relative path => sha256 of every file below .agent-loop */
    private function agentLoopFiles(): array
    {
        $files = [];
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->root . '/.agent-loop', RecursiveDirectoryIterator::SKIP_DOTS));
        foreach ($iterator as $item) {
            if ($item->isFile()) {
                $files[$item->getPathname()] = (string) hash_file('sha256', $item->getPathname());
            }
        }
        ksort($files);

        return $files;
    }

    /** @return string the receipt path */
    private function recordClosingReceipt(TaskContractStore $contracts, GovernedRun $run): string
    {
        $contract = $contracts->load(self::TASK);
        $session = (new SessionStore())->load((new ProjectLayout($this->root))->sessionsRoot(), $run->sessionId);
        $receipts = new RunVerificationReceiptStore($this->root);
        $receipts->record(
            $run,
            $contract,
            $session,
            ImplementationSnapshot::capture($this->root, $contract)->digest,
            'satisfied',
            [[
                'command' => 'composer ci',
                'status' => 'passed',
                'exit_code' => 0,
                'executed_at' => '2026-11-29T09:00:00+00:00',
                'recorded_by' => 'fixture',
                'duration_ms' => 10,
            ]],
        );

        return $receipts->path(self::TASK);
    }

    private function missingMapReadiness(): MapReadiness
    {
        return new MapReadiness(
            mapState: 'missing',
            mapPath: $this->root . '/.agent-loop/map/php-symbols.json',
            mapSnapshot: null,
            staleEntries: [],
            searchState: 'unavailable',
            searchPath: $this->root . '/.agent-loop/map/search.sqlite',
            searchSnapshot: null,
        );
    }

    private function approvedContract(): TaskContractStore
    {
        $contracts = $this->candidateContract();
        $contracts->approve(self::TASK, 'lars', 1);

        return $contracts;
    }

    private function preparedRun(TaskContractStore $contracts): GovernedRun
    {
        $session = (new SessionStore())->create((new ProjectLayout($this->root))->sessionsRoot(), self::TASK, by: 'lars');

        return (new GovernedRunStore($this->root))->prepare($contracts->load(self::TASK), $session, $this->root . '/.agent-loop/learning');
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
        ob_start();
        try {
            $exit = (new WorkflowPlanCommand($this->root))->run([
                self::TASK, '--by', 'claude', '--supersede', ...array_values($scopeArguments), '--format=json',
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

    /** @param list<string>|null $patterns */
    private function commitConfig(?array $patterns): void
    {
        if ($patterns !== null) {
            $this->writeConfig($patterns);
        }
        $this->git('add', '-A');
        $this->git('commit', '-q', '--allow-empty', '-m', 'fixture');
    }

    /** @param list<string> $patterns */
    private function writeConfig(array $patterns): void
    {
        $config = $this->root . '/' . ProjectLayout::CONFIG_RELATIVE;
        if (!is_dir(dirname($config))) {
            mkdir(dirname($config), 0o775, true);
        }
        file_put_contents($config, json_encode(['contract' => ['focused_test_paths' => $patterns]], JSON_THROW_ON_ERROR));
    }

    private function gitOutput(string ...$arguments): string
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
