<?php

declare(strict_types=1);

namespace voku\AgentLoop\Workflow;

use RuntimeException;

/**
 * One question of the developer interview round (`workflow interview`); the round runs both ways.
 *
 * An agent question ({@see self::ROLE_AGENT}) names the evidence it rests on; a named human answers it or waives it
 * with a reason. That answer is a human decision about business rules the code does not state: it is bound to the
 * Contract, never proof that the implementation follows it.
 *
 * A developer question ({@see self::ROLE_DEVELOPER}) is asked by a named human; the agent responds and names the
 * evidence its response rests on, or `unknown` when nothing it read settles it. That response is evidence, not
 * authority. The developer may withdraw their question by waiving it.
 */
final readonly class ContractInterviewQuestion
{
    public const int MAX_TEXT_BYTES = 1000;
    public const int MAX_ANSWER_BYTES = 4000;
    public const int MAX_EVIDENCE = 8;
    public const string ROLE_AGENT = 'agent';
    public const string ROLE_DEVELOPER = 'developer';

    /**
     * @param list<string> $evidence       references into the evidence pack (`MEMORY.md:12`, `gap:no_acceptance_criteria`,
     *                                     a scope path): what made the agent ask, not proof of an answer; empty for a
     *                                     developer question
     * @param list<string> $answerEvidence what the agent's response to a developer question rests on
     */
    public function __construct(
        public string $id,
        public string $question,
        public ?string $why,
        public array $evidence,
        public string $askedBy,
        public string $askedAt,
        public int $askedOnRevision,
        public ?string $answer = null,
        public ?string $answeredBy = null,
        public ?string $answeredAt = null,
        public ?int $answeredOnRevision = null,
        public ?string $waiverReason = null,
        public ?string $waivedBy = null,
        public ?string $waivedAt = null,
        public ?int $waivedOnRevision = null,
        public ?string $recordedBy = null,
        public string $askedByRole = self::ROLE_AGENT,
        public array $answerEvidence = [],
    ) {
    }

    public function isAskedByDeveloper(): bool
    {
        return $this->askedByRole === self::ROLE_DEVELOPER;
    }

    public function isAnswered(): bool
    {
        return $this->answer !== null;
    }

    public function isWaived(): bool
    {
        return $this->waiverReason !== null;
    }

    public function isOpen(): bool
    {
        return !$this->isAnswered() && !$this->isWaived();
    }

    public function withAnswer(string $answer, string $by, string $at, int $revision, ?string $recordedBy): self
    {
        return new self(
            $this->id,
            $this->question,
            $this->why,
            $this->evidence,
            $this->askedBy,
            $this->askedAt,
            $this->askedOnRevision,
            self::text($answer, 'answer', self::MAX_ANSWER_BYTES),
            $by,
            $at,
            $revision,
            recordedBy: $recordedBy,
            askedByRole: $this->askedByRole,
        );
    }

    /**
     * The agent's response to a developer question, with the evidence it rests on.
     *
     * @param list<string> $evidence
     */
    public function withAgentResponse(string $answer, array $evidence, string $by, string $at, int $revision): self
    {
        return new self(
            $this->id,
            $this->question,
            $this->why,
            $this->evidence,
            $this->askedBy,
            $this->askedAt,
            $this->askedOnRevision,
            self::text($answer, 'response', self::MAX_ANSWER_BYTES),
            $by,
            $at,
            $revision,
            askedByRole: $this->askedByRole,
            answerEvidence: self::references($evidence, 'Each agent response must name the evidence it rests on (a path:line, gap:<code> or scope path), or unknown when nothing read settles it.'),
        );
    }

    public function withWaiver(string $reason, string $by, string $at, int $revision, ?string $recordedBy): self
    {
        return new self(
            $this->id,
            $this->question,
            $this->why,
            $this->evidence,
            $this->askedBy,
            $this->askedAt,
            $this->askedOnRevision,
            waiverReason: self::text($reason, 'waiver reason', self::MAX_TEXT_BYTES),
            waivedBy: $by,
            waivedAt: $at,
            waivedOnRevision: $revision,
            recordedBy: $recordedBy,
            askedByRole: $this->askedByRole,
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'question' => $this->question,
            'why' => $this->why,
            'evidence' => $this->evidence,
            'asked_by' => $this->askedBy,
            'asked_by_role' => $this->askedByRole,
            'asked_at' => $this->askedAt,
            'asked_on_revision' => $this->askedOnRevision,
            'status' => $this->isAnswered() ? 'answered' : ($this->isWaived() ? 'waived' : 'open'),
            'answer' => $this->isAnswered() ? [
                'text' => $this->answer,
                'by' => $this->answeredBy,
                'at' => $this->answeredAt,
                'on_revision' => $this->answeredOnRevision,
            ] + ($this->isAskedByDeveloper() ? ['evidence' => $this->answerEvidence, 'authority' => 'none'] : [])
                + WorkflowActorAttribution::recorderFields($this->recordedBy) : null,
            'waiver' => $this->isWaived() ? [
                'reason' => $this->waiverReason,
                'by' => $this->waivedBy,
                'at' => $this->waivedAt,
                'on_revision' => $this->waivedOnRevision,
            ] + WorkflowActorAttribution::recorderFields($this->recordedBy) : null,
        ];
    }

    /** @param array<array-key, mixed> $data */
    public static function fromArray(array $data, string $path): self
    {
        $id = $data['id'] ?? null;
        $question = $data['question'] ?? null;
        $why = $data['why'] ?? null;
        $evidence = $data['evidence'] ?? null;
        $askedBy = $data['asked_by'] ?? null;
        $askedAt = $data['asked_at'] ?? null;
        $revision = $data['asked_on_revision'] ?? null;
        // Records written before the round ran both ways hold agent questions only.
        $role = $data['asked_by_role'] ?? self::ROLE_AGENT;
        if (
            !is_string($id) || preg_match('/\Aq[1-9][0-9]*\z/', $id) !== 1
            || !is_string($question) || !is_string($askedBy) || !is_string($askedAt)
            || !in_array($role, [self::ROLE_AGENT, self::ROLE_DEVELOPER], true)
            || ($why !== null && !is_string($why)) || ($role === self::ROLE_AGENT && $why === null)
            || !is_int($revision) || !self::isStringList($evidence)
        ) {
            throw new RuntimeException('Invalid interview question in ' . $path . '.');
        }
        /** @var list<string> $evidence */
        $answer = self::decision($data['answer'] ?? null, 'text', $path);
        $rawAnswer = $data['answer'] ?? null;
        $answerEvidence = is_array($rawAnswer) ? ($rawAnswer['evidence'] ?? []) : [];
        if (!self::isStringList($answerEvidence) || ($role === self::ROLE_DEVELOPER && $answer !== null && $answerEvidence === [])) {
            throw new RuntimeException('Invalid interview response evidence in ' . $path . '.');
        }
        /** @var list<string> $answerEvidence */
        $waiver = self::decision($data['waiver'] ?? null, 'reason', $path);
        if ($answer !== null && $waiver !== null) {
            throw new RuntimeException('Interview question ' . $id . ' is both answered and waived in ' . $path . '.');
        }
        $decision = $answer ?? $waiver;

        return new self(
            $id,
            $question,
            $why,
            $evidence,
            $askedBy,
            $askedAt,
            $revision,
            $answer['value'] ?? null,
            $answer['by'] ?? null,
            $answer['at'] ?? null,
            $answer['on_revision'] ?? null,
            $waiver['value'] ?? null,
            $waiver['by'] ?? null,
            $waiver['at'] ?? null,
            $waiver['on_revision'] ?? null,
            $decision['recorded_by'] ?? null,
            $role,
            $answerEvidence,
        );
    }

    /** @phpstan-assert-if-true list<string> $value */
    private static function isStringList(mixed $value): bool
    {
        return is_array($value) && array_is_list($value) && array_filter($value, static fn (mixed $ref): bool => !is_string($ref)) === [];
    }

    /**
     * Validate a question the agent asks; refuses empty, multi-line-control or oversized text and missing evidence.
     *
     * @param list<string> $evidence
     *
     * @return array{question: string, why: string, evidence: list<string>}
     */
    public static function asked(string $question, string $why, array $evidence): array
    {
        return [
            'question' => self::text($question, 'question', self::MAX_TEXT_BYTES),
            'why' => self::text($why, 'why', self::MAX_TEXT_BYTES),
            'evidence' => self::references($evidence, 'Each interview question must name the evidence it rests on (a path:line, gap:<code> or scope path).'),
        ];
    }

    /**
     * @param list<string> $evidence
     *
     * @return list<string>
     */
    private static function references(array $evidence, string $missing): array
    {
        $refs = [];
        foreach ($evidence as $ref) {
            $ref = trim($ref);
            if ($ref === '' || preg_match('/[\x00-\x1F\x7F]/', $ref) === 1 || strlen($ref) > 300) {
                throw new RuntimeException('Each interview evidence reference must be a non-empty one-line text of at most 300 bytes.');
            }
            $refs[] = $ref;
        }
        $refs = array_values(array_unique($refs));
        if ($refs === []) {
            throw new RuntimeException($missing);
        }
        if (count($refs) > self::MAX_EVIDENCE) {
            throw new RuntimeException(sprintf('An interview question or response names at most %d evidence references.', self::MAX_EVIDENCE));
        }

        return $refs;
    }

    public static function text(string $value, string $label, int $maxBytes): string
    {
        $value = trim($value);
        if ($value === '') {
            throw new RuntimeException('The interview ' . $label . ' must not be empty.');
        }
        if (preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $value) === 1) {
            throw new RuntimeException('The interview ' . $label . ' must not contain control characters.');
        }
        if (strlen($value) > $maxBytes) {
            throw new RuntimeException(sprintf('The interview %s must be at most %d bytes.', $label, $maxBytes));
        }

        return $value;
    }

    /**
     * @return array{value: string, by: string, at: string, on_revision: int, recorded_by: ?string}|null
     */
    private static function decision(mixed $data, string $valueKey, string $path): ?array
    {
        if ($data === null) {
            return null;
        }
        if (
            !is_array($data)
            || !is_string($data[$valueKey] ?? null)
            || !is_string($data['by'] ?? null)
            || !is_string($data['at'] ?? null)
            || !is_int($data['on_revision'] ?? null)
        ) {
            throw new RuntimeException('Invalid interview answer or waiver in ' . $path . '.');
        }

        return [
            'value' => $data[$valueKey],
            'by' => $data['by'],
            'at' => $data['at'],
            'on_revision' => $data['on_revision'],
            'recorded_by' => WorkflowActorAttribution::recorderFromRecord($data, $path),
        ];
    }
}
