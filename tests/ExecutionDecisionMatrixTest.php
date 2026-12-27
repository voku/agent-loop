<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use voku\AgentLoop\Dispatcher;
use voku\AgentLoop\Execution\ExecutionGateway;
use voku\AgentLoop\Execution\ExecutionProfileName;
use voku\AgentLoop\Execution\StageOutcome;
use voku\AgentLoop\Run\GovernedRunStore;
use voku\AgentLoop\Run\RunManifestProjector;
use voku\AgentLoop\Run\RunPolicyEvaluation;
use voku\AgentLoop\Run\RunPolicyEvaluator;
use voku\AgentLoop\Tests\Support\LifecycleCellFixture;
use voku\AgentLoop\Tests\Support\VerifyStageRunFixture;
use voku\AgentLoop\Workflow\HostFrontDoorApplication;
use voku\AgentLoop\Workflow\TaskValidity;
use voku\AgentLoop\Workflow\WorkflowHumanDecisionService;
use voku\AgentLoop\Workflow\WorkflowPipelineCommand;
use voku\AgentLearning\RunLearningDecisionStore;

/**
 * #1482, execution and recovery dimension, kept apart from the Run x revision matrix (LifecycleDecisionMatrixTest).
 *
 * Who decides: RunPolicyEvaluator::nextStep ranks the gates for `workflow status`, `enter` and `finish`;
 * WorkflowPipelineCommand::status computes `pipeline status` itself and names the same Attention decision.
 */
#[Group('slow')]
final class ExecutionDecisionMatrixTest extends TestCase
{
    private const string RESOLVE = 'agent-loop workflow attention ABC-123 --resolve attention:abc --by <actor>';

    /**
     * The gates, highest first. The first one present in a row decides it.
     */
    private const array GATES = ['task_validity', 'stopped_execution_contract', 'failing_validation', 'attention', 'pipeline'];

    private ?VerifyStageRunFixture $run = null;

    private ?LifecycleCellFixture $lifecycle = null;

    protected function tearDown(): void
    {
        $this->run?->remove();
        $this->lifecycle?->remove();
    }

    /**
     * Every combination of verification (an ordinary pending review, a recovered pipeline, failing declared validation),
     * a pending Attention, a task-validity decision and a stopped execution Contract.
     *
     * @return iterable<string, array{0: string, 1: bool, 2: bool, 3: bool, 4: string}>
     */
    public static function gateCombinations(): iterable
    {
        foreach (['pending review', 'recovered pipeline', 'failing validation'] as $verification) {
            foreach ([false, true] as $attention) {
                foreach ([false, true] as $taskValidity) {
                    foreach ([false, true] as $stopped) {
                        $present = array_filter([
                            'task_validity' => $taskValidity,
                            'stopped_execution_contract' => $stopped,
                            'failing_validation' => $verification === 'failing validation',
                            'attention' => $attention,
                            'pipeline' => true,
                        ]);
                        $winner = array_values(array_intersect(self::GATES, array_keys($present)))[0];
                        $name = sprintf('%s, Attention %s, task validity %s, execution Contract %s', $verification, $attention ? 'pending' : 'none', $taskValidity ? 'dropped' : 'valid', $stopped ? 'stopped' : 'not required');
                        yield $name => [$verification, $attention, $taskValidity, $stopped, $winner];
                    }
                }
            }
        }
    }

    #[DataProvider('gateCombinations')]
    public function testThePolicyRanksTheExecutionGatesInOneOrder(string $verification, bool $attention, bool $taskValidity, bool $stopped, string $winner): void
    {
        $policy = (new RunPolicyEvaluator())->evaluate('ABC-123', 'governed', $this->references($verification, $attention, $stopped), $taskValidity
            ? [['code' => TaskValidity::CARD_DROPPED, 'owner' => 'agent-kanban', 'message' => 'Board card ABC-123 is archived as dropped.']]
            : []);

        // The outranked gates are references, not owner disagreements, so the task-validity action names no
        // "Also blocked by" codes here.
        [$kind, $action] = match ($winner) {
            'task_validity' => [RunPolicyEvaluation::KIND_DECISION_REQUIRED, 'Board card ABC-123 is archived as dropped.'],
            'stopped_execution_contract' => [RunPolicyEvaluation::KIND_DECISION_REQUIRED, 'revise the approved Contract for ABC-123 to satisfy the execution-contract minimum change; persist the complete revised intent with workflow plan --supersede; explicit approval remains required'],
            'failing_validation' => [RunPolicyEvaluation::KIND_HOST_WORK, 'change the implementation so the declared validation passes: phpunit failed; if the cause was the environment rather than the code (for example a missing tool or a refused root run), fix the environment and repeat finish with --revalidate'],
            'attention' => [RunPolicyEvaluation::KIND_DECISION_REQUIRED, self::RESOLVE],
            'pipeline' => [RunPolicyEvaluation::KIND_COMMAND, 'agent-loop pipeline stage ABC-123'],
            default => self::fail('Unknown gate ' . $winner),
        };
        self::assertSame($kind, $policy->nextActionKind);
        self::assertSame($action, $policy->nextAction);
        self::assertFalse($policy->ordinaryCloseAllowed, 'no execution gate allows closing');
        // Only host work may mutate: a decision (task validity, a stopped execution Contract, a pending Attention)
        // is never mutation-ready, while failing validation, which outranks the Attention, needs a code change.
        self::assertSame(in_array($winner, ['failing_validation', 'pipeline'], true), $policy->mutationAllowed, 'mutation readiness of the winning gate');
    }

    /**
     * `contract.approval: delegated` changes the Contract approval step only: with the approval reference saying a
     * delegated approval, every execution gate keeps its kind, action and mutation readiness. An invariance check: it
     * passes without the delegated code too, and fails once that code changes another decision.
     */
    #[DataProvider('gateCombinations')]
    public function testADelegatedApprovalChangesNoExecutionDecision(string $verification, bool $attention, bool $taskValidity, bool $stopped, string $winner): void
    {
        $disagreements = $taskValidity
            ? [['code' => TaskValidity::CARD_DROPPED, 'owner' => 'agent-kanban', 'message' => 'Board card ABC-123 is archived as dropped.']]
            : [];
        $references = $this->references($verification, $attention, $stopped);
        $delegated = $references;
        $delegated['approval']['approval_policy'] = 'delegated';

        $human = (new RunPolicyEvaluator())->evaluate('ABC-123', 'governed', $references, $disagreements);
        $agent = (new RunPolicyEvaluator())->evaluate('ABC-123', 'governed', $delegated, $disagreements);

        self::assertSame(
            [$human->nextActionKind, $human->nextAction, $human->mutationAllowed, $human->ordinaryCloseAllowed],
            [$agent->nextActionKind, $agent->nextAction, $agent->mutationAllowed, $agent->ordinaryCloseAllowed],
            $winner,
        );
    }

    /**
     * Where the delegated step could shadow another human decision: a rejection, an interview answer and an accepted
     * risk stay a human's, even while the approval reference says the agent may approve.
     *
     * @return iterable<string, array{0: array<string, array<string, mixed>>, 1: non-empty-string}>
     */
    public static function humanDecisionsBesideADelegatedApproval(): iterable
    {
        $available = ['owner' => 'agent-loop', 'state' => 'missing', 'contract_revision' => 1, 'delegated_approval' => 'available'];
        yield 'rejected Contract' => [
            ['contract' => ['owner' => 'agent-loop', 'state' => 'rejected', 'revision' => 1, 'rejected_by' => 'lars', 'rejection_kind' => 'rejection'], 'approval' => $available],
            'a human (lars) rejected Contract revision 1 of ABC-123',
        ];
        yield 'interview answer' => [
            [
                'contract' => ['owner' => 'agent-loop', 'state' => 'candidate', 'revision' => 1],
                'approval' => $available,
                'interview' => ['owner' => 'agent-loop', 'state' => 'awaiting_answers', 'open_question_ids' => ['q1'], 'open_developer_question_ids' => []],
            ],
            'agent-loop workflow interview ABC-123 --answer q1 --text <answer> --by <named-actor>',
        ];
        yield 'accepted risk after a delegated approval' => [
            [
                'session' => ['owner' => 'agent-session', 'state' => 'active'],
                'contract' => ['owner' => 'agent-loop', 'state' => 'approved', 'revision' => 1],
                'approval' => ['owner' => 'agent-loop', 'state' => 'current', 'approval_policy' => 'delegated'],
                'recall' => ['owner' => 'agent-recall-compiler', 'state' => 'compiled'],
                'execution_contract' => ['owner' => 'agent-loop', 'state' => 'not_required'],
                'verification' => ['owner' => 'agent-loop', 'state' => 'blocked', 'gate' => 'review', 'reason' => 'review failed', 'action' => 'agent-loop workflow close ABC-123 --status done --accept-risk <reason> --accept-risk-by <named-human>'],
                'review' => ['owner' => 'agent-recall-compiler', 'state' => 'blocked'],
                'learning' => ['owner' => 'agent-learning', 'state' => 'decided'],
            ],
            'agent-loop workflow close ABC-123 --status done --accept-risk <reason> --accept-risk-by <named-human>',
        ];
    }

    /**
     * @param array<string, array<string, mixed>> $references
     * @param non-empty-string $action
     */
    #[DataProvider('humanDecisionsBesideADelegatedApproval')]
    public function testADelegatedApprovalNeverShadowsAnotherHumanDecision(array $references, string $action): void
    {
        $policy = (new RunPolicyEvaluator())->evaluate('ABC-123', 'governed', $references, []);

        self::assertSame(RunPolicyEvaluation::KIND_DECISION_REQUIRED, $policy->nextActionKind);
        self::assertStringStartsWith($action, $policy->nextAction);
        self::assertStringNotContainsString('--delegated', $policy->nextAction);
        self::assertFalse($policy->mutationAllowed);
    }

    /**
     * A review that asks a question stops the pipeline at a clarification Attention. `pipeline status`, `workflow
     * status`, `enter` and `finish` all name the same resolve decision, the three front doors that render cards render
     * the same one, and none of them changes durable state while the Attention is pending.
     */
    public function testEveryEntryPointNamesTheSameDecisionForAReviewQuestion(): void
    {
        $attentionId = $this->reviewQuestion();
        $resolve = 'agent-loop workflow attention VER-1 --resolve ' . $attentionId . ' --by <actor>';
        $runId = (new GovernedRunStore($this->root()))->find('VER-1')?->runId;
        $before = LifecycleCellFixture::snapshotOf($this->root());

        $pipeline = $this->pipelineStatus();
        $status = $this->workflowStatus();
        $enter = $this->frontDoor('enter');
        $finish = $this->frontDoor('finish');
        self::assertSame($finish, $this->frontDoor('finish'), 'a repeated finish returns the same result');
        // While the human decision is pending no front door writes durable state: finish neither validates nor drafts
        // review reports, on its first call or any later one.
        self::assertSame($before, LifecycleCellFixture::snapshotOf($this->root()), 'no front door writes while the Attention is pending');

        foreach (['pipeline status' => $pipeline, 'enter' => $enter, 'finish' => $finish] as $door => $payload) {
            self::assertSame('decision_required', $payload['next_action_kind'], $door);
            self::assertSame($resolve, $payload['next_action'], $door);
            self::assertSame('execution_attention', $payload['human_decision']['type'] ?? null, $door);
            self::assertSame($attentionId, $payload['human_decision']['subject']['attention_id'] ?? null, $door);
            self::assertSame($pipeline['human_decision']['card']['choices'], $payload['human_decision']['card']['choices'], $door . ' renders the same choices');
        }
        self::assertSame('decision_required', $status['policy']['next_action_kind']);
        self::assertSame($resolve, $status['policy']['next_action'], 'workflow status names the decision without a card');
        self::assertFalse($enter['mutation_ready'], 'a Run waiting for a human decision is not mutation-ready');
        self::assertFalse($status['policy']['mutation_allowed']);

        // Once the human answers, the review resumes and finish validates and drafts the review reports as before.
        (new WorkflowHumanDecisionService($this->root()))->resolveAttention('VER-1', $attentionId, 'lars', 'Keep the approved scope.');
        $afterResolve = LifecycleCellFixture::snapshotOf($this->root());
        $this->frontDoor('finish');
        $written = array_keys(array_diff_assoc(LifecycleCellFixture::snapshotOf($this->root()), $afterResolve));
        self::assertNotSame([], preg_grep('#^\.agent-loop/sessions/[^/]+/validation#', $written), 'finish validates after the decision');
        self::assertNotSame([], preg_grep('#^\.agent-loop/recall/VER-1/reviews/#', $written), 'and drafts the review reports');
        self::assertSame($runId, (new GovernedRunStore($this->root()))->find('VER-1')?->runId);
    }

    /**
     * A finish the host ran before the review asked its question already drafted the review reports. While the
     * Attention is pending, a later finish only re-renders the disposable reviews/<task>.human.html from them; it
     * writes nothing else.
     */
    public function testAFinishAfterAnEarlierReviewDraftOnlyReRendersTheHumanReview(): void
    {
        $attentionId = $this->reviewQuestion(inPlace: true, afterBuild: fn () => $this->frontDoor('finish'));
        self::assertFileExists($this->root() . '/.agent-loop/recall/VER-1/reviews/VER-1.blindspots.json', 'the earlier finish drafted the review report');
        $before = LifecycleCellFixture::snapshotOf($this->root());

        $finish = $this->frontDoor('finish');

        self::assertSame('decision_required', $finish['next_action_kind']);
        self::assertSame($attentionId, $finish['human_decision']['subject']['attention_id'] ?? null);
        self::assertSame([], $this->changedPaths($before, '#^\.agent-loop/recall/VER-1/reviews/VER-1\.human\.html$#'), 'finish writes nothing beyond the review presentation');
    }

    /**
     * A fast_path finish acknowledges the review and closes Learning on its own once validation and the review pass.
     * While an execution Attention is pending it must not: the human decides first (#1482). The earlier finish
     * validated and drafted the review, then stopped at the fast-path scope check on a stray file, so only the
     * pending Attention stands between the later finish and the automatic acknowledgement.
     */
    public function testAFastPathFinishDoesNotAcknowledgeOrCloseWhileAnAttentionIsPending(): void
    {
        $attentionId = $this->fastPathAttention();
        $acknowledgement = $this->root() . '/.agent-loop/runs/VER-1/review-acknowledgement.json';
        self::assertFileExists($this->root() . '/.agent-loop/recall/VER-1/reviews/VER-1.blindspots.json', 'the earlier finish drafted the review report');
        self::assertFileDoesNotExist($acknowledgement);
        $before = LifecycleCellFixture::snapshotOf($this->root());

        $finish = $this->frontDoor('finish');

        self::assertSame('decision_required', $finish['next_action_kind']);
        self::assertSame($attentionId, $finish['human_decision']['subject']['attention_id'] ?? null);
        self::assertFileDoesNotExist($acknowledgement, 'no automatic review acknowledgement while the Attention is pending');
        self::assertSame([], $this->changedPaths($before, '#^\.agent-loop/recall/VER-1/reviews/VER-1\.human\.html$#'), 'and no Learning decision or other write');

        // Once the human answers, the automatic acknowledgement works as before.
        (new WorkflowHumanDecisionService($this->root()))->resolveAttention('VER-1', $attentionId, 'lars', 'Keep the approved scope.');
        $this->frontDoor('finish');
        self::assertFileExists($acknowledgement, 'finish acknowledges the review once the Attention is resolved');
    }

    /**
     * A blocker that outranks the Attention changes the next action, not the human's authority: while the Attention
     * is pending, a fast_path finish neither acknowledges the review nor closes Learning, whichever action leads.
     *
     * @return iterable<string, array{0: callable(string): void, 1: string}>
     */
    public static function blockersOutrankingTheAttention(): iterable
    {
        yield 'unreadable board configuration (host work)' => [
            static function (string $root): void {
                mkdir($root . '/.agent-loop/todo', 0o775, true);
                file_put_contents($root . '/.agent-loop/todo/kanban.config.json', "{not json\n");
            },
            RunPolicyEvaluation::KIND_HOST_WORK,
        ];
        yield 'unreadable Learning decision record (host work)' => [
            static function (string $root): void {
                $runId = (new GovernedRunStore($root))->find('VER-1')?->runId;
                self::assertIsString($runId);
                $path = (new RunLearningDecisionStore($root . '/.agent-loop/learning'))->path($runId);
                mkdir(dirname($path), 0o775, true);
                file_put_contents($path, "{not json\n");
            },
            RunPolicyEvaluation::KIND_HOST_WORK,
        ];
    }

    /** @param callable(string): void $block */
    #[DataProvider('blockersOutrankingTheAttention')]
    public function testAFastPathFinishDoesNotAcknowledgeWhileAnOutrankedAttentionIsPending(callable $block, string $leadingKind): void
    {
        $attentionId = $this->fastPathAttention();
        $block($this->root());
        $acknowledgement = $this->root() . '/.agent-loop/runs/VER-1/review-acknowledgement.json';
        $before = LifecycleCellFixture::snapshotOf($this->root());

        $finish = $this->frontDoor('finish');

        self::assertSame($leadingKind, $finish['next_action_kind'], 'the blocker leads');
        self::assertSame($attentionId, (new RunPolicyEvaluator())->pendingAttention((new RunManifestProjector($this->root()))->project('VER-1')), 'the Attention is still pending');
        self::assertFileDoesNotExist($acknowledgement, 'no automatic review acknowledgement while the Attention is pending');
        self::assertSame([], $this->changedPaths($before, '#^\.agent-loop/recall/VER-1/reviews/VER-1\.human\.html$#'), 'and no Learning decision or other write');
    }

    /** Without an Attention the fast path still acknowledges the review and closes Learning on its own. */
    public function testAFastPathFinishWithoutAnAttentionStillAcknowledgesAndCloses(): void
    {
        $this->run = new VerifyStageRunFixture(true);
        $this->run->reachPreReviewWith("<?php\nfinal class Foo { public const int VALUE = 1; }\n", profile: ExecutionProfileName::STANDARD, tags: ['fast_path']);
        self::assertNull((new RunPolicyEvaluator())->pendingAttention((new RunManifestProjector($this->root()))->project('VER-1')));

        $this->frontDoor('finish');

        self::assertFileExists($this->root() . '/.agent-loop/runs/VER-1/review-acknowledgement.json', 'the fast path acknowledges the review');
        self::assertSame('decided', $this->manifestReference('learning'), 'and records the automatic Learning decision');
    }

    /** A Contract with the fast_path tag can run a pipeline with reviews. finish closes it like a quick fix. */
    public function testAFastPathRunWithReviewsIsNotCalledUnreviewed(): void
    {
        $run = $this->run = new VerifyStageRunFixture(true);
        $run->reachPreReviewWith("<?php\nfinal class Foo { public const int VALUE = 1; }\n", profile: ExecutionProfileName::STANDARD, tags: ['fast_path']);
        $gateway = new ExecutionGateway($this->root());
        $gateway->runDeterministicStage('VER-1', 'pre-review-validation', $run->workspace);
        $candidate = $gateway->projection('VER-1')->candidateRevision;
        foreach (['correctness-review', 'blindspot-review'] as $review) {
            $run->submit($gateway, $gateway->prepareStage('VER-1', $review), StageOutcome::PASS, $candidate, 'ctx:' . $review);
        }
        $gateway->runDeterministicStage('VER-1', 'verify', $run->workspace);

        $finish = $this->frontDoor('finish');

        self::assertSame('complete', $finish['state']);
        self::assertArrayNotHasKey('not_reviewed', $finish);
        [$exit, $report] = LifecycleCellFixture::cliIn($this->root(), ['workflow', 'report', 'VER-1']);
        self::assertSame(0, $exit, $report);
        self::assertStringContainsString('Reviewer results:', $report);
        self::assertStringNotContainsString('nobody reviewed', $report);
    }

    /**
     * The human answers the review question with a response that needs a wider scope. The answer resumes the review
     * (the decision moves on), and the wider scope is a new Contract revision that again needs a human approval:
     * `enter` stops there without preparing a Run or touching the Run that exists.
     */
    public function testAHumanResponseThatNeedsAContractRevisionStopsAtItsApproval(): void
    {
        $attentionId = $this->reviewQuestion();
        (new WorkflowHumanDecisionService($this->root()))->resolveAttention('VER-1', $attentionId, 'lars', 'Also cover tests/FooTest.php.');
        self::assertNotSame('decision_required', $this->frontDoor('enter')['next_action_kind'], 'the resolved Attention no longer blocks');

        $this->mustRun(['workflow', 'plan', 'VER-1', '--by', 'lars', '--supersede', '--add-scope', 'tests/FooTest.php']);
        $runId = (new GovernedRunStore($this->root()))->find('VER-1')?->runId;
        $before = LifecycleCellFixture::snapshotOf($this->root());

        $status = $this->workflowStatus();
        $enter = $this->frontDoor('enter');

        $approve = 'agent-loop workflow approve VER-1 --revision 2 --by <named-actor>' . ApprovalCommandDigest::suffix($this->root(), 'VER-1');
        self::assertSame($approve, $status['policy']['next_action']);
        self::assertSame($approve, $enter['next_action']);
        self::assertSame('decision_required', $enter['next_action_kind']);
        self::assertSame('contract_approval', $enter['human_decision']['type'] ?? null);
        self::assertFalse($enter['mutation_ready']);
        self::assertSame($runId, (new GovernedRunStore($this->root()))->find('VER-1')?->runId);
        self::assertSame($before, LifecycleCellFixture::snapshotOf($this->root()));
    }

    /**
     * @return iterable<string, array{0: callable(string): list<string>, 1: callable(string, string): string}>
     */
    public static function staleSubmissions(): iterable
    {
        yield 'retire the earlier Run' => [
            static fn (string $earlierRun): array => ['workflow', 'retire', LifecycleCellFixture::TASK, '--run', $earlierRun, '--status', 'abandoned', '--reason', 'Given up.', '--by', 'lars'],
            static fn (string $earlierRun, string $successor): string => 'RUN_RETIREMENT_STALE: the command names Run ' . $earlierRun . ', but the current Run of KAN-1482 is ' . $successor . '; nothing was retired.',
        ];
        yield 'approve the earlier revision' => [
            static fn (string $earlierRun): array => ['workflow', 'approve', LifecycleCellFixture::TASK, '--revision', '1', '--by', 'lars'],
            static fn (): string => 'Contract revision changed since it was reviewed (reviewed 1, current 2)',
        ];
        yield 'retire the earlier revision' => [
            static fn (string $earlierRun): array => ['workflow', 'retire', LifecycleCellFixture::TASK, '--revision', '1', '--status', 'abandoned', '--reason', 'Given up.', '--by', 'lars'],
            static fn (): string => '--revision 1 does not name the current Contract revision 2 of KAN-1482',
        ];
    }

    /**
     * A decision rendered for an earlier Run, submitted after a successor Run exists, is refused with its reason and
     * writes nothing.
     *
     * @param callable(string): list<string> $command
     * @param callable(string, string): string $reason
     */
    #[DataProvider('staleSubmissions')]
    public function testADecisionRenderedForAnEarlierRunIsRefusedOnceASuccessorExists(callable $command, callable $reason): void
    {
        // The Run of revision 1 was retired and revision 2 approved; the successor Run belongs to revision 2.
        $fixture = $this->lifecycle = LifecycleCellFixture::build('retired older/approved');
        $earlierRun = $fixture->run()?->runId;
        self::assertIsString($earlierRun);
        $successor = $fixture->prepareRun()->runId;
        self::assertNotSame($earlierRun, $successor);
        $before = $fixture->snapshot();

        $result = LifecycleCellFixture::process($fixture->root, $command($earlierRun));

        self::assertNotSame(0, $result['exit']);
        self::assertStringContainsString($reason($earlierRun, $successor), $result['stderr']);
        self::assertSame($successor, (new GovernedRunStore($fixture->root))->find(LifecycleCellFixture::TASK)?->runId, 'the successor stays the current Run');
        self::assertSame($before, $fixture->snapshot());
        self::assertSame('incomplete', $this->manifestState($fixture->root), 'workflow status still projects the successor as incomplete');
    }

    /** The workflow status manifest state for $root, read through the CLI. */
    private function manifestState(string $root): string
    {
        [$exit, $output] = LifecycleCellFixture::cliIn($root, ['workflow', 'status', LifecycleCellFixture::TASK, '--details', '--format=json']);
        $status = json_decode($output, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($status, 'workflow status exit ' . $exit);
        self::assertIsArray($status['manifest'] ?? null);
        self::assertIsString($status['manifest']['state'] ?? null);

        return $status['manifest']['state'];
    }

    /**
     * An Attention a predecessor Run raised cannot be resolved once a successor Run replaced it: the owner refuses it
     * as no longer pending for the current execution, and nothing is written.
     */
    public function testAnAttentionRaisedByAPredecessorRunIsRefusedForTheSuccessor(): void
    {
        $attentionId = $this->reviewQuestion();
        $earlierRun = (new GovernedRunStore($this->root()))->find('VER-1')?->runId;
        self::assertIsString($earlierRun);
        $this->mustRun(['workflow', 'retire', 'VER-1', '--run', $earlierRun, '--status', 'abandoned', '--reason', 'Replaced by revision 2.', '--by', 'lars']);
        $this->mustRun(['workflow', 'plan', 'VER-1', '--by', 'lars', '--supersede', '--add-scope', 'tests/FooTest.php']);
        $this->mustRun(['workflow', 'approve', 'VER-1', '--revision', '2', '--by', 'lars']);
        $enter = $this->frontDoor('enter');
        $successor = (new GovernedRunStore($this->root()))->find('VER-1')?->runId;
        self::assertNotSame($earlierRun, $successor, 'enter prepared the successor Run: ' . json_encode($enter['next_action'] ?? null));
        $before = LifecycleCellFixture::snapshotOf($this->root());

        $result = LifecycleCellFixture::process($this->root(), ['workflow', 'attention', 'VER-1', '--resolve', $attentionId, '--by', 'lars']);

        self::assertNotSame(0, $result['exit']);
        // The refusal names the requested stale Attention id (#1530); the exit code and owner state stay unchanged.
        self::assertStringContainsString('No matching pending Attention exists for this execution. Requested: ' . $attentionId . ';', $result['stderr']);
        self::assertSame($successor, (new GovernedRunStore($this->root()))->find('VER-1')?->runId);
        self::assertSame($before, LifecycleCellFixture::snapshotOf($this->root()));
    }

    /**
     * Reaches correctness-review with the standard profile and lets the review ask a question; returns the Attention id.
     *
     * @param list<string>  $tags        Contract tags, such as fast_path
     * @param null|callable $afterBuild  host work between the build and pre-review validation, such as an early finish
     */
    private function reviewQuestion(bool $inPlace = false, array $tags = [], ?callable $afterBuild = null): string
    {
        $this->run = new VerifyStageRunFixture($inPlace);
        $this->run->reachPreReviewWith("<?php\nfinal class Foo { public const int VALUE = 1; }\n", profile: ExecutionProfileName::STANDARD, tags: $tags);
        if ($afterBuild !== null) {
            $afterBuild();
        }
        $gateway = new ExecutionGateway($this->run->root);
        self::assertSame('correctness-review', $gateway->runDeterministicStage('VER-1', 'pre-review-validation', $this->run->workspace)->currentStageId);
        $candidate = $gateway->projection('VER-1')->candidateRevision;
        $this->run->submit($gateway, $gateway->prepareStage('VER-1', 'correctness-review'), StageOutcome::NEEDS_CLARIFICATION, $candidate, 'ctx:correctness-question');
        $attention = $gateway->projection('VER-1')->attention;
        self::assertNotNull($attention);

        return $attention->id;
    }

    /**
     * A fast_path Run whose earlier finish validated and drafted a passing review, then stopped at the fast-path scope
     * check on a stray file, and whose correctness review then asked a question; returns the Attention id.
     */
    private function fastPathAttention(): string
    {
        return $this->reviewQuestion(inPlace: true, tags: ['fast_path'], afterBuild: function (): void {
            file_put_contents($this->root() . '/stray.txt', "x\n");
            try {
                $this->frontDoorExit('finish');
            } finally {
                unlink($this->root() . '/stray.txt');
            }
        });
    }

    private function manifestReference(string $name): ?string
    {
        $state = (new RunManifestProjector($this->root()))->project('VER-1')->references[$name]['state'] ?? null;

        return is_string($state) ? $state : null;
    }

    private function root(): string
    {
        self::assertNotNull($this->run);

        return $this->run->root;
    }

    /** @return array<string, array<string, mixed>> */
    private function references(string $verification, bool $attention, bool $stopped): array
    {
        return [
            'session' => ['owner' => 'agent-session', 'state' => 'active'],
            'contract' => ['owner' => 'agent-loop', 'state' => 'approved', 'revision' => 1],
            'approval' => ['owner' => 'agent-loop', 'state' => 'current'],
            'recall' => ['owner' => 'agent-recall-compiler', 'state' => 'compiled'],
            'execution_contract' => ['owner' => 'agent-loop', 'state' => $stopped ? 'blocked' : 'not_required'],
            'verification' => match ($verification) {
                'pending review' => ['owner' => 'agent-loop', 'state' => 'blocked', 'gate' => 'execution_review', 'reason' => 'independent review pipeline is incomplete at stage correctness-review'],
                'recovered pipeline' => ['owner' => 'agent-loop', 'state' => 'blocked', 'gate' => 'execution_review', 'reason' => 'recovered execution pipeline: independent review pipeline is incomplete at stage correctness-review'],
                'failing validation' => ['owner' => 'agent-loop', 'state' => 'blocked', 'gate' => 'validation', 'validation_failed' => true, 'reason' => 'phpunit failed'],
                default => self::fail('Unknown verification ' . $verification),
            },
            'review' => ['owner' => 'agent-recall-compiler', 'state' => 'missing'],
            'learning' => ['owner' => 'agent-learning', 'state' => 'missing'],
            'execution_plan' => ['owner' => 'agent-loop', 'state' => 'prepared', 'pipeline' => $attention
                ? ['state' => 'waiting_for_attention', 'attention_id' => 'attention:abc', 'current_stage' => 'correctness-review']
                : ['state' => 'in_progress', 'current_stage' => 'correctness-review']],
        ];
    }

    /** @return array<string, mixed> */
    private function pipelineStatus(): array
    {
        return $this->json(fn (): int => (new WorkflowPipelineCommand($this->root()))->run(['status', 'VER-1', '--format=json']));
    }

    /** @return array<string, mixed> */
    private function workflowStatus(): array
    {
        return $this->json(fn (): int => (new Dispatcher($this->root()))->run(['agent-loop', 'workflow', 'status', 'VER-1', '--format=json']));
    }

    /** @return array<string, mixed> */
    private function frontDoor(string $command): array
    {
        return $this->json(fn (): int => (new HostFrontDoorApplication($this->root()))->run($command, ['VER-1', '--details', '--format=json']));
    }

    /**
     * The .agent-loop paths written, changed or removed since `$before`, except those matching `$allowed`.
     *
     * @param array<string, string> $before
     * @return list<string>
     */
    private function changedPaths(array $before, string $allowed): array
    {
        $after = LifecycleCellFixture::snapshotOf($this->root());
        $changed = array_keys(array_diff_assoc($after, $before) + array_diff_key($before, $after));

        return array_values(array_filter($changed, static fn (string $path): bool => preg_match($allowed, $path) !== 1));
    }

    /** Runs a front door whose output may not be JSON (a refused fast-path finish) and returns its exit code. */
    private function frontDoorExit(string $command): int
    {
        $level = ob_get_level();
        $cwd = getcwd();
        chdir($this->root());
        ob_start();
        try {
            return (new HostFrontDoorApplication($this->root()))->run($command, ['VER-1', '--format=json']);
        } finally {
            while (ob_get_level() > $level) {
                ob_end_clean();
            }
            if (is_string($cwd)) {
                chdir($cwd);
            }
        }
    }

    /** @param list<string> $argv without the leading `agent-loop` */
    private function mustRun(array $argv): void
    {
        [$exit, $output] = LifecycleCellFixture::cliIn($this->root(), $argv);
        self::assertSame(0, $exit, implode(' ', $argv) . "\n" . $output);
    }

    /**
     * @param callable(): int $run
     * @return array<string, mixed>
     */
    private function json(callable $run): array
    {
        $cwd = getcwd();
        chdir($this->root());
        $level = ob_get_level();
        ob_start();
        try {
            $run();
            $output = (string) ob_get_clean();
        } finally {
            while (ob_get_level() > $level) {
                ob_end_clean();
            }
            if (is_string($cwd)) {
                chdir($cwd);
            }
        }
        $payload = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($payload);

        return $payload;
    }
}
