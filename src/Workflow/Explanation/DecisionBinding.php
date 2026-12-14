<?php

declare(strict_types=1);

namespace voku\AgentLoop\Workflow\Explanation;

use voku\AgentLoop\Run\RunManifestProjector;
use voku\AgentLoop\Workflow\WorkflowHumanDecisionProjector;

/**
 * Ties an explanation to the decision that is pending right now.
 *
 * The pending decision comes only from WorkflowHumanDecisionProjector (the
 * same projection enter/finish attach as human_decision); nothing here
 * decides what is pending or which actions exist. The subject digest covers
 * type, task, action and subject - not the localized card - so a language
 * change does not make an explanation stale, while any change to what is
 * being decided does.
 */
final readonly class DecisionBinding
{
    public const string CURRENT = 'current';
    public const string STALE = 'stale';
    public const string UNBOUND = 'unbound';

    /**
     * @param array{task_id: string, type: string, subject_digest: string}|null $declared
     * @param array<string, mixed>|null $pending the projector's human_decision, if one is pending
     */
    private function __construct(
        public string $status,
        public string $cause,
        public string $reason,
        public ?array $declared,
        public ?array $pending,
    ) {
    }

    /** @return array<string, mixed>|null the projector's current human_decision for the task */
    public static function pendingDecision(string $rootPath, string $taskId): ?array
    {
        $manifest = (new RunManifestProjector($rootPath))->project($taskId);

        return (new WorkflowHumanDecisionProjector($rootPath))->projectManifest($manifest);
    }

    /** @param array<string, mixed> $decision a projected human_decision */
    public static function subjectDigest(array $decision): string
    {
        $identity = [
            'task_id' => $decision['task_id'] ?? null,
            'type' => $decision['type'] ?? null,
            'action' => $decision['action'] ?? null,
            'subject' => $decision['subject'] ?? null,
        ];

        return 'sha256:' . hash('sha256', json_encode(self::canonical($identity), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }

    /**
     * @param array{task_id: string, type: string, subject_digest: string}|null $declared
     * @param array<string, mixed>|null $pending
     */
    public static function resolve(?array $declared, ?array $pending): self
    {
        if ($declared === null) {
            return new self(
                self::UNBOUND,
                $pending === null ? 'none_declared_none_pending' : 'none_declared',
                $pending === null
                    ? 'The explanation names no decision, and no decision is pending.'
                    : 'The explanation names no decision, so it is not tied to the decision that is pending.',
                null,
                $pending,
            );
        }
        if ($pending === null) {
            return new self(self::STALE, 'no_longer_pending', 'The decision this explanation was written for is no longer pending.', $declared, null);
        }
        if ($declared['type'] !== ($pending['type'] ?? null)) {
            $type = $pending['type'] ?? null;

            return new self(self::STALE, 'different_type', 'The pending decision is a different kind of decision ("' . (is_string($type) ? $type : '') . '", not "' . $declared['type'] . '").', $declared, $pending);
        }
        if (!hash_equals(self::subjectDigest($pending), $declared['subject_digest'])) {
            return new self(self::STALE, 'subject_changed', 'The pending decision changed since this explanation was written (its subject digest differs).', $declared, $pending);
        }

        return new self(self::CURRENT, 'matches', 'The explanation was written for the decision that is pending now.', $declared, $pending);
    }

    /** Pin only the generated Contract commands. The decision identity stays unchanged. */
    public function withReference(?string $digest): self
    {
        $pending = $this->pending;
        if ($digest === null || preg_match('/\Asha256:[a-f0-9]{64}\z/', $digest) !== 1 || !$this->isCurrent() || ($pending['type'] ?? null) !== 'contract_approval'
            || !is_array($pending['card'] ?? null) || !is_array($pending['card']['choices'] ?? null)) {
            return $this;
        }
        foreach ($pending['card']['choices'] as $index => $choice) {
            if (is_array($choice) && is_string($choice['command'] ?? null)
                && preg_match('/^agent-loop workflow (approve|reject|request-changes) /', $choice['command']) === 1) {
                $pending['card']['choices'][$index]['command'] .= ' --explanation ' . $digest;
            }
        }

        return new self($this->status, $this->cause, $this->reason, $this->declared, $pending);
    }

    public function isCurrent(): bool
    {
        return $this->status === self::CURRENT;
    }

    /** Read access to the pending decision, if one is pending. */
    public function pendingView(): ?ExplanationBlock
    {
        return $this->pending === null ? null : new ExplanationBlock($this->pending);
    }

    /** Read access to the pending decision's card, when the projector built one. */
    public function cardView(): ?ExplanationBlock
    {
        $card = $this->pending['card'] ?? null;

        return is_array($card) ? new ExplanationBlock($card) : null;
    }

    public function pendingSubjectDigest(): ?string
    {
        return $this->pending === null ? null : self::subjectDigest($this->pending);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'status' => $this->status,
            'cause' => $this->cause,
            'reason' => $this->reason,
            'usable_for_decision' => $this->isCurrent(),
            'declared' => $this->declared,
            'pending' => $this->pending === null ? null : [
                'type' => $this->pending['type'] ?? null,
                'task_id' => $this->pending['task_id'] ?? null,
                'action' => $this->pending['action'] ?? null,
                'subject_digest' => self::subjectDigest($this->pending),
            ],
        ];
    }

    /**
     * @param array<array-key, mixed>|string|int|float|bool|null $value decoded JSON
     * @return array<array-key, mixed>|string|int|float|bool|null
     */
    private static function canonical(array|string|int|float|bool|null $value): array|string|int|float|bool|null
    {
        if (!is_array($value)) {
            return $value;
        }
        if (!array_is_list($value)) {
            ksort($value);
        }

        return array_map(self::canonical(...), $value);
    }
}
