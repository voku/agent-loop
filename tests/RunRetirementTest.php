<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\TestCase;
use RuntimeException;
use voku\AgentLoop\Run\GovernedRun;
use voku\AgentLoop\Run\GovernedRunStore;
use voku\AgentLoop\Execution\ExecutionGateway;
use voku\AgentLoop\Run\RunManifestProjector;
use voku\AgentLoop\Run\RunManifestStore;
use voku\AgentLoop\Run\RunManifestTransitionWriter;
use voku\AgentLoop\Run\RunRetirementStore;
use voku\AgentLoop\Run\RunVerificationReceiptStore;
use voku\AgentLoop\Workflow\TaskContractStore;
use voku\AgentLoop\Workflow\TaskValidity;
use voku\AgentLoop\Workflow\WorkflowCloseCommand;
use voku\AgentLoop\Workflow\WorkflowHumanDecisionProjector;
use voku\AgentLoop\Workflow\WorkflowHumanDecisionService;
use voku\AgentLoop\Workflow\WorkflowRetireCommand;
use voku\AgentLoop\Workflow\WorkflowStatusCommand;
use voku\AgentSession\SessionStatus;
use voku\AgentSession\SessionStore;

/**
 * A Run that was overtaken or never finished must be able to end honestly: retired is terminal, says who
 * decided and why, is bound to that one Run, and is not a successful close.
 */
final class RunRetirementTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/agent-loop-retirement-' . bin2hex(random_bytes(4));
        mkdir($this->root . '/src', 0o775, true);
        file_put_contents($this->root . '/src/Foo.php', "<?php\nfinal class Foo {}\n");
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    public function testRetiredRunProjectsAsTerminalWithNothingLeftToDo(): void
    {
        $run = $this->preparedRun();

        (new RunRetirementStore($this->root))->record($run, 'superseded', 'A later product decision replaced this work.', 'lars');
        $manifest = (new RunManifestProjector($this->root))->project('ABC-123');

        self::assertSame('retired', $manifest->state);
        self::assertSame('none', $manifest->nextAction);
        self::assertSame('superseded', $manifest->references['retirement']['status']);
        self::assertSame('lars', $manifest->references['retirement']['retired_by']);
        self::assertSame('A later product decision replaced this work.', $manifest->references['retirement']['reason']);
    }

    public function testRunWithoutRetirementKeepsItsReferencesUntouched(): void
    {
        $this->preparedRun();

        $manifest = (new RunManifestProjector($this->root))->project('ABC-123');

        self::assertNotSame('retired', $manifest->state);
        self::assertArrayNotHasKey('retirement', $manifest->references);
    }

    public function testRetirementIsBoundToOneRunAndNotInheritedBySuccessor(): void
    {
        $run = $this->preparedRun();
        (new RunRetirementStore($this->root))->record($run, 'abandoned', 'Never finished.', 'lars');
        $sessions = new SessionStore();
        $sessions->setStatus($sessions->load($this->root . '/.agent-loop/sessions', $run->sessionId), SessionStatus::DONE);
        $contracts = new TaskContractStore($this->root);
        $revised = $contracts->approve('ABC-123', 'lars', $contracts->revise('ABC-123', 'Second attempt.', ['src/Foo.php'], [], ['vendor/bin/phpunit'], 'lars')->revision);

        $beforeSuccessor = (new RunManifestProjector($this->root))->project('ABC-123');
        self::assertSame('incomplete', $beforeSuccessor->state, 'Approved successor must be preparable through enter.');
        self::assertSame('retired', $beforeSuccessor->references['retirement']['state'], 'Previous Run remains retired.');

        $successorRun = (new GovernedRunStore($this->root))->prepare(
            $revised,
            $sessions->create($this->root . '/.agent-loop/sessions', 'ABC-123', by: 'lars'),
            $this->root . '/.agent-loop/learning',
        );

        $successorManifest = (new RunManifestProjector($this->root))->project('ABC-123');
        self::assertNotSame('retired', $successorManifest->state);

        (new RunRetirementStore($this->root))->record($successorRun, 'abandoned', 'Second attempt stopped.', 'lars');
        $archivedRunId = trim((string) preg_replace('/[^A-Za-z0-9._-]+/', '-', $run->runId), '-');
        $archivedRetirementPath = (new \voku\AgentLoop\ProjectLayout($this->root))->runHistoryRoot('ABC-123')
            . '/' . $archivedRunId . '/retirement.json';
        self::assertFileExists($archivedRetirementPath, 'Superseding the current Run must preserve its retirement history.');
        $archivedRetirement = json_decode((string) file_get_contents($archivedRetirementPath), true, 8, JSON_THROW_ON_ERROR);
        self::assertSame($run->runId, $archivedRetirement['run_id'] ?? null);
        self::assertSame($successorRun->runId, (new RunRetirementStore($this->root))->find('ABC-123')?->runId);

        $manifest = (new RunManifestProjector($this->root))->project('ABC-123');
        self::assertSame('retired', $manifest->state);
    }

    public function testRetirementRejectsCloseAndExecutionWithoutWritingCompletionEvidence(): void
    {
        $run = $this->preparedRun();
        (new RunRetirementStore($this->root))->record($run, 'abandoned', 'No acceptable outcome.', 'lars');

        ob_start();
        try {
            $closeStatus = (new WorkflowCloseCommand($this->root))->run([
                'ABC-123', '--status', 'done', '--accept-risk', 'Legacy work.',
                '--accept-risk-by', 'lars', '--format=json',
            ]);
            $output = (string) ob_get_contents();
        } finally {
            ob_end_clean();
        }

        self::assertSame(1, $closeStatus, $output);
        self::assertStringContainsString('retired', $output);
        self::assertNull((new RunVerificationReceiptStore($this->root))->find('ABC-123'));
        $session = (new SessionStore())->load($this->root . '/.agent-loop/sessions', $run->sessionId);
        self::assertFalse($session->status->isClosed());

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('retired');
        (new ExecutionGateway($this->root))->prepareStage('ABC-123', 'build');
    }

    public function testRetirementRejectsLateVerificationReceiptBeforeWriting(): void
    {
        $run = $this->preparedRun();
        (new RunRetirementStore($this->root))->record($run, 'abandoned', 'No acceptable outcome.', 'lars');
        $contract = (new TaskContractStore($this->root))->load('ABC-123');
        $session = (new SessionStore())->load($this->root . '/.agent-loop/sessions', $run->sessionId);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Verification receipt refused: governed Run is retired.');

        (new RunVerificationReceiptStore($this->root))->record(
            $run,
            $contract,
            $session,
            'sha256:' . str_repeat('a', 64),
            'satisfied',
            [[
                'command' => 'vendor/bin/phpunit',
                'status' => 'passed',
                'exit_code' => 0,
                'executed_at' => '2026-11-15T00:00:00+00:00',
                'recorded_by' => 'lars',
                'duration_ms' => 1,
            ]],
        );
    }

    public function testRetirementNeedsAReasonAndAnActor(): void
    {
        $run = $this->preparedRun();

        $this->expectException(RuntimeException::class);

        (new RunRetirementStore($this->root))->record($run, 'abandoned', '  ', 'lars');
    }

    public function testRetirementRejectsReservedActorWithoutWritingAndAcceptsNamedActor(): void
    {
        $run = $this->preparedRun();
        $store = new RunRetirementStore($this->root);

        try {
            $store->record($run, 'abandoned', 'Stopped.', ' standing:spoof ');
            self::fail('Reserved standing actor was accepted.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('standing:', $exception->getMessage());
        }
        self::assertNull($store->findForRun($run));

        $retirement = $store->record($run, 'abandoned', 'Stopped.', ' operator-1 ');
        self::assertSame('operator-1', $retirement->retiredBy);
    }

    public function testLegacyReservedRetirementDoesNotRetireRunAndCanBeReplaced(): void
    {
        $run = $this->preparedRun();
        $store = new RunRetirementStore($this->root);
        $store->record($run, 'abandoned', 'Legacy record.', 'lars');
        $path = (new \voku\AgentLoop\ProjectLayout($this->root))->runChildFile('ABC-123', 'retirement.json');
        $artifact = json_decode((string) file_get_contents($path), true, 8, JSON_THROW_ON_ERROR);
        $artifact['retired_by'] = ' standing:legacy-spoof ';
        file_put_contents($path, json_encode($artifact, JSON_THROW_ON_ERROR));

        self::assertNull($store->findForRun($run));
        self::assertNotSame('retired', (new RunManifestProjector($this->root))->project('ABC-123')->state);

        $replacement = $store->record($run, 'abandoned', 'Confirmed by an operator.', 'operator-1');
        self::assertSame('operator-1', $replacement->retiredBy);
        $persisted = json_decode((string) file_get_contents($path), true, 8, JSON_THROW_ON_ERROR);
        self::assertSame('operator-1', $persisted['retired_by'] ?? null);
    }

    public function testRunWithFinalVerificationEvidenceCannotBeRetired(): void
    {
        $run = $this->preparedRun();
        (new RunVerificationReceiptStore($this->root))->record(
            $run,
            (new TaskContractStore($this->root))->load('ABC-123'),
            (new SessionStore())->load($this->root . '/.agent-loop/sessions', $run->sessionId),
            'sha256:' . str_repeat('a', 64),
            'satisfied',
            [['command' => 'vendor/bin/phpunit', 'status' => 'passed', 'exit_code' => 0, 'executed_at' => '2026-10-28T00:00:00+00:00', 'recorded_by' => 'lars', 'duration_ms' => 1]],
        );

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('final verification evidence');

        (new RunRetirementStore($this->root))->record($run, 'abandoned', 'Gave up.', 'lars');
    }

    public function testVerificationReceiptRejectsReservedRecordedByWithoutWriting(): void
    {
        $run = $this->preparedRun();
        $contracts = new TaskContractStore($this->root);
        $contract = $contracts->load('ABC-123');
        $session = (new SessionStore())->load($this->root . '/.agent-loop/sessions', $run->sessionId);
        $store = new RunVerificationReceiptStore($this->root);
        $obligations = [[
            'command' => 'vendor/bin/phpunit',
            'status' => 'passed',
            'exit_code' => 0,
            'executed_at' => '2026-11-15T00:00:00+00:00',
            'recorded_by' => ' standing:spoof ',
            'duration_ms' => 1,
        ]];

        try {
            $store->record($run, $contract, $session, 'sha256:' . str_repeat('a', 64), 'satisfied', $obligations);
            self::fail('Reserved standing actor was accepted as verification evidence attribution.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('standing:', $exception->getMessage());
        }
        self::assertNull($store->find('ABC-123'));

        $obligations[0]['recorded_by'] = ' operator-1 ';
        $receipt = $store->record($run, $contract, $session, 'sha256:' . str_repeat('a', 64), 'satisfied', $obligations);
        self::assertSame('operator-1', $receipt->obligations[0]['recorded_by']);
    }

    public function testOnlyAbandonedAndSupersededAreAccepted(): void
    {
        $run = $this->preparedRun();

        $this->expectException(RuntimeException::class);

        (new RunRetirementStore($this->root))->record($run, 'done', 'No.', 'lars');
    }

    public function testCommandRetiresAndRefusesTheSameRunTwice(): void
    {
        $this->preparedRun();
        $command = new WorkflowRetireCommand($this->root);
        $args = ['ABC-123', '--status', 'abandoned', '--reason', 'Obsolete.', '--by', 'lars'];

        ob_start();
        $first = $command->run($args);
        ob_end_clean();
        $second = @$command->run($args);

        self::assertSame(0, $first);
        self::assertSame(1, $second);
    }

    public function testACommandRenderedForOneRunIsRefusedOnceASuccessorRunExists(): void
    {
        $run = $this->preparedRun();
        $rendered = TaskValidity::giveUpCommands('ABC-123', $run->runId, 1, 'approved')[0];
        self::assertStringContainsString(' --run ' . $run->runId . ' ', $rendered);
        $args = array_slice(explode(' ', str_replace(['<reason>', '<named-human>'], ['Stale.', 'lars'], $rendered)), 3);

        (new RunRetirementStore($this->root))->record($run, 'abandoned', 'Never finished.', 'lars');
        $sessions = new SessionStore();
        $sessions->setStatus($sessions->load($this->root . '/.agent-loop/sessions', $run->sessionId), SessionStatus::DONE);
        $contracts = new TaskContractStore($this->root);
        $revised = $contracts->approve('ABC-123', 'lars', $contracts->revise('ABC-123', 'Second attempt.', ['src/Foo.php'], [], ['vendor/bin/phpunit'], 'lars')->revision);
        $successor = (new GovernedRunStore($this->root))->prepare(
            $revised,
            $sessions->create($this->root . '/.agent-loop/sessions', 'ABC-123', by: 'lars'),
            $this->root . '/.agent-loop/learning',
        );
        $before = (new RunManifestProjector($this->root))->project('ABC-123')->state;

        try {
            (new WorkflowHumanDecisionService($this->root))->retireRun('ABC-123', 'abandoned', 'Stale.', 'lars', $run->runId);
            self::fail('A retirement bound to the earlier Run must not retire its successor.');
        } catch (RuntimeException $exception) {
            self::assertStringStartsWith('RUN_RETIREMENT_STALE:', $exception->getMessage());
            self::assertStringContainsString($run->runId, $exception->getMessage());
            self::assertStringContainsString($successor->runId, $exception->getMessage());
        }
        self::assertSame(1, @(new WorkflowRetireCommand($this->root))->run($args), implode(' ', $args));

        self::assertNotSame($successor->runId, (new RunRetirementStore($this->root))->find('ABC-123')?->runId, 'the successor Run stays unretired');
        self::assertSame($before, (new RunManifestProjector($this->root))->project('ABC-123')->state);

        ob_start();
        try {
            $exit = (new WorkflowRetireCommand($this->root))->run(['ABC-123', '--run', $successor->runId, '--status', 'abandoned', '--reason', 'Shown and decided.', '--by', 'lars']);
        } finally {
            ob_end_clean();
        }
        self::assertSame(0, $exit, 'the Run the human was shown is retired');
        self::assertSame($successor->runId, (new RunRetirementStore($this->root))->find('ABC-123')?->runId);
    }

    public function testTheStoreRefusesARunObjectThatASuccessorReplaced(): void
    {
        $run = $this->preparedRun();
        $sessions = new SessionStore();
        $sessions->setStatus($sessions->load($this->root . '/.agent-loop/sessions', $run->sessionId), SessionStatus::DONE);
        $contracts = new TaskContractStore($this->root);
        $revised = $contracts->approve('ABC-123', 'lars', $contracts->revise('ABC-123', 'Second attempt.', ['src/Foo.php'], [], ['vendor/bin/phpunit'], 'lars')->revision);
        $successor = (new GovernedRunStore($this->root))->prepare(
            $revised,
            $sessions->create($this->root . '/.agent-loop/sessions', 'ABC-123', by: 'lars'),
            $this->root . '/.agent-loop/learning',
        );
        self::assertNotSame($run->runId, $successor->runId);

        try {
            (new RunRetirementStore($this->root))->record($run, 'abandoned', 'Read before the successor existed.', 'lars');
            self::fail('A Run object a successor replaced must not be recorded as retired.');
        } catch (RuntimeException $exception) {
            self::assertStringStartsWith('RUN_RETIREMENT_STALE:', $exception->getMessage());
            self::assertStringContainsString($successor->runId, $exception->getMessage());
        }
        self::assertNull((new RunRetirementStore($this->root))->find('ABC-123'), 'nothing is written into the successor Run directory');
        self::assertNotSame('retired', (new RunManifestProjector($this->root))->project('ABC-123')->state);
    }

    public function testRunBindingDoesNotApplyToAContractRetirement(): void
    {
        $run = $this->preparedRun();

        self::assertSame(1, @(new WorkflowRetireCommand($this->root))->run([
            'ABC-123', '--revision', '1', '--run', $run->runId, '--status', 'abandoned', '--reason', 'x', '--by', 'lars',
        ]));
        self::assertNull((new RunRetirementStore($this->root))->find('ABC-123'));
    }

    public function testCommandRefreshesExistingManifestAndTextStatusExplainsRetirement(): void
    {
        $this->preparedRun();
        $manifestStore = new RunManifestStore($this->root);
        (new RunManifestTransitionWriter($this->root))->writeRecoveryProjection('ABC-123');
        self::assertNotSame('retired', $manifestStore->read('ABC-123')['state'] ?? null);

        ob_start();
        try {
            $retireExit = (new WorkflowRetireCommand($this->root))->run([
                'ABC-123', '--status', 'abandoned', '--reason', 'No longer needed.', '--by', 'lars',
            ]);
        } finally {
            ob_end_clean();
        }

        self::assertSame(0, $retireExit);
        self::assertSame('retired', $manifestStore->read('ABC-123')['state'] ?? null);
        $projected = (new RunManifestProjector($this->root))->project('ABC-123');
        self::assertSame('current', $manifestStore->status($projected)['state']);

        ob_start();
        try {
            $statusExit = (new WorkflowStatusCommand($this->root))->run(['ABC-123']);
            $text = (string) ob_get_contents();
        } finally {
            ob_end_clean();
        }

        self::assertSame(0, $statusExit);
        self::assertStringContainsString('Manifest:', $text);
        self::assertStringContainsString('Retirement:', $text);
        self::assertStringContainsString('abandoned by "lars"', $text);
        self::assertStringContainsString('No longer needed.', $text);
    }

    public function testCommandRefusesATaskWithoutAGovernedRun(): void
    {
        self::assertSame(1, @(new WorkflowRetireCommand($this->root))->run(['NOPE-1', '--status', 'abandoned', '--reason', 'x', '--by', 'lars']));
    }

    /**
     * GH-1241: a rejected revision 2 over a Run still open for revision 1. Retiring the Run alone
     * leaves the task blocked, as before; retiring the rejected revision retires both, once.
     */
    public function testRetiringARejectedRevisionAlsoRetiresTheOpenRunOfAnOlderRevision(): void
    {
        $run = $this->preparedRun();
        $contracts = new TaskContractStore($this->root);
        $contracts->revise('ABC-123', 'Prove retirement, v2.', ['src/Foo.php'], [], ['vendor/bin/phpunit'], 'lars');
        $contracts->reject('ABC-123', 'Lars', 2, 'Not v2.');
        self::assertNotSame('retired', (new RunManifestProjector($this->root))->project('ABC-123')->state);

        ob_start();
        try {
            $exit = (new WorkflowRetireCommand($this->root))->run(['ABC-123', '--revision', '2', '--status', 'abandoned', '--reason', 'Ends here.', '--by', 'lars']);
            $output = (string) ob_get_contents();
        } finally {
            ob_end_clean();
        }

        self::assertSame(0, $exit, $output);
        self::assertStringContainsString('with its open Run ' . $run->runId, $output);
        $runRetirement = (new RunRetirementStore($this->root))->findForRun($run);
        self::assertNotNull($runRetirement);
        self::assertSame([1, 'abandoned', 'Ends here.', 'lars'], [$runRetirement->contractRevision, $runRetirement->status, $runRetirement->reason, $runRetirement->retiredBy]);
        self::assertSame('lars', $contracts->load('ABC-123')->retiredBy);
        $manifest = (new RunManifestProjector($this->root))->project('ABC-123');
        self::assertSame('retired', $manifest->state);
        self::assertSame('none', $manifest->nextAction);
        self::assertSame(['contract', 2, $run->runId], [
            $manifest->references['retirement']['scope'],
            $manifest->references['retirement']['contract_revision'],
            $manifest->references['retirement']['run_id'],
        ]);
        self::assertSame('retired', (new RunManifestStore($this->root))->read('ABC-123')['state'] ?? null);
    }

    public function testAPlainRunRetirementUnderARejectedRevisionStaysRunScopedAndTheRevisionCanStillBeRetired(): void
    {
        $run = $this->preparedRun();
        $contracts = new TaskContractStore($this->root);
        $contracts->revise('ABC-123', 'Prove retirement, v2.', ['src/Foo.php'], [], ['vendor/bin/phpunit'], 'lars');
        $contracts->reject('ABC-123', 'Lars', 2, 'Not v2.');
        $retirement = (new RunRetirementStore($this->root))->record($run, 'superseded', 'Overtaken.', 'lars');

        $manifest = (new RunManifestProjector($this->root))->project('ABC-123');
        self::assertSame('blocked', $manifest->state, 'A Run retirement alone does not end a task whose current revision is newer.');
        self::assertArrayNotHasKey('scope', $manifest->references['retirement']);
        self::assertFalse($contracts->load('ABC-123')->isRetired());

        $result = $contracts->retireRejected('ABC-123', 2, 'abandoned', 'Ends here.', 'lars');
        self::assertNull($result['run_retirement'], 'An already retired Run is not retired again.');
        self::assertEquals($retirement, (new RunRetirementStore($this->root))->findForRun($run));
        self::assertSame('retired', (new RunManifestProjector($this->root))->project('ABC-123')->state);
    }

    /**
     * #1482: the Session is working memory and ends no governed Run. A Session marked done without the Run's own
     * verification receipt leaves the Run open for every decider, so retiring a rejected later revision retires it.
     */
    public function testASessionMarkedDoneWithoutAReceiptLeavesTheRunOpenAndARevisionRetirementRetiresIt(): void
    {
        $run = $this->preparedRun();
        $sessions = new SessionStore();
        $sessions->setStatus($sessions->load($this->root . '/.agent-loop/sessions', $run->sessionId), SessionStatus::DONE);
        $contracts = new TaskContractStore($this->root);
        self::assertNull((new RunVerificationReceiptStore($this->root))->find('ABC-123'));

        self::assertTrue(TaskValidity::hasOpenRun($this->root, 'ABC-123'));
        self::assertTrue($contracts->runStillOpenFor($contracts->load('ABC-123')), 'the same rule as TaskValidity: no receipt, no retirement');

        $contracts->revise('ABC-123', 'Prove retirement, v2.', ['src/Foo.php'], [], ['vendor/bin/phpunit'], 'lars');
        $rejected = $contracts->reject('ABC-123', 'Lars', 2, 'Not v2.');
        self::assertTrue($contracts->runStillOpenFor($rejected));

        $result = $contracts->retireRejected('ABC-123', 2, 'abandoned', 'Ends here.', 'lars');
        self::assertNotNull($result['run_retirement'], 'the open Run is retired with the rejected revision');
        self::assertEquals($result['run_retirement'], (new RunRetirementStore($this->root))->findForRun($run));
        self::assertSame(1, $result['run_retirement']->contractRevision);
        self::assertFalse(TaskValidity::hasOpenRun($this->root, 'ABC-123'));
        self::assertFalse($contracts->runStillOpenFor($contracts->load('ABC-123')));
        self::assertSame('retired', (new RunManifestProjector($this->root))->project('ABC-123')->state);
    }

    /**
     * #1482: the rejection decision projects the open Run as retirable with the rejected revision while its Session is
     * only marked done without a receipt; once the Run is retired on the record, it is not.
     */
    public function testTheRejectionDecisionProjectsARunWhoseSessionIsDoneWithoutAReceiptAsRetirable(): void
    {
        $run = $this->preparedRun();
        $sessions = new SessionStore();
        $sessions->close($sessions->load($this->root . '/.agent-loop/sessions', $run->sessionId), SessionStatus::DONE, 'Marked done without close.');
        $contracts = new TaskContractStore($this->root);
        $contracts->revise('ABC-123', 'Prove retirement, v2.', ['src/Foo.php'], [], ['vendor/bin/phpunit'], 'lars');
        $contracts->reject('ABC-123', 'Lars', 2, 'Not v2.');
        $projector = new WorkflowHumanDecisionProjector($this->root);

        $decision = $projector->projectManifest((new RunManifestProjector($this->root))->project('ABC-123'));
        self::assertIsArray($decision);
        self::assertSame('contract_rejection', $decision['type']);
        self::assertSame(2, $decision['subject']['rejected_revision']);
        self::assertTrue($decision['subject']['governed_run_retirable'], 'a Session marked done ends no governed Run');
        self::assertTrue($decision['subject']['contract_retirable']);

        (new RunRetirementStore($this->root))->record($run, 'abandoned', 'Given up.', 'lars');
        $decision = $projector->projectManifest((new RunManifestProjector($this->root))->project('ABC-123'));
        self::assertIsArray($decision);
        self::assertSame('contract_rejection', $decision['type']);
        self::assertFalse($decision['subject']['governed_run_retirable'], 'a retired Run is not retired again');
    }

    private function preparedRun(): GovernedRun
    {
        $contracts = new TaskContractStore($this->root);
        $contracts->create('ABC-123', 'Prove retirement.', ['src/Foo.php'], [], ['vendor/bin/phpunit'], 'lars');
        $contract = $contracts->approve('ABC-123', 'lars', $contracts->load('ABC-123')->revision);
        $session = (new SessionStore())->create($this->root . '/.agent-loop/sessions', 'ABC-123', by: 'lars');

        return (new GovernedRunStore($this->root))->prepare($contract, $session, $this->root . '/.agent-loop/learning');
    }
}
