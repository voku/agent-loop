<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use voku\AgentLoop\GitWorkTree;
use voku\AgentLoop\Run\GovernedRunStore;
use voku\AgentLoop\Workflow\HostFrontDoorApplication;
use voku\AgentLoop\Workflow\HostFrontDoorCommand;
use voku\AgentLoop\Workflow\ImplementationSnapshot;
use voku\AgentLoop\Workflow\PassOutsideScope;
use voku\AgentLoop\Workflow\TaskContractStore;
use voku\AgentLoop\Workflow\WorkflowCloseCommand;
use voku\AgentLoop\Workflow\ValidationDiagnosticStore;
use voku\AgentLoop\Workflow\WorkflowReviewPreparer;
use voku\AgentLoop\Workflow\WorkflowReviewReportReader;
use voku\AgentLoop\Workflow\WorkflowValidationRunner;
use voku\AgentSession\Session;
use voku\AgentSession\SessionStore;
use voku\AgentSession\ValidationEvidence;
use voku\AgentSession\ValidationEvidenceStore;
use voku\AgentSession\ValidationStatus;
use voku\AgentLoop\Tests\Support\ManualProfileLifecycleFixture;

final class WorkflowFinishValidationConvergenceTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/agent-loop-finish-validation-convergence-' . bin2hex(random_bytes(5));
        if (!mkdir($this->root . '/src', 0o775, true) && !is_dir($this->root . '/src')) {
            throw new RuntimeException('Unable to create source fixture directory.');
        }
        if (!mkdir($this->root . '/.agent-loop/learning', 0o775, true) && !is_dir($this->root . '/.agent-loop/learning')) {
            throw new RuntimeException('Unable to create learning fixture directory.');
        }
        file_put_contents($this->root . '/src/Foo.php', "<?php\nreturn 'current';\n");
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->root);
    }

    public function testReviewPreparedBeforeFirstFinishDoesNotSkipValidationEvidence(): void
    {
        $session = $this->prepareRun('FINISH-REVIEW-FIRST');
        $contract = (new TaskContractStore($this->root))->load('FINISH-REVIEW-FIRST');
        $review = (new WorkflowReviewPreparer($this->root))->prepare($contract);

        self::assertNotNull($review['sha256']);
        self::assertCount(0, (new ValidationEvidenceStore())->all($session));

        $acknowledged = $this->finish('FINISH-REVIEW-FIRST', [
            '--reviewed-report-sha256', (string) $review['sha256'],
            '--by', 'fixture-reviewer',
        ]);

        self::assertSame(1, $acknowledged['exit']);
        $evidence = (new ValidationEvidenceStore())->all($session);
        self::assertCount(1, $evidence, 'finish must reconcile validation even when review already exists.');
        self::assertSame(ValidationStatus::PASSED, $evidence[0]->status);
        self::assertSame('php -r "exit(0);"', $evidence[0]->command);
        self::assertStringContainsString('--learning', (string) ($acknowledged['payload']['next_action'] ?? ''));

        $learned = $this->finish('FINISH-REVIEW-FIRST', [
            '--learning', 'no_durable_learning',
            '--learning-reason', 'No durable learning from this bounded regression.',
            '--by', 'fixture-reviewer',
        ]);

        self::assertSame(0, $learned['exit'], json_encode($learned['payload'], JSON_THROW_ON_ERROR));
        self::assertTrue($learned['payload']['complete'] ?? false);
        self::assertSame('none', $learned['payload']['next_action'] ?? null);
    }

    public function testFinishPreparedReviewUsesConfiguredPromptPresentation(): void
    {
        file_put_contents($this->root . '/.agent-loop/init.json', json_encode([
            'prompting' => ['language' => 'de', 'blindspots' => ['tone' => 'unflinching']],
        ], JSON_THROW_ON_ERROR));
        $this->prepareRun('FINISH-LOCALIZED');
        $contract = (new TaskContractStore($this->root))->load('FINISH-LOCALIZED');

        (new WorkflowReviewPreparer($this->root))->prepare($contract);

        $prompt = (string) file_get_contents($this->root . '/.agent-loop/recall/FINISH-LOCALIZED/reviews/FINISH-LOCALIZED.blindspots.prompt.md');
        self::assertStringContainsString('Write the final review in language de.', $prompt);
        self::assertStringContainsString('Be unflinching about evidenced defects', $prompt);
    }

    public function testReviewDoesNotTurnFailedValidationIntoAnAutomaticRetry(): void
    {
        $session = $this->prepareRun('FINISH-REVIEW-FAILED', 'php -r "exit(7);"');

        $failed = $this->finish('FINISH-REVIEW-FAILED', []);

        self::assertSame(1, $failed['exit']);
        $evidence = (new ValidationEvidenceStore())->all($session);
        self::assertCount(1, $evidence);
        self::assertSame(ValidationStatus::FAILED, $evidence[0]->status);
        self::assertSame(7, $evidence[0]->exitCode);

        $contract = (new TaskContractStore($this->root))->load('FINISH-REVIEW-FAILED');
        $review = (new WorkflowReviewPreparer($this->root))->prepare($contract);
        self::assertNotNull($review['sha256']);

        $acknowledged = $this->finish('FINISH-REVIEW-FAILED', [
            '--reviewed-report-sha256', (string) $review['sha256'],
            '--by', 'fixture-reviewer',
        ]);

        self::assertSame(1, $acknowledged['exit']);
        self::assertSame('host_work', $acknowledged['payload']['next_action_kind'] ?? null);
        $after = (new ValidationEvidenceStore())->all($session);
        self::assertCount(1, $after, 'Current failed validation must remain host work, not be auto-retried by finish.');
        self::assertSame(ValidationStatus::FAILED, $after[0]->status);
        self::assertSame(7, $after[0]->exitCode);
    }

    public function testFinishReconcilesStaleValidationWithCurrentAcknowledgedReview(): void
    {
        $taskId = 'FINISH-STALE';
        $session = $this->prepareRun($taskId);
        $first = $this->finish($taskId, []);
        $oldReview = $first['payload']['manifest']['references']['review']['source']['sha256'] ?? null;
        self::assertIsString($oldReview);
        $this->finish($taskId, ['--reviewed-report-sha256', $oldReview, '--by', 'fixture-reviewer']);
        self::assertCount(1, (new ValidationEvidenceStore())->all($session));

        file_put_contents($this->root . '/src/Foo.php', "<?php\nreturn 'changed';\n");
        $contract = (new TaskContractStore($this->root))->load($taskId);
        $snapshot = ImplementationSnapshot::capture($this->root, $contract);
        $currentReview = (new WorkflowReviewPreparer($this->root))->prepare($contract);
        self::assertIsString($currentReview['sha256']);
        $this->finish($taskId, ['--reviewed-report-sha256', $currentReview['sha256'], '--by', 'fixture-reviewer']);
        $result = $this->finish($taskId, []);

        $evidence = (new ValidationEvidenceStore())->all($session);
        self::assertCount(2, $evidence, 'finish must rerun stale validation for the new implementation.');
        self::assertSame(ValidationStatus::PASSED, $evidence[1]->status);
        self::assertSame($snapshot->digest, $evidence[1]->implementationSnapshot);
        $review = (new WorkflowReviewReportReader($this->root))->read($taskId);
        self::assertSame($snapshot->digest, $review['implementation_snapshot']);
        self::assertNotSame($oldReview, $review['sha256']);
        self::assertSame($currentReview['sha256'], $review['sha256']);
        self::assertStringContainsString('--learning', (string) ($result['payload']['next_action'] ?? ''));
        self::assertFalse($result['payload']['complete'] ?? true);
    }

    public function testStaleRevalidationFailureDoesNotRecordLearningOrRetryCurrentFailure(): void
    {
        $taskId = 'FINISH-STALE-FAIL';
        $session = $this->prepareRun($taskId, 'php -l src/Foo.php');
        $first = $this->finish($taskId, []);
        $oldReview = $first['payload']['manifest']['references']['review']['source']['sha256'] ?? null;
        self::assertIsString($oldReview);
        $this->finish($taskId, ['--reviewed-report-sha256', $oldReview, '--by', 'fixture-reviewer']);
        file_put_contents($this->root . '/src/Foo.php', "<?php\nthis is invalid php\n");
        $contract = (new TaskContractStore($this->root))->load($taskId);
        $review = (new WorkflowReviewPreparer($this->root))->prepare($contract);
        self::assertIsString($review['sha256']);
        $result = $this->finish($taskId, ['--reviewed-report-sha256', $review['sha256'], '--by', 'fixture-reviewer']);
        ob_start();
        $exit = (new HostFrontDoorApplication($this->root))->run('finish', [$taskId, '--details', '--format=json', '--learning', 'no_durable_learning', '--by', 'fixture-reviewer']);
        $payload = json_decode((string) ob_get_clean(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(1, $exit);
        self::assertSame('refused', $payload['mutation_status'] ?? null);
        $result = ['payload' => $payload];

        $evidence = (new ValidationEvidenceStore())->all($session);
        self::assertCount(2, $evidence);
        self::assertSame(ValidationStatus::FAILED, $evidence[1]->status);
        self::assertSame('host_work', $result['payload']['next_action_kind'] ?? null);
        self::assertNotSame('decided', $result['payload']['manifest']['references']['learning']['state']);
        $this->finish($taskId, []);
        self::assertCount(2, (new ValidationEvidenceStore())->all($session), 'Current failed validation must not be retried automatically.');
    }

    public function testCurrentFailureIsNotRetriedWhenAnotherValidationIsStale(): void
    {
        $taskId = 'FINISH-MIXED';
        $commands = ['php -l src/Foo.php', 'php -r "exit(0);"'];
        $session = $this->prepareRun($taskId, $commands);
        $first = $this->finish($taskId, []);
        $oldReview = $first['payload']['manifest']['references']['review']['source']['sha256'] ?? null;
        self::assertIsString($oldReview);
        $this->finish($taskId, ['--reviewed-report-sha256', $oldReview, '--by', 'fixture-reviewer']);
        file_put_contents($this->root . '/src/Foo.php', "<?php\nreturn 'changed';\n");
        $contract = (new TaskContractStore($this->root))->load($taskId);
        $snapshot = ImplementationSnapshot::capture($this->root, $contract);
        (new ValidationEvidenceStore())->record($session, $contract->revision, $commands[0], ValidationStatus::FAILED, 1, recordedBy: 'fixture', implementationSnapshot: $snapshot->digest);
        $review = (new WorkflowReviewPreparer($this->root))->prepare($contract);
        self::assertIsString($review['sha256']);
        $this->finish($taskId, ['--reviewed-report-sha256', $review['sha256'], '--by', 'fixture-reviewer']);
        $result = $this->finish($taskId, ['--learning', 'no_durable_learning', '--by', 'fixture-reviewer']);

        self::assertCount(3, (new ValidationEvidenceStore())->all($session));
        self::assertSame('host_work', $result['payload']['next_action_kind'] ?? null);
        self::assertNotSame('decided', $result['payload']['manifest']['references']['learning']['state']);
    }

    public function testCurrentValidationWithStaleReviewRequiresNewAcknowledgement(): void
    {
        $taskId = 'FINISH-STALE-REVIEW';
        $session = $this->prepareRun($taskId);
        $first = $this->finish($taskId, []);
        $oldReview = $first['payload']['manifest']['references']['review']['source']['sha256'] ?? null;
        self::assertIsString($oldReview);
        $this->finish($taskId, ['--reviewed-report-sha256', $oldReview, '--by', 'fixture-reviewer']);
        file_put_contents($this->root . '/src/Foo.php', "<?php\nreturn 'changed';\n");
        $contract = (new TaskContractStore($this->root))->load($taskId);
        $snapshot = ImplementationSnapshot::capture($this->root, $contract);
        (new ValidationEvidenceStore())->record($session, $contract->revision, 'php -r "exit(0);"', ValidationStatus::PASSED, 0, recordedBy: 'fixture', implementationSnapshot: $snapshot->digest);

        $result = $this->finish($taskId, []);
        $review = (new WorkflowReviewReportReader($this->root))->read($taskId);
        self::assertSame($snapshot->digest, $review['implementation_snapshot']);
        self::assertNotSame($oldReview, $review['sha256']);
        self::assertStringContainsString('--reviewed-report-sha256', (string) ($result['payload']['next_action'] ?? ''));
        self::assertCount(2, (new ValidationEvidenceStore())->all($session));
    }

    public function testCurrentFailureIsNotRetriedWhileReviewIsStale(): void
    {
        $taskId = 'FINISH-MIXED-STALE-REVIEW';
        $commands = ['php -l src/Foo.php', 'php -r "exit(0);"'];
        $session = $this->prepareRun($taskId, $commands);
        $first = $this->finish($taskId, []);
        $review = $first['payload']['manifest']['references']['review']['source']['sha256'] ?? null;
        self::assertIsString($review);
        $this->finish($taskId, ['--reviewed-report-sha256', $review, '--by', 'fixture-reviewer']);
        file_put_contents($this->root . '/src/Foo.php', "<?php\nreturn 'changed';\n");
        $contract = (new TaskContractStore($this->root))->load($taskId);
        $snapshot = ImplementationSnapshot::capture($this->root, $contract);
        (new ValidationEvidenceStore())->record($session, $contract->revision, $commands[0], ValidationStatus::FAILED, 1, recordedBy: 'fixture', implementationSnapshot: $snapshot->digest);

        $result = $this->finish($taskId, []);
        self::assertCount(3, (new ValidationEvidenceStore())->all($session));
        self::assertSame('host_work', $result['payload']['next_action_kind'] ?? null);
        self::assertFalse($result['payload']['complete'] ?? true);
    }

    public function testInvalidReviewIsNotReplacedWhenValidationIsStale(): void
    {
        $taskId = 'FINISH-INVALID-REVIEW';
        $this->prepareRun($taskId);
        $this->finish($taskId, []);
        file_put_contents($this->root . '/src/Foo.php', "<?php\nreturn 'changed';\n");
        $path = $this->root . '/.agent-loop/recall/' . $taskId . '/reviews/' . $taskId . '.blindspots.json';
        file_put_contents($path, '{invalid');

        $result = $this->finish($taskId, []);
        self::assertSame('{invalid', file_get_contents($path));
        self::assertFalse($result['payload']['complete'] ?? true);
        self::assertSame('invalid', $result['payload']['manifest']['references']['review']['state'] ?? null);
    }

    /**
     * #1406: finish closes the Run and the close moves the card on; before, an active card stayed in DOING
     * and finish asked for a manual reconciliation. This board (only a prefix configured) has no archive,
     * so VERIFY is the completed state and nothing is left to do.
     */
    public function testFinishWithActiveCardCompletesTheRunAndMovesTheCardToVerify(): void
    {
        mkdir($this->root . '/.agent-loop/todo/cards', 0o775, true);
        file_put_contents(
            $this->root . '/.agent-loop/todo/kanban.config.json',
            json_encode(['projectPrefix' => 'FINISH'], JSON_THROW_ON_ERROR),
        );
        file_put_contents(
            $this->root . '/.agent-loop/todo/cards/FINISH-1.md',
            "# FINISH-1: Active work\n\n- **Ticket:** FINISH-1\n- **Lane:** DOING\n- **Status:** In Progress\n\n## Brief\nActive.\n",
        );

        $session = $this->prepareRun('FINISH-1');
        $contract = (new TaskContractStore($this->root))->load('FINISH-1');
        $review = (new WorkflowReviewPreparer($this->root))->prepare($contract);

        $this->finish('FINISH-1', [
            '--reviewed-report-sha256', (string) $review['sha256'],
            '--by', 'fixture-reviewer',
        ]);

        $learned = $this->finish('FINISH-1', [
            '--learning', 'no_durable_learning',
            '--learning-reason', 'No durable learning.',
            '--by', 'fixture-reviewer',
        ]);

        self::assertSame(0, $learned['exit'], json_encode($learned['payload'], JSON_THROW_ON_ERROR));
        self::assertTrue($learned['payload']['complete'] ?? false, 'Run must be complete.');
        self::assertSame('none', $learned['payload']['next_action_kind'] ?? null);
        self::assertStringContainsString(
            '- **Lane:** VERIFY',
            (string) file_get_contents($this->root . '/.agent-loop/todo/cards/FINISH-1.md'),
        );
    }

    /** The task's test reads src/Other.php, which the task never touches and another branch changes. */
    private const string USES_OTHER = 'php -r "exit(require \'src/Other.php\');"';

    public function testAPassDoesNotCountAfterACommitOfAnotherBranchBreaksIt(): void
    {
        $session = $this->prepareCommittedRun('FOREIGN-BREAKS');
        $review = $this->finishedOnce('FOREIGN-BREAKS');
        $this->commitOfAnotherBranch('src/Other.php', "<?php\nreturn 1;\n");

        $result = $this->finish('FOREIGN-BREAKS', $this->closing($review));

        self::assertSame([ValidationStatus::PASSED, ValidationStatus::FAILED], $this->results($session));
        self::assertFalse($result['payload']['complete'] ?? true, 'a task must not close on a test that fails now');
        self::assertSame('host_work', $result['payload']['next_action_kind'] ?? null);
        self::assertNotSame('decided', $result['payload']['manifest']['references']['learning']['state'] ?? null);
    }

    public function testAPassAfterACommitOfAnotherBranchKeepsTheApprovalAndTheReview(): void
    {
        $session = $this->prepareCommittedRun('FOREIGN-HARMLESS');
        $approved = (new TaskContractStore($this->root))->load('FOREIGN-HARMLESS');
        $review = $this->finishedOnce('FOREIGN-HARMLESS');
        $this->commitOfAnotherBranch('src/Other.php', "<?php\nreturn 0; // harmless\n");

        // The review that was read before the other commit is still the current one: nothing in the scope changed.
        $result = $this->finish('FOREIGN-HARMLESS', $this->closing($review));

        self::assertSame([ValidationStatus::PASSED, ValidationStatus::PASSED], $this->results($session));
        self::assertTrue($result['payload']['complete'] ?? false, json_encode($result['payload'], JSON_THROW_ON_ERROR));
        self::assertEquals($approved, (new TaskContractStore($this->root))->load('FOREIGN-HARMLESS'));

        $this->commitOfAnotherBranch('src/Other.php', "<?php\nreturn 1;\n");
        $later = $this->finish('FOREIGN-HARMLESS', []);
        self::assertTrue($later['payload']['complete'] ?? false, 'a later commit does not reopen a closed task');
        self::assertCount(2, $this->results($session));
    }

    public function testALearningDecisionFromBeforeTheRerunIsRecordedOnceMore(): void
    {
        $session = $this->prepareCommittedRun('FOREIGN-LEARNING');
        $meta = $this->root . '/.agent-loop/recall/FOREIGN-LEARNING/meta.json';
        $recall = json_decode((string) file_get_contents($meta), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($recall);
        file_put_contents($meta, json_encode(['selected_guidance' => ['G-1']] + $recall, JSON_THROW_ON_ERROR));
        $review = $this->finishedOnce('FOREIGN-LEARNING');
        // Only the outcome of the used guidance is missing, so the task stays open.
        $open = $this->finish('FOREIGN-LEARNING', $this->closing($review));
        self::assertSame(['warn', 'decided'], $this->judgments($open));

        $this->commitOfAnotherBranch('src/Other.php', "<?php\nreturn 0; // harmless\n");
        self::assertSame(['warn', 'stale'], $this->judgments($this->finish('FOREIGN-LEARNING', [])), 'it was decided on the earlier test result');

        self::assertSame(['warn', 'decided'], $this->judgments($this->finish('FOREIGN-LEARNING', array_slice($this->closing($review), 2))));
        self::assertCount(2, $this->results($session));
    }

    public function testAnOutdatedPassWaitsForRevalidateWhileAnotherCommandFails(): void
    {
        $session = $this->prepareCommittedRun('FOREIGN-MIXED', [self::USES_OTHER, 'php -r "exit(3);"']);
        $this->finish('FOREIGN-MIXED', []);
        $this->commitOfAnotherBranch('src/Other.php', "<?php\nreturn 0; // harmless\n");

        $this->finish('FOREIGN-MIXED', []);
        self::assertSame([ValidationStatus::PASSED, ValidationStatus::FAILED], $this->results($session), 'finish does not repeat a failure');
        self::assertStringContainsString('stale post-execution evidence cannot be accepted as risk', $this->closeWithRisk('FOREIGN-MIXED'));

        $this->finish('FOREIGN-MIXED', ['--revalidate']);
        self::assertSame([ValidationStatus::PASSED, ValidationStatus::FAILED, ValidationStatus::PASSED, ValidationStatus::FAILED], $this->results($session));
        self::assertStringNotContainsString('stale post-execution evidence', $this->closeWithRisk('FOREIGN-MIXED'));
    }

    public function testRevalidateAlsoRunsAnOutdatedPassBehindACommandThatStillFails(): void
    {
        $session = $this->prepareCommittedRun('FOREIGN-LATER', [self::USES_OTHER, 'php -r "exit(0);"', 'php -r "exit(2 * require \'src/Other.php\');"']);
        $this->finish('FOREIGN-LATER', []);
        $this->commitOfAnotherBranch('src/Other.php', "<?php\nreturn 1;\n");

        $this->finish('FOREIGN-LATER', []);
        $before = [ValidationStatus::PASSED, ValidationStatus::PASSED, ValidationStatus::PASSED, ValidationStatus::FAILED];
        self::assertSame($before, $this->results($session), 'the first failure still ends a finish');
        self::assertStringContainsString('stale post-execution evidence cannot be accepted as risk', $this->closeWithRisk('FOREIGN-LATER'));

        $this->finish('FOREIGN-LATER', ['--revalidate']);
        self::assertSame([...$before, ValidationStatus::FAILED, ValidationStatus::PASSED, ValidationStatus::FAILED], $this->results($session));
        $diagnostic = (new ValidationDiagnosticStore($this->root))->find('FOREIGN-LATER');
        self::assertSame(self::USES_OTHER, $diagnostic?->command, 'the failure stays the one to repair');
        self::assertStringNotContainsString('stale post-execution evidence', $this->closeWithRisk('FOREIGN-LATER'));
    }

    /** Like `composer install` before the tests: the second command reads what the first one wrote. */
    #[TestWith([false])]
    #[TestWith([true])]
    public function testACommandRunsAgainBehindARepeatedOneThatItMayDependOn(bool $interrupted): void
    {
        $setup = 'php -r "is_file(\'ready\') && copy(\'src/Other.php\', \'installed.php\') || exit(1);"';
        $test = 'php -r "exit(require \'installed.php\');"';
        touch($this->root . '/ready');
        $session = $this->prepareCommittedRun('FOREIGN-SETUP', [$setup, $test]);
        $review = $this->finishedOnce('FOREIGN-SETUP');
        $this->commitOfAnotherBranch('src/Other.php', "<?php\nreturn 1;\n");
        unlink($this->root . '/ready');
        $this->finish('FOREIGN-SETUP', []);
        $this->finish('FOREIGN-SETUP', ['--revalidate']);
        self::assertSame(['passed', 'passed', 'failed', 'failed', 'passed'], array_column($this->results($session), 'value'), 'the test ran on the old setup');

        touch($this->root . '/ready');
        if ($interrupted) {
            // The setup ran again and passed, and finish was stopped before the test.
            copy($this->root . '/src/Other.php', $this->root . '/installed.php');
            $contract = (new TaskContractStore($this->root))->load('FOREIGN-SETUP');
            (new ValidationEvidenceStore())->record($session, $contract->revision, $setup, ValidationStatus::PASSED, 0, recordedBy: WorkflowValidationRunner::RECORDED_BY, implementationSnapshot: ImplementationSnapshot::capture($this->root, $contract)->digest, headCommit: GitWorkTree::headCommit($this->root));
        }
        $result = $this->finish('FOREIGN-SETUP', ['--revalidate', ...$this->closing($review)]);

        self::assertSame(['passed', 'failed'], array_slice(array_column($this->results($session), 'value'), 5));
        self::assertFalse($result['payload']['complete'] ?? true, 'the test fails on the new setup');
    }

    public function testACommitThatArrivesWhileTheCommandRunsEndsItsPass(): void
    {
        $session = $this->prepareCommittedRun('FOREIGN-DURING', 'php -r "is_file(\'late\') && unlink(\'late\') && passthru(\'git commit -q -m late -- src/Other.php\');"');
        file_put_contents($this->root . '/src/Other.php', "<?php\nreturn 1;\n");
        touch($this->root . '/late');
        $started = GitWorkTree::headCommit($this->root);

        $this->finish('FOREIGN-DURING', []);
        self::assertSame([$started], array_column((new ValidationEvidenceStore())->all($session), 'headCommit'));
        self::assertNotSame($started, GitWorkTree::headCommit($this->root));

        $this->finish('FOREIGN-DURING', []);
        $this->finish('FOREIGN-DURING', []);
        self::assertCount(2, $this->results($session), 'it runs once more, on the new commit');
    }

    public function testAPassDoesNotCountWhenGitNoLongerReadsTheRepository(): void
    {
        $session = $this->prepareCommittedRun('FOREIGN-UNREADABLE');
        $this->finishedOnce('FOREIGN-UNREADABLE');
        $pass = (new ValidationEvidenceStore())->all($session)[0];
        $contract = (new TaskContractStore($this->root))->load('FOREIGN-UNREADABLE');
        rename($this->root . '/.git', $this->root . '/git-moved');

        self::assertSame('it cannot be compared with commit ' . $pass->headCommit . ', on which it passed', (new PassOutsideScope($this->root, $contract))->outdated($pass, [$pass]));
        $this->finish('FOREIGN-UNREADABLE', []);
        $this->finish('FOREIGN-UNREADABLE', []);
        self::assertCount(2, $this->results($session), 'without Git, a pass without a commit counts as before');
    }

    #[DataProvider('provideChangesThatKeepAPass')]
    public function testAPassStaysWhenNoOtherCommitChangedAFileOutsideTheScope(string $path, string $content, bool $commit): void
    {
        $session = $this->prepareCommittedRun('FOREIGN-NONE');
        $review = $this->finishedOnce('FOREIGN-NONE');
        file_put_contents($this->root . '/' . $path, $content);
        if ($commit) {
            $this->git('add -A', 'commit -q -m change');
        }

        $result = $this->finish('FOREIGN-NONE', $this->closing($review));

        self::assertCount(1, $this->results($session), 'the command must not run a second time');
        self::assertTrue($result['payload']['complete'] ?? false, json_encode($result['payload'], JSON_THROW_ON_ERROR));
    }

    /** @return iterable<string, array{string, string, bool}> */
    public static function provideChangesThatKeepAPass(): iterable
    {
        yield 'the task commits its own file' => ['src/New.php', "<?php\nreturn 0;\n", true];
        yield 'a card is committed' => ['todo/cards/CARD-1.md', "# CARD-1: moved\n", true];
        yield 'the state of Agent Loop is committed' => ['.agent-loop/learning/note.md', "A note.\n", true];
        yield 'another task has a change that is not committed' => ['src/Other.php', "<?php\nreturn 1;\n", false];
    }

    public function testAPassWithoutACommitCountsOnlyWhileNoOtherCommitArrivedSinceTheContract(): void
    {
        $session = $this->prepareCommittedRun('FOREIGN-UNKNOWN');
        $contract = (new TaskContractStore($this->root))->load('FOREIGN-UNKNOWN');
        $record = fn () => (new ValidationEvidenceStore())->record($session, $contract->revision, self::USES_OTHER, ValidationStatus::PASSED, 0, recordedBy: 'host', implementationSnapshot: ImplementationSnapshot::capture($this->root, $contract)->digest);
        $record();
        $this->finish('FOREIGN-UNKNOWN', []);
        self::assertCount(1, $this->results($session), 'nothing else was committed since the Contract');

        $this->commitOfAnotherBranch('src/Other.php', "<?php\nreturn 1;\n");
        $this->finish('FOREIGN-UNKNOWN', []);

        self::assertSame([ValidationStatus::PASSED, ValidationStatus::FAILED], $this->results($session));
    }

    public function testThePlaceOfTheProjectAndOfItsStateDoesNotEndAPass(): void
    {
        $session = $this->prepareCommittedRun('FOREIGN-PLACES');
        $contract = (new TaskContractStore($this->root))->load('FOREIGN-PLACES');
        $this->finishedOnce('FOREIGN-PLACES');
        $pass = (new ValidationEvidenceStore())->all($session)[0];
        $link = $this->root . '-link';
        $shared = $this->root . '-shared';
        try {
            self::assertTrue(symlink($this->root, $link));
            $this->commitOfAnotherBranch('todo/cards/CARD-1.md', "# CARD-1: moved\n");
            self::assertNull((new PassOutsideScope($link, $contract))->outdated($pass, [$pass]), 'a card, in a project behind a link');

            putenv('AGENT_LOOP_TRUSTED_EXTERNAL_STATE_PATHS=' . json_encode([realpath(dirname($shared)) . '/' . basename($shared)], JSON_THROW_ON_ERROR));
            file_put_contents($this->root . '/.agent-loop/init.json', json_encode(['version' => 1, 'paths' => ['learning_root' => '../' . basename($shared)]], JSON_THROW_ON_ERROR));
            self::assertNull((new PassOutsideScope($this->root, $contract))->outdated($pass, [$pass]), 'learnings beside the project, before the first one');
            self::assertTrue(mkdir($shared));
            self::assertNull((new PassOutsideScope($this->root, $contract))->outdated($pass, [$pass]), 'learnings beside the project');
        } finally {
            putenv('AGENT_LOOP_TRUSTED_EXTERNAL_STATE_PATHS');
            @unlink($link);
            $this->removeDirectory($shared);
        }
    }

    public function testTheReasonOfAnOutdatedPassIsReadableForAnyFileName(): void
    {
        $session = $this->prepareCommittedRun('FOREIGN-LATIN1');
        $this->finishedOnce('FOREIGN-LATIN1');
        $this->git('update-index --add --cacheinfo 100644,$(git -C ' . escapeshellarg($this->root) . ' rev-parse HEAD:src/Other.php),"$(printf \'src/caf\\351.php\')"', 'commit -q -m latin1');

        $reason = (new PassOutsideScope($this->root, (new TaskContractStore($this->root))->load('FOREIGN-LATIN1')))->outdated((new ValidationEvidenceStore())->all($session)[0], []);

        self::assertSame('commits after its pass changed 1 file outside the approved scope: src/caf?.php', $reason);
    }

    /** @param string|list<string> $validation */
    private function prepareCommittedRun(string $taskId, string|array $validation = self::USES_OTHER): Session
    {
        mkdir($this->root . '/todo/cards', 0o775, true);
        file_put_contents($this->root . '/todo/cards/CARD-1.md', "# CARD-1\n");
        file_put_contents($this->root . '/src/Other.php', "<?php\nreturn 0;\n");
        $this->git('init -q -b main', 'config user.name fixture', 'config user.email fixture@example.invalid', 'add src todo', 'commit -q -m base');
        $session = $this->prepareRun($taskId, $validation, ['src/Foo.php', 'src/New.php'], GitWorkTree::headCommit($this->root));
        file_put_contents($this->root . '/src/New.php', "<?php\nreturn 0;\n");

        return $session;
    }

    /** finish has run the validation and prepared the review; the digest of that review. */
    private function finishedOnce(string $taskId): string
    {
        $review = $this->finish($taskId, [])['payload']['manifest']['references']['review']['source']['sha256'] ?? null;
        self::assertIsString($review);

        return $review;
    }

    /** @return list<string> */
    private function closing(string $review): array
    {
        return ['--reviewed-report-sha256', $review, '--learning', 'no_durable_learning', '--learning-reason', 'No durable learning.', '--by', 'fixture-reviewer'];
    }

    /**
     * @param array{exit: int, payload: array<string, mixed>} $result
     * @return list<mixed> the state of the review report (`unacknowledged` until somebody accepted it) and of the Learning decision
     */
    private function judgments(array $result): array
    {
        $references = $result['payload']['manifest']['references'] ?? [];

        return [$references['review']['state'] ?? null, $references['learning']['state'] ?? null];
    }

    private function closeWithRisk(string $taskId): string
    {
        ob_start();
        try {
            (new WorkflowCloseCommand($this->root))->run([$taskId, '--status', 'done', '--accept-risk', 'known', '--accept-risk-by', 'fixture-maintainer']);
        } finally {
            $output = (string) ob_get_clean();
        }

        return $output;
    }

    private function commitOfAnotherBranch(string $path, string $content): void
    {
        file_put_contents($this->root . '/' . $path, $content);
        $this->git('commit -q -m other -- ' . $path);
    }

    private function git(string ...$commands): void
    {
        foreach ($commands as $command) {
            exec('git -C ' . escapeshellarg($this->root) . ' ' . $command . ' 2>&1', $output, $exit);
            self::assertSame(0, $exit, $command . ': ' . implode("\n", $output));
        }
    }

    /** @return list<ValidationStatus> */
    private function results(Session $session): array
    {
        return array_map(static fn (ValidationEvidence $evidence): ValidationStatus => $evidence->status, (new ValidationEvidenceStore())->all($session));
    }

    /**
     * @param string|list<string> $validation
     * @param list<string>        $scope
     */
    private function prepareRun(string $taskId, string|array $validation = 'php -r "exit(0);"', array $scope = ['src/Foo.php'], ?string $baseCommit = null): Session
    {
        $contracts = new TaskContractStore($this->root);
        $contracts->create(
            $taskId,
            'Keep finish validation reconciliation independent of review ordering.',
            $scope,
            [],
            is_array($validation) ? $validation : [$validation],
            'fixture-planner',
            $baseCommit,
        );
        $contract = $contracts->approve($taskId, 'fixture-approver', $contracts->load($taskId)->revision);
        $session = (new SessionStore())->create($this->root . '/.agent-loop/sessions', $taskId, by: 'fixture-agent');
        ManualProfileLifecycleFixture::run($this->root, $contract, $session, $this->root . '/.agent-loop/learning');

        $recallDirectory = $this->root . '/.agent-loop/recall/' . $taskId;
        if (!mkdir($recallDirectory, 0o775, true) && !is_dir($recallDirectory)) {
            throw new RuntimeException('Unable to create Recall fixture directory.');
        }
        file_put_contents(
            $recallDirectory . '/meta.json',
            json_encode([
                'schema_version' => '1.0',
                'task_id' => $taskId,
                'compilation_id' => strtolower($taskId) . '-fixture',
                'bundle_sha256' => str_repeat('a', 64),
                'selected_guidance' => [],
                'selected_constraints' => [],
                'output_hashes' => [],
            ], JSON_THROW_ON_ERROR),
        );
        file_put_contents($recallDirectory . '/validation-plan.md', "# Validation\n\nRun the approved commands.\n");

        return $session;
    }

    /**
     * @param list<string> $options
     * @return array{exit: int, payload: array<string, mixed>}
     */
    private function finish(string $taskId, array $options): array
    {
        ob_start();
        try {
            $exit = (new HostFrontDoorCommand($this->root))->run(
                'finish',
                [$taskId, '--format=json', ...$options],
            );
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
