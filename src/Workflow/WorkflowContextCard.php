<?php

declare(strict_types=1);

namespace voku\AgentLoop\Workflow;

use voku\AgentLoop\Presentation\MessageCatalog;

/**
 * The short form of `workflow report`: what a developer or an agent needs to pick a task up again. It reads only the
 * report array, so it cannot say more than the report.
 */
final readonly class WorkflowContextCard
{
    private const int GOAL_ROWS = 4;

    /** The most characters of a change request that a text shows; `workflow history` has the rest. */
    private const int CHANGE_REQUEST_CHARACTERS = 1000;

    public function __construct(private MessageCatalog $catalog)
    {
    }

    /**
     * @param array<string, mixed> $report WorkflowReportCommand::buildReport()
     * @return list<string>
     */
    public function lines(array $report): array
    {
        $rows = new WorkflowCardRows($this->catalog);
        $rows->add(sprintf($rows->text('Context card: %s'), $report['task_id']));
        $this->contract($rows, $report['task_id'], $report['contract']);
        (new RunPipelineLines($report['pipeline']))->card($rows);
        if ($report['contract']['status'] !== 'missing') {
            $this->validation($rows, $report);
        }
        if ($report['accepted_risk']['recorded']) {
            $rows->add(sprintf($rows->text('Accepted risk: %s'), sprintf($rows->text('recorded at %s'), $report['accepted_risk']['path'])));
        }
        $rows->add($rows->text('Full report: ') . self::fullReport($report));

        return $rows->lines();
    }

    /**
     * Who approved the Contract, for the text report as well.
     *
     * @param array<string, mixed> $approval
     */
    public function approval(array $approval): string
    {
        if ($approval['by'] === null) {
            return $this->catalog->text('not approved');
        }

        return sprintf($this->catalog->text('approved by %s'), $approval['by'])
            . ($approval['by'] === TaskContract::FAST_PATH_APPROVER ? $this->catalog->text(' (quick, no human approval)') : '')
            . (($approval['policy'] ?? null) === TaskContract::APPROVAL_POLICY_DELEGATED ? $this->catalog->text(' (delegated approval, not a human approval)') : '')
            . (is_int($approval['approval_carried_from_revision'] ?? null)
                ? ', ' . sprintf($this->catalog->text(match ($approval['approval_carry_kind'] ?? null) {
                    TaskContract::SCOPE_EXTENSION_BASE_REFRESH => 'carried from revision %d across a base refresh',
                    TaskContract::SCOPE_EXTENSION_FOCUSED_TESTS => 'carried from revision %d for added focused tests',
                    default => 'carried from revision %d',
                }), $approval['approval_carried_from_revision'])
                : '');
    }

    /**
     * Who asked for changes on which revision, and why, as one line; for every text that shows it.
     *
     * @param array{revision: int, requested_by: string, reason_in_own_words: string} $request TaskContract::changeRequest()
     */
    public function changeRequest(string $taskId, array $request): string
    {
        $reason = WorkflowTextRows::clean($request['reason_in_own_words']);
        $hidden = mb_strlen($reason) - self::CHANGE_REQUEST_CHARACTERS;

        return sprintf($this->catalog->text("Changes requested by %s on revision %d, in the person's own words: %s"), WorkflowTextRows::clean($request['requested_by']), $request['revision'], $hidden <= 0
            ? $reason
            : mb_substr($reason, 0, self::CHANGE_REQUEST_CHARACTERS) . ' ' . sprintf($this->catalog->text('… (+%d characters)'), $hidden) . ': agent-loop workflow history ' . $taskId);
    }

    /**
     * The state of the receipt, for the text report as well.
     *
     * @param array<string, mixed> $report
     */
    public function receipt(array $report): string
    {
        return sprintf($this->catalog->text('Verification receipt: %s'), $report['verification']['status']) . $this->receiptNote($report);
    }

    /**
     * What the state of the receipt does not say: that another Run wrote it, or that it is of an earlier revision. The
     * receipt of a closed revision stays on disk when the task is planned again.
     *
     * @param array<string, mixed> $report
     */
    public function receiptNote(array $report): string
    {
        $revision = $report['verification']['contract_revision'];
        if (($report['verification']['belongs_to_run'] ?? null) === false) {
            return $this->catalog->text(' (does not belong to this Run, its checks do not count here)');
        }

        return ($revision === null || $revision === $report['contract']['revision'] ? '' : sprintf($this->catalog->text(' (of revision %d, not of the current one)'), $revision));
    }

    /**
     * That nobody reviewed the change of a `quick` task; its status alone reads like the result of a review.
     *
     * @param array<string, mixed> $report
     */
    public function reviewNote(array $report): string
    {
        return $report['review']['acknowledged_by'] === ReviewAcknowledgement::FAST_PATH_ACTOR && (new RunPipelineLines($report['pipeline']))->withoutReviews()
            ? $this->catalog->text(' (quick, nobody reviewed the change)')
            : '';
    }

    /**
     * The command that prints what the card leaves out.
     *
     * @param array<string, mixed> $report
     */
    public static function fullReport(array $report): string
    {
        return 'agent-loop workflow report ' . $report['task_id'] . ' --format json';
    }

    /** @param array<string, mixed> $contract */
    private function contract(WorkflowCardRows $rows, string $taskId, array $contract): void
    {
        if ($contract['status'] === 'missing') {
            $rows->add(sprintf($rows->text('Contract: %s'), $rows->text('missing')));

            return;
        }
        $rows->add($rows->text('Goal: ') . $contract['goal'], self::GOAL_ROWS);
        $rows->add(sprintf($rows->text('Contract: %s revision %d (%s)'), $contract['status'], $contract['revision'], $this->approval($contract['approval'])));
        if (isset($contract['change_request'])) {
            $rows->add($this->changeRequest($taskId, $contract['change_request']));
        }
        $rows->add(sprintf($rows->text('Acceptance criteria: %d, non-goals: %d'), count($contract['acceptance_criteria']), count($contract['non_goals'])));
    }

    /**
     * The latest evidence per declared command. It belongs to the Contract revision, not to a state, and an agent can
     * record it as well as `finish`; the pipeline has its own checks.
     *
     * @param array<string, mixed> $report
     */
    private function validation(WorkflowCardRows $rows, array $report): void
    {
        $validation = array_column($report['validation'], 'status', 'command');
        $rows->add($validation === []
            ? $rows->text('Validation: the Contract declares no command.')
            : sprintf(
                $rows->text('Contract checks recorded for this revision: %d of %d passed, %d without a result'),
                count(array_keys($validation, 'passed', true)),
                count($validation),
                count(array_diff($validation, ['passed', 'failed'])),
            ) . (array_intersect($validation, ['passed', 'failed']) === [] ? '' : $rows->text(' (can be from an earlier state, or reported by an agent)')));
        foreach (array_keys($validation, 'failed', true) as $command) {
            $rows->add('  - ' . $rows->text('Failed') . ': ' . $command);
        }
        foreach (ContractValidationGuidance::externalCiEntries($report) as $entry) {
            $rows->add('  - ' . $rows->text(ContractValidationGuidance::EXTERNAL_CI_LABEL) . ': ' . $entry);
        }
        // Without a history of this revision, the evidence on disk is that of an earlier one, which is no problem.
        if ($report['remote_verification'] === null && $report['pipeline']['status'] !== 'none') {
            $rows->add(sprintf($rows->text('Verify evidence unavailable (%s).'), $report['remote_verification_error']));
        }
        $rows->add($this->receipt($report));
    }
}
