<?php

declare(strict_types=1);

namespace voku\AgentLoop\Run;

use voku\AgentLoop\Workflow\ContractApprovalCommand;
use voku\AgentLoop\Workflow\TaskContract;
use voku\AgentLoop\Workflow\ContractApprovalPolicy;
use voku\AgentLoop\Workflow\TaskValidity;

/**
 * Pure lifecycle policy over already-observed owner facts.
 *
 * Fact acquisition, reconciliation, cache refreshes and mutations deliberately
 * live outside this class. Identical inputs therefore produce identical policy.
 */
final readonly class RunPolicyEvaluator
{
    /**
     * Board drift that never blocks the Run: the card lags behind it. Loop moves such a card itself at the next
     * command where it can (#1406).
     */
    private const array BOARD_DRIFT_CODES = ['board.active_after_run_complete', 'board.backlog_with_governed_run', 'board.ready_with_governed_run'];

    public function evaluateManifest(RunManifest $manifest): RunPolicyEvaluation
    {
        return $this->evaluate(
            $manifest->taskId,
            $manifest->mode,
            $manifest->references,
            $manifest->disagreements,
        );
    }

    /**
     * The id of the execution Attention the Run's pipeline waits for, or null. It is pending whatever action the policy
     * ranks first: a blocker that outranks it changes the next action, not the human's authority over the Run (#1482).
     */
    public function pendingAttention(RunManifest $manifest): ?string
    {
        return $this->pendingAttentionId($manifest->references);
    }

    /**
     * @param array<string, array<string, mixed>> $references
     * @param list<array{code: string, owner: string, message: string, repair_action?: string, repair_invocation?: array{executable: non-empty-string, arguments: list<string>, template: bool}}> $disagreements
     */
    public function evaluate(string $taskId, string $mode, array $references, array $disagreements): RunPolicyEvaluation
    {
        $state = $this->state($mode, $references, $disagreements);
        $step = $this->nextStep($taskId, $state, $mode, $references, $disagreements);

        return new RunPolicyEvaluation(
            $state,
            // A Run whose next action is a human decision is not mutation-ready (#1482): enter must not report it, and
            // finish, which gates validation and review drafting on this flag, writes nothing until the human decides.
            $step['kind'] !== RunPolicyEvaluation::KIND_DECISION_REQUIRED
                && $this->mutationAllowed($state, $mode, $references, $disagreements),
            in_array($state, ['ready_to_close', 'complete'], true),
            $this->blockers($state, $references, $disagreements),
            $step['action'],
            $step['kind'],
            $step['invocation'],
        );
    }

    /**
     * @param array<string, array<string, mixed>> $references
     * @param list<array{code: string, owner: string, message: string, repair_action?: string, repair_invocation?: array{executable: non-empty-string, arguments: list<string>, template: bool}}> $disagreements
     */
    private function state(string $mode, array $references, array $disagreements): string
    {
        if ($this->referenceState($references, 'retirement') === 'retired'
            && (($references['retirement']['scope'] ?? null) === 'contract'
                ? $this->retiresCurrentContract($references)
                : $this->runMatchesCurrentContract($references))) {
            return 'retired';
        }
        $blockingDisagreements = array_values(array_filter(
            $disagreements,
            static fn (array $d): bool => !in_array($d['code'], self::BOARD_DRIFT_CODES, true),
        ));
        if ($blockingDisagreements !== []) {
            return 'blocked';
        }
        if ($mode === 'governed' && $this->isClosedRun($references)) {
            // A closed Run is frozen (#1237): its receipt and Learning decision are final.
            return 'complete';
        }
        if ($mode === 'ephemeral') {
            return 'experiment';
        }
        if ($mode !== 'governed' || $this->referenceState($references, 'contract') !== 'approved') {
            return 'incomplete';
        }
        if (!$this->runMatchesCurrentContract($references)) {
            return 'incomplete';
        }
        // The next step asks this first, too, so the state and its blocker say the same while enter has files to restore.
        if ($this->needsHumanForConfigChange($references)) {
            return 'blocked';
        }
        if ($this->referenceState($references, 'recall') !== 'compiled') {
            return 'incomplete';
        }
        if ($this->referenceState($references, 'execution_plan') === RunManifestProjector::PLAN_MISSING) {
            return 'incomplete';
        }
        if (in_array($this->referenceState($references, 'execution_contract'), ['blocked', 'rejected', 'invalid', 'stale'], true)) {
            return 'blocked';
        }

        $reviewState = $this->referenceState($references, 'review');
        if ($reviewState === 'fail') {
            return 'blocked';
        }
        if (in_array($reviewState, ['missing', 'invalid', 'stale', 'unacknowledged'], true)) {
            return 'incomplete';
        }
        $verificationState = $this->referenceState($references, 'verification');
        if ($verificationState === 'blocked'
            && ($references['verification']['gate'] ?? null) === 'execution_review') {
            return 'blocked';
        }
        if ($this->referenceState($references, 'learning') !== 'decided') {
            return 'incomplete';
        }
        if (in_array($verificationState, ['failed', 'blocked', 'invalid'], true)) {
            return 'blocked';
        }
        if (in_array($verificationState, ['passed', 'accepted_risk'], true)) {
            return $this->sessionClosedOrMissing($references) ? 'complete' : 'ready_to_close';
        }
        if ($verificationState === 'ready') {
            return 'ready_to_close';
        }

        return 'incomplete';
    }

    /**
     * @param array<string, array<string, mixed>> $references
     * @param list<array{code: string, owner: string, message: string, repair_action?: string, repair_invocation?: array{executable: non-empty-string, arguments: list<string>, template: bool}}> $disagreements
     */
    private function mutationAllowed(string $state, string $mode, array $references, array $disagreements): bool
    {
        $blockingDisagreements = array_values(array_filter(
            $disagreements,
            static fn (array $d): bool => !in_array($d['code'], self::BOARD_DRIFT_CODES, true),
        ));
        if ($state !== 'incomplete' || $mode !== 'governed' || $blockingDisagreements !== []) {
            return false;
        }

        if (in_array($this->referenceState($references, 'review'), ['unacknowledged', 'ok', 'warn'], true)) {
            return false;
        }

        return $this->referenceState($references, 'contract') === 'approved'
            && $this->referenceState($references, 'approval') === 'current'
            && $this->runMatchesCurrentContract($references)
            && $this->referenceState($references, 'execution_plan') !== RunManifestProjector::PLAN_MISSING
            && $this->referenceState($references, 'session') === 'active'
            && $this->referenceState($references, 'recall') === 'compiled'
            && in_array($this->referenceState($references, 'execution_contract'), ['ready', 'not_required'], true);
    }

    /**
     * @param array<string, array<string, mixed>> $references
     * @param list<array{code: string, owner: string, message: string, repair_action?: string, repair_invocation?: array{executable: non-empty-string, arguments: list<string>, template: bool}}> $disagreements
     * @return array{action: string, kind: string, invocation: ?RunCommandInvocation}
     */
    private function nextStep(
        string $taskId,
        string $state,
        string $mode,
        array $references,
        array $disagreements,
    ): array {
        if ($state === 'retired') {
            return ['action' => 'none', 'kind' => RunPolicyEvaluation::KIND_NONE, 'invocation' => null];
        }
        if ($state === 'complete' && $this->isClosedRun($references)) {
            // Nothing reopens a closed Run; an amendment is a new approved Contract
            // revision, which references.closure.amendment_action names.
            return $this->completedRunStep($disagreements);
        }
        // A disagreement is an unexpected state, and naming the inspection
        // command for it was non-convergent by construction: `workflow manifest
        // --format=json` is read-only, so it can never alter the state that
        // produced the disagreement. Prefer the owner's own repair; when no
        // owner supplies one, say the artifact needs host work rather than
        // naming a command that cannot change anything.
        $pendingExecutionReview = $this->referenceState($references, 'verification') === 'blocked'
            && ($references['verification']['gate'] ?? null) === 'execution_review'
            && $this->referenceState($references, 'review') !== 'fail'
            && ($this->isPendingOrdinaryExecutionReview($references)
                || $this->isPendingRecoveredExecutionReview($references));
        $blockingDisagreements = array_values(array_filter(
            $disagreements,
            fn (array $disagreement): bool => !in_array(
                $disagreement['code'],
                self::BOARD_DRIFT_CODES,
                true,
            )
                && !$this->isPendingSupersession($disagreement, $references)
                && !($pendingExecutionReview && $disagreement['code'] === 'review.report_invalid'),
        ));
        if ($blockingDisagreements !== []) {
            $humanDecision = null;
            $otherCodes = [];
            foreach ($blockingDisagreements as $disagreement) {
                if (
                    $disagreement['code'] === RunManifestProjector::COMPLETED_WITHOUT_GOVERNANCE_EVIDENCE
                    || in_array($disagreement['code'], TaskValidity::CODES, true)
                ) {
                    $humanDecision ??= $disagreement;
                } else {
                    $otherCodes[] = $disagreement['code'];
                }
            }
            if ($humanDecision !== null) {
                // Finished-looking work without a Contract is neither new work (PLAN)
                // nor an artifact an agent can repair: keeping it closed or reopening
                // it is a human decision, like a rejected Contract (GH-1156). So is
                // continuing work the board no longer wants (#1478). The
                // decision wins wherever it sorts, and the blockers it outranks stay
                // named instead of hidden (GH-1325).
                return [
                    'action' => $humanDecision['message']
                        . ($otherCodes === [] ? '' : ' Also blocked by: ' . implode(', ', array_values(array_unique($otherCodes))) . '.'),
                    'kind' => RunPolicyEvaluation::KIND_DECISION_REQUIRED,
                    'invocation' => null,
                ];
            }
            foreach ($blockingDisagreements as $disagreement) {
                $repair = $disagreement['repair_action'] ?? null;
                if (is_string($repair) && $repair !== '') {
                    return $this->classifyAction($repair, $disagreement['repair_invocation'] ?? null);
                }
            }

            $first = $blockingDisagreements[0];

            return [
                'action' => 'repair the ' . $first['owner'] . ' artifact this task depends on ('
                    . $first['code'] . '): ' . $first['message'],
                'kind' => RunPolicyEvaluation::KIND_HOST_WORK,
                'invocation' => null,
            ];
        }
        if (in_array($this->referenceState($references, 'execution_contract'), ['blocked', 'rejected'], true)) {
            return [
                'action' => $this->stoppedExecutionContractDecision($taskId, $references),
                'kind' => RunPolicyEvaluation::KIND_DECISION_REQUIRED,
                'invocation' => null,
            ];
        }
        if ($this->needsHumanForConfigChange($references)) {
            $reason = $references['verification']['reason'] ?? null;

            return [
                'action' => is_string($reason) ? $reason : 'a human decides about the changed project config',
                'kind' => RunPolicyEvaluation::KIND_DECISION_REQUIRED,
                'invocation' => null,
            ];
        }
        if (
            $this->referenceState($references, 'verification') === 'blocked'
            && $this->isPendingRecoveredExecutionReview($references)
            // A recovered pipeline that stopped again for Attention is presented like any other (#1480).
            && $this->pendingAttentionId($references) === null
        ) {
            return $this->pipelineCommand($taskId, $references);
        }
        if (
            $this->referenceState($references, 'verification') === 'blocked'
            && ($references['verification']['gate'] ?? null) === 'validation'
            && ($references['verification']['validation_failed'] ?? false) === true
        ) {
            $reason = $references['verification']['reason'] ?? null;
            $detail = $references['verification']['failure_detail'] ?? null;
            $repair = $references['verification']['repair_action'] ?? null;

            return [
                'action' => 'change the implementation so the declared validation passes'
                    . (is_string($reason) && $reason !== '' ? ': ' . $reason : '')
                    . (is_array($detail) ? '; details: ' . $detail['text'] : '')
                    . (is_array($detail) && !$detail['complete'] && is_string($repair) ? ' (' . $repair . ' shows more)' : '')
                    . '; if the cause was the environment rather than the code (for example a missing tool or a refused root run), fix the environment and repeat finish with --revalidate',
                'kind' => RunPolicyEvaluation::KIND_HOST_WORK,
                'invocation' => null,
            ];
        }
        $attentionId = $this->pendingAttentionId($references);
        if ($attentionId !== null) {
            // #1480: after failing validation, a pipeline stopped for Attention is the current gate. enter and
            // finish name the resolve gate pipeline status names, so every front door attaches the same card.
            return [
                'action' => 'agent-loop workflow attention ' . $taskId . ' --resolve ' . $attentionId . ' --by <actor>',
                'kind' => RunPolicyEvaluation::KIND_DECISION_REQUIRED,
                'invocation' => null,
            ];
        }
        $residueWork = $references['verification']['host_work'] ?? null;
        if (
            $this->referenceState($references, 'verification') === 'blocked'
            && ($references['verification']['gate'] ?? null) === 'edit_verification'
            && is_array($residueWork)
            && ($residueWork['kind'] ?? null) === 'edit_residue'
        ) {
            return [
                'action' => 'resolve the Markdown/template mentions of the old symbol that agent-edit left open ('
                    . (is_string($residueWork['summary'] ?? null) ? $residueWork['summary'] : 'see the work item')
                    . '): the files, lines and confidence are in manifest.references.verification.host_work; fix them and re-run '
                    . '`agent-loop edit refactor verify --bundle=<bundle>`, or accept them with `--accept-residue=<reason>`',
                'kind' => RunPolicyEvaluation::KIND_HOST_WORK,
                'invocation' => null,
            ];
        }
        if ($this->mutationAllowed($state, $mode, $references, $disagreements)) {
            $reviewState = $this->referenceState($references, 'review');
            if (
                in_array($reviewState, ['missing', 'invalid', 'stale', 'ok', 'warn'], true)
                && $this->referenceState($references, 'verification') === 'blocked'
                && ($references['verification']['gate'] ?? null) === 'execution_review'
            ) {
                return $this->isPendingOrdinaryExecutionReview($references)
                    ? $this->pipelineCommand($taskId, $references)
                    : $this->blockedExecutionReviewAction($references);
            }
            // Nothing is left to implement: finish runs the validation that has no current evidence, and names the way
            // back when the workspace changed after the reviews. Stale evidence is the integrity gate; finish renews the
            // report bound to it in the same call.
            if (
                $this->completedPipeline($references)
                && $this->referenceState($references, 'verification') === 'blocked'
                && in_array($references['verification']['gate'] ?? null, ['validation', 'integrity'], true)
            ) {
                return $this->command('agent-loop', ['finish', $taskId]);
            }

            return [
                'action' => $this->hostImplementationAction($taskId, $references),
                'kind' => RunPolicyEvaluation::KIND_HOST_WORK,
                'invocation' => null,
            ];
        }

        $step = $this->nextAction($taskId, $state, $mode, $references, $disagreements);
        // `workflow status` and `workflow manifest` print this very evaluation, so naming either as the next command
        // loops by construction: running it changes nothing (#1868, recovery-constraint census). Name the repair instead.
        if (
            str_starts_with($step['action'], 'agent-loop workflow status ' . $taskId . ' ')
            || str_starts_with($step['action'], 'agent-loop workflow manifest ' . $taskId . ' ')
        ) {
            $blockers = $this->blockers($state, $references, $disagreements);
            if ($blockers !== []) {
                $first = $blockers[0];

                return [
                    'action' => 'repair the ' . $first['owner'] . ' blocker this task depends on ('
                        . $first['code'] . '): ' . $first['message'],
                    'kind' => RunPolicyEvaluation::KIND_HOST_WORK,
                    'invocation' => null,
                ];
            }

            return [
                'action' => 'no lifecycle step covers this Run\'s state ' . $state . ' (' . $this->referenceSummary($references)
                    . '); inspect agent-loop workflow manifest ' . $taskId . ' --format=json and repair the artifact whose state disagrees',
                'kind' => RunPolicyEvaluation::KIND_HOST_WORK,
                'invocation' => null,
            ];
        }

        return $step;
    }

    /**
     * The post-approval host work, naming the pipeline stages finish will
     * require. They come from the execution_plan reference of the prepared
     * plan bound to this Run; a completed pipeline is said to be complete, and
     * without a usable projection no requirement is invented.
     *
     * @param array<string, array<string, mixed>> $references
     */
    private function hostImplementationAction(string $taskId, array $references): string
    {
        $work = 'perform the approved host-native implementation for ' . $taskId;
        $finish = ' before calling agent-loop finish ' . $taskId;
        $plan = $references['execution_plan'] ?? null;
        if (!is_array($plan) || ($plan['state'] ?? null) !== 'prepared') {
            return $work . $finish;
        }
        $profile = $plan['profile'] ?? null;
        $stages = $plan['stages'] ?? null;
        if (!is_string($profile) || $profile === '' || !is_array($stages) || !array_is_list($stages)) {
            return $work . $finish;
        }
        if ($stages === []) {
            return $work . $finish . '; the approved ' . $profile . ' execution profile requires no independent pipeline stages';
        }
        foreach ($stages as $stage) {
            if (!is_string($stage) || $stage === '') {
                return $work . $finish;
            }
        }
        $pipeline = $plan['pipeline'] ?? null;
        $progress = is_array($pipeline) ? ($pipeline['state'] ?? null) : null;
        if ($progress === 'complete') {
            return $work . $finish . '; the ' . $profile . ' execution pipeline of this Run is already complete';
        }
        if (!in_array($progress, ['not_started', 'in_progress', 'waiting_for_attention'], true)) {
            return $work . $finish;
        }

        return $work . ' through the ' . $profile . ' execution pipeline, whose stages finish requires to complete: '
            . implode(', ', $stages)
            . ' (agent-loop pipeline status ' . $taskId . ' --format=json names the current stage)'
            . $finish;
    }

    /**
     * Whether every stage of the prepared plan passed. A manual profile has no stages: its pipeline is complete from the
     * start and says nothing about the work.
     *
     * @param array<string, array<string, mixed>> $references
     */
    private function completedPipeline(array $references): bool
    {
        $plan = $references['execution_plan'] ?? [];
        $pipeline = $plan['pipeline'] ?? null;

        return ($plan['state'] ?? null) === 'prepared'
            && ($plan['stages'] ?? []) !== []
            && is_array($pipeline)
            && ($pipeline['state'] ?? null) === 'complete';
    }

    /**
     * The Attention the bound pipeline waits for, as the manifest's execution_plan reference projects it.
     *
     * @param array<string, array<string, mixed>> $references
     */
    private function pendingAttentionId(array $references): ?string
    {
        $plan = $references['execution_plan'] ?? null;
        $pipeline = is_array($plan) && ($plan['state'] ?? null) === 'prepared' ? ($plan['pipeline'] ?? null) : null;
        if (!is_array($pipeline) || ($pipeline['state'] ?? null) !== 'waiting_for_attention') {
            return null;
        }
        $id = $pipeline['attention_id'] ?? null;

        return is_string($id) && preg_match('/^\S+$/', $id) === 1 ? $id : null;
    }

    /** @param array<string, array<string, mixed>> $references */
    private function rejectedContractDecision(string $taskId, array $references): string
    {
        $revision = $references['contract']['revision'] ?? null;
        $revisionText = is_int($revision) ? sprintf('%d', $revision) : '<rejected-revision>';
        $rejectedBy = $references['contract']['rejected_by'] ?? null;

        return 'a human (' . (is_string($rejectedBy) && $rejectedBy !== '' ? $rejectedBy : 'unknown') . ') rejected Contract revision '
            . $revisionText . ' of ' . $taskId . '; the task stays blocked until a human decides to re-plan it with agent-loop workflow plan '
            . $taskId . ' --supersede --replan-rejected ' . $revisionText . ' --by <named-human> ... (the new revision still needs its own approval)';
    }

    /**
     * @param non-empty-string $executable
     * @param list<string> $arguments
     * @return array{action: string, kind: string, invocation: RunCommandInvocation}
     */
    private function command(
        string $executable,
        array $arguments,
        bool $template = false,
        ?string $kind = null,
    ): array {
        $invocation = new RunCommandInvocation($executable, $arguments, $template);

        return [
            'action' => implode(' ', [$executable, ...$arguments]),
            'kind' => $kind ?? ($template ? RunPolicyEvaluation::KIND_COMMAND_TEMPLATE : RunPolicyEvaluation::KIND_COMMAND),
            'invocation' => $invocation,
        ];
    }

    /** @return array{action: string, kind: string, invocation: ?RunCommandInvocation} */
    private function classifyAction(string $action, mixed $invocation): array
    {
        $typedInvocation = $this->invocationFromReference($invocation);
        if ($typedInvocation !== null) {
            return [
                'action' => $action,
                'kind' => $typedInvocation->template
                    ? RunPolicyEvaluation::KIND_COMMAND_TEMPLATE
                    : RunPolicyEvaluation::KIND_COMMAND,
                'invocation' => $typedInvocation,
            ];
        }
        if ($action === 'none') {
            return ['action' => $action, 'kind' => RunPolicyEvaluation::KIND_NONE, 'invocation' => null];
        }
        if (str_starts_with($action, 'reconcile ')) {
            return ['action' => $action, 'kind' => RunPolicyEvaluation::KIND_HOST_WORK, 'invocation' => null];
        }
        if ($this->isHumanDecisionAction($action)) {
            return ['action' => $action, 'kind' => RunPolicyEvaluation::KIND_DECISION_REQUIRED, 'invocation' => null];
        }
        if (preg_match('/<[A-Za-z0-9_.|:-]+>/', $action) === 1) {
            return ['action' => $action, 'kind' => RunPolicyEvaluation::KIND_COMMAND_TEMPLATE, 'invocation' => null];
        }

        return ['action' => $action, 'kind' => RunPolicyEvaluation::KIND_COMMAND, 'invocation' => null];
    }

    private function invocationFromReference(mixed $value): ?RunCommandInvocation
    {
        if (!is_array($value)) {
            return null;
        }

        $executable = $value['executable'] ?? null;
        $arguments = $value['arguments'] ?? null;
        $template = $value['template'] ?? null;
        if (!is_string($executable) || trim($executable) === '' || !is_array($arguments) || !array_is_list($arguments) || !is_bool($template)) {
            return null;
        }
        foreach ($arguments as $argument) {
            if (!is_string($argument)) {
                return null;
            }
        }

        /** @var non-empty-string $executable */
        /** @var list<string> $arguments */
        return new RunCommandInvocation($executable, $arguments, $template);
    }

    /**
     * The developer interview round before approval (contract.interview = required): the agent records its
     * evidence-grounded questions first, then a named human answers or waives each open one. A question the
     * developer asked the agent comes first, whatever the policy: the agent responds with the evidence it rests on.
     *
     * @param array<string, array<string, mixed>> $references
     * @return array{action: string, kind: string, invocation: ?RunCommandInvocation}|null
     */
    private function interviewStep(string $taskId, array $references): ?array
    {
        if ($this->referenceState($references, 'contract') !== 'candidate') {
            return null;
        }
        $interview = $references['interview'] ?? [];
        $open = is_array($interview['open_question_ids'] ?? null) ? $interview['open_question_ids'] : [];
        $firstOpen = $open[0] ?? null;
        $forAgent = is_array($interview['open_developer_question_ids'] ?? null) ? $interview['open_developer_question_ids'] : [];
        $firstForAgent = $forAgent[0] ?? null;

        return match ($interview['state'] ?? null) {
            'awaiting_agent' => is_string($firstForAgent) ? $this->command(
                'agent-loop',
                ['workflow', 'interview', $taskId, '--respond', $firstForAgent, '--text', '<response>', '--evidence', '<evidence-ref>', '--by', '<actor>'],
                true,
            ) : null,
            'questions_pending' => $this->command(
                'agent-loop',
                ['workflow', 'interview', $taskId, '--questions-file', '<questions-file>', '--by', '<actor>'],
                true,
            ),
            'awaiting_answers' => is_string($firstOpen) ? $this->command(
                'agent-loop',
                ['workflow', 'interview', $taskId, '--answer', $firstOpen, '--text', '<answer>', '--by', '<named-actor>'],
                true,
                RunPolicyEvaluation::KIND_DECISION_REQUIRED,
            ) : null,
            'unreadable' => [
                'action' => 'repair the unreadable developer interview record of ' . $taskId . ' ('
                    . (is_string($interview['reason'] ?? null) ? $interview['reason'] : 'unknown') . ') before approval',
                'kind' => RunPolicyEvaluation::KIND_HOST_WORK,
                'invocation' => null,
            ],
            default => null,
        };
    }

    private function isHumanDecisionAction(string $action): bool
    {
        if (str_starts_with($action, 'agent-loop workflow approve ')) {
            // A delegated approval is the agent's own step under the committed policy.
            return !str_contains($action, ' --delegated ');
        }
        // The developer interview answer is the human's, like the approval it precedes.
        if (str_starts_with($action, 'agent-loop workflow interview ') && str_contains($action, ' --answer ')) {
            return true;
        }

        // Once the exact Contract is approved (by a named human, or by the agent
        // under the committed delegated policy), ordinary review acknowledgement
        // and Learning disposition are delegated task work. They remain explicit,
        // attributable and auditable, but their model-owned actor/status/reason
        // placeholders must not create another human gate.
        return str_contains($action, '--accept-risk ')
            || str_contains($action, '--accept-risk-by ');
    }

    /**
     * @param array<string, array<string, mixed>> $references
     * @param list<array{code: string, owner: string, message: string, repair_action?: string, repair_invocation?: array{executable: non-empty-string, arguments: list<string>, template: bool}}> $disagreements
     * @return array{action: string, kind: string, invocation: ?RunCommandInvocation}
     */
    private function nextAction(
        string $taskId,
        string $state,
        string $mode,
        array $references,
        array $disagreements,
    ): array {
        if ($mode === 'ephemeral') {
            $sessionId = $references['session']['session_id'] ?? null;

            return is_string($sessionId) && $sessionId !== ''
                ? $this->command('agent-loop', ['session', 'close', $sessionId, '--status', 'dropped'])
                : $this->command('agent-loop', ['workflow', 'status', $taskId, '--format=json']);
        }
        if (
            $this->referenceState($references, 'contract') === 'missing'
            && $this->referenceState($references, 'board') === RunManifestProjector::ARCHIVED_COMPLETED
        ) {
            // A human archived the card as completed work: nothing is left to do, and no
            // completion is claimed for Loop either (GH-1325). Restoring the card reopens it.
            return ['action' => 'none', 'kind' => RunPolicyEvaluation::KIND_NONE, 'invocation' => null];
        }
        if ($this->referenceState($references, 'contract') === 'missing') {
            return $this->command(
                'agent-loop',
                ['workflow', 'plan', $taskId, '--by', '<actor>', '--file', '<path>', '--goal', '<goal>', '--validation', '<validation>'],
                true,
            );
        }
        if ($this->referenceState($references, 'contract') === 'rejected') {
            // A change request asks for a revised candidate, which an agent may prepare (it
            // still needs its own approval). A rejection declines the work: only a human may
            // decide to re-plan it, so no agent-fillable invocation is offered (GH-1241).
            if (($references['contract']['rejection_kind'] ?? null) === TaskContract::CHANGE_REQUEST) {
                return $this->command(
                    'agent-loop',
                    ['workflow', 'plan', $taskId, '--supersede', '--by', '<actor>', '--file', '<path>', '--goal', '<goal>', '--validation', '<validation>'],
                    true,
                );
            }

            return [
                'action' => $this->rejectedContractDecision($taskId, $references),
                'kind' => RunPolicyEvaluation::KIND_DECISION_REQUIRED,
                'invocation' => null,
            ];
        }
        if ($this->referenceState($references, 'contract') !== 'approved') {
            $repair = $references['approval']['repair_action'] ?? null;
            if (is_string($repair) && $repair !== '') {
                return $this->classifyAction($repair, $references['approval']['repair_invocation'] ?? null);
            }
            $interview = $this->interviewStep($taskId, $references);
            if ($interview !== null) {
                return $interview;
            }
            $revision = RunApprovalRevisionArgument::fromContractReference($references['contract'] ?? []);
            $contentSha256 = ContractApprovalCommand::contractSha256($references['contract']['content_sha256'] ?? null);
            if (($references['approval']['delegated_approval'] ?? null) === ContractApprovalPolicy::AVAILABLE) {
                // The committed delegated policy lets the acting agent approve this first revision under its own name.
                return $this->command('agent-loop', ContractApprovalCommand::arguments($taskId, $revision, $contentSha256, true), true);
            }

            return $this->command(
                'agent-loop',
                ContractApprovalCommand::arguments($taskId, $revision, $contentSha256),
                true,
                RunPolicyEvaluation::KIND_DECISION_REQUIRED,
            );
        }
        if ($this->referenceState($references, 'approval') !== 'current') {
            return $this->command('agent-loop', ['workflow', 'status', $taskId, '--format=json']);
        }
        if (
            $state === 'incomplete'
            && (
                $mode !== 'governed'
                || !$this->runMatchesCurrentContract($references)
                || $this->referenceState($references, 'session') !== 'active'
                || $this->referenceState($references, 'recall') !== 'compiled'
                || $this->referenceState($references, 'execution_plan') === RunManifestProjector::PLAN_MISSING
            )
        ) {
            return $this->command('agent-loop', ['enter', $taskId]);
        }
        if (in_array($this->referenceState($references, 'execution_contract'), ['missing', 'pending_recall'], true)) {
            return $this->command(
                'agent-loop',
                ['workflow', 'contract', $taskId, '--status', 'ready', '--from', '<l1.md>', '--by', '<actor>'],
                true,
            );
        }
        if (in_array($this->referenceState($references, 'execution_contract'), ['invalid', 'stale'], true)) {
            return $this->command(
                'agent-loop',
                ['workflow', 'contract', $taskId, '--status', 'ready', '--from', '<l1.md>', '--by', '<actor>'],
                true,
            );
        }
        if (in_array($this->referenceState($references, 'execution_contract'), ['blocked', 'rejected'], true)) {
            return [
                'action' => $this->stoppedExecutionContractDecision($taskId, $references),
                'kind' => RunPolicyEvaluation::KIND_DECISION_REQUIRED,
                'invocation' => null,
            ];
        }
        if (
            $this->referenceState($references, 'verification') === 'blocked'
            && $this->isPendingRecoveredExecutionReview($references)
        ) {
            return $this->pipelineCommand($taskId, $references);
        }
        if (
            $this->referenceState($references, 'review') !== 'fail'
            && $this->referenceState($references, 'verification') === 'blocked'
            && $this->isPendingOrdinaryExecutionReview($references)
        ) {
            return $this->pipelineCommand($taskId, $references);
        }

        if (
            $this->referenceState($references, 'review') === 'unacknowledged'
            && $this->referenceState($references, 'verification') === 'blocked'
            && ($references['verification']['gate'] ?? null) === 'execution_review'
        ) {
            return $this->blockedExecutionReviewAction($references);
        }
        if (
            in_array($this->referenceState($references, 'review'), ['missing', 'invalid', 'stale', 'ok', 'warn'], true)
            && $this->referenceState($references, 'verification') === 'blocked'
            && ($references['verification']['gate'] ?? null) === 'execution_review'
            && !$this->isPendingOrdinaryExecutionReview($references)
        ) {
            return $this->blockedExecutionReviewAction($references);
        }

        $reviewState = $this->referenceState($references, 'review');
        if (in_array($reviewState, ['missing', 'invalid', 'stale'], true)) {
            return $this->command('agent-loop', ['finish', $taskId]);
        }
        if ($reviewState === 'unacknowledged') {
            $digest = $this->reviewDigest($references);
            // Only the acknowledgement and the Learning conclusion are open: one finish takes both.
            $learning = $references['verification']['learning_disposition'] ?? null;
            if ($digest !== null && is_array($learning)) {
                $invocation = RunLearningDispositionTemplate::invocation($taskId, ($learning['review_observations'] ?? []) !== [], $digest);

                return $this->command($invocation->executable, $invocation->arguments, $invocation->template);
            }

            return $digest === null
                ? $this->command('agent-loop', ['workflow', 'manifest', $taskId, '--format=json'])
                : $this->command(
                    'agent-loop',
                    ['finish', $taskId, '--reviewed-report-sha256', $digest, '--by', '<actor>'],
                    true,
                );
        }
        if ($reviewState === 'fail') {
            return $this->command('agent-loop', ['review', 'blindspots', $taskId]);
        }
        if (
            $this->referenceState($references, 'verification') === 'blocked'
            && ($references['verification']['gate'] ?? null) === 'recall_outcomes'
        ) {
            $draft = $references['verification']['recall_outcome_draft'] ?? null;
            if (is_string($draft) && $draft !== '') {
                return $this->command(
                    'agent-loop',
                    ['finish', $taskId, '--recall-outcome-draft', $draft, '--by', '<actor>', '--commit', '<commit>'],
                    true,
                );
            }
            $action = $this->referenceAction($references, 'verification');

            return $action === null
                ? $this->command('agent-loop', ['finish', $taskId])
                : $this->classifyAction($action, $references['verification']['action_invocation'] ?? null);
        }
        if (
            $this->referenceState($references, 'verification') === 'blocked'
            && ($references['verification']['gate'] ?? null) === 'execution_review'
        ) {
            return $this->pipelineCommand($taskId, $references);
        }
        if ($this->referenceState($references, 'learning') !== 'decided') {
            // Recorded review observations make no_durable_learning need a
            // reason, so the template names the reason flag.
            $observed = ($references['learning']['review_observations'] ?? $references['verification']['learning_disposition']['review_observations'] ?? []) !== [];
            $invocation = RunLearningDispositionTemplate::invocation($taskId, $observed);

            return $this->command($invocation->executable, $invocation->arguments, $invocation->template);
        }
        if ($this->referenceState($references, 'verification') === 'blocked') {
            $action = $this->referenceAction($references, 'verification');

            return $action === null
                ? $this->command('agent-loop', ['workflow', 'status', $taskId, '--format=json'])
                : $this->classifyAction($action, $references['verification']['action_invocation'] ?? null);
        }
        if ($this->referenceState($references, 'verification') === 'ready') {
            return $this->command('agent-loop', ['finish', $taskId]);
        }
        if (in_array($this->referenceState($references, 'verification'), ['passed', 'accepted_risk'], true)) {
            if (!$this->sessionClosedOrMissing($references)) {
                return $this->command('agent-loop', ['finish', $taskId]);
            }

            return $this->completedRunStep($disagreements);
        }

        return $this->command('agent-loop', ['workflow', 'status', $taskId, '--format=json']);
    }

    /**
     * @param list<array{code: string, owner: string, message: string, repair_action?: string, repair_invocation?: array{executable: non-empty-string, arguments: list<string>, template: bool}}> $disagreements
     * @return array{action: string, kind: string, invocation: ?RunCommandInvocation}
     */
    private function completedRunStep(array $disagreements): array
    {
        foreach ($disagreements as $disagreement) {
            if ($disagreement['code'] === 'board.active_after_run_complete') {
                // The owner's own repair, where one exists, is an executable command (#1406).
                $repair = $disagreement['repair_action'] ?? null;
                if (is_string($repair) && $repair !== '') {
                    return $this->classifyAction($repair, $disagreement['repair_invocation'] ?? null);
                }

                return [
                    'action' => 'reconcile the ' . $disagreement['owner'] . ' task card this completed Run depends on ('
                        . $disagreement['code'] . '): ' . $disagreement['message'],
                    'kind' => RunPolicyEvaluation::KIND_HOST_WORK,
                    'invocation' => null,
                ];
            }
        }

        return ['action' => 'none', 'kind' => RunPolicyEvaluation::KIND_NONE, 'invocation' => null];
    }

    /**
     * The config that decides who approves changed under a Contract that no human approved
     * ({@see ContractApprovalPolicy::unapprovedConfigChange()}).
     *
     * @param array<string, array<string, mixed>> $references
     */
    private function needsHumanForConfigChange(array $references): bool
    {
        return ContractApprovalPolicy::waitsForConfigDecision($references);
    }

    /** @param array<string, array<string, mixed>> $references */
    private function isClosedRun(array $references): bool
    {
        return $this->referenceState($references, 'closure') === 'closed';
    }

    /** @param array<string, array<string, mixed>> $references */
    private function stoppedExecutionContractDecision(string $taskId, array $references): string
    {
        $minimumChange = $references['execution_contract']['minimum_contract_change'] ?? null;
        $detail = is_string($minimumChange) && trim($minimumChange) !== ''
            ? ': ' . trim($minimumChange)
            : '';

        return 'revise the approved Contract for ' . $taskId . ' to satisfy the execution-contract minimum change'
            . $detail . '; persist the complete revised intent with workflow plan --supersede; explicit approval remains required';
    }

    /** @param array<string, array<string, mixed>> $references */
    private function isPendingRecoveredExecutionReview(array $references): bool
    {
        $reason = $references['verification']['reason'] ?? null;

        return ($references['verification']['gate'] ?? null) === 'execution_review'
            && is_string($reason)
            && str_starts_with($reason, 'recovered execution pipeline:');
    }

    /** @param array<string, array<string, mixed>> $references */
    private function isPendingOrdinaryExecutionReview(array $references): bool
    {
        if (($references['verification']['gate'] ?? null) !== 'execution_review') {
            return false;
        }

        $reason = $references['verification']['reason'] ?? null;
        if (!is_string($reason)) {
            return false;
        }

        return $reason === 'independent review pipeline has not started'
            || str_starts_with($reason, 'independent review pipeline is incomplete at stage ')
            || $reason === 'independent review pipeline is waiting for Attention';
    }

    /**
     * @param array<string, array<string, mixed>> $references
     * @return array{action: string, kind: string, invocation: RunCommandInvocation}
     */
    private function pipelineCommand(string $taskId, array $references): array
    {
        $reason = $references['verification']['reason'] ?? null;

        return $this->command('agent-loop', PipelineNextStep::arguments($taskId, is_string($reason) ? $reason : ''));
    }

    /** @param array<string, array<string, mixed>> $references
     *  @return array{action: string, kind: string, invocation: null}
     */
    private function blockedExecutionReviewAction(array $references): array
    {
        $reason = $references['verification']['reason'] ?? null;

        return [
            'action' => 'resolve the blocked independent execution review'
                . (is_string($reason) && trim($reason) !== '' ? ': ' . trim($reason) : '')
                . '; the pipeline has no pending stage to advance, so keep this Run incomplete and use an approved recovery path',
            'kind' => RunPolicyEvaluation::KIND_HOST_WORK,
            'invocation' => null,
        ];
    }

    /** @param array<string, array<string, mixed>> $references */
    private function referenceSummary(array $references): string
    {
        $parts = [];
        foreach ($references as $name => $reference) {
            $state = $reference['state'] ?? null;
            if (is_string($state)) {
                $parts[] = $name . '=' . $state;
            }
        }

        return $parts === [] ? 'no references' : implode(', ', $parts);
    }

    /**
     * @param array<string, array<string, mixed>> $references
     * @param list<array{code: string, owner: string, message: string, repair_action?: string, repair_invocation?: array{executable: non-empty-string, arguments: list<string>, template: bool}}> $disagreements
     * @return list<array{code: string, owner: string, message: string, repair_action?: string}>
     */
    private function blockers(string $state, array $references, array $disagreements): array
    {
        if ($state === 'retired') {
            return [];
        }
        $blockingDisagreements = array_values(array_filter(
            $disagreements,
            static fn (array $d): bool => !in_array($d['code'], self::BOARD_DRIFT_CODES, true),
        ));
        if ($blockingDisagreements !== []) {
            return $blockingDisagreements;
        }
        if ($state !== 'blocked') {
            return [];
        }

        $executionContractState = $this->referenceState($references, 'execution_contract');
        if (in_array($executionContractState, ['blocked', 'rejected', 'invalid', 'stale'], true)) {
            return [[
                'code' => 'execution_contract.' . $executionContractState,
                'owner' => $this->referenceOwner($references, 'execution_contract', 'agent-loop'),
                'message' => $this->referenceReason($references, 'execution_contract')
                    ?? 'Execution contract is ' . $executionContractState . '.',
            ]];
        }
        $verificationState = $this->referenceState($references, 'verification');
        if ($verificationState === 'blocked'
            && ($references['verification']['gate'] ?? null) === 'execution_review') {
            return [[
                'code' => 'verification.execution_review',
                'owner' => $this->referenceOwner($references, 'verification', 'agent-loop'),
                'message' => $this->referenceReason($references, 'verification')
                    ?? 'Independent execution reviews are not current for the candidate.',
            ]];
        }
        // As in the state and the next step, the changed project config comes before a failed review.
        if ($this->referenceState($references, 'review') === 'fail' && !$this->needsHumanForConfigChange($references)) {
            return [[
                'code' => 'review.failed',
                'owner' => $this->referenceOwner($references, 'review', 'agent-recall-compiler'),
                'message' => 'Blind-spot review reported failure.',
            ]];
        }

        if (in_array($verificationState, ['failed', 'blocked', 'invalid'], true)) {
            $gate = $references['verification']['gate'] ?? null;

            return [[
                'code' => 'verification.' . (is_string($gate) && $gate !== '' ? $gate : $verificationState),
                'owner' => $this->referenceOwner($references, 'verification', 'agent-loop'),
                'message' => $this->referenceReason($references, 'verification')
                    ?? 'Verification is ' . $verificationState . '.',
            ]];
        }

        return [[
            'code' => 'lifecycle.blocked',
            'owner' => 'agent-loop',
            'message' => 'Lifecycle policy is blocked by current owner facts.',
        ]];
    }

    /**
     * A Contract-level retirement ends the task when it retired exactly the current revision, with or
     * without a Run, and whatever revision an older Run was bound to.
     *
     * @param array<string, array<string, mixed>> $references
     */
    private function retiresCurrentContract(array $references): bool
    {
        $retiredRevision = $references['retirement']['contract_revision'] ?? null;

        return is_int($retiredRevision)
            && $retiredRevision === ($references['contract']['revision'] ?? null);
    }

    /** @param array<string, array<string, mixed>> $references */
    private function runMatchesCurrentContract(array $references): bool
    {
        $contractRevision = $references['contract']['revision'] ?? null;
        $runRevision = $references['contract']['run_revision'] ?? null;
        if (!is_int($contractRevision) || $runRevision === null) {
            return true;
        }

        return is_int($runRevision) && $runRevision === $contractRevision;
    }

    /**
     * A newer Contract revision that still awaits approval, over a Run bound to an older revision, is the
     * supersession the workflow itself asks for (`workflow plan --supersede`). The mismatch stays visible and
     * blocks mutation, but its resolution is the human approval decision, not host repair work. A Run that is
     * ahead of its Contract is a different, genuinely inconsistent state and keeps routing to repair.
     *
     * @param array{code: string, owner: string, message: string} $disagreement
     * @param array<string, array<string, mixed>> $references
     */
    private function isPendingSupersession(array $disagreement, array $references): bool
    {
        $contractRevision = $references['contract']['revision'] ?? null;
        $runRevision = $references['contract']['run_revision'] ?? null;

        return $disagreement['code'] === 'run.contract_revision_mismatch'
            && is_int($contractRevision)
            && is_int($runRevision)
            && $runRevision < $contractRevision
            && $this->referenceState($references, 'contract') !== 'approved'
            && $this->referenceState($references, 'approval') === 'missing';
    }

    /** @param array<string, array<string, mixed>> $references */
    private function sessionClosedOrMissing(array $references): bool
    {
        return in_array($this->referenceState($references, 'session'), ['missing', 'done', 'dropped'], true);
    }

    /** @param array<string, array<string, mixed>> $references */
    private function reviewDigest(array $references): ?string
    {
        $source = $references['review']['source'] ?? null;
        $digest = is_array($source) ? ($source['sha256'] ?? null) : null;

        return is_string($digest) && preg_match('/^sha256:[a-f0-9]{64}$/', $digest) === 1 ? $digest : null;
    }

    /** @param array<string, array<string, mixed>> $references */
    private function referenceState(array $references, string $name): ?string
    {
        $state = $references[$name]['state'] ?? null;

        return is_string($state) ? $state : null;
    }

    /** @param array<string, array<string, mixed>> $references */
    private function referenceAction(array $references, string $name): ?string
    {
        $action = $references[$name]['action'] ?? null;

        return is_string($action) && $action !== '' ? $action : null;
    }

    /** @param array<string, array<string, mixed>> $references */
    private function referenceReason(array $references, string $name): ?string
    {
        $reason = $references[$name]['reason'] ?? null;

        return is_string($reason) && $reason !== '' ? $reason : null;
    }

    /** @param array<string, array<string, mixed>> $references */
    private function referenceOwner(array $references, string $name, string $fallback): string
    {
        $owner = $references[$name]['owner'] ?? null;

        return is_string($owner) && $owner !== '' ? $owner : $fallback;
    }
}
