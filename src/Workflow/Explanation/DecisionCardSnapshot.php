<?php

declare(strict_types=1);

namespace voku\AgentLoop\Workflow\Explanation;

use RuntimeException;
use voku\AgentLoop\Presentation\MessageCatalog;
use voku\AgentLoop\ProjectLayout;
use voku\AgentLoop\Workflow\WorkflowDecisionCardFactory;
use voku\AgentLoop\Workflow\WorkflowTextRows;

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
        $whyNow = is_array($pending['card']['why_now'] ?? null) ? $pending['card']['why_now'] : [];
        $why = new ExplanationBlock($whyNow);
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
        $goal = [$catalog->text('Goal'), [$card->text('goal')]];
        $reason = [$catalog->text('Why now'), [$why->text('summary')]];
        $changes = $why->strings('changes');
        $scope = [['Scope', $card->strings('may_change')], [$catalog->text('Excluded'), $card->strings('out_of_scope')]];
        $checks = [$catalog->text('Planned checks'), $validation->strings('planned')];
        $unknowns = [$catalog->text('Unknowns', 'card snapshot'), $card->strings('unknown')];
        $previous = $whyNow['previous_revision'] ?? null;
        if ($pending['type'] === 'contract_approval' && is_int($previous)) {
            // A revision after the first (#1868): why it is asked again, the complete current Contract, and only then
            // what differs from the earlier revision. A difference the card marks as restated stands whole above it
            // and is cut to one row; an added scope path is not among them.
            foreach (is_array($whyNow['restated'] ?? null) ? $whyNow['restated'] : [] as $index) {
                if (is_int($index) && isset($changes[$index])) {
                    $changes[$index] = WorkflowTextRows::oneRow(WorkflowTextRows::clean($changes[$index]), WorkflowDecisionCardFactory::ADDED);
                }
            }
            $outcomes = new ExplanationBlock(is_array($pending['card']['proposed_outcomes'] ?? null) ? $pending['card']['proposed_outcomes'] : []);
            $criteria = [$catalog->text('Acceptance criteria'), $outcomes->strings('acceptance_criteria')];
            $subject = new ExplanationBlock($pending['subject']);
            if (($pending['subject']['project_config_changed'] ?? false) === true) {
                // As in the brief: approving accepts the file that decides who approves.
                $view = $subject->optional('project_config_view');
                array_push(
                    $reason[1],
                    sprintf($catalog->text('%s changed after the previous revision was approved. It decides who approves a Contract. Your approval accepts the file as it is now.'), ProjectLayout::CONFIG_RELATIVE),
                    ...($view === null ? [] : [sprintf($catalog->text('Show the change: %s'), $view)]),
                );
            }
            $sections = [$reason, $goal, ...$scope, $criteria, $checks, [sprintf($catalog->text('Changes since revision %d'), $previous), $changes], $unknowns];
        } else {
            $sections = [$goal, $reason, [$catalog->text('Changes'), $changes], ...$scope, $checks, $unknowns];
        }
        foreach ($sections as [$title, $items]) {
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
