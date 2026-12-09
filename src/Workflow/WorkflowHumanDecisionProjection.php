<?php

declare(strict_types=1);

namespace voku\AgentLoop\Workflow;

final readonly class WorkflowHumanDecisionProjection
{
    public const string APPROVE_CONTRACT = 'approve_contract';
    public const string REJECT_CONTRACT = 'reject_contract';
    public const string ACKNOWLEDGE_REVIEW = 'acknowledge_review';
    public const string RECORD_LEARNING = 'record_learning';
    /** The current revision was rejected and may be retired: WorkflowHumanDecisionService::retireRejectedContract(). */
    public const string RETIRE_REJECTED_CONTRACT = 'retire_rejected_contract';
    /** The candidate's developer interview has open questions a named human answers or waives (`workflow interview`). */
    public const string ANSWER_INTERVIEW = 'answer_interview';

    /** @param list<self::APPROVE_CONTRACT|self::REJECT_CONTRACT|self::ACKNOWLEDGE_REVIEW|self::RECORD_LEARNING|self::RETIRE_REJECTED_CONTRACT|self::ANSWER_INTERVIEW> $actions */
    public function __construct(
        public string $taskId,
        public array $actions,
        public ?string $reviewReportSha256,
    ) {
    }

    public function allows(string $action): bool
    {
        return in_array($action, $this->actions, true);
    }
}
