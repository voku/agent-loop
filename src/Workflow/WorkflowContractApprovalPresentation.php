<?php

declare(strict_types=1);

namespace voku\AgentLoop\Workflow;

use voku\AgentLoop\Init\InitContractSettings;

/**
 * Typed host projection of the candidate Contract a human is asked to approve.
 * The revision delta is mechanical evidence, not a judgment about the change.
 */
final readonly class WorkflowContractApprovalPresentation
{
    /**
     * @param array{}|array{delegated_approval: string}|array{delegated_approval: string, delegated_approval_reason: string} $delegatedApproval
     *        ContractApprovalPolicy::fields() of this candidate: empty under the plain human policy
     * @param ProjectConfigChange|null $projectConfigChange the change of the project config after the previous revision
     *        was approved; approving this one also accepts it
     * @param TaskContract|null $changeRequested the revision directly before this one, when it came back with a change
     *        request and the comparison goes further back, to the last approved revision
     */
    public function __construct(
        public TaskContract $contract,
        public ?TaskContract $previousRevision,
        public string $action,
        public ?string $headCommit = null,
        public array $delegatedApproval = [],
        public ?ProjectConfigChange $projectConfigChange = null,
        public ?TaskContract $changeRequested = null,
    ) {
    }

    /**
     * What the card says about who may approve; both the subject and the card carry it.
     *
     * @return array{delegated_approval?: string, delegated_approval_reason?: string, project_config_changed?: true, project_config_change?: array<string, mixed>}
     */
    public function approvalPolicyFields(): array
    {
        return $this->delegatedApproval
            + ($this->projectConfigChange === null ? [] : ['project_config_changed' => true, 'project_config_change' => $this->projectConfigChange->toArray()]);
    }

    /** @return array<string, mixed> */
    public function subject(string $contractPath): array
    {
        return [
            'contract_revision' => $this->contract->revision,
            'base_commit' => $this->contract->baseCommit,
            'head_commit' => $this->headCommit,
            'goal' => $this->contract->goal,
            'scope' => $this->contract->scope,
            'non_goals' => $this->contract->nonGoals,
            'acceptance_criteria' => $this->contract->acceptanceCriteria,
            'validation' => $this->contract->validation,
            'behavior_anchors' => $this->contract->behaviorAnchors,
            'operating_prompt_manifest' => $this->contract->operatingPromptManifest,
            'operating_prompts' => $this->contract->operatingPrompts,
            'revision_delta' => $this->revisionDelta(),
            'contract_path' => $contractPath,
        ] + $this->approvalPolicyFields();
    }

    /**
     * The `contract.focused_test_paths` globs committed at this revision's base commit:
     * after approval, files matching one may join through `workflow plan --supersede --add-scope`
     * without a new approval. The same committed config decides that carry, so the card
     * shows what the human actually allows, never the working-tree file.
     *
     * @return array{base_commit: string|null, patterns: list<string>, warnings: list<string>}
     */
    public function committedFocusedTestPaths(string $rootPath): array
    {
        $committed = (new InitContractSettings($rootPath))->committedFocusedTestPatterns($this->contract->baseCommit);

        return [
            'base_commit' => $this->contract->baseCommit,
            'patterns' => array_map(static fn (FocusedTestPathPattern $pattern): string => $pattern->pattern, $committed['patterns']),
            'warnings' => $committed['warnings'],
        ];
    }

    /**
     * @param list<array{id: string, arguments: array<string, bool|int|string>}> $prompts
     * @return list<string>
     */
    public function operatingPromptSummaries(array $prompts): array
    {
        $summaries = [];
        foreach ($prompts as $prompt) {
            $arguments = $prompt['arguments'];
            ksort($arguments, SORT_STRING);
            $summaries[] = $prompt['id'] . ($arguments === [] ? '' : ' ' . json_encode(
                $arguments,
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
            ));
        }

        return $summaries;
    }

    /**
     * @return array{
     *     from_revision: int,
     *     to_revision: int,
     *     previous_was_approved: bool,
     *     previous_approved_by: string|null,
     *     previous_approved_at: string|null,
     *     previous_approval_policy?: 'delegated',
     *     previous_goal: string|null,
     *     previous_rejection_kind: 'rejection'|'change_request'|null,
     *     previous_rejected_by: string|null,
     *     previous_rejection_reason: string|null,
     *     base_commit_change: array{from: string|null, to: string|null}|null,
     *     lists: array<string, array{added: list<string>, removed: list<string>}>,
     *     empty: bool
     * }|null
     */
    public function revisionDelta(): ?array
    {
        if ($this->previousRevision === null) {
            return null;
        }

        $lists = $this->listChanges($this->previousRevision);

        $previousGoal = $this->previousRevision->goal === $this->contract->goal
            ? null
            : $this->previousRevision->goal;

        // A rebase onto a newer main changes only the base commit; it is still a change.
        $baseCommitChange = $this->previousRevision->baseCommit === $this->contract->baseCommit
            ? null
            : ['from' => $this->previousRevision->baseCommit, 'to' => $this->contract->baseCommit];

        $wasApproved = $this->previousRevision->hasRecordedNonReservedApproval();

        return [
            'from_revision' => $this->previousRevision->revision,
            'to_revision' => $this->contract->revision,
            'previous_was_approved' => $wasApproved,
            'previous_approved_by' => $wasApproved ? $this->previousRevision->approvedBy : null,
            'previous_approved_at' => $wasApproved ? $this->previousRevision->approvedAt : null,
            // Only for a delegated approval, so every other delta keeps its shape.
            ...($wasApproved && $this->previousRevision->isDelegatedApproval() ? ['previous_approval_policy' => TaskContract::APPROVAL_POLICY_DELEGATED] : []),
            'previous_goal' => $previousGoal,
            // The archived revision keeps the human decision that ended it, so a
            // later revision can say whether it answers a change request or a rejection.
            'previous_rejection_kind' => $this->previousRevision->rejectedBy === null ? null : $this->previousRevision->rejectionKind,
            'previous_rejected_by' => $this->previousRevision->rejectedBy,
            'previous_rejection_reason' => $this->previousRevision->rejectedBy === null ? null : $this->previousRevision->rejectionReason,
            'base_commit_change' => $baseCommitChange,
            'lists' => $lists,
            'empty' => $previousGoal === null && $baseCommitChange === null && $lists === [],
        ];
    }
    /**
     * @return array<string, array{added: list<string>, removed: list<string>}>
     */
    private function listChanges(TaskContract $previous): array
    {
        $beforePrompts = $this->operatingPromptSummaries($previous->operatingPrompts);
        $afterPrompts = $this->operatingPromptSummaries($this->contract->operatingPrompts);
        // One entry per criterion and command, so that a changed order alone is no change.
        $proofs = static function (TaskContract $contract): array {
            $entries = [];
            foreach ($contract->acceptanceObservations as $observation) {
                foreach ($observation['validations'] as $command) {
                    $entries[] = $observation['acceptance'] . ' -> ' . $command;
                }
            }

            return $entries;
        };
        $comparisons = [
            'Scope' => [$previous->scope, $this->contract->scope],
            'Validation' => [$previous->validation, $this->contract->validation],
            // The heading under which the brief lists these commands.
            'Runs before each review' => [$previous->preReviewValidation, $this->contract->preReviewValidation],
            'Non-goals' => [$previous->nonGoals, $this->contract->nonGoals],
            'Acceptance criteria' => [$previous->acceptanceCriteria, $this->contract->acceptanceCriteria],
            'Proof of acceptance criteria' => [$proofs($previous), $proofs($this->contract)],
            'Behavior anchors' => [$previous->behaviorAnchors, $this->contract->behaviorAnchors],
            'Tags' => [$previous->tags, $this->contract->tags],
            'Surfaces' => [$previous->surfaces, $this->contract->surfaces],
            'Operating prompt manifest' => [
                $previous->operatingPromptManifest === null ? [] : [$previous->operatingPromptManifest],
                $this->contract->operatingPromptManifest === null ? [] : [$this->contract->operatingPromptManifest],
            ],
            'Operating prompts' => [$beforePrompts, $afterPrompts],
        ];

        $changes = [];
        foreach ($comparisons as $label => [$before, $after]) {
            $added = array_values(array_diff($after, $before));
            $removed = array_values(array_diff($before, $after));
            if ($added !== [] || $removed !== []) {
                $changes[$label] = ['added' => $added, 'removed' => $removed];
            }
        }

        $orderChange = $this->promptOrderChange($previous->operatingPrompts, $this->contract->operatingPrompts, $beforePrompts, $afterPrompts);
        if ($orderChange !== null) {
            $changes['Operating prompt order'] = $orderChange;
        }

        return $changes;
    }

    /**
     * @param list<array{id: string, arguments: array<string, bool|int|string>}> $beforePrompts
     * @param list<array{id: string, arguments: array<string, bool|int|string>}> $afterPrompts
     * @param list<string> $before
     * @param list<string> $after
     * @return array{added: list<string>, removed: list<string>}|null
     */
    private function promptOrderChange(array $beforePrompts, array $afterPrompts, array $before, array $after): ?array
    {
        if ($before === $after) {
            return null;
        }

        $beforeIds = array_column($beforePrompts, 'id');
        $afterIds = array_column($afterPrompts, 'id');

        // Added/removed or reconfigured prompts must not mask reordered shared prompts.
        $sharedBefore = array_values(array_intersect($beforeIds, $afterIds));
        $sharedAfter = array_values(array_intersect($afterIds, $beforeIds));
        if ($sharedBefore === $sharedAfter) {
            return null;
        }

        return [
            'added' => [implode(' -> ', $after)],
            'removed' => [implode(' -> ', $before)],
        ];
    }
}
