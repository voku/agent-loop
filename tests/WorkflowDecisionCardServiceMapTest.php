<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use LogicException;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionMethod;
use voku\AgentLearning\RunLearningDecisionStatus;
use voku\AgentLoop\Workflow\TaskContractStore;
use voku\AgentLoop\Workflow\WorkflowContractApprovalPresentation;
use voku\AgentLoop\Workflow\WorkflowDecisionCardFactory;
use voku\AgentLoop\Workflow\WorkflowHumanDecisionProjector;
use voku\AgentLoop\Workflow\WorkflowHumanDecisionService;
use voku\AgentLoop\Workflow\WorkflowRiskAcceptanceResult;

/**
 * GH-1355: an embedding host such as agent-ui records a human decision through
 * WorkflowHumanDecisionService, not through the CLI. A decision-card choice whose
 * decision only the CLI can record leaves such a host with a button it cannot
 * press without bypassing the service boundary (finding.2026-11-28.696667, GH-1126).
 *
 * Every choice id the card factory can project (WorkflowDecisionCardFactory::CHOICE_IDS,
 * which the factory enforces when it builds a card) must therefore be classified here.
 * A new choice fails this test until it names its method, with a parameter for every
 * option its CLI command takes, or one of the other explicit categories.
 *
 * @internal
 */
final class WorkflowDecisionCardServiceMapTest extends TestCase
{
    private const string FACTORY_SOURCE = __DIR__ . '/../src/Workflow/WorkflowDecisionCardFactory.php';

    /** The choice records this decision through the named public service method. */
    private const string SERVICE = 'service';

    /** The choice records this decision through the named public method of the owning store (TaskContractStore). */
    private const string OWNER_STORE = 'owner_store';

    /** The choice records nothing: it inspects state or leaves the task as it is. */
    private const string RECORDS_NOTHING = 'records_nothing';

    /** The choice runs another owner's command as written (the gate the owner reported, or an agent-kanban card mutation). */
    private const string OTHER_OWNER = 'other_owner';

    /**
     * The decision can be recorded only through the CLI. Each entry would be a known
     * gap, not an exemption for new choices: give it a service method and move it to
     * self::SERVICE. There are none.
     */
    private const string CLI_ONLY_GAP = 'cli_only_gap';

    /** @var array<string, array{0: string, 1?: string}> */
    private const array CHOICES = [
        // contract_approval
        'approve' => [self::SERVICE, 'approveContract'],
        'request_changes' => [self::SERVICE, 'requestContractChanges'],
        'reject' => [self::SERVICE, 'rejectContract'],
        // #1851: the same approval plus the host session's interaction preference; abandon rejects and retires a candidate
        'approve_and_continue' => [self::SERVICE, 'approveContractAndContinue'],
        'pause' => [self::RECORDS_NOTHING],
        'abandon' => [self::SERVICE, 'retireRejectedContract'],
        // contract_interview (it also offers request_changes and reject)
        'answer_question' => [self::SERVICE, 'answerInterviewQuestion'],
        'waive_question' => [self::SERVICE, 'waiveInterviewQuestion'],
        'ask_agent' => [self::SERVICE, 'askAgentInterviewQuestion'],
        // review_acknowledgement
        'acknowledge' => [self::SERVICE, 'acknowledgeReview'],
        'inspect' => [self::RECORDS_NOTHING],
        // learning_disposition
        'no_durable_learning' => [self::SERVICE, 'recordLearning'],
        'findings_recorded' => [self::SERVICE, 'recordLearning'],
        'follow_up_required' => [self::SERVICE, 'recordLearning'],
        // execution_attention
        'answer_then_resolve' => [self::SERVICE, 'resolveAttention'],
        'resolve_to_rework' => [self::SERVICE, 'resolveAttention'],
        'fix_then_resolve' => [self::SERVICE, 'resolveAttention'],
        'retry_with_remote_ci' => [self::SERVICE, 'resolveAttention'],
        'authorize_repair' => [self::SERVICE, 'resolveAttention'],
        'resolve' => [self::SERVICE, 'resolveAttention'],
        // risk_acceptance
        // #1688: the variant that also returns what the board did, as `workflow close` prints it.
        'accept_risk' => [self::SERVICE, 'acceptRiskAndCloseWithBoard'],
        'fix_blocker' => [self::RECORDS_NOTHING],
        // contract_rejection
        'replan' => [self::OWNER_STORE, 'revise'],
        'keep_blocked' => [self::RECORDS_NOTHING],
        'retire' => [self::SERVICE, 'retireRejectedContract'],
        // contract_supersession
        'supersede' => [self::OWNER_STORE, 'revise'],
        'stop' => [self::RECORDS_NOTHING],
        // human_authority for earlier work completed without governance evidence
        'keep_completed' => [self::OTHER_OWNER],
        'reopen' => [self::OTHER_OWNER],
        // human_authority when the board no longer wants the task (#1478); it also offers supersede, reject, retire and stop
        'restore_card' => [self::OTHER_OWNER],
        'retire_run' => [self::SERVICE, 'retireRun'],
        // human_authority when a card was archived without a named human while its Run is open (#1406)
        'close_board_completed' => [self::SERVICE, 'retireRun'],
        // human_authority when the project config changed under an approval without a human; it also offers supersede and stop
        'undo_config_change' => [self::RECORDS_NOTHING],
        // human_authority without a typed subject, and a gate behind review/Learning cards
        'perform_action' => [self::OTHER_OWNER],
        'gate_action' => [self::OTHER_OWNER],
    ];

    /**
     * For each method-backed choice: CLI option => parameter of its method (null: fixed by the
     * choice), and the options a CLI caller may leave out beyond what the rendered command
     * shows, whose parameters must stay optional or nullable.
     *
     * @var array<string, array{array<string, string|null>, list<string>}>
     */
    private const array OPTIONS = [
        'approve' => [['--revision' => 'expectedRevision', '--by' => 'approvedBy', '--head' => 'expectedHead', '--recorded-by' => 'recordedBy'], ['--head', '--recorded-by']],
        'approve_and_continue' => [['--revision' => 'expectedRevision', '--by' => 'approvedBy', '--continue-autonomously' => 'hostSession', '--head' => 'expectedHead', '--recorded-by' => 'recordedBy'], ['--head', '--recorded-by']],
        'abandon' => [['--revision' => 'expectedRevision', '--status' => 'status', '--reason' => 'reason', '--by' => 'retiredBy', '--recorded-by' => 'recordedBy'], ['--recorded-by']],
        'request_changes' => [['--revision' => 'expectedRevision', '--by' => 'requestedBy', '--reason' => 'reason', '--head' => 'expectedHead', '--recorded-by' => 'recordedBy'], ['--head', '--recorded-by']],
        'reject' => [['--revision' => 'expectedRevision', '--by' => 'rejectedBy', '--reason' => 'reason', '--head' => 'expectedHead', '--recorded-by' => 'recordedBy'], ['--head', '--recorded-by']],
        'answer_question' => [['--answer' => 'questionId', '--text' => 'answer', '--by' => 'answeredBy', '--recorded-by' => 'recordedBy'], ['--recorded-by']],
        'waive_question' => [['--waive' => 'questionId', '--reason' => 'reason', '--by' => 'waivedBy', '--recorded-by' => 'recordedBy'], ['--recorded-by']],
        'ask_agent' => [['--ask-agent' => 'question', '--why' => 'why', '--by' => 'askedBy'], ['--why']],
        'acknowledge' => [['--reviewed-report-sha256' => 'reportSha256', '--by' => 'acknowledgedBy', '--recorded-by' => 'recordedBy'], ['--recorded-by']],
        'no_durable_learning' => [['--learning' => null, '--by' => 'decidedBy', '--learning-reason' => 'reason'], ['--learning-reason']],
        'findings_recorded' => [['--learning' => null, '--by' => 'decidedBy', '--finding' => 'findingIds', '--learning-reason' => 'reason'], ['--learning-reason']],
        'follow_up_required' => [['--by' => 'decidedBy', '--follow-up-ref' => 'followUpRef', '--learning-reason' => 'reason'], ['--learning-reason']],
        'answer_then_resolve' => [self::ATTENTION, ['--response']],
        'resolve_to_rework' => [self::ATTENTION, ['--response']],
        'fix_then_resolve' => [self::ATTENTION, ['--response']],
        'retry_with_remote_ci' => [self::ATTENTION, ['--response']],
        'authorize_repair' => [self::ATTENTION + ['--repair' => 'route'], ['--response']],
        'resolve' => [self::ATTENTION, ['--response']],
        'accept_risk' => [['--status' => null, '--accept-risk' => 'reason', '--accept-risk-by' => 'acceptedBy'], []],
        'replan' => [self::PLAN + ['--replan-rejected' => 'replanRejectedRevision'], []],
        'retire' => [['--revision' => 'expectedRevision', '--status' => 'status', '--reason' => 'reason', '--by' => 'retiredBy', '--recorded-by' => 'recordedBy'], ['--recorded-by']],
        'supersede' => [self::PLAN + ['--add-scope' => 'scope'], []],
        'retire_run' => [['--run' => 'expectedRunId', '--status' => 'status', '--reason' => 'reason', '--by' => 'retiredBy'], ['--run']],
        'close_board_completed' => [['--run' => 'expectedRunId', '--status' => 'status', '--reason' => 'reason', '--by' => 'retiredBy'], ['--run']],
    ];

    private const array ATTENTION = ['--resolve' => 'attentionId', '--by' => 'actor', '--response' => 'response'];

    private const array PLAN = ['--supersede' => null, '--by' => 'plannedBy', '--file' => 'scope', '--goal' => 'goal', '--validation' => 'validation'];

    /** The Learning dispositions the card projects from its subject instead of from a literal id. */
    private const array LEARNING_DISPOSITIONS = ['no_durable_learning', 'findings_recorded', 'follow_up_required'];

    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/agent-loop-card-service-map-' . bin2hex(random_bytes(5));
        mkdir($this->root . '/src', 0o775, true);
        file_put_contents($this->root . '/src/Foo.php', "<?php\nfinal class Foo {}\n");
    }

    protected function tearDown(): void
    {
        foreach (new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->root, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        ) as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($this->root);
    }

    public function testEveryChoiceTheFactoryCanProjectIsClassified(): void
    {
        $projectable = array_values(array_unique(array_merge(...array_values(WorkflowDecisionCardFactory::CHOICE_IDS))));
        sort($projectable);
        $classified = array_keys(self::CHOICES);
        sort($classified);

        self::assertSame(
            [],
            array_values(array_diff($projectable, $classified)),
            'A decision-card choice is unclassified: name the WorkflowHumanDecisionService method that records it, or classify it explicitly in self::CHOICES.',
        );
        self::assertSame(
            [],
            array_values(array_diff($classified, $projectable)),
            'self::CHOICES names a choice the card factory no longer projects; remove it.',
        );
    }

    public function testEveryServiceBackedChoiceNamesAPublicServiceMethod(): void
    {
        foreach (self::CHOICES as $id => $classification) {
            self::assertContains($classification[0], [self::SERVICE, self::OWNER_STORE, self::RECORDS_NOTHING, self::OTHER_OWNER, self::CLI_ONLY_GAP], $id);
            self::assertNotSame(self::CLI_ONLY_GAP, $classification[0], $id . ' can be recorded only through the CLI; give it a WorkflowHumanDecisionService method.');
            if (!in_array($classification[0], [self::SERVICE, self::OWNER_STORE], true)) {
                self::assertArrayNotHasKey(1, $classification, $id . ' names a method but is not classified as method-backed.');
                self::assertArrayNotHasKey($id, self::OPTIONS, $id . ' maps CLI options but is not classified as method-backed.');

                continue;
            }

            [$class, $method] = self::method($id);
            self::assertTrue(method_exists($class, $method), $id . ': ' . $class . '::' . $method . '() does not exist.');
            self::assertTrue((new ReflectionMethod($class, $method))->isPublic(), $id . ': ' . $class . '::' . $method . '() is not public.');
        }
    }

    public function testEveryMethodBackedChoiceTakesEveryOptionTheCliTakes(): void
    {
        foreach (self::CHOICES as $id => $classification) {
            if (!in_array($classification[0], [self::SERVICE, self::OWNER_STORE], true)) {
                continue;
            }
            $mapped = self::OPTIONS[$id] ?? null;
            self::assertNotNull($mapped, $id . ' is method-backed but maps no CLI options.');
            [$class, $method] = self::method($id);
            [$options, $omittable] = $mapped;
            $parameters = [];
            foreach ((new ReflectionMethod($class, $method))->getParameters() as $parameter) {
                $parameters[$parameter->getName()] = $parameter;
            }
            foreach ($options as $option => $name) {
                if ($name !== null) {
                    self::assertArrayHasKey($name, $parameters, sprintf('%s: %s::%s() has no $%s for %s.', $id, $class, $method, $name, $option));
                }
            }
            foreach ($omittable as $option) {
                $name = $options[$option] ?? null;
                self::assertNotNull($name, $id . ': ' . $option . ' is accepted by the CLI but mapped to no parameter.');
                self::assertTrue(
                    $parameters[$name]->isOptional() || $parameters[$name]->allowsNull(),
                    sprintf('%s: $%s (%s) must stay optional or nullable, as the CLI lets a caller leave it out.', $id, $name, $option),
                );
            }
        }
    }

    /**
     * #1688: both accept-risk methods take the same options, so the option check above cannot tell them apart. A host
     * that records the choice presents the close, so the mapped method must return what the board did on it.
     */
    public function testTheAcceptRiskChoiceReturnsTheBoardResultOfTheClose(): void
    {
        self::assertSame([self::SERVICE, 'acceptRiskAndCloseWithBoard'], self::CHOICES['accept_risk']);
        self::assertSame(
            WorkflowRiskAcceptanceResult::class,
            (string) (new ReflectionMethod(WorkflowHumanDecisionService::class, self::CHOICES['accept_risk'][1]))->getReturnType(),
        );
    }

    public function testEveryRenderedChoiceOptionIsMappedAndEveryChoiceIsRendered(): void
    {
        $rendered = [];
        foreach ($this->cards() as $card) {
            foreach ($card['choices'] as $choice) {
                $rendered[$card['catalog'] . '/' . $choice['id']] = true;
                if (!isset(self::OPTIONS[$choice['id']]) || $choice['command'] === null) {
                    continue;
                }
                preg_match_all('/(?<=\s)--[a-z][a-z0-9-]*/', $choice['command'], $matches);
                foreach ($matches[0] as $option) {
                    self::assertArrayHasKey($option, self::OPTIONS[$choice['id']][0], sprintf('%s renders %s, which no parameter of its method takes.', $choice['id'], $option));
                }
            }
        }

        $declared = [];
        foreach (WorkflowDecisionCardFactory::CHOICE_IDS as $catalog => $ids) {
            foreach ($ids as $id) {
                $declared[] = $catalog . '/' . $id;
            }
        }
        self::assertSame([], array_values(array_diff($declared, array_keys($rendered))), 'Every declared choice is rendered by a fixture card below, so every factory branch is exercised.');
    }

    public function testAChoiceOutsideTheCatalogIsRefusedWhenTheCardIsBuilt(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Decision card learning_disposition offers choice invented_disposition, which WorkflowDecisionCardFactory::CHOICE_IDS does not declare.');

        WorkflowDecisionCardFactory::forRoot($this->root)->forDecision('learning_disposition', 'DEMO-1', '', ['allowed_dispositions' => ['invented_disposition']]);
    }

    /**
     * The static half of the catalog check: a literal choice() in a branch no fixture card reaches
     * would otherwise pass the rendered check above and throw only in production.
     */
    public function testEveryLiteralChoiceIdIsDeclaredForTheCardThatBuildsIt(): void
    {
        $everyCard = array_merge(...array_values(WorkflowDecisionCardFactory::CHOICE_IDS));
        foreach ($this->choiceCalls() as [$card, $id]) {
            if (!self::isLiteral($id)) {
                continue;
            }
            $idValue = self::literal($id);
            if (self::isLiteral($card)) {
                $cardValue = self::literal($card);
                self::assertContains($idValue, WorkflowDecisionCardFactory::CHOICE_IDS[$cardValue] ?? [], sprintf('choice(%s, %s) is not declared in WorkflowDecisionCardFactory::CHOICE_IDS[%s].', $cardValue, $idValue, $cardValue));

                continue;
            }
            // gate_action is built for whichever card raised the gate ($type).
            self::assertSame([T_VARIABLE, '$type'], [$card[0] ?? null, $card[1] ?? null], 'choice() for ' . $idValue . ' takes its card key from an unexpected expression.');
            self::assertContains($idValue, $everyCard, 'choice($type, ' . $idValue . ') is declared for no card in WorkflowDecisionCardFactory::CHOICE_IDS.');
        }
    }

    public function testOnlyTheLearningDispositionChoiceTakesItsIdFromTheSubject(): void
    {
        $dynamic = array_values(array_filter(
            array_column($this->choiceCalls(), 1),
            static fn (array|string $token): bool => !self::isLiteral($token),
        ));
        self::assertSame(
            [[T_VARIABLE, '$disposition']],
            array_map(static fn (array|string $token): array => is_array($token) ? [$token[0], $token[1]] : [$token], $dynamic),
            'A new choice() call takes its id from a variable; enumerate its ids in this test so they are classified too.',
        );
        self::assertSame(self::LEARNING_DISPOSITIONS, array_values(array_diff(WorkflowDecisionCardFactory::CHOICE_IDS['learning_disposition'], ['gate_action'])));
        self::assertSame(self::LEARNING_DISPOSITIONS, $this->learningChoiceIds());
    }

    public function testTheLearningDispositionCatalogIsTheOwnersDecisionStatusSet(): void
    {
        $statuses = array_map(static fn (RunLearningDecisionStatus $status): string => $status->value, RunLearningDecisionStatus::cases());
        $catalog = array_values(array_diff(WorkflowDecisionCardFactory::CHOICE_IDS['learning_disposition'], ['gate_action']));
        sort($statuses);
        sort($catalog);

        self::assertSame($statuses, $catalog, 'agent-learning changed RunLearningDecisionStatus; update WorkflowDecisionCardFactory::CHOICE_IDS and the learning card together.');
    }

    public function testTheProjectorOffersTheCatalogDispositionsInCatalogOrder(): void
    {
        $projector = new WorkflowHumanDecisionProjector($this->root);
        $decision = (new ReflectionMethod($projector, 'learningDisposition'))->invoke($projector, 'DEMO-1', 'agent-loop finish DEMO-1');
        self::assertIsArray($decision);
        self::assertIsArray($decision['subject']);

        // A list, not a keyed array: the JSON subject stays a JSON array.
        self::assertSame(self::LEARNING_DISPOSITIONS, $decision['subject']['allowed_dispositions']);
        self::assertIsArray($decision['card']);
        self::assertSame([...self::LEARNING_DISPOSITIONS, 'gate_action'], array_column($decision['card']['choices'], 'id'));
    }

    public function testAnUndeclaredDispositionFailsTheProjectionInsteadOfDroppingTheCard(): void
    {
        $projector = new WorkflowHumanDecisionProjector($this->root);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('offers choice invented_disposition');
        (new ReflectionMethod($projector, 'decision'))->invoke(
            $projector,
            'learning_disposition',
            'DEMO-1',
            'agent-loop finish DEMO-1',
            ['allowed_dispositions' => ['invented_disposition'], 'review_observations' => []],
        );
    }

    /** @return array{class-string, string} */
    private static function method(string $id): array
    {
        $classification = self::CHOICES[$id];
        $method = $classification[1] ?? null;
        self::assertNotNull($method, $id . ' is method-backed but names no method.');

        return [$classification[0] === self::OWNER_STORE ? TaskContractStore::class : WorkflowHumanDecisionService::class, $method];
    }

    /** @param array{0: int, 1: string, 2: int}|string $token */
    private static function isLiteral(array|string $token): bool
    {
        return is_array($token) && $token[0] === T_CONSTANT_ENCAPSED_STRING;
    }

    /** @param array{0: int, 1: string, 2: int}|string $token */
    private static function literal(array|string $token): string
    {
        return is_array($token) ? substr($token[1], 1, -1) : $token;
    }

    /**
     * The card-key and id argument tokens of every `$this->choice(` call in the factory.
     *
     * @return list<array{array{0: int, 1: string, 2: int}|string, array{0: int, 1: string, 2: int}|string}>
     */
    private function choiceCalls(): array
    {
        $source = file_get_contents(self::FACTORY_SOURCE);
        self::assertIsString($source);
        $tokens = array_values(array_filter(
            token_get_all($source),
            static fn (array|string $token): bool => !is_array($token) || !in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true),
        ));

        $calls = [];
        $count = count($tokens);
        for ($i = 3; $i < $count - 4; ++$i) {
            $token = $tokens[$i];
            if (
                is_array($token) && $token[0] === T_STRING && $token[1] === 'choice'
                && is_array($tokens[$i - 1]) && $tokens[$i - 1][0] === T_OBJECT_OPERATOR
                && is_array($tokens[$i - 2]) && $tokens[$i - 2][0] === T_VARIABLE && $tokens[$i - 2][1] === '$this'
                && $tokens[$i + 1] === '('
            ) {
                self::assertSame(',', $tokens[$i + 3], 'choice() takes the catalog key, then the id.');
                $calls[] = [$tokens[$i + 2], $tokens[$i + 4]];
            }
        }
        self::assertNotSame([], $calls, 'The factory no longer builds choices through $this->choice(); update this test.');

        return $calls;
    }

    /** @return list<string> */
    private function learningChoiceIds(): array
    {
        $card = WorkflowDecisionCardFactory::forRoot($this->root)->forDecision(
            'learning_disposition',
            'DEMO-1',
            '',
            ['allowed_dispositions' => self::LEARNING_DISPOSITIONS, 'review_observations' => []],
        )->toArray();

        return array_column($card['choices'], 'id');
    }

    /**
     * One card per factory branch, with owner actions in the form the policy routes them.
     *
     * @return list<array{catalog: string, choices: list<array{id: string, command: string|null}>}>
     */
    private function cards(): array
    {
        $contract = (new TaskContractStore($this->root))->create('T-1', 'Add bar().', ['src/Foo.php'], [], ['php -l src/Foo.php'], 'lars');
        $factory = WorkflowDecisionCardFactory::forRoot($this->root);
        $attention = 'agent-loop workflow attention T-1 --resolve att-1 --by <actor>';
        $gate = 'agent-loop do-something T-1';
        // A bound host session without a saved mode, so the card offers approve_and_continue too (#1851).
        $previous = ['AGENT_LOOP_HOST_SESSION_ID' => getenv('AGENT_LOOP_HOST_SESSION_ID'), 'AGENT_LOOP_INTERACTION_DIR' => getenv('AGENT_LOOP_INTERACTION_DIR')];
        putenv('AGENT_LOOP_HOST_SESSION_ID=sess-1');
        putenv('AGENT_LOOP_INTERACTION_DIR=' . $this->root . '/interaction');
        try {
            $built = [['contract_approval', $factory->contractApproval(new WorkflowContractApprovalPresentation(
                $contract,
                null,
                'agent-loop workflow approve T-1 --revision 1 --by <named-actor>',
            ))]];
        } finally {
            foreach ($previous as $name => $value) {
                putenv($value === false ? $name : $name . '=' . $value);
            }
        }
        foreach ([
            ['contract_interview', 'agent-loop workflow interview T-1 --answer q1 --text <answer> --by <named-actor>', ['question_id' => 'q1', 'question' => 'Per line or on the total?', 'why' => 'Undocumented.', 'evidence' => ['gap:scope_not_documented'], 'open_question_ids' => ['q1']]],
            ['review_acknowledgement', $gate, ['review_sha256' => 'sha256:' . str_repeat('a', 64), 'report_status' => 'ok', 'findings' => []]],
            ['learning_disposition', $gate, ['allowed_dispositions' => self::LEARNING_DISPOSITIONS]],
            ['risk_acceptance', 'agent-loop workflow close T-1 --status done --accept-risk <reason> --accept-risk-by <actor>', []],
            ['contract_rejection', '', ['rejected_revision' => 1, 'contract_retirable' => true]],
            ['contract_supersession', 'revise the approved Contract for T-1; persist the complete revised intent with workflow plan --supersede', []],
            ['human_authority', $gate, []],
            ['human_authority', $gate, ['completed_without_governance_evidence' => true]],
            ['human_authority', $gate, ['project_config_changed' => true]],
            ...array_map(
                static fn (array $state): array => ['human_authority', $gate, ['task_validity' => [
                    'code' => 'board.task_card_dropped', 'card_id' => 'T-1', 'reason' => 'card_dropped', 'archive_disposition' => 'dropped',
                    'board_selector' => '', 'governed_run' => $state[0], 'governed_run_id' => $state[0] ? 'run:T-1:0000000000000000' : null,
                    'contract_revision' => 1, 'contract_status' => $state[1],
                ]]],
                [[true, 'approved'], [false, 'approved'], [false, 'candidate'], [false, 'rejected']],
            ),
            ['human_authority', $gate, ['task_validity' => [
                'code' => 'board.task_card_archived_unattributed', 'card_id' => 'T-1', 'reason' => 'card_archived_unattributed', 'archive_disposition' => 'completed',
                'board_selector' => '', 'governed_run' => true, 'governed_run_id' => 'run:T-1:0000000000000000',
                'contract_revision' => 1, 'contract_status' => 'approved',
            ]]],
            ['human_authority', $gate, ['task_validity' => [
                'code' => 'board.task_card_paused', 'card_id' => 'T-1', 'reason' => 'card_paused', 'archive_disposition' => null,
                'board_selector' => '', 'governed_run' => true, 'governed_run_id' => 'run:T-1:0000000000000000',
                'contract_revision' => 1, 'contract_status' => 'approved',
                'resume_command' => 'agent-loop board card move T-1 --to=DOING --actor=<named-human>',
            ]]],
            ...array_map(
                static fn (string $kind): array => ['execution_attention', $attention, ['attention_kind' => $kind, 'stage_id' => 'build', 'resumes_stage_id' => 'build', 'run_id' => 'run:T-1:0000000000000000']],
                ['clarification_required', 'review_changes_required', 'runner_failed', 'validation_failed'],
            ),
            ['execution_attention', $attention, ['attention_kind' => 'runner_failed', 'stage_id' => 'verify', 'resumes_stage_id' => 'verify', 'repair_stage_id' => 'build', 'run_id' => 'run:T-1:0000000000000000']],
        ] as [$type, $action, $subject]) {
            $built[] = [$type, $factory->forDecision($type, 'T-1', $action, $subject)];
        }

        return array_map(static fn (array $entry): array => ['catalog' => $entry[0], 'choices' => $entry[1]->toArray()['choices']], $built);
    }
}
