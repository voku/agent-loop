<?php

declare(strict_types=1);

namespace voku\AgentLoop\Workflow\Explanation;

use RuntimeException;
use voku\AgentLoop\Presentation\MessageCatalog;

/** Reuse the explanation schema and its renderers without authoring advice or copying executable choices. */
final class DecisionCardSnapshot
{
    /** @param array<string, mixed>|null $pending */
    public static function document(string $taskId, ?array $pending): string
    {
        $binding = DecisionBinding::resolve(null, $pending);
        $card = $binding->cardView();
        if ($pending === null || $card === null) {
            throw new RuntimeException('No pending decision card for ' . $taskId . '.');
        }

        $catalog = MessageCatalog::forLanguage($card->text('language'));
        $why = new ExplanationBlock(is_array($pending['card']['why_now'] ?? null) ? $pending['card']['why_now'] : []);
        $proof = $pending['card']['proof'] ?? [];
        $validation = new ExplanationBlock(is_array($proof['validation'] ?? null) ? $proof['validation'] : []);
        $review = new ExplanationBlock(is_array($proof['review'] ?? null) ? $proof['review'] : []);
        $blocks = [[
            'kind' => 'table',
            'title' => $catalog->text('Evidence status'),
            'columns' => [$catalog->text('Check'), 'Status'],
            'rows' => [
                [$catalog->text('Validation'), $validation->optional('state') ?? 'unknown'],
                ['Review', $review->optional('state') ?? 'unknown'],
            ],
        ]];
        foreach ([
            [$catalog->text('Goal'), [$card->text('goal')]],
            [$catalog->text('Why now'), [$why->text('summary')]],
            [$catalog->text('Changes'), $why->strings('changes')],
            ['Scope', $card->strings('may_change')],
            [$catalog->text('Excluded'), $card->strings('out_of_scope')],
            [$catalog->text('Planned checks'), $validation->strings('planned')],
            [$catalog->text('Unknowns', 'card snapshot'), $card->strings('unknown')],
        ] as [$title, $items]) {
            $body = implode("\n", $items);
            if (trim($body) !== '') {
                $blocks[] = ['kind' => 'text', 'title' => $title, 'body' => $body];
            }
        }

        return json_encode([
            'schema' => DecisionExplanation::SCHEMA,
            'language' => $card->text('language'),
            'title' => $catalog->text('Automatic card snapshot'),
            'summary' => $card->optional('question'),
            'decision' => ['task_id' => $taskId, 'type' => $pending['type'], 'subject_digest' => DecisionBinding::subjectDigest($pending)],
            'blocks' => $blocks,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
