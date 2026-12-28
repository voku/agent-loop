<?php

declare(strict_types=1);

namespace voku\AgentLoop\Workflow;

use voku\AgentLoop\Run\CanonicalJson;

final readonly class TaskContract
{
    public const string CANDIDATE = 'candidate';
    public const string APPROVED = 'approved';
    public const string REJECTED = 'rejected';
    public const string SUPERSEDED = 'superseded';
    /** A human refused this revision. */
    public const string REJECTION = 'rejection';
    /** A human asked for a revised version of this revision; like a rejection it is never approved. */
    public const string CHANGE_REQUEST = 'change_request';
    public const array REJECTION_KINDS = [self::REJECTION, self::CHANGE_REQUEST];
    /** A scope extension that added only files matching the project's committed focused-test globs. */
    public const string SCOPE_EXTENSION_FOCUSED_TESTS = 'focused_tests';

    /** A revision that only moved its base commit forward, with no approved scope path changed in between. */
    public const string SCOPE_EXTENSION_BASE_REFRESH = 'base_refresh';
    /**
     * The one `approval_policy` value a Contract records: the acting agent approved under its own name because the
     * committed `contract.approval` policy allowed it. An approval without the key was recorded without that policy;
     * it is named and self-asserted, never proof that a human approved.
     */
    public const string APPROVAL_POLICY_DELEGATED = 'delegated';

    /** Who stands as approver of a Contract that `quick` approved by itself. */
    public const string FAST_PATH_APPROVER = 'fast-path-preapproval';

    /** Tags `quick` writes; `fast_path` turns on the micro-task ceilings at finish. */
    public const array FAST_PATH_TAGS = ['fast_path', 'micro_task', 'surgical'];

    /** Non-goals `quick` writes; they state the limits of the fast path, and nobody asked for them. */
    public const array FAST_PATH_NON_GOALS = [
        'No architectural refactoring',
        'No modifications outside declared fast-path scope',
        'No breaking changes',
    ];

    /** Acceptance criteria `quick` writes; they hold for the fast path only and say nothing about the goal. */
    public const array FAST_PATH_ACCEPTANCE_CRITERIA = [
        'Surgical change applied within declared fast-path scope',
        'Required verification passes',
    ];

    /**
     * @param list<string> $scope
     * @param list<string> $nonGoals
     * @param list<string> $validation
     * @param list<string> $tags
     * @param list<string> $behaviorAnchors
     * @param list<array{id: string, arguments: array<string, bool|int|string>}> $operatingPrompts
     * @param list<string> $acceptanceCriteria Required outcomes from the approved task definition.
     *        Their presence is not evidence that they are satisfied.
     * @param list<array{acceptance: string, validations: list<string>}> $acceptanceObservations
     *        Declared observation coverage for acceptance criteria. This is Contract intent, not proof.
     * @param 'rejection'|'change_request'|null $rejectionKind Which human decision ended this revision; null while none did.
     */
    public function __construct(
        public string $taskId,
        public string $goal,
        public array $scope,
        public array $nonGoals,
        public array $validation,
        public string $status,
        public int $revision,
        public string $createdAt,
        public string $updatedAt,
        public string $path,
        public string $plannedBy,
        public ?string $baseCommit = null,
        public array $tags = [],
        public array $behaviorAnchors = [],
        public ?string $operatingPromptManifest = null,
        public array $operatingPrompts = [],
        public ?string $approvedBy = null,
        public ?string $approvedAt = null,
        public array $acceptanceCriteria = [],
        public array $acceptanceObservations = [],
        public ?string $rejectedBy = null,
        public ?string $rejectedAt = null,
        public ?string $rejectionReason = null,
        public ?string $rejectionKind = null,
        /** Who entered the decision, when it was not the decision-maker; attribution, not authentication. */
        public ?string $recordedBy = null,
        /**
         * The earlier revision whose human approval this revision carries, when it only added focused test files or
         * only refreshed its base commit. The approval fields then repeat that revision's decision; no new human
         * approval was recorded.
         */
        public ?int $approvalCarriedFromRevision = null,
        /**
         * For `focused_tests`, `paths` holds every focused test file added since the carried human approval, across
         * chained carries. `coverage_claims`, present only when an agent recorded one, lists which added test claims
         * to cover which acceptance criterion (by its digest); a claim is unverified review input, never evidence or
         * approval. For `base_refresh`, `from_base_commit` is the base the human approved and `to_base_commit` this
         * revision's base; no approved scope path differs between them. `after_validation_failures` marks the one refresh
         * of the chain that followed failed pre-review validation.
         *
         * @var array{kind: string, paths: list<string>, patterns: list<string>, added_by: string, coverage_claims?: list<array{path: string, criterion_sha256: string}>}|array{kind: string, from_base_commit: string, to_base_commit: string, refreshed_by: string, after_validation_failures?: true}|null
         */
        public ?array $scopeExtension = null,
        /**
         * Who retired this rejected revision: a final, attributed end of the task's governed work
         * (`workflow retire --revision`). Only a rejection, never a change request, can be retired.
         */
        public ?string $retiredBy = null,
        public ?string $retiredAt = null,
        public ?string $retirementReason = null,
        /** Who entered the retirement, when it was not the decision-maker; attribution, not authentication. */
        public ?string $retirementRecordedBy = null,
        /**
         * Optional, explicitly approved commands the candidate-validation stages run before review (#1518); empty
         * when the Contract declares none, and then those stages run `validation` exactly as before. `validation`
         * stays the acceptance list that verify requires.
         *
         * @var list<string>
         */
        public array $preReviewValidation = [],
        /**
         * The typed surfaces this revision declares, in ContractSurface canonical order (#1492).
         * They only feed advisory developer hints; they select no reviewer and add no stage.
         *
         * @var list<string>
         */
        public array $surfaces = [],
        public ?string $explanationDigest = null,
        /** `delegated` when the approval was recorded under the delegated policy; null for any other approval or none. */
        public ?string $approvalPolicy = null,
        /**
         * The contentSha256() the approver presented with `--contract-sha256` and the store verified against this
         * content. Null when the approval named no content (bound to the revision number only) or none was recorded.
         * A carried approval keeps the digest of the revision the human approved.
         */
        public ?string $approvedContractSha256 = null,
        /**
         * What the project config held when the Contract got an approval without a human review (`delegated`, or a
         * fast-path task): in the working tree, and as committed at HEAD (null: no such file).
         * `ContractApprovalPolicy::unapprovedConfigChange()` compares it before the Run closes. Null for every other
         * approval, for one that an older version recorded, and when none was recorded.
         *
         * @var array{working_tree: ?string, committed: ?string}|null
         */
        public ?array $approvedProjectConfig = null,
    ) {
    }

    /**
     * How a recorded approval is bound to this Contract's content: `verified` when the approver named the content
     * digest and the store checked it, `unverified` when the approval named only the revision number (any approval
     * recorded before the binding existed, or a command written without it). Null while no approval is recorded.
     * A carried approval reports the binding of the human approval it carries.
     *
     * @return array{status: 'verified', contract_sha256: string}|array{status: 'unverified', reason: string}|null
     */
    public function approvalContentBinding(): ?array
    {
        if ($this->approvedBy === null || $this->approvedAt === null) {
            return null;
        }

        return $this->approvedContractSha256 === null
            ? ['status' => 'unverified', 'reason' => 'The approval named only the revision number, not the Contract content it saw.']
            : ['status' => 'verified', 'contract_sha256' => $this->approvedContractSha256];
    }

    /**
     * What an approval binds besides the revision number: the canonical digest of the Contract's content, without the
     * fields a decision, a retirement or the clock writes. It is equal for a candidate and its approved record, and
     * differs for two checkouts that hold different content under the same revision number. A field added later is
     * covered unless it is listed here, so the digest errs towards refusing an approval rather than binding less.
     */
    public function contentSha256(): string
    {
        $content = array_diff_key($this->toArray(), array_flip([
            'status', 'approved_by', 'approved_at', 'rejected_by', 'rejected_at', 'rejection_reason', 'rejection_kind',
            'created_at', 'updated_at', 'approval_policy', 'recorded_by', 'authority_evidence', 'explanation_digest',
            'approval_carried_from_revision', 'retired_by', 'retired_at', 'retirement_reason', 'retirement_recorded_by',
            'approved_contract_sha256', 'approved_project_config',
        ]));

        return 'sha256:' . hash('sha256', CanonicalJson::pretty($content));
    }

    /**
     * The coverage claims recorded with the focused test files this revision carries (#1263).
     *
     * @return list<array{path: string, criterion_sha256: string}>
     */
    public function coverageClaims(): array
    {
        return $this->scopeExtension['coverage_claims'] ?? [];
    }

    /**
     * The tags a revision keeps when it does not restate them: all of them, except the fast-path tags of a
     * `quick` task. Re-planning is how a fast-path task escalates to a standard Contract, so it must leave the
     * micro-task ceilings behind (#1296); an explicit fast_path tag on the new revision keeps the fast path.
     * `workflow plan --supersede` and TaskContractStore::reviseKeeping() share this rule.
     *
     * @param list<string> $tags
     * @return list<string>
     */
    public static function tagsKeptOnRevision(array $tags): array
    {
        if (!in_array('fast_path', $tags, true)) {
            return $tags;
        }

        return array_values(array_diff($tags, self::FAST_PATH_TAGS));
    }

    /**
     * The non-goals a revision keeps when it does not restate them: all of them, except those `quick` wrote once the
     * revision leaves the fast path. A person would otherwise approve limits that nobody stated.
     *
     * @param list<string> $revisionTags the tags of the new revision
     * @return list<string>
     */
    public function nonGoalsKeptOnRevision(array $revisionTags): array
    {
        return $this->leavesFastPath($revisionTags)
            ? array_values(array_diff($this->nonGoals, self::FAST_PATH_NON_GOALS))
            : $this->nonGoals;
    }

    /**
     * The acceptance criteria a revision keeps when it does not restate them, by the rule of nonGoalsKeptOnRevision().
     *
     * @param list<string> $revisionTags the tags of the new revision
     * @return list<string>
     */
    public function acceptanceCriteriaKeptOnRevision(array $revisionTags): array
    {
        return $this->leavesFastPath($revisionTags)
            ? array_values(array_diff($this->acceptanceCriteria, self::FAST_PATH_ACCEPTANCE_CRITERIA))
            : $this->acceptanceCriteria;
    }

    /** @param list<string> $revisionTags the tags of the new revision */
    private function leavesFastPath(array $revisionTags): bool
    {
        return in_array('fast_path', $this->tags, true) && !in_array('fast_path', $revisionTags, true);
    }

    /** Whether a human retired this rejected revision; a retired revision cannot be re-planned. */
    public function isRetired(): bool
    {
        return $this->retiredBy !== null;
    }

    /**
     * Whether a human declined this revision (GH-1241): it was rejected, not returned with a change
     * request, whether or not it was retired since. A legacy rejection without a kind is a rejection.
     */
    public function isRejection(): bool
    {
        return $this->status === self::REJECTED
            && $this->rejectionKind !== self::CHANGE_REQUEST;
    }

    /**
     * What a person asked for when this revision came back with a change request; null for every other revision.
     *
     * @param array<array-key, mixed> $contract toArray(), or the Contract reference of a manifest
     * @return array{revision: int, requested_by: string, reason_in_own_words: string}|null
     */
    public static function changeRequest(array $contract): ?array
    {
        $revision = $contract['revision'] ?? null;
        $requestedBy = $contract['rejected_by'] ?? null;
        $reason = $contract['rejection_reason'] ?? null;

        return ($contract['rejection_kind'] ?? null) === self::CHANGE_REQUEST && is_int($revision) && is_string($requestedBy) && is_string($reason)
            ? ['revision' => $revision, 'requested_by' => $requestedBy, 'reason_in_own_words' => $reason]
            : null;
    }

    /**
     * Whether a human may still retire this revision (GH-1241): it is a rejection that is not
     * retired yet. TaskContractStore::retireRejected() checks the same conditions under its lock,
     * each with its own refusal message.
     */
    public function isRetirableRejection(): bool
    {
        return $this->isRejection() && !$this->isRetired();
    }

    /**
     * Scope entries that are approved as single files only: the focused test files added since the
     * human approval this revision carries. A directory at one of them is never approved content.
     *
     * @return list<string>
     */
    public function focusedTestFilePaths(): array
    {
        return $this->scopeExtension['paths'] ?? [];
    }

    /** Whether the approval this revision holds (its own or carried) was recorded under the delegated policy. */
    public function isDelegatedApproval(): bool
    {
        return $this->approvalPolicy === self::APPROVAL_POLICY_DELEGATED && $this->approvedBy !== null;
    }

    /** Whether this revision's approval was carried over from an earlier revision rather than recorded for it. */
    public function hasCarriedApproval(): bool
    {
        return $this->approvalCarriedFromRevision !== null;
    }

    /**
     * Why this revision carries an earlier approval: `focused_tests` or `base_refresh` (#1593); null when it holds
     * its own approval or none.
     */
    public function approvalCarryKind(): ?string
    {
        if (!$this->hasCarriedApproval()) {
            return null;
        }
        return $this->scopeExtension['kind'] ?? self::SCOPE_EXTENSION_FOCUSED_TESTS;
    }

    /**
     * Classify recorded approval metadata independently of the current status.
     *
     * Archived, formerly approved revisions have status SUPERSEDED. This
     * classification is evidence for display, not current authorization.
     * A reserved pseudo-actor is never evidence of human approval.
     */
    public function hasRecordedNonReservedApproval(): bool
    {
        $actor = $this->approvedBy === null ? null : trim($this->approvedBy);

        return $actor !== null
            && $actor !== ''
            && $this->approvedAt !== null
            && trim($this->approvedAt) !== ''
            && !str_starts_with($actor, 'standing:');
    }

    /**
     * A reserved pseudo-actor cannot authorize an approved Contract.
     *
     * This does not authenticate ordinary named actors or grant standing authority.
     */
    public function hasNonReservedApproval(): bool
    {
        return $this->status === self::APPROVED
            && $this->hasRecordedNonReservedApproval();
    }

    /** @return list<string> */
    public function uncoveredAcceptanceCriteria(): array
    {
        $covered = [];
        foreach ($this->acceptanceObservations as $observation) {
            $covered[$observation['acceptance']] = true;
        }

        return array_values(array_filter(
            $this->acceptanceCriteria,
            static fn (string $criterion): bool => !isset($covered[$criterion]),
        ));
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'schema_version' => '1.0',
            'kind' => 'task_contract',
            'task_id' => $this->taskId,
            'goal' => $this->goal,
            'scope' => $this->scope,
            'non_goals' => $this->nonGoals,
            'validation' => $this->validation,
        ] + ($this->preReviewValidation === [] ? [] : [
            // Written only when declared, so a Contract without it keeps its exact bytes and source digest.
            'pre_review_validation' => $this->preReviewValidation,
        ]) + [
            'acceptance_criteria' => $this->acceptanceCriteria,
            'acceptance_observations' => $this->acceptanceObservations,
            'tags' => $this->tags,
        ] + ($this->surfaces === [] ? [] : ['surfaces' => $this->surfaces]) + [
            'behavior_anchors' => $this->behaviorAnchors,
            'operating_prompt_manifest' => $this->operatingPromptManifest,
            'operating_prompts' => $this->operatingPrompts,
            'status' => $this->status,
            'revision' => $this->revision,
            'planned_by' => $this->plannedBy,
            'base_commit' => $this->baseCommit,
            'approved_by' => $this->approvedBy,
            'approved_at' => $this->approvedAt,
            'rejected_by' => $this->rejectedBy,
            'rejected_at' => $this->rejectedAt,
            'rejection_reason' => $this->rejectionReason,
            'created_at' => $this->createdAt,
            'updated_at' => $this->updatedAt,
        ] + ($this->rejectionKind === null ? [] : ['rejection_kind' => $this->rejectionKind])
            // Written only when set, so every other Contract keeps its exact bytes and source digest.
            + ($this->approvalPolicy === null ? [] : ['approval_policy' => $this->approvalPolicy])
            + WorkflowActorAttribution::recorderFields($this->recordedBy)
            + ($this->explanationDigest === null ? [] : ['explanation_digest' => $this->explanationDigest])
            + ($this->approvedContractSha256 === null ? [] : ['approved_contract_sha256' => $this->approvedContractSha256])
            + ($this->approvedProjectConfig === null ? [] : ['approved_project_config' => $this->approvedProjectConfig])
            + ($this->approvalCarriedFromRevision === null ? [] : [
                'approval_carried_from_revision' => $this->approvalCarriedFromRevision,
                'scope_extension' => $this->scopeExtension,
            ])
            + ($this->retiredBy === null ? [] : [
                'retired_by' => $this->retiredBy,
                'retired_at' => $this->retiredAt,
                'retirement_reason' => $this->retirementReason,
            ] + ($this->retirementRecordedBy === null ? [] : ['retirement_recorded_by' => $this->retirementRecordedBy]));
    }
}
