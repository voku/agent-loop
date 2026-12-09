<?php

declare(strict_types=1);

namespace voku\AgentLoop\Workflow;

use Throwable;
use voku\AgentLoop\Init\InitContractSettings;

/**
 * Whether the developer interview round lets a candidate Contract be approved.
 *
 * The policy is `contract.interview` in `.agent-loop/init.json` as committed at the Contract base commit
 * ({@see InitContractSettings::committedInterview()}), so an agent cannot switch it off for its own Contract. While
 * it is `required`, approval waits until the agent has asked at least one question and a named human has answered
 * or waived each one, or has waived the round. An interview record that exists but cannot be read blocks approval
 * whatever the policy.
 *
 * Whatever the policy, a question the developer asked the agent blocks approval until the agent has responded or
 * the developer has withdrawn it: the developer asked because they want the response before they decide.
 */
final readonly class ContractInterviewGate
{
    public const string NOT_REQUIRED = 'not_required';
    public const string QUESTIONS_PENDING = 'questions_pending';
    public const string AWAITING_ANSWERS = 'awaiting_answers';
    public const string AWAITING_AGENT = 'awaiting_agent';
    public const string COMPLETE = 'complete';
    public const string UNREADABLE = 'unreadable';

    public function __construct(private string $rootPath)
    {
    }

    /**
     * @return array{
     *     state: self::NOT_REQUIRED|self::QUESTIONS_PENDING|self::AWAITING_ANSWERS|self::AWAITING_AGENT|self::COMPLETE|self::UNREADABLE,
     *     policy: string,
     *     policy_warnings: list<string>,
     *     context: list<string>,
     *     interview: ?ContractInterview,
     *     open_question_ids: list<string>,
     *     open_developer_question_ids: list<string>,
     *     reason: ?string
     * }
     */
    public function evaluate(TaskContract $contract): array
    {
        $policy = (new InitContractSettings($this->rootPath))->committedInterview($contract->baseCommit);
        $base = [
            'policy' => $policy['mode'],
            'policy_warnings' => $policy['warnings'],
            'context' => $policy['context'],
            'interview' => null,
            'open_question_ids' => [],
            'open_developer_question_ids' => [],
            'reason' => null,
        ];
        try {
            $interview = (new ContractInterviewStore($this->rootPath))->find($contract->taskId);
        } catch (Throwable $exception) {
            // Fail closed: an interview nobody can read cannot show that the developer was asked.
            return ['state' => self::UNREADABLE, 'reason' => $exception->getMessage()] + $base;
        }
        $base['interview'] = $interview;
        $ids = static fn (ContractInterviewQuestion $question): string => $question->id;
        $base['open_question_ids'] = $interview === null ? [] : array_map($ids, $interview->openAgentQuestions());
        $base['open_developer_question_ids'] = $interview === null ? [] : array_map($ids, $interview->openDeveloperQuestions());
        if ($base['open_developer_question_ids'] !== []) {
            return ['state' => self::AWAITING_AGENT] + $base;
        }
        if ($interview !== null && $interview->isComplete()) {
            return ['state' => self::COMPLETE] + $base;
        }
        if ($policy['mode'] !== InitContractSettings::INTERVIEW_REQUIRED) {
            return ['state' => self::NOT_REQUIRED] + $base;
        }
        if ($interview === null || $interview->agentQuestions() === []) {
            return ['state' => self::QUESTIONS_PENDING] + $base;
        }

        return ['state' => self::AWAITING_ANSWERS] + $base;
    }

    /**
     * Why approval must wait for the interview round, or null when it need not.
     *
     * @param array{state: string, policy: string, open_question_ids: list<string>, open_developer_question_ids: list<string>, reason: ?string}|null $evaluation
     *        this Contract's {@see self::evaluate()} result when the caller already holds it
     */
    public function refusal(TaskContract $contract, ?array $evaluation = null): ?string
    {
        $evaluation ??= $this->evaluate($contract);

        // An unreadable record blocks under any policy: it may hold a developer question that approval must wait for.
        // A missing record is not unreadable; without the policy it stays not_required.
        return match ($evaluation['state']) {
            self::QUESTIONS_PENDING => sprintf(
                'the project requires a developer interview round (contract.interview) and the agent has recorded no question for %s yet; record them with agent-loop workflow interview %s --questions-file <file> --by <actor>, or a named human waives the round with agent-loop workflow interview %s --waive all --reason <reason> --by <named-actor>.',
                $contract->taskId,
                $contract->taskId,
                $contract->taskId,
            ),
            self::AWAITING_ANSWERS => sprintf(
                'the developer interview of %s still has %d open question(s) (%s); a named human answers or waives each with agent-loop workflow interview %s --answer <question-id> --text <answer> --by <named-actor>.',
                $contract->taskId,
                count($evaluation['open_question_ids']),
                implode(', ', $evaluation['open_question_ids']),
                $contract->taskId,
            ),
            self::AWAITING_AGENT => sprintf(
                'the developer asked the agent %d interview question(s) on %s (%s) that are not responded to yet; the agent responds with agent-loop workflow interview %s --respond <question-id> --text <response> --evidence <ref> --by <actor>, or the developer withdraws one with --waive <question-id>.',
                count($evaluation['open_developer_question_ids']),
                $contract->taskId,
                implode(', ', $evaluation['open_developer_question_ids']),
                $contract->taskId,
            ),
            self::UNREADABLE => sprintf('the developer interview record of %s cannot be read (%s); repair it before approval.', $contract->taskId, $evaluation['reason'] ?? 'unknown'),
            default => null,
        };
    }
}
