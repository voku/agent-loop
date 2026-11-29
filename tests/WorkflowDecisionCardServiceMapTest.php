<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use voku\AgentLoop\Workflow\WorkflowDecisionCardFactory;
use voku\AgentLoop\Workflow\WorkflowHumanDecisionService;

/**
 * GH-1355: an embedding host such as agent-ui records a human decision through
 * WorkflowHumanDecisionService, not through the CLI. A decision-card choice whose
 * decision only the CLI can record leaves such a host with a button it cannot
 * press without bypassing the service boundary (finding.2026-11-28.696667, GH-1126).
 *
 * Every choice id the card factory can project must therefore be classified here.
 * A new choice fails this test until it names its service method or one of the
 * other explicit categories.
 *
 * @internal
 */
final class WorkflowDecisionCardServiceMapTest extends TestCase
{
    private const string FACTORY_SOURCE = __DIR__ . '/../src/Workflow/WorkflowDecisionCardFactory.php';

    /** The choice records this decision through the named public service method. */
    private const string SERVICE = 'service';

    /** The choice records nothing: it inspects state or leaves the task as it is. */
    private const string RECORDS_NOTHING = 'records_nothing';

    /** The choice runs another owner's command as written (the gate the owner reported, or an agent-kanban card mutation). */
    private const string OTHER_OWNER = 'other_owner';

    /**
     * The decision can be recorded only through the CLI today. Each entry is a known
     * gap, not an exemption for new choices: give it a service method and move it to
     * self::SERVICE.
     */
    private const string CLI_ONLY_GAP = 'cli_only_gap';

    /** @var array<string, array{0: string, 1?: string}> */
    private const array CHOICES = [
        // contract_approval
        'approve' => [self::SERVICE, 'approveContract'],
        'request_changes' => [self::SERVICE, 'requestContractChanges'],
        'reject' => [self::SERVICE, 'rejectContract'],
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
        'resolve' => [self::SERVICE, 'resolveAttention'],
        // risk_acceptance
        'accept_risk' => [self::CLI_ONLY_GAP],
        'fix_blocker' => [self::RECORDS_NOTHING],
        // contract_rejection
        'replan' => [self::CLI_ONLY_GAP],
        'keep_blocked' => [self::RECORDS_NOTHING],
        'retire' => [self::SERVICE, 'retireRejectedContract'],
        // contract_supersession
        'supersede' => [self::CLI_ONLY_GAP],
        'stop' => [self::RECORDS_NOTHING],
        // human_authority for earlier work completed without governance evidence
        'keep_completed' => [self::OTHER_OWNER],
        'reopen' => [self::OTHER_OWNER],
        // human_authority without a typed subject, and a gate behind review/Learning cards
        'perform_action' => [self::OTHER_OWNER],
        'gate_action' => [self::OTHER_OWNER],
    ];

    /** The Learning dispositions the card projects from its subject instead of from a literal id. */
    private const array LEARNING_DISPOSITIONS = ['no_durable_learning', 'findings_recorded', 'follow_up_required'];

    public function testEveryChoiceTheFactoryCanProjectIsClassified(): void
    {
        $projectable = array_values(array_unique([...$this->literalChoiceIds(), ...$this->learningChoiceIds()]));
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
            self::assertContains($classification[0], [self::SERVICE, self::RECORDS_NOTHING, self::OTHER_OWNER, self::CLI_ONLY_GAP], $id);
            if ($classification[0] !== self::SERVICE) {
                self::assertArrayNotHasKey(1, $classification, $id . ' names a method but is not classified as service-backed.');

                continue;
            }

            $method = $classification[1];
            self::assertTrue(method_exists(WorkflowHumanDecisionService::class, $method), $id . ': WorkflowHumanDecisionService::' . $method . '() does not exist.');
            self::assertTrue((new ReflectionMethod(WorkflowHumanDecisionService::class, $method))->isPublic(), $id . ': WorkflowHumanDecisionService::' . $method . '() is not public.');
        }
    }

    public function testOnlyTheLearningDispositionChoiceTakesItsIdFromTheSubject(): void
    {
        self::assertSame(
            1,
            $this->dynamicChoiceIdCount(),
            'A new choice() call takes its id from a variable; enumerate its ids in this test so they are classified too.',
        );
    }

    /**
     * The literal first argument of every `$this->choice(...)` call in the factory.
     *
     * @return list<string>
     */
    private function literalChoiceIds(): array
    {
        $ids = [];
        foreach ($this->choiceIdTokens() as $token) {
            if (is_array($token) && $token[0] === T_CONSTANT_ENCAPSED_STRING) {
                $ids[] = substr($token[1], 1, -1);
            }
        }

        return $ids;
    }

    private function dynamicChoiceIdCount(): int
    {
        return count(array_filter(
            $this->choiceIdTokens(),
            static fn (array|string $token): bool => !is_array($token) || $token[0] !== T_CONSTANT_ENCAPSED_STRING,
        ));
    }

    /**
     * The first argument token of every `$this->choice(` call.
     *
     * @return list<array{0: int, 1: string, 2: int}|string>
     */
    private function choiceIdTokens(): array
    {
        $source = file_get_contents(self::FACTORY_SOURCE);
        self::assertIsString($source);
        $tokens = array_values(array_filter(
            token_get_all($source),
            static fn (array|string $token): bool => !is_array($token) || !in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true),
        ));

        $first = [];
        $count = count($tokens);
        for ($i = 3; $i < $count - 2; ++$i) {
            $token = $tokens[$i];
            if (
                is_array($token) && $token[0] === T_STRING && $token[1] === 'choice'
                && is_array($tokens[$i - 1]) && $tokens[$i - 1][0] === T_OBJECT_OPERATOR
                && is_array($tokens[$i - 2]) && $tokens[$i - 2][0] === T_VARIABLE && $tokens[$i - 2][1] === '$this'
                && $tokens[$i + 1] === '('
            ) {
                $first[] = $tokens[$i + 2];
            }
        }
        self::assertNotSame([], $first, 'The factory no longer builds choices through $this->choice(); update this test.');

        return $first;
    }

    /** @return list<string> */
    private function learningChoiceIds(): array
    {
        $card = WorkflowDecisionCardFactory::forRoot(sys_get_temp_dir())->forDecision(
            'learning_disposition',
            'DEMO-1',
            '',
            ['allowed_dispositions' => self::LEARNING_DISPOSITIONS, 'review_observations' => []],
        )->toArray();
        $ids = array_column($card['choices'], 'id');
        self::assertSame(self::LEARNING_DISPOSITIONS, $ids);

        return $ids;
    }
}
