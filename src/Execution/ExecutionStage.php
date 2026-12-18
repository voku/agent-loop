<?php

declare(strict_types=1);

namespace voku\AgentLoop\Execution;

use InvalidArgumentException;

final readonly class ExecutionStage
{
    /**
     * @param list<non-empty-string> $requires
     * @param array<string, non-empty-string|null> $transitions outcome value => next stage id, null when terminal
     * @param bool $reviewRound whether this review belongs to the plan's review round: its stages each take one verdict
     *                          on the validated candidate, in any order, and the Run moves on only when all have one
     */
    public function __construct(
        public string $id,
        public ExecutionStageKind $kind,
        public ?string $roleId,
        public bool $mayMutate,
        public array $requires,
        public array $transitions,
        public ExecutionContextPolicy $contextPolicy = ExecutionContextPolicy::REUSE_ALLOWED,
        public bool $reviewRound = false,
    ) {
        if (preg_match('/^[a-z][a-z0-9-]*$/', $this->id) !== 1) {
            throw new InvalidArgumentException('Execution stage id must match [a-z][a-z0-9-]*.');
        }
        if ($this->kind === ExecutionStageKind::AGENT && ($this->roleId === null || trim($this->roleId) === '')) {
            throw new InvalidArgumentException('Agent execution stages require a role id.');
        }
        if ($this->kind === ExecutionStageKind::DETERMINISTIC && $this->roleId !== null) {
            throw new InvalidArgumentException('Deterministic execution stages must not declare an agent role.');
        }
        if ($this->reviewRound && ($this->kind !== ExecutionStageKind::AGENT || $this->mayMutate)) {
            throw new InvalidArgumentException('Only a read-only agent stage can belong to a review round.');
        }
        foreach ($this->requires as $requiredStage) {
            if (preg_match('/^[a-z][a-z0-9-]*$/', $requiredStage) !== 1) {
                throw new InvalidArgumentException('Execution stage dependencies must be valid stage ids.');
            }
        }
        foreach ($this->transitions as $outcome => $nextStage) {
            if (StageOutcome::tryFrom($outcome) === null) {
                throw new InvalidArgumentException('Unsupported execution stage outcome: ' . $outcome);
            }
            if ($nextStage !== null && preg_match('/^[a-z][a-z0-9-]*$/', $nextStage) !== 1) {
                throw new InvalidArgumentException('Execution stage transition target must be a valid stage id or null.');
            }
        }
    }

    /** The mutation route a human-resolved review or validation cap resumes; null when this stage has none. */
    public function repairRoute(): ?string
    {
        return $this->transitions[StageOutcome::CHANGES_REQUIRED->value]
            ?? ($this->kind === ExecutionStageKind::DETERMINISTIC ? ($this->transitions[StageOutcome::FAILED->value] ?? null) : null);
    }

    /**
     * @return array{
     *     id: string,
     *     kind: string,
     *     role: string|null,
     *     may_mutate: bool,
     *     requires: list<non-empty-string>,
     *     transitions: array<string, non-empty-string|null>,
     *     context_policy?: string,
     *     review_round?: true
     * }
     */
    public function toArray(): array
    {
        $payload = [
            'id' => $this->id,
            'kind' => $this->kind->value,
            'role' => $this->roleId,
            'may_mutate' => $this->mayMutate,
            'requires' => $this->requires,
            'transitions' => $this->transitions,
        ];

        if ($this->contextPolicy !== ExecutionContextPolicy::REUSE_ALLOWED) {
            $payload['context_policy'] = $this->contextPolicy->value;
        }
        if ($this->reviewRound) {
            // Written only for a round stage, so every other plan keeps its bytes and digest.
            $payload['review_round'] = true;
        }

        return $payload;
    }

    public function next(StageOutcome $outcome): ?string
    {
        if (!array_key_exists($outcome->value, $this->transitions)) {
            throw new InvalidArgumentException(sprintf(
                'Outcome %s is not legal for execution stage %s.',
                $outcome->value,
                $this->id,
            ));
        }

        return $this->transitions[$outcome->value];
    }
}
