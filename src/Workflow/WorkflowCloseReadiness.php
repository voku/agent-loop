<?php

declare(strict_types=1);

namespace voku\AgentLoop\Workflow;

use InvalidArgumentException;

/**
 * Read-only result of evaluating whether an ordinary `workflow close --status done`
 * can succeed against the current implementation and evidence boundary.
 *
 * Non-waivable failures are integrity/Contract failures that `--accept-risk` must
 * never bypass. Gate failures may be accepted explicitly during the mutating close
 * transition, but they still mean the ordinary close action is not ready now.
 */
final readonly class WorkflowCloseReadiness
{
    /**
     * @param list<array{gate: string, detail: string}> $nonWaivableFailures
     * @param list<array{gate: string, detail: string}> $gateFailures
     * @param list<array{command: string, status: string, exit_code: int|null, executed_at: string|null, recorded_by: string|null, duration_ms: int|null}> $validationObligations
     * @param list<string> $passedMessages
     * @param int|null $staleLearningBindingPosition index in $nonWaivableFailures of the integrity entry that reports a Learning decision bound to an older evidence boundary, if any
     */
    public function __construct(
        public ?PostExecutionEvidenceBoundary $boundary,
        public array $nonWaivableFailures,
        public array $gateFailures,
        public array $validationObligations,
        public array $passedMessages,
        public ?int $staleLearningBindingPosition = null,
    ) {
        if ($staleLearningBindingPosition !== null && !isset($nonWaivableFailures[$staleLearningBindingPosition])) {
            throw new InvalidArgumentException('The stale Learning binding position must name a non-waivable failure.');
        }
    }

    /**
     * The integrity entry that reports a Learning decision bound to an older
     * evidence boundary, if any.
     *
     * @return array{gate: string, detail: string}|null
     */
    public function staleLearningBinding(): ?array
    {
        return $this->staleLearningBindingPosition === null ? null : $this->nonWaivableFailures[$this->staleLearningBindingPosition];
    }

    /**
     * Whether the first failure is the stale Learning binding: stale evidence
     * that a named actor clears by recording the Learning decision again.
     *
     * Decided by the entry's recorded position, so another integrity entry
     * with the same text can never be taken for it (#1340).
     */
    public function firstFailureIsStaleLearningBinding(): bool
    {
        return $this->staleLearningBindingPosition === 0;
    }

    public function isReady(): bool
    {
        return $this->nonWaivableFailures === [] && $this->gateFailures === [];
    }

    /** @return array{gate: string, detail: string}|null */
    public function firstFailure(): ?array
    {
        return $this->nonWaivableFailures[0] ?? $this->gateFailures[0] ?? null;
    }

    /**
     * Whether nothing but the review acknowledgement and the Learning conclusion is open, so one `finish` can take
     * both. Any other open gate comes between them and may change what they are bound to.
     */
    public function needsOnlyReviewAndLearning(): bool
    {
        return $this->nonWaivableFailures === [] && array_column($this->gateFailures, 'gate') === ['review', 'learning_decision'];
    }

    /**
     * Whether a declared obligation ran against the current implementation and
     * failed, as opposed to simply having no current evidence yet.
     *
     * The two need different next steps: failed evidence needs the
     * implementation changed, missing evidence only needs the obligation run.
     */
    public function hasFailedValidationEvidence(): bool
    {
        foreach ($this->validationObligations as $obligation) {
            if ($obligation['status'] === 'failed') {
                return true;
            }
        }

        return false;
    }

    public function firstUnsatisfiedValidationCommand(): ?string
    {
        foreach ($this->validationObligations as $obligation) {
            if ($obligation['status'] !== 'passed') {
                return $obligation['command'];
            }
        }

        return null;
    }
}
