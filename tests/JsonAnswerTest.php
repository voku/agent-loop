<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\TestCase;
use voku\AgentLoop\Workflow\JsonAnswer;

/** The default JSON says what the next step needs; `--details` only adds to it. */
final class JsonAnswerTest extends TestCase
{
    /** @return array<string, mixed> */
    private static function full(string $nextActionKind = 'command'): array
    {
        return [
            'schema_version' => '1.0',
            'command' => 'finish',
            'task_id' => 'ABC-1',
            'complete' => false,
            'next_action' => 'agent-loop finish ABC-1 --learning <no_durable_learning>',
            'next_action_kind' => $nextActionKind,
            'manifest' => [
                'run_id' => 'run:ABC-1:1',
                'state' => 'incomplete',
                'references' => [
                    'contract' => ['owner' => 'agent-loop', 'state' => 'approved', 'source' => ['path' => 'contract.json', 'sha256' => 'sha256:' . str_repeat('a', 64)]],
                    'session' => ['owner' => 'agent-session', 'state' => 'missing', 'reason' => 'The Session was pruned.'],
                    'verification' => [
                        'owner' => 'agent-loop',
                        'state' => 'blocked',
                        'gate' => 'learning_decision',
                        'reason' => 'missing durable Run learning conclusion',
                        'recall_outcome_draft' => null,
                        'validation_failed' => false,
                        'implementation_snapshot' => 'sha256:' . str_repeat('b', 64),
                        'learning_disposition' => ['review_observations' => ['The delay is a bare literal.']],
                    ],
                ],
                'disagreements' => [],
            ],
            'context' => ['schema_version' => '2.0', 'prompting' => ['language' => 'en'], 'lines' => ['Task: ABC-1'], 'omitted' => [], 'skipped' => ['recall: missing']],
        ];
    }

    public function testTheDefaultAnswerNamesOneStatePerOwnerAndWhatTheOpenGateAsksFor(): void
    {
        self::assertSame([
            'schema_version' => '1.0',
            'command' => 'finish',
            'task_id' => 'ABC-1',
            'run_id' => 'run:ABC-1:1',
            'state' => 'incomplete',
            'states' => ['contract' => 'approved', 'session' => 'missing', 'verification' => 'blocked'],
            'verification' => [
                'gate' => 'learning_decision',
                'reason' => 'missing durable Run learning conclusion',
                'learning_disposition' => ['review_observations' => ['The delay is a bare literal.']],
            ],
            'reasons' => ['session' => 'The Session was pruned.'],
            'complete' => false,
            'next_action' => 'agent-loop finish ABC-1 --learning <no_durable_learning>',
            'next_action_kind' => 'command',
            'context' => ['lines' => ['Task: ABC-1'], 'skipped' => ['recall: missing']],
        ], JsonAnswer::project(self::full(), ['ABC-1', '--format=json']));
    }

    public function testTheContextWaitsForAPendingDecisionAsInTextOutput(): void
    {
        self::assertArrayNotHasKey('context', JsonAnswer::project(self::full('decision_required'), []));
    }

    public function testDetailsAddsTheWholeManifestAndContextAndTakesNothingAway(): void
    {
        $full = self::full('decision_required');
        $detailed = JsonAnswer::project($full, ['--details']);

        self::assertSame($full, array_intersect_key($detailed, $full));
        self::assertSame([], array_diff_key(JsonAnswer::project($full, []), $detailed));
    }

    public function testTheDecisionStatesItsBriefOnceAndLeavesTheRestToDetails(): void
    {
        $brief = ['question' => 'Approve Contract ABC-1 revision 1?', 'markdown' => 'every entry', 'choices' => [['id' => 'approve']]];
        $decision = ['type' => 'contract_approval', 'card' => ['question' => '…'], 'brief' => [...$brief, 'width' => 92, 'lines' => ['every entry'], 'blocks' => [[['kind' => 'field']]], 'render' => ['format' => 'gfm']]];

        self::assertSame(
            ['human_decision' => ['type' => 'contract_approval', 'brief' => $brief]],
            JsonAnswer::project(['human_decision' => $decision], []),
        );
        $approval = $decision;
        $approval['brief']['human'] = ['lines' => ['for a person'], 'markdown' => 'for a person'];
        self::assertSame('for a person', JsonAnswer::project(['human_decision' => $approval], [])['human_decision']['brief']['markdown'], 'of the two texts of an approval the one that a person reads');
        self::assertSame(['human_decision' => $decision], JsonAnswer::project(['human_decision' => $decision], ['--details']));
        $withoutCard = ['human_decision' => ['card' => null, 'brief' => ['lines' => ['Decision: ABC-1: human decision required']]]];
        self::assertSame($withoutCard, JsonAnswer::project($withoutCard, []), 'a card that could not be built still says so');
    }

    public function testAnAnswerWithoutAManifestStaysAsItIs(): void
    {
        $error = ['schema_version' => '1.0', 'command' => 'enter', 'task_id' => null, 'status' => 'error'];

        self::assertSame($error, JsonAnswer::project($error, []));
        self::assertSame('{"schema_version":"1.0","command":"enter","task_id":null,"status":"error"}' . "\n", JsonAnswer::encode($error, []));
    }
}
