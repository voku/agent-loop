<?php

declare(strict_types=1);

namespace voku\AgentLoop\Workflow;

use Closure;
use DateTimeImmutable;
use DateTimeInterface;
use JsonException;
use RuntimeException;
use voku\AgentLoop\ProjectLayout;
use voku\AgentLoop\Run\CanonicalJson;

/**
 * Persists the developer interview round of a task (`.agent-loop/contracts/<task>/interview.json`).
 *
 * Questions, answers and waivers are recorded only while the task's Contract is a candidate, under the Contract
 * mutation lock that approval takes too, so an approval never passes a question asked in between. Recording an
 * answer or a waiver names a human actor; like every actor label it is attribution, not authentication.
 *
 * The round runs both ways: {@see self::askAgent()} records a question the developer asks the agent and
 * {@see self::respond()} the agent's evidence-backed response to it.
 */
final readonly class ContractInterviewStore
{
    public const string WAIVE_ALL = 'all';
    public const int MAX_QUESTIONS_PER_ASK = 12;

    public function __construct(private string $rootPath)
    {
    }

    public function path(string $taskId): string
    {
        return (new ProjectLayout($this->rootPath))->contractInterviewPath((new WorkflowTaskId($taskId))->value);
    }

    public function find(string $taskId): ?ContractInterview
    {
        $path = $this->path($taskId);
        if (!is_file($path)) {
            return null;
        }
        $contents = file_get_contents($path);
        if (!is_string($contents)) {
            throw new RuntimeException('Unable to read interview record: ' . $path);
        }
        try {
            $interview = json_decode($contents, true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new RuntimeException('Invalid interview JSON in ' . $path . ': ' . $exception->getMessage(), 0, $exception);
        }
        if (!is_array($interview)) {
            throw new RuntimeException('Invalid interview record in ' . $path . '.');
        }

        return ContractInterview::fromArray($interview, $path, (new WorkflowTaskId($taskId))->value);
    }

    /**
     * Record the agent's evidence-grounded questions on the current candidate revision.
     *
     * @param list<array{question: string, why: string, evidence: list<string>}> $questions
     */
    public function ask(string $taskId, array $questions, string $askedBy): ContractInterview
    {
        $askedBy = WorkflowActorAttribution::normalize($askedBy, 'ask interview questions');
        if ($questions === []) {
            // No filler questions: when the evidence settles every rule, the round ends by a human's waiver, not by the agent.
            throw new RuntimeException(sprintf(
                'Record at least one interview question. If the evidence settles every business rule %s depends on, record none: a named human decides whether to waive the round with agent-loop workflow interview %s --waive all --reason <reason> --by <named-actor>.',
                $taskId,
                $taskId,
            ));
        }
        if (count($questions) > self::MAX_QUESTIONS_PER_ASK) {
            throw new RuntimeException(sprintf('Record at most %d interview questions at once.', self::MAX_QUESTIONS_PER_ASK));
        }
        $validated = array_map(
            static fn (array $question): array => ContractInterviewQuestion::asked($question['question'], $question['why'], $question['evidence']),
            $questions,
        );

        return $this->mutate($taskId, function (ContractInterview $interview, TaskContract $contract) use ($validated, $askedBy): ContractInterview {
            if ($interview->roundWaiver !== null) {
                throw new RuntimeException(sprintf('%s waived the interview round of %s; no further question is recorded.', $interview->roundWaiver['by'], $interview->taskId));
            }
            if (count($interview->questions) + count($validated) > ContractInterview::MAX_QUESTIONS) {
                throw new RuntimeException(sprintf('An interview round holds at most %d questions.', ContractInterview::MAX_QUESTIONS));
            }
            $now = self::now();
            $all = $interview->questions;
            foreach ($validated as $question) {
                $all[] = new ContractInterviewQuestion(
                    'q' . (count($all) + 1),
                    $question['question'],
                    $question['why'],
                    $question['evidence'],
                    $askedBy,
                    $now,
                    $contract->revision,
                );
            }

            return $interview->withQuestions($all);
        });
    }

    /**
     * Record a question a named developer asks the agent; approval waits for the agent's response or the
     * developer's withdrawal (a waiver), whatever the project's interview policy.
     */
    public function askAgent(string $taskId, string $question, ?string $why, string $askedBy): ContractInterview
    {
        $askedBy = WorkflowActorAttribution::normalize($askedBy, 'ask the agent an interview question');
        $question = ContractInterviewQuestion::text($question, 'question', ContractInterviewQuestion::MAX_TEXT_BYTES);
        $why = $why === null ? null : ContractInterviewQuestion::text($why, 'why', ContractInterviewQuestion::MAX_TEXT_BYTES);

        return $this->mutate($taskId, static function (ContractInterview $interview, TaskContract $contract) use ($question, $why, $askedBy): ContractInterview {
            if (count($interview->questions) >= ContractInterview::MAX_QUESTIONS) {
                throw new RuntimeException(sprintf('An interview round holds at most %d questions.', ContractInterview::MAX_QUESTIONS));
            }
            $all = $interview->questions;
            $all[] = new ContractInterviewQuestion(
                $interview->nextQuestionId(),
                $question,
                $why,
                [],
                $askedBy,
                self::now(),
                $contract->revision,
                askedByRole: ContractInterviewQuestion::ROLE_DEVELOPER,
            );

            return $interview->withQuestions($all);
        });
    }

    /**
     * Record the agent's response to a developer question, naming the evidence it rests on (or `unknown`).
     *
     * @param list<string> $evidence
     */
    public function respond(string $taskId, string $questionId, string $response, array $evidence, string $respondedBy): ContractInterview
    {
        $respondedBy = WorkflowActorAttribution::normalize($respondedBy, 'respond to an interview question');

        return $this->mutate($taskId, function (ContractInterview $interview, TaskContract $contract) use ($questionId, $response, $evidence, $respondedBy): ContractInterview {
            $question = $this->openQuestion($interview, $questionId, 'answer');
            if (!$question->isAskedByDeveloper()) {
                throw new RuntimeException(sprintf('Interview question %s of %s was asked by the agent; a named human answers it with --answer.', $questionId, $interview->taskId));
            }

            return $interview->withQuestions(self::replace($interview->questions, $question->withAgentResponse($response, $evidence, $respondedBy, self::now(), $contract->revision)));
        });
    }

    public function answer(string $taskId, string $questionId, string $answer, string $answeredBy, ?string $recordedBy = null): ContractInterview
    {
        $answeredBy = WorkflowActorAttribution::normalize($answeredBy, 'answer an interview question');
        $recordedBy = WorkflowActorAttribution::recorder($recordedBy);

        return $this->mutate($taskId, function (ContractInterview $interview, TaskContract $contract) use ($questionId, $answer, $answeredBy, $recordedBy): ContractInterview {
            $question = $this->openQuestion($interview, $questionId, 'answer');
            if ($question->isAskedByDeveloper()) {
                throw new RuntimeException(sprintf('Interview question %s of %s was asked by the developer; the agent responds to it with --respond.', $questionId, $interview->taskId));
            }
            $answered = $question->withAnswer($answer, $answeredBy, self::now(), $contract->revision, $recordedBy);

            return $interview->withQuestions(self::replace($interview->questions, $answered));
        });
    }

    /**
     * Waive one open question, or with {@see self::WAIVE_ALL} every open question; when the agent asked none, waiving
     * all waives the round itself, a human's explicit decision that this task needs no interview.
     */
    public function waive(string $taskId, string $questionId, string $reason, string $waivedBy, ?string $recordedBy = null): ContractInterview
    {
        $waivedBy = WorkflowActorAttribution::normalize($waivedBy, 'waive an interview question');
        $recordedBy = WorkflowActorAttribution::recorder($recordedBy);

        return $this->mutate($taskId, function (ContractInterview $interview, TaskContract $contract) use ($questionId, $reason, $waivedBy, $recordedBy): ContractInterview {
            $now = self::now();
            if ($questionId !== self::WAIVE_ALL) {
                $question = $this->openQuestion($interview, $questionId, 'waive');

                return $interview->withQuestions(self::replace($interview->questions, $question->withWaiver($reason, $waivedBy, $now, $contract->revision, $recordedBy)));
            }
            // The developer's own questions to the agent do not make a round; they stay open until answered or withdrawn.
            if ($interview->agentQuestions() === []) {
                $validated = ContractInterviewQuestion::text($reason, 'waiver reason', ContractInterviewQuestion::MAX_TEXT_BYTES);

                return $interview->withRoundWaiver(['reason' => $validated, 'by' => $waivedBy, 'at' => $now, 'on_revision' => $contract->revision, 'recorded_by' => $recordedBy]);
            }
            $open = $interview->openQuestions();
            if ($open === []) {
                throw new RuntimeException('Every interview question of ' . $interview->taskId . ' is already answered or waived.');
            }
            $questions = $interview->questions;
            foreach ($open as $question) {
                $questions = self::replace($questions, $question->withWaiver($reason, $waivedBy, $now, $contract->revision, $recordedBy));
            }

            return $interview->withQuestions($questions);
        });
    }

    /** @param Closure(ContractInterview, TaskContract): ContractInterview $change */
    private function mutate(string $taskId, Closure $change): ContractInterview
    {
        $task = new WorkflowTaskId($taskId);
        $contracts = new TaskContractStore($this->rootPath);

        return $contracts->withContractLock($task->value, function () use ($task, $contracts, $change): ContractInterview {
            $contract = $contracts->load($task->value);
            if ($contract->status !== TaskContract::CANDIDATE) {
                throw new RuntimeException(sprintf(
                    'The interview round of %s is recorded only while its Contract awaits approval; revision %d is %s.',
                    $task->value,
                    $contract->revision,
                    $contract->status,
                ));
            }
            $interview = $this->find($task->value) ?? new ContractInterview($task->value, [], null, $this->path($task->value));
            $changed = $change($interview, $contract);
            $this->write($changed);

            return $changed;
        });
    }

    private function openQuestion(ContractInterview $interview, string $questionId, string $verb): ContractInterviewQuestion
    {
        $question = $interview->question($questionId);
        if ($question === null) {
            throw new RuntimeException(sprintf('The interview of %s has no question %s.', $interview->taskId, $questionId));
        }
        if (!$question->isOpen()) {
            throw new RuntimeException(sprintf(
                'Interview question %s of %s is already %s; it cannot be %s again.',
                $questionId,
                $interview->taskId,
                $question->isAnswered() ? 'answered' : 'waived',
                $verb === 'answer' ? 'answered' : 'waived',
            ));
        }

        return $question;
    }

    /**
     * @param list<ContractInterviewQuestion> $questions
     *
     * @return list<ContractInterviewQuestion>
     */
    private static function replace(array $questions, ContractInterviewQuestion $changed): array
    {
        return array_map(
            static fn (ContractInterviewQuestion $question): ContractInterviewQuestion => $question->id === $changed->id ? $changed : $question,
            $questions,
        );
    }

    private function write(ContractInterview $interview): void
    {
        $directory = dirname($interview->path);
        if (!is_dir($directory) && !mkdir($directory, 0o775, true) && !is_dir($directory)) {
            throw new RuntimeException('Unable to create interview directory: ' . $directory);
        }
        $tmp = $interview->path . '.tmp.' . bin2hex(random_bytes(6));
        if (file_put_contents($tmp, CanonicalJson::pretty($interview->toArray())) === false || !rename($tmp, $interview->path)) {
            @unlink($tmp);
            throw new RuntimeException('Unable to write interview record: ' . $interview->path);
        }
    }

    private static function now(): string
    {
        return (new DateTimeImmutable())->format(DateTimeInterface::ATOM);
    }
}
