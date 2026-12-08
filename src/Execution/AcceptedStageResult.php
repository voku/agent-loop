<?php

declare(strict_types=1);

namespace voku\AgentLoop\Execution;

use InvalidArgumentException;

final readonly class AcceptedStageResult
{
    /**
     * @param ?string $failureSignature for a failed candidate validation, the declared command it stopped at, as
     *     read once when the result was accepted (#1586): '' for a run that could not complete, null when the
     *     evidence could not be read then. Later damage to that evidence cannot change it.
     * @param bool $failureSignatureRecorded whether the signature was recorded at acceptance; false for every other
     *     result and for history written before #1586, whose signature is unknown
     */
    public function __construct(
        public StageResult $result,
        public ?HandoffEnvelope $handoff,
        public string $acceptedAt,
        public ?string $failureSignature = null,
        public bool $failureSignatureRecorded = false,
    ) {
        if ($failureSignature !== null && !$failureSignatureRecorded) {
            throw new InvalidArgumentException('A failure signature can only be given when it is recorded.');
        }
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        $data = [
            'result' => $this->result->toArray(),
            'handoff' => $this->handoff?->toArray(),
            'accepted_at' => $this->acceptedAt,
        ];
        if ($this->failureSignatureRecorded) {
            // null records that the evidence could not be read at acceptance; an absent key means none was recorded.
            $data['failure_signature'] = $this->failureSignature;
        }

        return $data;
    }
}
