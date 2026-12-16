<?php

declare(strict_types=1);

namespace voku\AgentLoop\Workflow;

use Throwable;
use voku\AgentLoop\GitWorkTree;
use voku\AgentLoop\Init\InitContractSettings;
use voku\AgentLoop\ProjectLayout;
use voku\AgentLoop\Workflow\Transparency\ApprovedScope;

/**
 * Whether the acting agent may record a candidate Contract's approval under the delegated policy.
 *
 * The policy is `contract.approval` in `.agent-loop/init.json` as committed at the Contract base commit and at HEAD
 * ({@see InitContractSettings::committedApproval()}): a working-tree edit, or a commit inside the candidate, enables
 * nothing, and switching back at HEAD withdraws delegation from every unapproved candidate. When the base does not say
 * `delegated`, the result is the plain human policy and nothing new is shown anywhere.
 *
 * Under a delegated base a named human still approves when HEAD does not agree, the task already holds a recorded
 * approval or rejection (only a task's first decision is delegated), an interview question is open or the interview
 * record cannot be read, the Contract carries the `fast_path` tag, its scope covers the project config, or the
 * Contract history cannot be read. `TaskContractStore::approve()` asks this under the Contract mutation lock.
 *
 * A workflow preference, not a security boundary: Loop does not authenticate who committed the setting or who ran
 * the approve command.
 */
final readonly class ContractApprovalPolicy
{
    public const string AVAILABLE = 'available';
    public const string NEEDS_HUMAN = 'needs_human';

    public const string NOT_COMMITTED_AT_HEAD = 'not_committed_at_head';
    public const string EARLIER_DECISION = 'earlier_decision';
    public const string OPEN_QUESTION = 'open_question';
    public const string FAST_PATH_TAG = 'fast_path_tag';
    public const string CONFIG_IN_SCOPE = 'config_in_scope';
    public const string STATE_UNREADABLE = 'state_unreadable';
    /** Only in a refusal: the base commit does not say `delegated`. */
    public const string NOT_DELEGATED = 'not_delegated';

    public function __construct(private string $rootPath)
    {
    }

    /** The agent command that records a delegated approval of `$revision` with the content `$contractSha256`. */
    public static function command(string $taskId, string $revision, ?string $contractSha256 = null): string
    {
        return ContractApprovalCommand::render($taskId, $revision, $contractSha256, true);
    }

    /** Why a named human approves, for `$reason` of evaluate() or NOT_DELEGATED. */
    public static function explain(string $reason): string
    {
        return match ($reason) {
            self::NOT_DELEGATED => 'contract.approval is not "delegated" in ' . ProjectLayout::CONFIG_RELATIVE . ' as committed at the Contract base commit',
            self::NOT_COMMITTED_AT_HEAD => 'contract.approval is not "delegated" in ' . ProjectLayout::CONFIG_RELATIVE . ' as committed at HEAD',
            self::EARLIER_DECISION => 'the task already holds a recorded Contract approval or rejection, and only its first decision may be delegated',
            self::OPEN_QUESTION => 'an interview question is open, or the interview record cannot be read',
            self::FAST_PATH_TAG => 'the Contract carries the fast_path tag',
            self::CONFIG_IN_SCOPE => 'the Contract scope covers ' . ProjectLayout::CONFIG_RELATIVE,
            default => 'the Contract history cannot be read',
        };
    }

    /** The refusal of a `--delegated` approval; the code prefix lets `workflow approve` route it to the human. */
    public static function refusal(TaskContract $contract, string $reason): string
    {
        return sprintf(
            'DELEGATED_APPROVAL_REFUSED (%s): a named human approves Contract revision %d of %s because %s. Nothing was recorded; the human approves with %s.',
            $reason,
            $contract->revision,
            $contract->taskId,
            self::explain($reason),
            ContractApprovalCommand::render($contract->taskId, (string) $contract->revision, $contract->contentSha256()),
        );
    }

    /**
     * `delegated` is true only when the agent may approve; `reason` names why a human approves under a delegated base,
     * and is null under the plain human policy.
     *
     * @return array{delegated: bool, reason: ?string, warnings: list<string>}
     */
    public function evaluate(TaskContract $contract): array
    {
        $settings = new InitContractSettings($this->rootPath);
        $base = $settings->committedApproval($contract->baseCommit);
        if ($base['mode'] !== InitContractSettings::APPROVAL_DELEGATED) {
            return ['delegated' => false, 'reason' => null, 'warnings' => $base['warnings']];
        }
        $head = $settings->committedApproval(GitWorkTree::headCommit($this->rootPath));
        $reason = $head['mode'] === InitContractSettings::APPROVAL_DELEGATED
            ? $this->humanReason($contract)
            : self::NOT_COMMITTED_AT_HEAD;

        return ['delegated' => $reason === null, 'reason' => $reason, 'warnings' => $head['warnings']];
    }

    /**
     * The keys a candidate's projections gain: none under the plain human policy.
     *
     * @param array{delegated: bool, reason: ?string, warnings: list<string>} $evaluation
     *
     * @return array{}|array{delegated_approval: string}|array{delegated_approval: string, delegated_approval_reason: string}
     */
    public static function fields(array $evaluation): array
    {
        if ($evaluation['delegated']) {
            return ['delegated_approval' => self::AVAILABLE];
        }

        return $evaluation['reason'] === null ? [] : ['delegated_approval' => self::NEEDS_HUMAN, 'delegated_approval_reason' => $evaluation['reason']];
    }

    private function humanReason(TaskContract $contract): ?string
    {
        try {
            foreach ((new TaskContractStore($this->rootPath))->supersededRevisions($contract->taskId) as $earlier) {
                // Any recorded decision: human, delegated, quick or carried approvals, rejections and change requests.
                if ($earlier->approvedBy !== null || $earlier->rejectedBy !== null) {
                    return self::EARLIER_DECISION;
                }
            }
        } catch (Throwable) {
            return self::STATE_UNREADABLE;
        }
        // Whatever contract.interview says: an agent could otherwise record a question and approve past it.
        $interview = (new ContractInterviewGate($this->rootPath))->evaluate($contract);
        if ($interview['state'] === ContractInterviewGate::UNREADABLE
            || $interview['open_question_ids'] !== []
            || $interview['open_developer_question_ids'] !== []) {
            return self::OPEN_QUESTION;
        }

        return match (true) {
            in_array('fast_path', $contract->tags, true) => self::FAST_PATH_TAG,
            ApprovedScope::fromContract($contract)->contains(ProjectLayout::CONFIG_RELATIVE) => self::CONFIG_IN_SCOPE,
            default => null,
        };
    }
}
