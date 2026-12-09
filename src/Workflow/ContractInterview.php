<?php

declare(strict_types=1);

namespace voku\AgentLoop\Workflow;

use RuntimeException;

/**
 * The developer interview round of one task's Contract (`workflow interview`).
 *
 * One record per task, across Contract revisions: each question names the revision it was asked on, each answer
 * or waiver the revision it was given on, so a re-planned revision that turns answers into acceptance criteria
 * keeps the interview that led to them. It is complete when the agent asked at least one question and every
 * question is answered or waived, or when a named human waived the whole round. Questions the developer asks the
 * agent ride in the same record; while one is open the agent still owes a response ({@see self::openDeveloperQuestions()}).
 */
final readonly class ContractInterview
{
    public const string SCHEMA_VERSION = '1.0';
    public const string KIND = 'contract_interview';
    public const int MAX_QUESTIONS = 40;

    /**
     * @param list<ContractInterviewQuestion> $questions
     * @param array{reason: string, by: string, at: string, on_revision: int, recorded_by: ?string}|null $roundWaiver
     */
    public function __construct(
        public string $taskId,
        public array $questions,
        public ?array $roundWaiver,
        public string $path,
    ) {
    }

    public function isComplete(): bool
    {
        if ($this->roundWaiver !== null) {
            return true;
        }

        return $this->agentQuestions() !== [] && $this->openQuestions() === [];
    }

    /** @return list<ContractInterviewQuestion> the questions the agent asked; the developer's own do not count for the round */
    public function agentQuestions(): array
    {
        return array_values(array_filter($this->questions, static fn (ContractInterviewQuestion $question): bool => !$question->isAskedByDeveloper()));
    }

    /** @return list<ContractInterviewQuestion> */
    public function openQuestions(): array
    {
        return array_values(array_filter($this->questions, static fn (ContractInterviewQuestion $question): bool => $question->isOpen()));
    }

    /** @return list<ContractInterviewQuestion> open questions the agent asked, which a named human answers */
    public function openAgentQuestions(): array
    {
        return array_values(array_filter($this->openQuestions(), static fn (ContractInterviewQuestion $question): bool => !$question->isAskedByDeveloper()));
    }

    /** @return list<ContractInterviewQuestion> open questions the developer asked, which the agent responds to */
    public function openDeveloperQuestions(): array
    {
        return array_values(array_filter($this->openQuestions(), static fn (ContractInterviewQuestion $question): bool => $question->isAskedByDeveloper()));
    }

    public function question(string $id): ?ContractInterviewQuestion
    {
        foreach ($this->questions as $question) {
            if ($question->id === $id) {
                return $question;
            }
        }

        return null;
    }

    public function nextQuestionId(): string
    {
        return 'q' . (count($this->questions) + 1);
    }

    /** @param list<ContractInterviewQuestion> $questions */
    public function withQuestions(array $questions): self
    {
        return new self($this->taskId, $questions, $this->roundWaiver, $this->path);
    }

    /** @param array{reason: string, by: string, at: string, on_revision: int, recorded_by: ?string} $waiver */
    public function withRoundWaiver(array $waiver): self
    {
        return new self($this->taskId, $this->questions, $waiver, $this->path);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'schema_version' => self::SCHEMA_VERSION,
            'kind' => self::KIND,
            'task_id' => $this->taskId,
            'questions' => array_map(static fn (ContractInterviewQuestion $question): array => $question->toArray(), $this->questions),
            'round_waiver' => $this->roundWaiver === null ? null : [
                'reason' => $this->roundWaiver['reason'],
                'by' => $this->roundWaiver['by'],
                'at' => $this->roundWaiver['at'],
                'on_revision' => $this->roundWaiver['on_revision'],
            ] + WorkflowActorAttribution::recorderFields($this->roundWaiver['recorded_by']),
        ];
    }

    /** @param array<array-key, mixed> $data */
    public static function fromArray(array $data, string $path, string $expectedTaskId): self
    {
        if (($data['schema_version'] ?? null) !== self::SCHEMA_VERSION || ($data['kind'] ?? null) !== self::KIND) {
            throw new RuntimeException('Unsupported interview schema in ' . $path . '.');
        }
        if (($data['task_id'] ?? null) !== $expectedTaskId) {
            throw new RuntimeException('Interview record in ' . $path . ' belongs to another task.');
        }
        $rawQuestions = $data['questions'] ?? null;
        if (!is_array($rawQuestions) || !array_is_list($rawQuestions) || count($rawQuestions) > self::MAX_QUESTIONS) {
            throw new RuntimeException('Invalid interview questions in ' . $path . '.');
        }
        $questions = [];
        foreach ($rawQuestions as $index => $raw) {
            if (!is_array($raw)) {
                throw new RuntimeException('Invalid interview question in ' . $path . '.');
            }
            $question = ContractInterviewQuestion::fromArray($raw, $path);
            // Ids are assigned in order (q1, q2, ...); anything else was not written by this store.
            if ($question->id !== 'q' . ($index + 1)) {
                throw new RuntimeException('Interview question ids are out of order in ' . $path . '.');
            }
            $questions[] = $question;
        }

        return new self($expectedTaskId, $questions, self::roundWaiver($data['round_waiver'] ?? null, $path), $path);
    }

    /** @return array{reason: string, by: string, at: string, on_revision: int, recorded_by: ?string}|null */
    private static function roundWaiver(mixed $data, string $path): ?array
    {
        if ($data === null) {
            return null;
        }
        if (
            !is_array($data)
            || !is_string($data['reason'] ?? null)
            || !is_string($data['by'] ?? null)
            || !is_string($data['at'] ?? null)
            || !is_int($data['on_revision'] ?? null)
        ) {
            throw new RuntimeException('Invalid interview round waiver in ' . $path . '.');
        }

        return [
            'reason' => $data['reason'],
            'by' => $data['by'],
            'at' => $data['at'],
            'on_revision' => $data['on_revision'],
            'recorded_by' => WorkflowActorAttribution::recorderFromRecord($data, $path),
        ];
    }
}
