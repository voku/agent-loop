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
use voku\AgentLoop\Run\RunPolicyEvaluation;
use voku\AgentLoop\Run\RunPolicyEvaluator;
use voku\AgentLoop\Tests\Support\LifecycleMatrixFixture;
use voku\AgentLoop\Tests\Support\VerifyStageRunFixture;
use voku\AgentLoop\Workflow\HostFrontDoorApplication;
use voku\AgentLoop\Workflow\TaskValidity;
use voku\AgentLoop\Workflow\WorkflowHumanDecisionService;
use voku\AgentLoop\Workflow\WorkflowPipelineCommand;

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

    private ?LifecycleMatrixFixture $lifecycle = null;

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
            'pipeline' => [RunPolicyEvaluation::KIND_COMMAND, 'agent-loop pipeline status ABC-123 --format=json'],
            default => self::fail('Unknown gate ' . $winner),
        };
        self::assertSame($kind, $policy->nextActionKind);
        self::assertSame($action, $policy->nextAction);
        self::assertFalse($policy->ordinaryCloseAllowed, 'no execution gate allows closing');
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
        $before = LifecycleMatrixFixture::snapshotOf($this->root());

        $pipeline = $this->pipelineStatus();
        $status = $this->workflowStatus();
        $enter = $this->frontDoor('enter');
        self::assertSame($before, LifecycleMatrixFixture::snapshotOf($this->root()), 'pipeline status, workflow status and enter write nothing while the Attention is pending');

        // finish differs from the other doors: its first call still runs the declared validation and drafts the review
        // reports, which are evidence below the Session and the Recall reviews, not decisions. Whether finish should
        // skip them while an Attention is pending is an open question reported with #1482. This row pins that it
        // touches no decision-bearing state and writes nothing on a repeat.
        $finish = $this->frontDoor('finish');
        $written = array_keys(array_diff_assoc(LifecycleMatrixFixture::snapshotOf($this->root()), $before) + array_diff_key($before, LifecycleMatrixFixture::snapshotOf($this->root())));
        foreach ($written as $path) {
            self::assertMatchesRegularExpression('#^\.agent-loop/(sessions/[^/]+/validation[^/]*|recall/VER-1/reviews/[^/]+)$#', $path, 'finish writes only evidence');
        }
        $afterFinish = LifecycleMatrixFixture::snapshotOf($this->root());
        self::assertSame($finish, $this->frontDoor('finish'), 'a repeated finish returns the same result');
        self::assertSame($afterFinish, LifecycleMatrixFixture::snapshotOf($this->root()), 'and writes nothing');

        foreach (['pipeline status' => $pipeline, 'enter' => $enter, 'finish' => $finish] as $door => $payload) {
            self::assertSame('decision_required', $payload['next_action_kind'], $door);
            self::assertSame($resolve, $payload['next_action'], $door);
            self::assertSame('execution_attention', $payload['human_decision']['type'] ?? null, $door);
            self::assertSame($attentionId, $payload['human_decision']['subject']['attention_id'] ?? null, $door);
            self::assertSame($pipeline['human_decision']['card']['choices'], $payload['human_decision']['card']['choices'], $door . ' renders the same choices');
        }
        self::assertSame('decision_required', $status['policy']['next_action_kind']);
        self::assertSame($resolve, $status['policy']['next_action'], 'workflow status names the decision without a card');
        // mutation_ready reports the Contract-level authority (RunPolicyEvaluator::mutationAllowed), which does not read
        // the pipeline's Attention. Whether it should be false beside a decision_required next action is an open
        // question reported with #1482; this row pins only that enter and workflow status agree on it.
        self::assertSame($status['policy']['mutation_allowed'], $enter['mutation_ready']);
        self::assertSame($runId, (new GovernedRunStore($this->root()))->find('VER-1')?->runId);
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

        self::assertSame(0, $this->dispatch(['agent-loop', 'workflow', 'plan', 'VER-1', '--by', 'lars', '--supersede', '--add-scope', 'tests/FooTest.php']), 'revise the Contract');
        $runId = (new GovernedRunStore($this->root()))->find('VER-1')?->runId;
        $before = LifecycleMatrixFixture::snapshotOf($this->root());

        $status = $this->workflowStatus();
        $enter = $this->frontDoor('enter');

        $approve = 'agent-loop workflow approve VER-1 --revision 2 --by <named-actor>';
        self::assertSame($approve, $status['policy']['next_action']);
        self::assertSame($approve, $enter['next_action']);
        self::assertSame('decision_required', $enter['next_action_kind']);
        self::assertSame('contract_approval', $enter['human_decision']['type'] ?? null);
        self::assertFalse($enter['mutation_ready']);
        self::assertSame($runId, (new GovernedRunStore($this->root()))->find('VER-1')?->runId);
        self::assertSame($before, LifecycleMatrixFixture::snapshotOf($this->root()));
    }

    /**
     * @return iterable<string, array{0: callable(string): list<string>}>
     */
    public static function staleSubmissions(): iterable
    {
        yield 'retire the earlier Run' => [static fn (string $earlierRun): array => ['agent-loop', 'workflow', 'retire', LifecycleMatrixFixture::TASK, '--run', $earlierRun, '--status', 'abandoned', '--reason', 'Given up.', '--by', 'lars']];
        yield 'approve the earlier revision' => [static fn (string $earlierRun): array => ['agent-loop', 'workflow', 'approve', LifecycleMatrixFixture::TASK, '--revision', '1', '--by', 'lars']];
        yield 'retire the earlier revision' => [static fn (string $earlierRun): array => ['agent-loop', 'workflow', 'retire', LifecycleMatrixFixture::TASK, '--revision', '1', '--status', 'abandoned', '--reason', 'Given up.', '--by', 'lars']];
        yield 'resolve an Attention the successor never raised' => [static fn (string $earlierRun): array => ['agent-loop', 'workflow', 'attention', LifecycleMatrixFixture::TASK, '--resolve', 'attention:earlier', '--by', 'lars']];
    }

    /**
     * A decision rendered for an earlier Run, submitted after a successor Run exists, is refused and writes nothing.
     *
     * @param callable(string): list<string> $command
     */
    #[DataProvider('staleSubmissions')]
    public function testADecisionRenderedForAnEarlierRunIsRefusedOnceASuccessorExists(callable $command): void
    {
        $fixture = $this->lifecycle = new LifecycleMatrixFixture();
        $fixture->plan();
        $fixture->approve(1);
        $fixture->enter();
        $earlierRun = $fixture->runId();
        self::assertIsString($earlierRun);
        $fixture->retireRun();
        $fixture->plan(true);
        $fixture->approve(2);
        $fixture->enter();
        $successor = $fixture->runId();
        self::assertNotSame($earlierRun, $successor);
        $before = $fixture->snapshot();

        self::assertNotSame(0, $fixture->dispatch($command($earlierRun)));

        self::assertSame($successor, $fixture->runId(), 'the successor stays the current Run');
        self::assertSame($before, $fixture->snapshot());
        [, $status] = $fixture->status();
        self::assertSame('incomplete', $status['manifest']['state']);
    }

    /** Reaches correctness-review with the standard profile and lets the review ask a question; returns the Attention id. */
    private function reviewQuestion(): string
    {
        $this->run = new VerifyStageRunFixture();
        $this->run->reachPreReviewWith("<?php\nfinal class Foo { public const int VALUE = 1; }\n", profile: ExecutionProfileName::STANDARD);
        $gateway = new ExecutionGateway($this->run->root);
        self::assertSame('correctness-review', $gateway->runDeterministicStage('VER-1', 'pre-review-validation', $this->run->workspace)->currentStageId);
        $candidate = $gateway->projection('VER-1')->candidateRevision;
        $this->run->submit($gateway, $gateway->prepareStage('VER-1', 'correctness-review'), StageOutcome::NEEDS_CLARIFICATION, $candidate, 'ctx:correctness-question');
        $attention = $gateway->projection('VER-1')->attention;
        self::assertNotNull($attention);

        return $attention->id;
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
            'review' => ['owner' => 'agent-recall-compiler', 'state' => 'unacknowledged', 'source' => ['sha256' => 'sha256:' . str_repeat('a', 64)]],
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
        return $this->json(fn (): int => (new HostFrontDoorApplication($this->root()))->run($command, ['VER-1', '--format=json']));
    }

    /** @param list<string> $argv */
    private function dispatch(array $argv): int
    {
        return LifecycleMatrixFixture::dispatchIn($this->root(), $argv);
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
