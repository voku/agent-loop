<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use voku\AgentLoop\Workflow\TaskContract;
use voku\AgentLoop\Workflow\TaskContractStore;
use voku\AgentLoop\Workflow\WorkflowCli;

/**
 * A human "request changes" decision on an exact candidate revision is recorded
 * distinctly from a rejection, never approves, survives archival, and is named
 * on the next revision's approval card.
 */
final class WorkflowRequestChangesTest extends TestCase
{
    private string $root;
    private string $head;

    /** @var array<string, string|false> */
    private array $environment = [];

    protected function setUp(): void
    {
        // The text confirmation follows a saved host-session or user-default language; keep the developer's own out.
        foreach (['AGENT_LOOP_INTERACTION_DIR', 'AGENT_LOOP_HOST_SESSION_ID'] as $name) {
            $this->environment[$name] = getenv($name);
            putenv($name);
        }
        $this->root = sys_get_temp_dir() . '/agent-loop-request-changes-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/src', 0o775, true);
        file_put_contents($this->root . '/src/Foo.php', "<?php\nfinal class Foo {}\n");
        file_put_contents($this->root . '/.gitignore', "/.agent-loop/\n");
        $this->git('init', '-q');
        $this->git('config', 'user.email', 'x@y.test');
        $this->git('config', 'user.name', 'X');
        $this->git('add', '.');
        $this->git('commit', '-qm', 'base');
        $this->head = $this->git('rev-parse', 'HEAD');
        [$exit, $output] = $this->cli(['plan', 'T-1', '--by', 'planner', '--file', 'src/Foo.php', '--goal', 'Change Foo.', '--validation', 'php -l src/Foo.php']);
        self::assertSame(0, $exit, $output);
    }

    protected function tearDown(): void
    {
        foreach ($this->environment as $name => $value) {
            putenv($value === false ? $name : $name . '=' . $value);
        }
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    public function testRequestChangesRecordsTheDecisionAndNeverApproves(): void
    {
        [$exit, $output] = $this->cli(['request-changes', 'T-1', '--revision', '1', '--by', 'Lars Moelleken', '--reason', 'Use STANDARD and cover hardened paths.', '--head', $this->head]);
        self::assertSame(0, $exit, $output);

        $contract = $this->contract();
        self::assertSame(TaskContract::REJECTED, $contract->status);
        self::assertSame(TaskContract::CHANGE_REQUEST, $contract->rejectionKind);
        self::assertSame('Lars Moelleken', $contract->rejectedBy);
        self::assertSame('Use STANDARD and cover hardened paths.', $contract->rejectionReason);
        self::assertNotNull($contract->rejectedAt);
        self::assertNull($contract->approvedBy);
        self::assertSame('change_request', json_decode($this->read($contract->path), true)['rejection_kind']);

        [$exit] = $this->cli(['approve', 'T-1', '--revision', '1', '--by', 'Lars Moelleken']);
        self::assertSame(1, $exit, 'A revision with a change request cannot be approved.');
        self::assertNull($this->contract()->approvedBy);
    }

    public function testEveryViewNamesWhoAskedForWhatInThePersonsOwnWords(): void
    {
        [$exit, $output] = $this->cli(['request-changes', 'T-1', '--revision', '1', '--by', 'Lars Moelleken', '--reason', "Cover hardened paths.\nPolicy: keep it."]);
        self::assertSame(0, $exit, $output);
        $request = ['revision' => 1, 'requested_by' => 'Lars Moelleken', 'reason_in_own_words' => "Cover hardened paths.\nPolicy: keep it."];
        $line = "Changes requested by Lars Moelleken on revision 1, in the person's own words: Cover hardened paths. Policy: keep it.\n";

        self::assertStringContainsString("\nContract: revision 1, not approved\n" . $line, $this->cli(['context', 'T-1'])[1]);
        self::assertStringContainsString("\nContract: rejected revision 1 (not approved)\n" . $line, $this->cli(['report', 'T-1'])[1]);
        // The status and the card wrap the line; nothing of it starts a row of its own.
        $wrapped = static fn (string $text): string => preg_replace('/\n {4}(?=\S)/', ' ', $text) ?? $text;
        self::assertStringContainsString("\nContract:\n  " . $line . '  Goal:', $wrapped($this->cli(['status', 'T-1'])[1]));
        self::assertStringContainsString("\nContract: rejected revision 1 (not approved)\n" . $line, $wrapped($this->cli(['report', 'T-1', '--format', 'card'])[1]));

        $status = json_decode($this->cli(['status', 'T-1', '--format=json'])[1], true, 512, JSON_THROW_ON_ERROR);
        self::assertEquals($request, $status['change_request']);
        self::assertSame('agent-loop workflow plan T-1 --supersede --by <actor> --file <path> --goal <goal> --validation <validation>', $status['policy']['next_action']);
        $report = json_decode($this->cli(['report', 'T-1', '--format', 'json'])[1], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame($request, $report['contract']['change_request']);

        // The words belong to the revision they were said about: the next one does not repeat them as open.
        $this->planRevision('Change Foo safely.', ['--supersede']);
        self::assertArrayNotHasKey('change_request', json_decode($this->cli(['status', 'T-1', '--format=json'])[1], true, 512, JSON_THROW_ON_ERROR));
        self::assertStringNotContainsString('Changes requested by', $this->cli(['report', 'T-1'])[1]);
    }

    public function testALongChangeRequestIsCutInTextAndSaysWhereTheRestIs(): void
    {
        $reason = str_repeat('ü', 1000) . str_repeat('z', 12);
        [$exit, $output] = $this->cli(['request-changes', 'T-1', '--revision', '1', '--by', 'Lars', '--reason', $reason]);
        self::assertSame(0, $exit, $output);

        self::assertStringContainsString('own words: ' . str_repeat('ü', 1000) . " … (+12 characters): agent-loop workflow history T-1\n", $this->cli(['report', 'T-1'])[1]);
        self::assertStringContainsString($reason, $this->cli(['history', 'T-1'])[1]);
        self::assertSame($reason, json_decode($this->cli(['status', 'T-1', '--format=json'])[1], true, 512, JSON_THROW_ON_ERROR)['change_request']['reason_in_own_words']);
    }

    public function testAnUnchangedRevisionAfterAChangeRequestDoesNotClaimToAnswerIt(): void
    {
        [$exit, $output] = $this->cli(['request-changes', 'T-1', '--revision', '1', '--by', 'Lars', '--reason', 'Cover hardened.']);
        self::assertSame(0, $exit, $output);

        [$exit, $output] = $this->cli(['plan', 'T-1', '--supersede', '--by', 'planner', '--file', 'src/Foo.php', '--goal', 'Change Foo.', '--validation', 'php -l src/Foo.php']);
        self::assertSame(0, $exit, $output);
        self::assertStringContainsString("Why now: Revision 2 follows the change request Lars made on revision 1: Cover hardened.\n", $output);
        self::assertStringContainsString("\nChanges since revision 1: No Contract field changed.\n", $output);
    }

    public function testAChangeRequestAfterAnApprovedRevisionIsStillNamedInTheNextApproval(): void
    {
        [$exit, $output] = $this->cli(['approve', 'T-1', '--revision', '1', '--by', 'Lars']);
        self::assertSame(0, $exit, $output);
        $this->planRevision('Change Foo safely.', ['--supersede']);
        [$exit, $output] = $this->cli(['request-changes', 'T-1', '--revision', '2', '--by', 'Lars', '--reason', 'Cover hardened.']);
        self::assertSame(0, $exit, $output);

        // The comparison stays with the approved revision 1; the unchanged goal of revision 2 is said beside the request.
        $card = $this->planRevision('Change Foo safely.', ['--supersede']);
        self::assertSame('supersedes_approved', $card['why_now']['kind']);
        self::assertStringEndsWith(' Revision 3 follows the change request Lars made on revision 2: Cover hardened. No Contract field changed since revision 2.', $card['why_now']['summary']);

        $card = $this->planRevision('Change Foo and cover hardened.', ['--supersede']);
        self::assertStringNotContainsString('follows the change request', $card['why_now']['summary'], 'revision 3 lies between');
    }

    public function testTheConfirmationsReadGermanWhileTheReplanCommandStaysEnglish(): void
    {
        [$exit, $output] = $this->cli(['plan', 'T-2', '--by', 'planner', '--file', 'src/Foo.php', '--goal', 'Change Foo again.', '--validation', 'php -l src/Foo.php']);
        self::assertSame(0, $exit, $output);
        file_put_contents($this->root . '/.agent-loop/init.json', json_encode(['prompting' => ['language' => 'de']], JSON_THROW_ON_ERROR));

        self::assertSame(
            [0, "[OK] workflow request-changes: Änderungen für T-1 Contract-Revision 1 angefordert; sie bleibt ohne Freigabe, bis eine überarbeitete Revision freigegeben ist.\n"],
            $this->cli(['request-changes', 'T-1', '--revision', '1', '--by', 'Lars', '--reason', 'Cover hardened.']),
        );
        self::assertSame(
            [0, "[OK] workflow reject: Contract-Revision 1 für T-2 abgelehnt; die Aufgabe bleibt blockiert, bis ein namentlich genannter Mensch entscheidet, sie neu zu planen (workflow plan T-2 --supersede --replan-rejected 1 --by <named-human> ...).\n"],
            $this->cli(['reject', 'T-2', '--revision', '1', '--by', 'Lars', '--reason', 'Not needed.']),
        );
    }

    /** @return iterable<string, array{list<string>}> */
    public static function refusedRequests(): iterable
    {
        yield 'stale revision' => [['--revision', '2', '--by', 'Lars', '--reason', 'r']];
        yield 'reserved actor' => [['--revision', '1', '--by', 'standing:policy', '--reason', 'r']];
        yield 'blank actor' => [['--revision', '1', '--by', ' ', '--reason', 'r']];
        yield 'missing actor' => [['--revision', '1', '--reason', 'r']];
        yield 'missing reason' => [['--revision', '1', '--by', 'Lars']];
        yield 'oversized reason' => [['--revision', '1', '--by', 'Lars', '--reason', str_repeat('x', 4001)]];
        yield 'mismatching head' => [['--revision', '1', '--by', 'Lars', '--reason', 'r', '--head', str_repeat('a', 40)]];
    }

    /** @param list<string> $arguments */
    #[DataProvider('refusedRequests')]
    public function testInvalidRequestsAreRefusedWithoutWriting(array $arguments): void
    {
        $before = $this->read($this->contract()->path);

        [$exit] = $this->cli(['request-changes', 'T-1', ...$arguments]);

        self::assertSame(1, $exit);
        self::assertSame($before, $this->read($this->contract()->path));
    }

    public function testANonCandidateContractCannotReceiveAChangeRequest(): void
    {
        [$exit] = $this->cli(['reject', 'T-1', '--revision', '1', '--by', 'Lars', '--reason', 'No.']);
        self::assertSame(0, $exit);
        $before = $this->read($this->contract()->path);

        [$exit] = $this->cli(['request-changes', 'T-1', '--revision', '1', '--by', 'Lars', '--reason', 'Change it.']);

        self::assertSame(1, $exit);
        self::assertSame($before, $this->read($this->contract()->path));
        self::assertSame(TaskContract::REJECTION, $this->contract()->rejectionKind);
    }

    public function testRejectWritesItsKindAndALegacyRejectionStillLoadsAsRejection(): void
    {
        [$exit, $output] = $this->cli(['reject', 'T-1', '--revision', '1', '--by', 'Lars', '--reason', 'No.']);
        self::assertSame(0, $exit);
        // A rejection does not route to revision; it blocks until a human decides to re-plan (#1277).
        self::assertSame(
            "[OK] workflow reject: Contract revision 1 rejected for T-1; the task stays blocked until a named human decides to re-plan it (workflow plan T-1 --supersede --replan-rejected 1 --by <named-human> ...).\n",
            $output,
        );
        $path = $this->contract()->path;
        $data = json_decode($this->read($path), true);
        self::assertSame('rejection', $data['rejection_kind']);

        unset($data['rejection_kind']);
        file_put_contents($path, json_encode($data));
        $legacy = $this->contract();
        self::assertSame(TaskContract::REJECTED, $legacy->status);
        self::assertSame(TaskContract::REJECTION, $legacy->rejectionKind);

        // A legacy rejection blocks autonomous re-planning like a recorded one (GH-1241).
        [$exit] = $this->cli(['plan', 'T-1', '--by', 'planner', '--file', 'src/Foo.php', '--goal', 'Again.', '--validation', 'php -l src/Foo.php', '--supersede']);
        self::assertSame(1, $exit);
        self::assertSame(1, $this->contract()->revision);
        [$exit] = $this->cli(['plan', 'T-1', '--by', 'Lars', '--file', 'src/Foo.php', '--goal', 'Again.', '--validation', 'php -l src/Foo.php', '--supersede', '--replan-rejected', '1']);
        self::assertSame(0, $exit);
        self::assertSame(2, $this->contract()->revision);
        self::assertSame(TaskContract::CANDIDATE, $this->contract()->status);
    }

    public function testReplanAuthorizationIsRefusedForAChangeRequestAndAMissingContract(): void
    {
        [$exit] = $this->cli(['request-changes', 'T-1', '--revision', '1', '--by', 'Lars', '--reason', 'Narrow it.']);
        self::assertSame(0, $exit);
        [$exit, $output] = $this->cli(['plan', 'T-1', '--by', 'planner', '--file', 'src/Foo.php', '--goal', 'Narrower.', '--validation', 'php -l src/Foo.php', '--supersede', '--replan-rejected', '1', '--details', '--format=json']);
        self::assertSame(1, $exit);
        self::assertStringContainsString('applies only to a rejected Contract', $output);
        self::assertSame(1, $this->contract()->revision);

        [$exit, $output] = $this->cli(['plan', 'T-2', '--by', 'planner', '--file', 'src/Foo.php', '--goal', 'New.', '--validation', 'php -l src/Foo.php', '--replan-rejected', '1', '--details', '--format=json']);
        self::assertSame(1, $exit);
        self::assertStringContainsString('requires an existing rejected Contract revision', $output);
    }

    /** @return iterable<string, array{mixed, bool}> */
    public static function malformedKinds(): iterable
    {
        yield 'unknown value' => ['approved', true];
        yield 'empty string' => ['', true];
        yield 'wrong type' => [1, true];
        yield 'kind on a candidate' => ['change_request', false];
    }

    #[DataProvider('malformedKinds')]
    public function testMalformedRejectionKindsFailClosed(mixed $kind, bool $rejected): void
    {
        if ($rejected) {
            [$exit] = $this->cli(['reject', 'T-1', '--revision', '1', '--by', 'Lars', '--reason', 'No.']);
            self::assertSame(0, $exit);
        }
        $path = $this->contract()->path;
        $data = json_decode($this->read($path), true);
        $data['rejection_kind'] = $kind;
        file_put_contents($path, json_encode($data));

        $this->expectException(RuntimeException::class);
        $this->contract();
    }

    public function testTheStoreRefusesAnUnsupportedKindWithoutWriting(): void
    {
        $before = $this->read($this->contract()->path);
        try {
            (new TaskContractStore($this->root))->reject('T-1', 'Lars', 1, 'r', null, 'approve');
            self::fail('An unsupported kind must be refused.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('Unsupported Contract rejection kind', $exception->getMessage());
        }
        self::assertSame($before, $this->read($this->contract()->path));
    }

    public function testTheNextRevisionsCardsDistinguishChangeRequestRejectionAndPlannerRevision(): void
    {
        [$exit] = $this->cli(['request-changes', 'T-1', '--revision', '1', '--by', 'Lars Moelleken', '--reason', 'Cover hardened paths.']);
        self::assertSame(0, $exit);
        $card = $this->planRevision('Change Foo safely.');
        self::assertSame('supersedes_change_request', $card['why_now']['kind']);
        self::assertStringContainsString('Lars Moelleken', $card['why_now']['summary']);
        self::assertStringContainsString('Cover hardened paths.', $card['why_now']['summary']);

        // An ordinary planner revision of a never-decided draft stays a plain supersession.
        $card = $this->planRevision('Change Foo safely, v3.');
        self::assertSame('supersedes_draft', $card['why_now']['kind']);

        [$exit] = $this->cli(['reject', 'T-1', '--revision', '3', '--by', 'Reviewer', '--reason', 'Wrong approach.']);
        self::assertSame(0, $exit);

        // GH-1241: a rejection stops autonomous continuation. Status routes to a human
        // decision without an invocation, and plain re-planning is refused.
        [$exit, $output] = $this->cli(['status', 'T-1', '--format=json']);
        self::assertSame(0, $exit, $output);
        $policy = json_decode($output, true, 512, JSON_THROW_ON_ERROR)['policy'];
        self::assertSame('decision_required', $policy['next_action_kind']);
        self::assertNull($policy['next_action_invocation']);
        self::assertFalse($policy['mutation_allowed']);
        self::assertStringContainsString('--replan-rejected 3', $policy['next_action']);
        $decision = (new \voku\AgentLoop\Workflow\WorkflowHumanDecisionProjector($this->root))
            ->projectManifest((new \voku\AgentLoop\Run\RunManifestProjector($this->root))->project('T-1'));
        self::assertIsArray($decision);
        self::assertSame('contract_rejection', $decision['type']);
        self::assertSame(3, $decision['subject']['rejected_revision']);
        self::assertSame('Reviewer', $decision['subject']['rejected_by']);
        self::assertSame('Wrong approach.', $decision['subject']['rejection_reason']);
        $choices = array_column($decision['card']['choices'], 'command', 'id');
        self::assertIsString($choices['replan']);
        self::assertStringContainsString('--replan-rejected 3 --by <named-human>', $choices['replan']);
        self::assertNull($choices['keep_blocked']);
        self::assertSame('agent-loop workflow retire T-1 --revision 3 --status abandoned --reason <reason> --by <named-human>', $choices['retire'], 'The rejected revision can be retired without a Run.');
        foreach ([[], ['--supersede'], ['--supersede', '--replan-rejected', '2']] as $extra) {
            [$exit, $output] = $this->cli(['plan', 'T-1', '--by', 'planner', '--file', 'src/Foo.php', '--goal', 'Change Foo anyway.', '--validation', 'php -l src/Foo.php', ...$extra, '--details', '--format=json']);
            self::assertSame(1, $exit, $output);
            // The refusal is the same human-only gate status reports, never host work.
            self::assertSame('decision_required', json_decode($output, true, 512, JSON_THROW_ON_ERROR)['next_action_kind'], $output);
            self::assertSame(3, $this->contract()->revision, 'A refused re-plan writes nothing.');
        }

        $card = $this->planRevision('Change Foo differently.', ['--supersede', '--replan-rejected', '3']);
        self::assertSame('supersedes_rejection', $card['why_now']['kind']);
        self::assertStringContainsString('Reviewer', $card['why_now']['summary']);
        self::assertStringContainsString('Wrong approach.', $card['why_now']['summary']);

        // The original change request survives archival and every later revision.
        $archive = (new \voku\AgentLoop\ProjectLayout($this->root))->contractHistoryFile('T-1', 'contract.001.json');
        self::assertFileExists($archive, 'Revision 1 is archived.');
        $first = json_decode($this->read($archive), true);
        self::assertSame('change_request', $first['rejection_kind']);
        self::assertSame('Lars Moelleken', $first['rejected_by']);
        self::assertSame('Cover hardened paths.', $first['rejection_reason']);
        self::assertSame(4, $this->contract()->revision);
    }

    /**
     * GH-1241: a rejected first revision with no Run ends honestly. The retirement is attributed,
     * keeps the rejection, is reported as retired by status, enter and finish, and is final.
     */
    public function testRetiringARejectedRevisionWithoutARunEndsTheTaskOnTheRecord(): void
    {
        [$exit] = $this->cli(['reject', 'T-1', '--revision', '1', '--by', 'Lars', '--reason', 'Not wanted.', '--recorded-by', 'clerk']);
        self::assertSame(0, $exit);

        [$exit, $output] = $this->cli(['retire', 'T-1', '--revision', '1', '--status', 'abandoned', '--reason', 'Not pursued.', '--by', 'Lars Moelleken', '--recorded-by', 'claude']);
        self::assertSame(0, $exit, $output);
        self::assertStringContainsString('Contract revision 1 of T-1 retired as abandoned by Lars Moelleken', $output);

        $contract = $this->contract();
        self::assertSame(TaskContract::REJECTED, $contract->status);
        self::assertSame(TaskContract::REJECTION, $contract->rejectionKind);
        self::assertSame(['Lars', 'Not wanted.', 'clerk'], [$contract->rejectedBy, $contract->rejectionReason, $contract->recordedBy]);
        self::assertSame(['Lars Moelleken', 'Not pursued.', 'claude'], [$contract->retiredBy, $contract->retirementReason, $contract->retirementRecordedBy]);
        self::assertNotNull($contract->retiredAt);
        self::assertNull((new \voku\AgentLoop\Run\RunRetirementStore($this->root))->find('T-1'), 'No Run is fabricated.');

        [$exit, $output] = $this->cli(['status', 'T-1', '--details', '--format=json']);
        self::assertSame(0, $exit, $output);
        $status = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('retired', $status['manifest']['state']);
        self::assertSame('none', $status['policy']['next_action_kind']);
        $retirement = $status['manifest']['references']['retirement'];
        self::assertSame(['contract', 1, 'abandoned', 'Lars Moelleken', 'claude', 'Not pursued.'], [
            $retirement['scope'], $retirement['contract_revision'], $retirement['status'], $retirement['retired_by'], $retirement['recorded_by'], $retirement['reason'],
        ]);
        self::assertSame('Lars', $status['manifest']['references']['contract']['rejected_by']);
        [$exit] = $this->cli(['status', 'T-1', '--expect', 'retired']);
        self::assertSame(0, $exit);

        foreach (['enter' => 0, 'finish' => 0] as $command => $expectedExit) {
            ob_start();
            try {
                $exit = (new \voku\AgentLoop\Workflow\HostFrontDoorCommand($this->root))->run($command, ['T-1', '--details', '--format=json']);
                $json = ob_get_contents();
                self::assertIsString($json);
                $payload = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
            } finally {
                ob_end_clean();
            }
            // A retired task is terminal: both exit 0 (#1482), and it is reported retired, never complete.
            self::assertSame($expectedExit, $exit, $command);
            self::assertSame('retired', $payload['manifest']['state'], $command);
            self::assertSame('none', $payload['next_action_kind'], $command);
            self::assertSame('none', $payload['next_action'], $command);
        }

        // Retirement is final: re-planning and a repeat are refused without writing.
        $before = $this->read($contract->path);
        foreach ([['--supersede', '--replan-rejected', '1'], ['--supersede']] as $extra) {
            [$exit, $output] = $this->cli(['plan', 'T-1', '--by', 'Lars', '--file', 'src/Foo.php', '--goal', 'Again.', '--validation', 'php -l src/Foo.php', ...$extra, '--details', '--format=json']);
            self::assertSame(1, $exit, $output);
            self::assertStringContainsString('cannot be re-planned', $output);
        }
        $error = $this->retireError(['--revision', '1', '--status', 'abandoned', '--reason', 'Again.', '--by', 'Lars']);
        self::assertStringContainsString('already retired by Lars Moelleken at ' . $contract->retiredAt, $error);
        self::assertSame($before, $this->read($contract->path));
        self::assertSame(1, $this->contract()->revision);
    }

    /** @return iterable<string, array{?string, list<string>, string}> */
    public static function refusedRetirements(): iterable
    {
        $retire = static fn (string $revision = '1', string $status = 'abandoned', string $by = 'Lars'): array => ['--revision', $revision, '--status', $status, '--reason', 'Ends.', '--by', $by];
        yield 'change request' => ['request-changes', $retire(), 'workflow plan T-1 --supersede'];
        // A candidate is abandoned in one step since #1851 (ContractApprovalChoicesTest), so it is no refusal here.
        yield 'approved' => ['approve', $retire(), 'revision 1 of T-1 is approved'];
        yield 'stale revision' => ['reject', $retire('2'), '--revision 2 does not name the current Contract revision 1'];
        yield 'reserved actor' => ['reject', $retire(by: 'standing:policy'), 'standing: actor prefix is reserved'];
        yield 'reserved recorder' => ['reject', [...$retire(), '--recorded-by', 'standing:x'], 'standing: actor prefix is reserved'];
        yield 'superseded status' => ['reject', $retire(status: 'superseded'), 'only be retired as abandoned'];
        yield 'blank reason' => ['reject', ['--revision', '1', '--status', 'abandoned', '--reason', ' ', '--by', 'Lars'], '--reason requires a value'];
        yield 'recorder without revision' => ['reject', ['--status', 'abandoned', '--reason', 'Ends.', '--by', 'Lars', '--recorded-by', 'clerk'], '--recorded-by applies only'];
    }

    /** @param list<string> $arguments */
    #[DataProvider('refusedRetirements')]
    public function testRetirementIsRefusedWithoutWriting(?string $decision, array $arguments, string $message): void
    {
        if ($decision !== null) {
            $decisionArguments = $decision === 'approve' ? ['--revision', '1', '--by', 'Lars'] : ['--revision', '1', '--by', 'Lars', '--reason', 'No.'];
            [$exit] = $this->cli([$decision, 'T-1', ...$decisionArguments]);
            self::assertSame(0, $exit);
        }
        $before = $this->read($this->contract()->path);

        self::assertStringContainsString($message, $this->retireError($arguments));
        self::assertSame($before, $this->read($this->contract()->path));
        self::assertFalse($this->contract()->isRetired());
        self::assertNull((new \voku\AgentLoop\Run\RunRetirementStore($this->root))->find('T-1'));
    }

    /** @return iterable<string, array{string, array<string, mixed>}> */
    public static function malformedRetirements(): iterable
    {
        $retirement = ['retired_by' => 'Lars', 'retired_at' => '2026-11-29T00:00:00+00:00', 'retirement_reason' => 'Ends.'];
        yield 'on a candidate' => ['candidate', $retirement];
        yield 'on a change request' => ['request-changes', $retirement];
        yield 'without a reason' => ['reject', ['retirement_reason' => null] + $retirement];
        yield 'reserved actor' => ['reject', ['retired_by' => 'standing:policy'] + $retirement];
        yield 'orphaned recorder' => ['reject', ['retirement_recorded_by' => 'clerk']];
        yield 'reserved recorder' => ['reject', ['retirement_recorded_by' => 'standing:x'] + $retirement];
    }

    /** @param array<string, mixed> $fields */
    #[DataProvider('malformedRetirements')]
    public function testMalformedRetirementMetadataFailsClosed(string $decision, array $fields): void
    {
        if ($decision !== 'candidate') {
            [$exit] = $this->cli([$decision, 'T-1', '--revision', '1', '--by', 'Lars', '--reason', 'No.']);
            self::assertSame(0, $exit);
        }
        $path = $this->contract()->path;
        file_put_contents($path, json_encode($fields + json_decode($this->read($path), true)));

        $this->expectException(RuntimeException::class);
        $this->contract();
    }

    /**
     * Run `workflow retire` as a process, which reports a refusal on stderr, and return that refusal.
     *
     * @param list<string> $arguments
     */
    private function retireError(array $arguments): string
    {
        $pipes = [];
        $process = proc_open(
            [PHP_BINARY, dirname(__DIR__) . '/bin/agent-loop', 'workflow', 'retire', 'T-1', ...$arguments],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $this->root,
        );
        self::assertIsResource($process);
        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::assertIsString($stdout);
        self::assertIsString($stderr);
        self::assertSame(1, proc_close($process), $stdout . $stderr);

        return $stderr;
    }

    public function testTheApprovalCardOffersTheExactRequestChangesCommand(): void
    {
        $card = $this->planRevision('Change Foo again.');
        $choices = array_column($card['choices'], 'command', 'id');
        self::assertSame('agent-loop workflow request-changes T-1 --revision 2 --by <actor> --reason <reason>', $choices['request_changes']);
    }

    /**
     * @param list<string> $extra
     * @return array<string, mixed>
     */
    private function planRevision(string $goal, array $extra = []): array
    {
        [$exit, $output] = $this->cli(['plan', 'T-1', '--by', 'planner', '--file', 'src/Foo.php', '--goal', $goal, '--validation', 'php -l src/Foo.php', ...$extra, '--details', '--format=json']);
        self::assertSame(0, $exit, $output);
        $payload = json_decode($output, true, 512, JSON_THROW_ON_ERROR);

        return $payload['human_decision']['card'];
    }

    private function read(string $path): string
    {
        $contents = file_get_contents($path);
        self::assertIsString($contents);

        return $contents;
    }

    private function contract(): TaskContract
    {
        return (new TaskContractStore($this->root))->load('T-1');
    }

    /**
     * @param list<string> $arguments
     *
     * @return array{0: int, 1: string}
     */
    private function cli(array $arguments): array
    {
        $level = ob_get_level();
        ob_start();
        try {
            $exit = (new WorkflowCli($this->root))->run($arguments);
            $output = (string) ob_get_clean();
        } finally {
            while (ob_get_level() > $level) {
                ob_end_clean();
            }
        }

        return [$exit, $output];
    }

    private function git(string ...$arguments): string
    {
        exec('git -C ' . escapeshellarg($this->root) . ' ' . implode(' ', array_map('escapeshellarg', $arguments)) . ' 2>&1', $output, $exit);
        self::assertSame(0, $exit, implode("\n", $output));

        return trim(implode("\n", $output));
    }
}
