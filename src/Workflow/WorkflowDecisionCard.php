<?php

declare(strict_types=1);

namespace voku\AgentLoop\Workflow;

/**
 * Typed decision card for one decision_required gate. Every field is read from
 * owner state; facts the owner does not hold are listed under unknown instead of
 * being guessed. Presentation only: it never records or implies a decision.
 */
final readonly class WorkflowDecisionCard
{
    /**
     * @param array<string, mixed> $subject
     * @param array{kind: string, summary: string, changes: list<string>, restated?: list<int>, previous_revision?: int} $whyNow
     *        a Contract approval of a revision after the first also names the revision `changes` compares with
     *        (previous_revision) and the indexes of the `changes` whose full text the card states elsewhere (restated)
     * @param list<string> $mayChange
     * @param list<string> $outOfScope
     * @param array{validation: array{state: string, detail: string|null, planned: list<string>}, review: array{state: string, detail: string|null}} $proof
     * @param list<array{id: string, label: string, effect: string, command: string|null}> $choices
     * @param list<string> $unknown
     * @param list<string> $standingUnknown the entries of $unknown that are not about this decision: what every
     *        Contract approval states and the translation notice. WorkflowDecisionBrief does not repeat them one by
     *        one; toArray() lists $unknown whole.
     * @param array{
     *     state: 'proposed',
     *     behavior_anchors: list<string>,
     *     acceptance_criteria: list<string>,
     *     previous_contract_declaration?: array{revision: int, recorded_as_approved: bool, behavior_anchors: list<string>, acceptance_criteria: list<string>},
     *     criteria_unchanged_since_previous_revision?: bool,
     *     owner_note_review?: array{state: 'host_must_assess', conflict_detection: 'not_performed', guidance: string}
     * }|null $proposedOutcomes
     */
    public function __construct(
        public string $type,
        public string $language,
        public string $requestedLanguage,
        public string $title,
        public string $authorizes,
        public array $subject,
        public array $whyNow,
        public array $mayChange,
        public array $outOfScope,
        public array $proof,
        public array $choices,
        public array $unknown,
        public ?array $proposedOutcomes = null,
        // Decision-first owner facts (#1185): the decision in one line, the Contract goal when the owner
        // holds one, and what waits on the answer. Never a recommendation, benefit or cost estimate.
        public ?string $question = null,
        public ?string $goal = null,
        public ?string $blocked = null,
        public array $standingUnknown = [],
    ) {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'schema_version' => '1.0',
            'type' => $this->type,
            // The language the text is written in; requested_language is what the session or project asked for.
            'language' => $this->language,
            'requested_language' => $this->requestedLanguage,
            'title' => $this->title,
            'question' => $this->question,
            'goal' => $this->goal,
            'blocked' => $this->blocked,
            'subject' => $this->subject,
            'why_now' => $this->whyNow,
            'may_change' => $this->mayChange,
            'out_of_scope' => $this->outOfScope,
            'proof' => $this->proof,
            'authorizes' => $this->authorizes,
            'choices' => $this->choices,
            'unknown' => $this->unknown,
        ] + ($this->proposedOutcomes === null ? [] : ['proposed_outcomes' => $this->proposedOutcomes]);
    }
}
