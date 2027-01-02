<?php

declare(strict_types=1);

namespace voku\AgentLoop\Workflow;

use Closure;
use DateTimeImmutable;
use DateTimeInterface;
use InvalidArgumentException;
use JsonException;
use RuntimeException;
use voku\AgentLoop\Cli\PrintedCommands;
use voku\AgentLoop\Execution\ExecutionPlan;
use voku\AgentLoop\Execution\ExecutionProfile;
use voku\AgentLoop\Execution\ExecutionProfileName;
use voku\AgentLoop\Execution\ExecutionProfileSelectionStore;
use voku\AgentLoop\Execution\ExecutionProjection;
use voku\AgentLearning\RunLearningDecisionStore;
use voku\AgentLoop\Execution\StageOutcome;
use voku\AgentLoop\Execution\ExecutionStateStore;
use voku\AgentLoop\GitWorkTree;
use voku\AgentLoop\Init\InitConfigLoader;
use voku\AgentLoop\Init\InitContractSettings;
use voku\AgentLoop\Run\CanonicalJson;
use voku\AgentLoop\Run\GovernedRun;
use voku\AgentLoop\Run\GovernedRunStore;
use voku\AgentLoop\Run\RunRetirement;
use voku\AgentLoop\Run\RunRetirementStore;
use voku\AgentLoop\ProjectLayout;
use voku\AgentLoop\Workflow\Transparency\ApprovedScope;

final class TaskContractStore
{
    /**
     * Base refreshes one human approval may carry across its whole revision chain (#1518). Each starts a new Run, so
     * the chain is bounded, and at most one of them may follow pre-review validation failures; the next refresh needs
     * a human approval.
     */
    public const int MAX_BASE_REFRESH_CARRIES = 3;

    /** Exception code of a refused re-planning after a rejection: only a human may decide it (GH-1241). */
    public const int REPLANNING_REQUIRES_HUMAN_DECISION = 1241;
    /** reviseKeeping() was given a revision that is no longer current; re-read the Contract (GH-1546). */
    public const int REVISION_CHANGED_SINCE_SHOWN = 1546;

    /**
     * Whole validation values that only ever come from an unfilled command template: `workflow plan` placeholders
     * and the legacy `...` ellipsis. A command that merely contains one of them stays legitimate.
     */
    private const array VALIDATION_PLACEHOLDERS = ['<goal>', '<validation>', '<cmd>', '...'];

    /**
     * Contract mutation locks this process holds, by lock path, so a nested acquisition does not wait for itself.
     *
     * @var array<string, array{handle: resource, depth: int<1, max>}>
     */
    private static array $heldMutationLocks = [];

    public function __construct(private readonly string $rootPath)
    {
    }

    /**
     * @param list<string> $scope
     * @param list<string> $nonGoals
     * @param list<string> $validation
     * @param list<string> $tags
     * @param list<string> $behaviorAnchors
     * @param list<array{id: string, arguments: array<string, bool|int|string>}> $operatingPrompts
     * @param list<string> $acceptanceCriteria
     * @param list<array{acceptance: string, validations: list<string>}> $acceptanceObservations
     * @param list<string> $preReviewValidation optional commands candidate validation runs before review (#1518)
     * @param list<string> $surfaces
     */
    public function create(
        string $taskId,
        string $goal,
        array $scope,
        array $nonGoals,
        array $validation,
        string $plannedBy,
        ?string $baseCommit = null,
        array $tags = [],
        array $behaviorAnchors = [],
        ?string $operatingPromptManifest = null,
        array $operatingPrompts = [],
        array $acceptanceCriteria = [],
        array $acceptanceObservations = [],
        array $preReviewValidation = [],
        array $surfaces = [],
    ): TaskContract {
        return $this->withMutationLock($taskId, function () use (
            $taskId,
            $goal,
            $scope,
            $nonGoals,
            $validation,
            $plannedBy,
            $baseCommit,
            $tags,
            $behaviorAnchors,
            $operatingPromptManifest,
            $operatingPrompts,
            $acceptanceCriteria,
            $acceptanceObservations,
            $preReviewValidation,
            $surfaces,
        ): TaskContract {
            $plannedBy = WorkflowActorAttribution::normalize($plannedBy, 'plan a Task Contract');
            $this->assertClosableScope($scope);
            if ($this->find($taskId) !== null) {
                throw new RuntimeException('Task ' . $taskId . ' already has a Contract. Use revise instead.');
            }

            $now = $this->now();
            $contract = $this->newContract(
                $taskId,
                $goal,
                $scope,
                $nonGoals,
                $validation,
                TaskContract::CANDIDATE,
                1,
                $now,
                $now,
                $plannedBy,
                $baseCommit,
                $tags,
                $behaviorAnchors,
                $operatingPromptManifest,
                $operatingPrompts,
                $acceptanceCriteria,
                $acceptanceObservations,
                $preReviewValidation,
                $surfaces,
            );
            // Before the Contract exists, so that no other command can see the card and have its record replaced.
            (new BoardCardLinkStore($this->rootPath))->recordStart($taskId);
            $this->write($contract);

            return $contract;
        });
    }

    /**
     * @param list<string> $scope
     * @param list<string> $nonGoals
     * @param list<string> $validation
     * @param list<string> $tags
     * @param list<string> $behaviorAnchors
     * @param list<array{id: string, arguments: array<string, bool|int|string>}> $operatingPrompts
     * @param list<string> $acceptanceCriteria
     * @param list<array{acceptance: string, validations: list<string>}> $acceptanceObservations
     * @param ?int $replanRejectedRevision the exact revision a human rejected, passed as the explicit
     *        decision to re-plan after that rejection; required when the current revision was
     *        rejected (not a change request), refused otherwise (GH-1241)
     * @param list<string> $preReviewValidation optional commands candidate validation runs before review (#1518)
     * @param list<string> $surfaces
     */
    public function revise(
        string $taskId,
        string $goal,
        array $scope,
        array $nonGoals,
        array $validation,
        string $plannedBy,
        ?string $baseCommit = null,
        array $tags = [],
        array $behaviorAnchors = [],
        ?string $operatingPromptManifest = null,
        array $operatingPrompts = [],
        array $acceptanceCriteria = [],
        array $acceptanceObservations = [],
        ?int $replanRejectedRevision = null,
        array $preReviewValidation = [],
        array $surfaces = [],
    ): TaskContract {
        return $this->withMutationLock($taskId, function () use (
            $taskId,
            $goal,
            $scope,
            $nonGoals,
            $validation,
            $plannedBy,
            $baseCommit,
            $tags,
            $behaviorAnchors,
            $operatingPromptManifest,
            $operatingPrompts,
            $acceptanceCriteria,
            $acceptanceObservations,
            $replanRejectedRevision,
            $preReviewValidation,
            $surfaces,
        ): TaskContract {
            $plannedBy = WorkflowActorAttribution::normalize($plannedBy, 'revise a Task Contract');
            $this->assertClosableScope($scope);
            $previous = $this->load($taskId);
            $this->assertReplanningAuthority($previous, $replanRejectedRevision);
            $now = $this->now();
            $contract = $this->newContract(
                $taskId,
                $goal,
                $scope,
                $nonGoals,
                $validation,
                TaskContract::CANDIDATE,
                $previous->revision + 1,
                $now,
                $now,
                $plannedBy,
                $baseCommit,
                $tags,
                $behaviorAnchors,
                $operatingPromptManifest,
                $operatingPrompts,
                $acceptanceCriteria,
                $acceptanceObservations,
                $preReviewValidation,
                $surfaces,
            );
            $this->archive($previous);
            $this->write($contract);

            return $contract;
        });
    }

    /**
     * Revise a Contract while keeping what the caller does not restate, mostly by the rules of
     * `workflow plan --supersede`, so an embedding host (agent-ui) that edits only the plan fields
     * cannot drop the rest. The current revision is read under the same mutation lock that writes the
     * new one. A null $nonGoals or $acceptanceCriteria keeps the current list, without the entries that
     * `quick` wrote (TaskContract::nonGoalsKeptOnRevision(), acceptanceCriteriaKeptOnRevision()). The new revision always
     * keeps the tags (without a `quick` task's fast-path tags, see TaskContract::tagsKeptOnRevision()),
     * behaviour anchors, operating prompts, base commit, pre-review list and surfaces.
     *
     * Where it differs from the CLI: an acceptance observation is kept only while its criterion and all
     * of its validation commands are still part of the revision, and any other one is dropped silently.
     * `workflow plan --supersede` instead keeps every observation of a kept criterion while neither --acceptance nor
     * --acceptance-observation is given, and refuses the revision when one names a removed validation
     * command; when the criteria are restated without --acceptance-observation, it drops all observations,
     * still-valid ones too; and --acceptance-observation without --acceptance replaces all observations
     * with the given ones while keeping the criteria.
     * Focused-test coverage claims are dropped, because only a carried focused-test revision records them.
     * Each drop is named in $warnings, the same out-parameter the carry methods use, so an embedding host
     * can show what the CLI prints (GH-1546).
     *
     * Pass $expectedRevision, the revision the caller showed, so a stale form cannot overwrite a newer
     * revision: when it differs from the current one, nothing is written. Null skips that check.
     * Re-planning authority is checked as in revise().
     *
     * @param list<string> $scope
     * @param list<string> $validation
     * @param ?list<string> $nonGoals
     * @param ?list<string> $acceptanceCriteria
     * @param list<string> $warnings
     *
     * @param-out list<string> $warnings
     */
    public function reviseKeeping(
        string $taskId,
        string $goal,
        array $scope,
        array $validation,
        string $plannedBy,
        ?array $nonGoals = null,
        ?array $acceptanceCriteria = null,
        ?int $replanRejectedRevision = null,
        ?int $expectedRevision = null,
        array &$warnings = [],
    ): TaskContract {
        return $this->withMutationLock($taskId, function () use (
            $taskId,
            $goal,
            $scope,
            $validation,
            $plannedBy,
            $nonGoals,
            $acceptanceCriteria,
            $replanRejectedRevision,
            $expectedRevision,
            &$warnings,
        ): TaskContract {
            $current = $this->load($taskId);
            if ($expectedRevision !== null && $expectedRevision !== $current->revision) {
                throw new RuntimeException(sprintf(
                    'Contract revision changed since it was shown (shown %d, current %d); re-read it and revise again.',
                    $expectedRevision,
                    $current->revision,
                ), self::REVISION_CHANGED_SINCE_SHOWN);
            }
            $tags = TaskContract::tagsKeptOnRevision($current->tags);
            $acceptanceCriteria ??= $current->acceptanceCriteriaKeptOnRevision($tags);
            $keptCriteria = $this->normalizedLines($acceptanceCriteria);
            $keptValidation = $this->normalizedLines($validation);
            $observations = array_values(array_filter(
                $current->acceptanceObservations,
                static fn (array $observation): bool => in_array(trim($observation['acceptance']), $keptCriteria, true)
                    && array_diff(array_map('trim', $observation['validations']), $keptValidation) === [],
            ));
            $droppedObservations = count($current->acceptanceObservations) - count($observations);
            if ($droppedObservations > 0) {
                $warnings[] = sprintf(
                    'the %d acceptance observation(s) of revision %d whose criterion or validation command left the revision are not on the new revision',
                    $droppedObservations,
                    $current->revision,
                );
            }
            if ($current->coverageClaims() !== []) {
                // The wording of `workflow plan --supersede`, so a host and the CLI say the same thing.
                $warnings[] = sprintf(
                    'the %d coverage claim(s) of revision %d are not on the new revision: only a revision that carries a focused-test approval records coverage claims',
                    count($current->coverageClaims()),
                    $current->revision,
                );
            }

            return $this->revise(
                $taskId,
                $goal,
                $scope,
                $nonGoals ?? $current->nonGoalsKeptOnRevision($tags),
                $validation,
                $plannedBy,
                $current->baseCommit,
                $tags,
                $current->behaviorAnchors,
                $current->operatingPromptManifest,
                $current->operatingPrompts,
                $acceptanceCriteria,
                $observations,
                $replanRejectedRevision,
                $current->preReviewValidation,
                $current->surfaces,
            );
        });
    }

    /**
     * A rejection (unlike a change request) declines the work, so the next revision may
     * only be planned when the caller passes the exact rejected revision as the explicit
     * re-planning decision. Checked under the mutation lock; a stale or mismatched
     * revision, or the authorization without a rejection, writes nothing (GH-1241).
     */
    private function assertReplanningAuthority(TaskContract $previous, ?int $replanRejectedRevision): void
    {
        $rejected = $previous->isRejection();
        if ($rejected && $previous->isRetired()) {
            // Retirement is final: the task ends with the retired revision and is never re-planned.
            throw new RuntimeException(sprintf(
                'Contract revision %d of %s was retired by %s at %s; a retired Contract is final and cannot be re-planned.',
                $previous->revision,
                $previous->taskId,
                $previous->retiredBy,
                $previous->retiredAt,
            ));
        }
        if ($rejected && $replanRejectedRevision === null) {
            throw new RuntimeException(code: self::REPLANNING_REQUIRES_HUMAN_DECISION, message: sprintf(
                'Contract revision %d of %s was rejected, not returned with a change request; only a human may decide to re-plan it. '
                . 'Pass that decision explicitly: agent-loop workflow plan %s --supersede --replan-rejected %d --by <named-human> ...',
                $previous->revision,
                $previous->taskId,
                $previous->taskId,
                $previous->revision,
            ));
        }
        if ($replanRejectedRevision === null) {
            return;
        }
        if (!$rejected) {
            throw new RuntimeException(sprintf(
                '--replan-rejected applies only to a rejected Contract; revision %d of %s is %s.',
                $previous->revision,
                $previous->taskId,
                $previous->status === TaskContract::REJECTED ? 'a change request' : $previous->status,
            ));
        }
        if ($replanRejectedRevision !== $previous->revision) {
            throw new RuntimeException(code: self::REPLANNING_REQUIRES_HUMAN_DECISION, message: sprintf(
                '--replan-rejected %d does not name the current rejected revision %d of %s; re-read the Contract and decide again.',
                $replanRejectedRevision,
                $previous->revision,
                $previous->taskId,
            ));
        }
    }

    /**
     * Write the next revision with the current revision's human approval carried
     * over, when the only change is adding focused test files.
     *
     * Eligible only when the current revision holds a named, non-reserved human
     * approval (a carried one counts: it still names that human decision), resolves
     * to the standard execution profile (another selection binds to that revision and
     * must be seen again through workflow approve), its Run, if one exists, is neither
     * retired nor closed and accepts the carried successor (no Learning decision yet, see
     * GovernedRunStore::carriedContinuation()), and every
     * added path is a file path, not an existing directory, matching a focused-test glob
     * declared in `.agent-loop/init.json` as committed at the Contract's base commit.
     * Returns null, and writes nothing, when the change is not eligible, so the caller
     * takes the ordinary candidate path that needs a new approval.
     *
     * The approval fields repeat the earlier decision and the extension records who
     * added which paths under which globs; nothing records a new human approval.
     *
     * Run, retirement, receipt or execution-profile state that cannot be read never carries
     * the approval: the reason is appended to $warnings and null is returned. Warnings about
     * `contract.focused_test_paths` in the committed config are appended whether or not the
     * approval is carried, once the expected revision matches.
     *
     * @param list<string> $additions normalized repository-relative paths not yet in scope
     * @param list<string> $warnings
     * @param list<array{path: string, criterion_sha256: string}> $coverageClaims unverified claims that an added
     *        focused test covers an acceptance criterion; recorded only with a carried revision
     *
     * @param-out list<string> $warnings
     *
     * @throws InvalidArgumentException when an addition is not a normalized repository-relative path, or a
     *         coverage claim names no carried focused test or no acceptance criterion
     */
    public function carryApprovalForFocusedTests(string $taskId, int $expectedRevision, array $additions, string $addedBy, array &$warnings = [], array $coverageClaims = []): ?TaskContract
    {
        foreach ($additions as $addition) {
            if (self::normalizeScopePath($addition) !== $addition) {
                throw new InvalidArgumentException('Focused test scope additions must be normalized repository-relative paths: ' . $addition);
            }
        }

        return $this->withOptionalMutation($taskId, function () use ($taskId, $expectedRevision, $additions, $addedBy, &$warnings, $coverageClaims): ?TaskContract {
            $addedBy = WorkflowActorAttribution::normalize($addedBy, 'revise a Task Contract');
            $previous = $this->load($taskId);
            if ($previous->revision !== $expectedRevision || $additions === []) {
                return null;
            }
            // Read before any refusal, so a committed pattern warning reaches the planner on the
            // candidate path too: it explains why a file did or did not qualify.
            $committed = (new InitContractSettings($this->rootPath))->committedFocusedTestPatterns($previous->baseCommit);
            foreach ($committed['warnings'] as $warning) {
                $warnings[] = self::committedConfigWarning($warning);
            }
            if (!$previous->hasNonReservedApproval() || !$this->delegatedApprovalMayCarry($previous, $warnings)) {
                return null;
            }
            if (!$this->ownerStateAllowsCarry($previous, $warnings)) {
                return null;
            }
            $patterns = $committed['patterns'];
            if ($patterns === []) {
                return null;
            }
            $matchedPatterns = [];
            foreach ($additions as $addition) {
                if (is_dir($this->rootPath . '/' . $addition)) {
                    // A scope entry also covers everything below it; a directory is never one test file.
                    return null;
                }
                $matched = FocusedTestPathPattern::matching($patterns, $addition);
                if ($matched === []) {
                    return null;
                }
                foreach ($matched as $pattern) {
                    $matchedPatterns[$pattern] = true;
                }
            }
            // A chained carry keeps listing the files added since the human approval, so each stays a
            // single-file entry; the patterns that admitted them stay recorded with them.
            foreach ($previous->scopeExtension['patterns'] ?? [] as $pattern) {
                $matchedPatterns[$pattern] = true;
            }
            // A numeric pattern such as "123" becomes an integer array key; persist every pattern as the string it was.
            $patternList = array_map(strval(...), array_keys($matchedPatterns));
            sort($patternList, SORT_STRING);
            $focusedPaths = array_values(array_unique([...$previous->focusedTestFilePaths(), ...$additions]));
            // A chained carry keeps the claims recorded since the human approval, like the paths they name.
            $claims = [...$previous->coverageClaims(), ...$coverageClaims];
            FocusedTestCoverageClaims::assertValid($claims, $focusedPaths, $previous->acceptanceCriteria);
            $scope = [...$previous->scope, ...$additions];
            if ($previous->isDelegatedApproval() && (new ContractApprovalPolicy($this->rootPath))->coversProjectConfig($scope)) {
                // A delegated approval never reaches the configured process: the same rule as config_in_scope.
                $warnings[] = sprintf(
                    'approval was not carried, so this revision needs a human approval: revision %d was approved under the delegated policy, and the added focused-test paths bring %s into the scope',
                    $previous->revision,
                    ProjectLayout::CONFIG_RELATIVE,
                );

                return null;
            }
            $this->assertClosableScope($scope);
            $now = $this->now();
            $candidate = $this->newContract(
                $taskId,
                $previous->goal,
                $scope,
                $previous->nonGoals,
                $previous->validation,
                TaskContract::CANDIDATE,
                $previous->revision + 1,
                $now,
                $now,
                $addedBy,
                $previous->baseCommit,
                $previous->tags,
                $previous->behaviorAnchors,
                $previous->operatingPromptManifest,
                $previous->operatingPrompts,
                $previous->acceptanceCriteria,
                $previous->acceptanceObservations,
                $previous->preReviewValidation,
                $previous->surfaces,
            );
            $carried = new TaskContract(
                $candidate->taskId,
                $candidate->goal,
                $candidate->scope,
                $candidate->nonGoals,
                $candidate->validation,
                TaskContract::APPROVED,
                $candidate->revision,
                $candidate->createdAt,
                $candidate->updatedAt,
                $candidate->path,
                $candidate->plannedBy,
                $candidate->baseCommit,
                $candidate->tags,
                $candidate->behaviorAnchors,
                $candidate->operatingPromptManifest,
                $candidate->operatingPrompts,
                $previous->approvedBy,
                $previous->approvedAt,
                $candidate->acceptanceCriteria,
                $candidate->acceptanceObservations,
                recordedBy: $previous->recordedBy,
                approvalCarriedFromRevision: $previous->approvalCarriedFromRevision ?? $previous->revision,
                scopeExtension: [
                    'kind' => TaskContract::SCOPE_EXTENSION_FOCUSED_TESTS,
                    'paths' => $focusedPaths,
                    'patterns' => $patternList,
                    'added_by' => $addedBy,
                    ...($claims === [] ? [] : ['coverage_claims' => $claims]),
                ],
                preReviewValidation: $candidate->preReviewValidation,
                surfaces: $candidate->surfaces,
                approvalPolicy: $previous->approvalPolicy,
                approvedContractSha256: $previous->approvedContractSha256,
                approvedProjectConfig: $previous->approvedProjectConfig,
            );
            if (!$this->runContinuationAllowsCarry($previous, $carried, $warnings)) {
                return null;
            }
            $this->archive($previous);
            $this->write($carried);

            return $carried;
        });
    }

    /**
     * Write the next revision with the current revision's human approval carried over, when the only change is a
     * newer base commit (#1518, finding.2026-11-29.f8fae5): a mechanical refresh after the target branch moved.
     *
     * Eligible only when the current revision holds a named, non-reserved human approval that is its own or was
     * carried by an earlier base refresh (a focused-test carry keeps its own approval path), the new base descends
     * from the current one, no approved scope path and not the committed `.agent-loop/init.json` differs between
     * the two bases, and the owner state allows a carry as for focused tests (an open Run, the standard profile, no
     * reviewer override). The carried revision starts a new Run; it never continues the Run of the old base.
     * Returns null, and writes nothing, when the change is not eligible; the reason is appended to $warnings, so the
     * caller takes the ordinary candidate path that needs a new approval.
     *
     * @param list<string> $warnings
     *
     * @param-out list<string> $warnings
     */
    public function carryApprovalForBaseRefresh(string $taskId, int $expectedRevision, string $baseCommit, string $refreshedBy, array &$warnings = []): ?TaskContract
    {
        return $this->withOptionalMutation($taskId, function () use ($taskId, $expectedRevision, $baseCommit, $refreshedBy, &$warnings): ?TaskContract {
            $refreshedBy = WorkflowActorAttribution::normalize($refreshedBy, 'revise a Task Contract');
            $previous = $this->load($taskId);
            if ($previous->revision !== $expectedRevision || !$previous->hasNonReservedApproval()) {
                return null;
            }
            $notCarried = static function (string $why) use (&$warnings): null {
                $warnings[] = 'approval was not carried, so this revision needs a human approval: ' . $why;

                return null;
            };
            $previousExtension = $previous->scopeExtension;
            if ($previous->hasCarriedApproval() && ($previousExtension['kind'] ?? null) !== TaskContract::SCOPE_EXTENSION_BASE_REFRESH) {
                return $notCarried(sprintf('revision %d carries a focused-test approval, which a base refresh does not extend', $previous->revision));
            }
            $from = $previous->baseCommit === null ? null : GitWorkTree::resolveCommit($this->rootPath, $previous->baseCommit);
            $to = GitWorkTree::resolveCommit($this->rootPath, $baseCommit);
            if ($from === null || $to === null) {
                return $notCarried('the current or the new base commit cannot be resolved');
            }
            if ($from === $to || !$this->delegatedApprovalMayCarry($previous, $warnings)) {
                return null;
            }
            if (!GitWorkTree::isAncestor($this->rootPath, $from, $to)) {
                return $notCarried(sprintf('the new base %s does not descend from the approved base %s', $to, $from));
            }
            if (!GitWorkTree::pathsUnchangedBetween($this->rootPath, $from, $to, [...$previous->scope, ProjectLayout::CONFIG_RELATIVE])) {
                return $notCarried(sprintf('an approved scope path or %s changed between %s and %s', ProjectLayout::CONFIG_RELATIVE, $from, $to));
            }
            // A refresh follows a target branch that moved: an empty commit, or one only this checkout holds, is no reason.
            if (!GitWorkTree::treesDiffer($this->rootPath, $from, $to)) {
                return $notCarried(sprintf('the new base %s holds the same tree as the approved base %s', $to, $from));
            }
            if (!GitWorkTree::publishedOnRemote($this->rootPath, $to)) {
                return $notCarried(sprintf('no remote-tracking branch contains the new base %s, so it is no published upstream state', $to));
            }
            try {
                $chain = $this->baseRefreshChain($previous);
            } catch (RuntimeException $exception) {
                return $notCarried('an archived Contract revision cannot be read: ' . $exception->getMessage());
            }
            if (count($chain) >= self::MAX_BASE_REFRESH_CARRIES) {
                return $notCarried(sprintf('the approval of revision %d already carried %d base refreshes', $previous->approvalCarriedFromRevision ?? $previous->revision, self::MAX_BASE_REFRESH_CARRIES));
            }
            $afterValidationFailures = false;
            try {
                $refusal = $this->baseRefreshRunRefusal($previous, $afterValidationFailures);
            } catch (RuntimeException $exception) {
                $refusal = 'the task\'s governed Run state cannot be read: ' . $exception->getMessage();
            }
            if ($refusal !== null) {
                return $notCarried($refusal);
            }
            if ($afterValidationFailures) {
                foreach ($chain as $refreshed) {
                    if (($refreshed->scopeExtension['after_validation_failures'] ?? false) === true) {
                        return $notCarried(sprintf('revision %d already carried the approval across a base refresh after pre-review validation failures', $refreshed->revision));
                    }
                }
            }
            $warningCount = count($warnings);
            if (!$this->ownerStateAllowsCarry($previous, $warnings)) {
                // An unreadable owner file already explained itself; otherwise name the owner state that stopped it.
                return count($warnings) > $warningCount ? null : $notCarried(sprintf(
                    'the task\'s Run is closed or retired, or a human selected an execution profile or reviewers for revision %d',
                    $previous->revision,
                ));
            }
            $now = $this->now();
            $candidate = $this->newContract(
                $taskId,
                $previous->goal,
                $previous->scope,
                $previous->nonGoals,
                $previous->validation,
                TaskContract::CANDIDATE,
                $previous->revision + 1,
                $now,
                $now,
                $refreshedBy,
                $to,
                $previous->tags,
                $previous->behaviorAnchors,
                $previous->operatingPromptManifest,
                $previous->operatingPrompts,
                $previous->acceptanceCriteria,
                $previous->acceptanceObservations,
                $previous->preReviewValidation,
                $previous->surfaces,
            );
            $carried = new TaskContract(
                $candidate->taskId,
                $candidate->goal,
                $candidate->scope,
                $candidate->nonGoals,
                $candidate->validation,
                TaskContract::APPROVED,
                $candidate->revision,
                $candidate->createdAt,
                $candidate->updatedAt,
                $candidate->path,
                $candidate->plannedBy,
                $candidate->baseCommit,
                $candidate->tags,
                $candidate->behaviorAnchors,
                $candidate->operatingPromptManifest,
                $candidate->operatingPrompts,
                $previous->approvedBy,
                $previous->approvedAt,
                $candidate->acceptanceCriteria,
                $candidate->acceptanceObservations,
                recordedBy: $previous->recordedBy,
                approvalCarriedFromRevision: $previous->approvalCarriedFromRevision ?? $previous->revision,
                scopeExtension: [
                    'kind' => TaskContract::SCOPE_EXTENSION_BASE_REFRESH,
                    // A chained refresh keeps naming the base the human approved.
                    'from_base_commit' => is_string($previousExtension['from_base_commit'] ?? null) ? $previousExtension['from_base_commit'] : $from,
                    'to_base_commit' => $to,
                    'refreshed_by' => $refreshedBy,
                    // Recorded on the revision, so a new Run cannot reset the one refresh allowed after failures.
                    ...($afterValidationFailures ? ['after_validation_failures' => true] : []),
                ],
                preReviewValidation: $candidate->preReviewValidation,
                surfaces: $candidate->surfaces,
                approvalPolicy: $previous->approvalPolicy,
                approvedContractSha256: $previous->approvedContractSha256,
                approvedProjectConfig: $previous->approvedProjectConfig,
            );
            if (!$this->runContinuationAllowsCarry($previous, $carried, $warnings)) {
                return null;
            }
            $this->archive($previous);
            $this->write($carried);

            return $carried;
        });
    }

    /**
     * The base-refresh revisions carried from the human approval `$previous` works under, oldest first; empty when
     * `$previous` holds that approval itself.
     *
     * @return list<TaskContract>
     */
    private function baseRefreshChain(TaskContract $previous): array
    {
        $approvedRevision = $previous->approvalCarriedFromRevision;
        if ($approvedRevision === null) {
            return [];
        }

        return array_values(array_filter(
            [...$this->supersededRevisions($previous->taskId), $previous],
            static fn (TaskContract $revision): bool => $revision->revision > $approvedRevision
                && ($revision->scopeExtension['kind'] ?? null) === TaskContract::SCOPE_EXTENSION_BASE_REFRESH,
        ));
    }

    /**
     * Why the task's current Run must not be replaced under a carried approval, or null when it may: a new Run starts
     * with fresh repair and review budgets, so a pending Attention, a review that already requested changes, a failed
     * verify or another failed stage, a blocked or clarification result, or a recorded Learning decision stays with
     * the human, never with a base refresh. Failed pre-review validation alone does not refuse; `$afterValidationFailures`
     * then says so, and the caller allows that only once per human approval.
     */
    private function baseRefreshRunRefusal(TaskContract $previous, bool &$afterValidationFailures): ?string
    {
        $run = (new GovernedRunStore($this->rootPath))->find($previous->taskId);
        if ($run === null) {
            return null;
        }
        $state = (new ExecutionStateStore($this->rootPath))->find($previous->taskId);
        if ($state !== null && $state->runId === $run->runId) {
            if ($state->attention !== null) {
                return sprintf('governed Run %s is waiting for Attention %s', $run->runId, $state->attention->id);
            }
            foreach ($state->history as $accepted) {
                $result = $accepted->result;
                if ($result->outcome === StageOutcome::CHANGES_REQUIRED) {
                    return sprintf('a review in governed Run %s already requested changes, and a new Run would restart its review budget', $run->runId);
                }
                if ($result->outcome === StageOutcome::BLOCKED || $result->outcome === StageOutcome::NEEDS_CLARIFICATION) {
                    return sprintf('stage %s of governed Run %s ended %s', $result->stageId, $run->runId, $result->outcome->value);
                }
                if ($result->outcome === StageOutcome::FAILED) {
                    if (!ExecutionProfile::isCandidateValidationStage($result->stageId)) {
                        return sprintf('stage %s failed in governed Run %s', $result->stageId, $run->runId);
                    }
                    $afterValidationFailures = true;
                }
            }
        }
        if ((new RunLearningDecisionStore(WorkflowLearningRoot::forRun($this->rootPath, $run)))->find($run->runId) !== null) {
            return sprintf('governed Run %s recorded its Learning decision', $run->runId);
        }

        return null;
    }

    /**
     * A delegated approval is carried only while HEAD still commits `contract.approval: delegated`; once the project
     * switched back, the next revision is an ordinary candidate for a human. Any other approval carries as before.
     *
     * @param list<string> $warnings
     *
     * @param-out list<string> $warnings
     */
    private function delegatedApprovalMayCarry(TaskContract $previous, array &$warnings): bool
    {
        if (!$previous->isDelegatedApproval()
            || (new InitContractSettings($this->rootPath))->committedApproval(GitWorkTree::headCommit($this->rootPath))['mode'] === InitContractSettings::APPROVAL_DELEGATED) {
            return true;
        }
        $warnings[] = sprintf(
            'approval was not carried, so this revision needs a human approval: revision %d was approved under the delegated policy, and contract.approval is no longer "delegated" in %s as committed at HEAD',
            $previous->revision,
            ProjectLayout::CONFIG_RELATIVE,
        );

        return false;
    }

    /** A config warning as `workflow plan` prints it: its own `[WARN] ` prefix dropped, the committed source named. */
    private static function committedConfigWarning(string $warning): string
    {
        $message = str_starts_with($warning, '[WARN] ') ? substr($warning, strlen('[WARN] ')) : $warning;

        return $message . ' (in ' . ProjectLayout::CONFIG_RELATIVE . ' as committed at the Contract base commit)';
    }

    /**
     * Keep a human action bound to the approved revision while it records its
     * owner transition. Contract revisions use the same mutation lock.
     *
     * `$revision` is the revision the execution is bound to: the current one, or,
     * for a Run that continued under a carried approval (#1263), the anchor
     * revision its execution plan keeps.
     *
     * @param callable(TaskContract): ExecutionProjection $operation
     */
    public function withApprovedRevision(string $taskId, int $revision, callable $operation): ExecutionProjection
    {
        $lock = $this->acquireMutationLock($taskId);
        try {
            $contract = $this->load($taskId);
            $boundRevision = $contract->revision === $revision
                || (new GovernedRunStore($this->rootPath))->findForContract($contract)?->executionAnchorRevision() === $revision;
            if (!$boundRevision || !$contract->hasNonReservedApproval()) {
                throw new RuntimeException('ATTENTION_RESOLUTION_STALE: approved Contract revision changed.');
            }

            return $operation($contract);
        } finally {
            $this->releaseMutationLock($lock);
        }
    }

    /**
     * Continue the governed Run through `$operation` on the current revision while holding the Contract
     * mutation lock, so no other revision can be written until it returns (#1263). Refuses when the current
     * revision is not `$revision` and approved. The lock is re-entrant within this process, but `$operation` may
     * prepare an execution plan only after it has written the continued Run, since prepare() refuses a Run that
     * differs from run.json. withExecutionPlanLock() is the intended nesting for plan preparation under this lock.
     *
     * @param Closure(TaskContract): GovernedRun $operation
     */
    public function withCurrentRevision(string $taskId, int $revision, Closure $operation): GovernedRun
    {
        $lock = $this->acquireMutationLock($taskId);
        try {
            $contract = $this->load($taskId);
            if ($contract->revision !== $revision || !$contract->hasNonReservedApproval()) {
                throw new RuntimeException(sprintf(
                    'Contract %s is no longer at approved revision %d; run enter again.',
                    $taskId,
                    $revision,
                ));
            }

            return $operation($contract);
        } finally {
            $this->releaseMutationLock($lock);
        }
    }

    /**
     * Prepare an execution plan through `$operation` while holding the Contract mutation lock, so neither a
     * Contract revision nor a Run continuation (#1263) can be committed between the plan's re-check of the
     * Run it binds and its write. The lock is re-entrant within this process.
     *
     * @param Closure(): ExecutionPlan $operation
     */
    public function withExecutionPlanLock(string $taskId, Closure $operation): ExecutionPlan
    {
        $lock = $this->acquireMutationLock($taskId);
        try {
            return $operation();
        } finally {
            $this->releaseMutationLock($lock);
        }
    }

    /**
     * Run $operation under the Contract mutation lock of $taskId, so a change to state bound to the Contract (the
     * developer interview round) and a Contract transition (approval) never interleave.
     *
     * @param Closure(): ContractInterview $operation
     */
    public function withContractLock(string $taskId, Closure $operation): ContractInterview
    {
        $lock = $this->acquireMutationLock($taskId);
        try {
            return $operation();
        } finally {
            $this->releaseMutationLock($lock);
        }
    }

    /**
     * Record the approval of the exact candidate revision. With `$delegated`, the acting agent records it under its own
     * name: ContractApprovalPolicy decides under the mutation lock, a refusal (`DELEGATED_APPROVAL_REFUSED`) writes
     * nothing, and the record says `approval_policy: delegated`. An agent never records a delegated approval for
     * someone else, so `$recordedBy` is refused with it. `$contractSha256`, when given, must equal the candidate's
     * TaskContract::contentSha256(): the approver approves the content they were shown, not only its revision number,
     * which another checkout can reuse for other content. An approval without it is still accepted, and records no
     * `approved_contract_sha256`.
     */
    public function approve(string $taskId, string $by, int $expectedRevision, ?string $expectedHead = null, ?string $recordedBy = null, ?string $explanation = null, bool $delegated = false, ?string $contractSha256 = null): TaskContract
    {
        if ($contractSha256 !== null && preg_match('/\Asha256:[a-f0-9]{64}\z/D', $contractSha256) !== 1) {
            throw new RuntimeException('--contract-sha256 must be sha256:<64 lowercase hex>, as the approval command printed it. Nothing was approved.');
        }
        $recordedBy = WorkflowActorAttribution::recorder($recordedBy);
        if (str_starts_with(trim($by), 'standing:')) {
            throw new RuntimeException('The standing: actor prefix is reserved and cannot approve a Task Contract.');
        }
        if ($delegated && $recordedBy !== null) {
            throw new RuntimeException('A delegated approval is recorded by the approving agent under its own name; --recorded-by is refused with --delegated.');
        }

        return $this->withMutationLock($taskId, function () use ($taskId, $by, $expectedRevision, $expectedHead, $recordedBy, $explanation, $delegated, $contractSha256): TaskContract {
            $this->assertExpectedHead($expectedHead);
            $contract = $this->load($taskId);
            if ($expectedRevision !== $contract->revision) {
                throw new RuntimeException(sprintf(
                    'Contract revision changed since it was reviewed (reviewed %d, current %d); re-read it and approve again.',
                    $expectedRevision,
                    $contract->revision,
                ));
            }
            if ($contractSha256 !== null && !hash_equals($contract->contentSha256(), $contractSha256)) {
                throw new RuntimeException(sprintf(
                    'Contract revision %d of %s here has other content than the one that was reviewed (reviewed %s, current %s); nothing was approved. Show the current Contract and approve it with the command it prints.',
                    $contract->revision,
                    $taskId,
                    $contractSha256,
                    $contract->contentSha256(),
                ));
            }
            if ($contract->approvedBy !== null && str_starts_with(trim($contract->approvedBy), 'standing:')) {
                throw new RuntimeException(
                    'Persisted Contract approval uses a reserved standing: actor; revise the Contract before named approval.',
                );
            }
            if ($contract->status === TaskContract::APPROVED && $contract->approvedBy !== null && $contract->approvedAt !== null) {
                if ($recordedBy !== null && $recordedBy !== $contract->recordedBy) {
                    throw new RuntimeException(sprintf(
                        'Contract revision %d is already approved with a different recorder; the existing approval is kept unchanged.',
                        $contract->revision,
                    ));
                }

                return $contract;
            }
            if ($contract->status !== TaskContract::CANDIDATE) {
                throw new RuntimeException(sprintf('Contract revision %d is not awaiting approval.', $contract->revision));
            }

            $by = trim($by);
            if ($by === '') {
                throw new RuntimeException('Contract approval requires --by <actor>.');
            }
            $this->assertCandidateDoesNotGiveTheTaskUp($contract, 'Contract approval');
            // Checked under the same lock that guards the interview round, so no question can open in between.
            $interviewRefusal = (new ContractInterviewGate($this->rootPath))->refusal($contract);
            if ($interviewRefusal !== null) {
                throw new RuntimeException('Contract approval is not a currently available human action: ' . $interviewRefusal);
            }
            if ($delegated) {
                $policy = (new ContractApprovalPolicy($this->rootPath))->evaluate($contract);
                if (!$policy['delegated']) {
                    throw new RuntimeException(ContractApprovalPolicy::refusal($contract, $policy['reason'] ?? ContractApprovalPolicy::NOT_DELEGATED));
                }
            }
            $fastPath = in_array('fast_path', $contract->tags, true);
            if ($fastPath && (new ContractApprovalPolicy($this->rootPath))->coversProjectConfig($contract->scope)) {
                throw new RuntimeException(ContractApprovalPolicy::fastPathRefusal($taskId));
            }
            $now = $this->now();
            $approved = new TaskContract(
                $contract->taskId,
                $contract->goal,
                $contract->scope,
                $contract->nonGoals,
                $contract->validation,
                TaskContract::APPROVED,
                $contract->revision,
                $contract->createdAt,
                $now,
                $contract->path,
                $contract->plannedBy,
                $contract->baseCommit,
                $contract->tags,
                $contract->behaviorAnchors,
                $contract->operatingPromptManifest,
                $contract->operatingPrompts,
                $by,
                $now,
                $contract->acceptanceCriteria,
                $contract->acceptanceObservations,
                recordedBy: $recordedBy,
                preReviewValidation: $contract->preReviewValidation,
                surfaces: $contract->surfaces,
                explanationDigest: $this->verifiedExplanation($taskId, $explanation)->digest,
                approvalPolicy: $delegated ? TaskContract::APPROVAL_POLICY_DELEGATED : null,
                approvedContractSha256: $contractSha256,
                approvedProjectConfig: $delegated || $fastPath ? (new ContractApprovalPolicy($this->rootPath))->projectConfig() : null,
            );
            $this->write($approved);

            return $approved;
        });
    }

    /** Optional context only. A stale, missing or unreadable version grants no authority. */
    private function verifiedExplanation(string $taskId, ?string $digest): Explanation\ExplanationReference
    {
        if ($digest === null) {
            return Explanation\ExplanationReference::unverified();
        }
        try {
            $surface = Explanation\DecisionExplanationSurface::forTask($this->rootPath, $taskId, $digest);
        } catch (\Throwable) {
            return Explanation\ExplanationReference::unavailable();
        }

        return $surface?->binding->isCurrent() === true && ($surface->binding->declared['type'] ?? null) === 'contract_approval'
            ? Explanation\ExplanationReference::archived($digest) : Explanation\ExplanationReference::unverified();
    }

    public function reject(
        string $taskId,
        string $by,
        int $expectedRevision,
        string $reason,
        ?string $expectedHead = null,
        string $kind = TaskContract::REJECTION,
        ?string $recordedBy = null,
        ?string $explanation = null,
    ): TaskContract {
        $recordedBy = WorkflowActorAttribution::recorder($recordedBy);
        if (!in_array($kind, TaskContract::REJECTION_KINDS, true)) {
            throw new RuntimeException('Unsupported Contract rejection kind: ' . $kind . '.');
        }
        $by = trim($by);
        $reason = trim($reason);
        if ($by === '' || str_starts_with($by, 'standing:') || $reason === '' || strlen($reason) > 4000) {
            throw new RuntimeException('Contract rejection requires a named human actor and a reason of at most 4000 bytes.');
        }

        return $this->withMutationLock($taskId, function () use ($taskId, $by, $expectedRevision, $reason, $expectedHead, $kind, $recordedBy, $explanation): TaskContract {
            $this->assertExpectedHead($expectedHead);
            $contract = $this->load($taskId);
            if ($contract->revision !== $expectedRevision || $contract->status !== TaskContract::CANDIDATE) {
                throw new RuntimeException('Contract revision changed or is not awaiting a decision; reload before rejecting.');
            }
            if ($kind === TaskContract::CHANGE_REQUEST) {
                // A plain rejection stays legal: it is the printed step of giving the task up.
                $this->assertCandidateDoesNotGiveTheTaskUp($contract, 'A change request');
            }
            $now = $this->now();
            $rejected = new TaskContract(
                $contract->taskId,
                $contract->goal,
                $contract->scope,
                $contract->nonGoals,
                $contract->validation,
                TaskContract::REJECTED,
                $contract->revision,
                $contract->createdAt,
                $now,
                $contract->path,
                $contract->plannedBy,
                $contract->baseCommit,
                $contract->tags,
                $contract->behaviorAnchors,
                $contract->operatingPromptManifest,
                $contract->operatingPrompts,
                null,
                null,
                $contract->acceptanceCriteria,
                $contract->acceptanceObservations,
                $by,
                $now,
                $reason,
                $kind,
                $recordedBy,
                preReviewValidation: $contract->preReviewValidation,
                surfaces: $contract->surfaces,
                explanationDigest: $this->verifiedExplanation($taskId, $explanation)->digest,
            );
            $this->write($rejected);

            return $rejected;
        });
    }

    /**
     * Retire the current, rejected Contract revision: a human's final, attributed decision that the
     * declined work ends here, with or without a governed Run (GH-1241). Only `abandoned` applies,
     * and only to a rejection, never to a change request, candidate, approved or superseded revision.
     * When a Run for an older revision is still open, its retirement is recorded in the same call,
     * so no Run is left open under a retired Contract. Checked under the mutation lock; a refusal
     * writes nothing.
     *
     * @return array{contract: TaskContract, run_retirement: ?RunRetirement}
     */
    public function retireRejected(
        string $taskId,
        int $expectedRevision,
        string $status,
        string $reason,
        string $by,
        ?string $recordedBy = null,
    ): array {
        if ($status !== 'abandoned') {
            throw new RuntimeException('A rejected Contract revision can only be retired as abandoned; superseded applies to a Run overtaken by later work.');
        }
        $by = WorkflowActorAttribution::normalize($by, 'retire a Task Contract');
        $recordedBy = WorkflowActorAttribution::recorder($recordedBy);
        $reason = trim($reason);
        if ($reason === '' || strlen($reason) > 4000) {
            throw new RuntimeException('Contract retirement requires a reason of at most 4000 bytes.');
        }

        $lock = $this->acquireMutationLock($taskId);
        try {
            $contract = $this->load($taskId);
            if ($contract->revision !== $expectedRevision) {
                throw new RuntimeException(sprintf(
                    '--revision %d does not name the current Contract revision %d of %s; re-read the Contract and decide again.',
                    $expectedRevision,
                    $contract->revision,
                    $taskId,
                ));
            }
            if ($contract->status !== TaskContract::REJECTED) {
                throw new RuntimeException(sprintf(
                    'Only a rejected Contract revision can be retired; revision %d of %s is %s.',
                    $contract->revision,
                    $taskId,
                    $contract->status,
                ));
            }
            if ($contract->rejectionKind === TaskContract::CHANGE_REQUEST) {
                throw new RuntimeException(sprintf(
                    'Contract revision %d of %s was returned with a change request, not rejected; plan the revised candidate with agent-loop workflow plan %s --supersede ... instead of retiring it.',
                    $contract->revision,
                    $taskId,
                    $taskId,
                ));
            }
            if ($contract->isRetired()) {
                throw new RuntimeException(sprintf(
                    'Contract revision %d of %s is already retired by %s at %s.',
                    $contract->revision,
                    $taskId,
                    $contract->retiredBy,
                    $contract->retiredAt,
                ));
            }
            $run = (new GovernedRunStore($this->rootPath))->find($taskId);
            $runRetirement = $run !== null && $this->runStillOpenFor($contract)
                ? (new RunRetirementStore($this->rootPath))->record($run, $status, $reason, $by)
                : null;
            $now = $this->now();
            $retired = new TaskContract(
                $contract->taskId,
                $contract->goal,
                $contract->scope,
                $contract->nonGoals,
                $contract->validation,
                $contract->status,
                $contract->revision,
                $contract->createdAt,
                $now,
                $contract->path,
                $contract->plannedBy,
                $contract->baseCommit,
                $contract->tags,
                $contract->behaviorAnchors,
                $contract->operatingPromptManifest,
                $contract->operatingPrompts,
                null,
                null,
                $contract->acceptanceCriteria,
                $contract->acceptanceObservations,
                $contract->rejectedBy,
                $contract->rejectedAt,
                $contract->rejectionReason,
                $contract->rejectionKind,
                $contract->recordedBy,
                retiredBy: $by,
                retiredAt: $now,
                retirementReason: $reason,
                retirementRecordedBy: $recordedBy,
                explanationDigest: $contract->explanationDigest,
                preReviewValidation: $contract->preReviewValidation,
                surfaces: $contract->surfaces,
            );
            $this->write($retired);

            return ['contract' => $retired, 'run_retirement' => $runRetirement];
        } finally {
            $this->releaseMutationLock($lock);
        }
    }

    private function assertExpectedHead(?string $expectedHead): void
    {
        if ($expectedHead !== null && (preg_match('/^[a-f0-9]{40,64}$/D', $expectedHead) !== 1 || !hash_equals($expectedHead, \voku\AgentLoop\GitWorkTree::headCommit($this->rootPath) ?? ''))) {
            throw new RuntimeException('Repository HEAD changed since the decision was reviewed.');
        }
    }

    /**
     * Refuse scope the implementation snapshot can never accept, before the
     * Contract is written: otherwise only `finish` reports it, after approval.
     *
     * @param list<string> $scope
     */
    private function assertClosableScope(array $scope): void
    {
        foreach ($this->normalizedLines($scope) as $path) {
            if (ImplementationSnapshot::refusesScopeAsMetadata($this->rootPath, $path)) {
                throw new RuntimeException(
                    'Contract scope is workflow/dependency metadata, not implementation content: ' . $path
                    . '. The implementation snapshot refuses it at finish whatever the task does with it, so this Contract could never close;'
                    . ' scope the implementation files the task changes instead.',
                );
            }
        }
    }

    public function find(string $taskId): ?TaskContract
    {
        $path = $this->path($taskId);
        if (!is_file($path)) {
            return null;
        }

        $contents = file_get_contents($path);
        if (!is_string($contents)) {
            throw new RuntimeException('Unable to read Contract artifact: ' . $path);
        }

        return $this->decode($contents, $path, $taskId);
    }

    /**
     * The ids of every task that has a current Contract, sorted. Callers that need the Contracts themselves read each
     * with find(), so a damaged artifact surfaces as that call's error instead of being skipped here.
     *
     * @return list<string>
     */
    public function taskIds(): array
    {
        $paths = glob((new ProjectLayout($this->rootPath))->contractsRoot() . '/*/contract.json');
        if ($paths === false) {
            return [];
        }
        $ids = array_map(static fn (string $path): string => basename(dirname($path)), $paths);
        sort($ids);

        return $ids;
    }

    public function load(string $taskId): TaskContract
    {
        return $this->find($taskId) ?? throw new RuntimeException('No Contract exists for task ' . $taskId . '.');
    }

    public function path(string $taskId): string
    {
        return (new ProjectLayout($this->rootPath))->contractPath($taskId);
    }

    /**
     * Every superseded revision of one task's Contract, oldest first.
     *
     * `revise()` has always archived the revision it replaces, in full and
     * including who approved it, but nothing could read those back. The
     * decision that needs them most is the next approval: a human asked to
     * approve revision 2 has already approved revision 1, and without the
     * earlier revision neither this package nor a consumer can say what
     * changed. The alternative was for consumers to read the archive
     * directory themselves, which is exactly the private-layout coupling the
     * store exists to prevent.
     *
     * An archive that cannot be read is reported as unreadable rather than
     * skipped: a partial history would silently understate what changed.
     *
     * @return list<TaskContract> archived revisions, ascending by revision
     */
    public function supersededRevisions(string $taskId): array
    {
        $layout = new ProjectLayout($this->rootPath);
        $directory = $layout->contractHistoryRoot($taskId);
        if (!is_dir($directory)) {
            return [];
        }

        $paths = glob($directory . '/contract.*.json');
        if ($paths === false) {
            throw new RuntimeException('Unable to enumerate archived Contract revisions: ' . $directory);
        }
        sort($paths, SORT_STRING);

        $revisions = [];
        foreach ($paths as $candidatePath) {
            $path = $layout->contractHistoryFile($taskId, basename($candidatePath));
            $contents = file_get_contents($path);
            if (!is_string($contents)) {
                throw new RuntimeException('Unable to read archived Contract artifact: ' . $path);
            }
            $revisions[] = $this->decode($contents, $path, $taskId);
        }

        usort(
            $revisions,
            static fn (TaskContract $left, TaskContract $right): int => $left->revision <=> $right->revision,
        );

        return $revisions;
    }

    private function archive(TaskContract $contract): void
    {
        $layout = new ProjectLayout($this->rootPath);
        $directory = $layout->contractHistoryRoot($contract->taskId);
        $this->makeDirectory($directory);
        $archivePath = $layout->contractHistoryFile(
            $contract->taskId,
            sprintf('contract.%03d.json', $contract->revision),
        );
        $superseded = new TaskContract(
            $contract->taskId,
            $contract->goal,
            $contract->scope,
            $contract->nonGoals,
            $contract->validation,
            TaskContract::SUPERSEDED,
            $contract->revision,
            $contract->createdAt,
            $this->now(),
            $archivePath,
            $contract->plannedBy,
            $contract->baseCommit,
            $contract->tags,
            $contract->behaviorAnchors,
            $contract->operatingPromptManifest,
            $contract->operatingPrompts,
            $contract->approvedBy,
            $contract->approvedAt,
            $contract->acceptanceCriteria,
            $contract->acceptanceObservations,
            $contract->rejectedBy,
            $contract->rejectedAt,
            $contract->rejectionReason,
            $contract->rejectionKind,
            $contract->recordedBy,
            $contract->approvalCarriedFromRevision,
            $contract->scopeExtension,
            preReviewValidation: $contract->preReviewValidation,
            surfaces: $contract->surfaces,
            explanationDigest: $contract->explanationDigest,
            approvalPolicy: $contract->approvalPolicy,
            approvedContractSha256: $contract->approvedContractSha256,
            approvedProjectConfig: $contract->approvedProjectConfig,
        );
        $this->atomicWrite($superseded->path, CanonicalJson::pretty($superseded->toArray()));
    }

    /**
     * @param list<string> $scope
     * @param list<string> $nonGoals
     * @param list<string> $validation
     * @param list<string> $tags
     * @param list<string> $behaviorAnchors
     * @param list<array{id: string, arguments: array<string, bool|int|string>}> $operatingPrompts
     * @param list<string> $acceptanceCriteria
     * @param list<array{acceptance: string, validations: list<string>}> $acceptanceObservations
     * @param list<string> $preReviewValidation
     * @param list<string> $surfaces
     */
    private function newContract(
        string $taskId,
        string $goal,
        array $scope,
        array $nonGoals,
        array $validation,
        string $status,
        int $revision,
        string $createdAt,
        string $updatedAt,
        string $plannedBy,
        ?string $baseCommit,
        array $tags,
        array $behaviorAnchors,
        ?string $operatingPromptManifest,
        array $operatingPrompts,
        array $acceptanceCriteria,
        array $acceptanceObservations,
        array $preReviewValidation = [],
        array $surfaces = [],
    ): TaskContract {
        $goal = trim($goal);
        if ($goal === '') {
            throw new RuntimeException('A Contract requires a non-empty --goal.');
        }
        $scope = $this->normalizedLines($scope);
        $nonGoals = $this->normalizedLines($nonGoals);
        $validation = $this->normalizedLines($validation);
        $tags = $this->normalizedLines($tags);
        $behaviorAnchors = $this->normalizedLines($behaviorAnchors);
        $acceptanceCriteria = $this->normalizedLines($acceptanceCriteria);
        if ($scope === []) {
            throw new RuntimeException('A Contract requires at least one scope path.');
        }
        if ($validation === []) {
            throw new RuntimeException('A Contract requires at least one validation command.');
        }
        foreach ($validation as $command) {
            if (in_array($command, self::VALIDATION_PLACEHOLDERS, true)) {
                throw new RuntimeException(sprintf(
                    'A Contract validation command must be a real command, not the template placeholder %s; replace it with the command that proves the change, for example composer ci.',
                    $command,
                ));
            }
        }
        $preReviewValidation = $this->preReviewValidationLines($preReviewValidation);

        $acceptanceObservations = $this->normalizedAcceptanceObservations(
            $acceptanceObservations,
            $acceptanceCriteria,
            $validation,
        );

        $operatingPromptManifest = $this->optionalString($operatingPromptManifest);
        $operatingPrompts = $this->normalizedOperatingPrompts($operatingPrompts);
        if ($operatingPrompts !== [] && $operatingPromptManifest === null) {
            throw new RuntimeException('A Contract with operating prompts requires an explicit operating-prompt manifest path.');
        }

        return new TaskContract(
            $taskId,
            $goal,
            $scope,
            $nonGoals,
            $validation,
            $status,
            $revision,
            $createdAt,
            $updatedAt,
            $this->path($taskId),
            $plannedBy,
            $this->resolvedBaseCommit($baseCommit),
            $tags,
            $behaviorAnchors,
            $operatingPromptManifest,
            $operatingPrompts,
            acceptanceCriteria: $acceptanceCriteria,
            acceptanceObservations: $acceptanceObservations,
            preReviewValidation: $preReviewValidation,
            surfaces: ContractSurface::canonical($surfaces),
        );
    }

    /**
     * The optional pre-review validation list (#1518): each entry a real, non-empty command. Unlike `validation`, a
     * blank entry is refused rather than dropped, so an approver never sees fewer commands than were declared.
     *
     * @param list<string> $commands
     * @return list<string>
     */
    private function preReviewValidationLines(array $commands): array
    {
        $lines = [];
        foreach ($commands as $command) {
            $command = trim($command);
            if ($command === '') {
                throw new RuntimeException('A Contract pre-review validation command must not be empty.');
            }
            if (in_array($command, self::VALIDATION_PLACEHOLDERS, true)) {
                throw new RuntimeException(sprintf(
                    'A Contract pre-review validation command must be a real command, not the template placeholder %s.',
                    $command,
                ));
            }
            $lines[] = $command;
        }

        return array_values(array_unique($lines));
    }

    /**
     * Resolve before writing a Contract or archiving an approved revision.
     * A non-Git project retains its historical behavior.
     */
    private function resolvedBaseCommit(?string $baseCommit): ?string
    {
        $baseCommit = $this->optionalString($baseCommit);
        if ($baseCommit === null || !GitWorkTree::detected($this->rootPath)) {
            return $baseCommit;
        }

        return GitWorkTree::resolveCommit($this->rootPath, $baseCommit)
            ?? throw new RuntimeException(
                'Contract base_commit must resolve to exactly one Git commit before planning: ' . $baseCommit,
            );
    }

    private function write(TaskContract $contract): void
    {
        $this->makeDirectory(dirname($contract->path));
        $this->atomicWrite($contract->path, CanonicalJson::pretty($contract->toArray()));
        (new BoardCardLinkStore($this->rootPath))->recordCard($contract->taskId);
    }

    /**
     * Whether the Run and execution-profile state let a carried approval stand. State that cannot be
     * read is not proof that the work is still open, so it refuses the carry and says why.
     *
     * @param list<string> $warnings
     *
     * @param-out list<string> $warnings
     */
    private function ownerStateAllowsCarry(TaskContract $previous, array &$warnings): bool
    {
        try {
            // A human retired the Run, or it was closed: a successor needs a human approval, and a
            // carried one must not reopen the task. A profile selection binds to its exact revision: the
            // replacement Run would silently fall back to standard, so a human who chose another profile
            // must see it again through workflow approve.
            // A task reviewer override binds to its revision the same way, so it is not carried silently either.
            $selections = new ExecutionProfileSelectionStore($this->rootPath);

            return $this->runStillOpenFor($previous)
                && $selections->resolve($previous) === ExecutionProfileName::STANDARD
                && $selections->resolveReviewers($previous) === null;
        } catch (RuntimeException $exception) {
            $warnings[] = 'approval was not carried, so this revision needs a human approval: ' . $exception->getMessage();
        }

        return false;
    }

    /**
     * Whether the task's current Run lets `$carried` succeed it (GovernedRunStore::carriedContinuation()): a
     * Run that recorded its Learning decision, for example, needs a human approval for any successor, so the
     * planner gets an ordinary candidate instead of a carried revision that enter would refuse.
     *
     * @param list<string> $warnings
     *
     * @param-out list<string> $warnings
     */
    private function runContinuationAllowsCarry(TaskContract $previous, TaskContract $carried, array &$warnings): bool
    {
        try {
            $runs = new GovernedRunStore($this->rootPath);
            $run = $runs->find($previous->taskId);
            if ($run !== null) {
                $runs->carriedContinuation($run, $carried, [...$this->supersededRevisions($previous->taskId), $previous]);
            }

            return true;
        } catch (RuntimeException $exception) {
            $warnings[] = 'approval was not carried, so this revision needs a human approval: ' . $exception->getMessage();
        }

        return false;
    }

    /**
     * Normalize one repository-relative scope path, refusing paths that escape or ambiguously address
     * the repository (absolute, empty, `.` or `..` segments).
     *
     * @throws InvalidArgumentException
     */
    public static function normalizeScopePath(string $path): string
    {
        $path = trim(str_replace('\\', '/', $path));
        if (str_starts_with($path, './')) {
            $path = substr($path, 2);
        }
        if ($path === '' || str_starts_with($path, '/') || preg_match('/^[A-Za-z]:/', $path) === 1) {
            throw new InvalidArgumentException('Workflow scope must be repository-relative: ' . $path);
        }
        if (str_ends_with($path, '/')) {
            $path = substr($path, 0, -1);
        }
        if ($path === '') {
            throw new InvalidArgumentException('Workflow scope must be repository-relative.');
        }
        foreach (explode('/', $path) as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                throw new InvalidArgumentException('Workflow scope escapes or ambiguously addresses the repository: ' . $path);
            }
        }

        return $path;
    }

    /**
     * Whether the task's governed work is still open: no Run yet and none retired, or a Run that has not
     * ended by the authoritative rule {@see TaskValidity::runEnded()}: neither retired by a human nor closed
     * (closed is read from the durable verification receipt that close writes for that Run).
     *
     * The Session is working memory and decides nothing here (#1482): a Session marked done without that
     * receipt, or pruned after close, does not end a governed Run.
     */
    public function runStillOpenFor(TaskContract $contract): bool
    {
        $run = (new GovernedRunStore($this->rootPath))->find($contract->taskId);
        if ($run === null) {
            return (new RunRetirementStore($this->rootPath))->find($contract->taskId) === null;
        }

        return !TaskValidity::runEnded($this->rootPath, $run);
    }

    /**
     * #1482: refuses, before any write, to approve or take a change request on a candidate that is a step of giving
     * the task up. That is a candidate the board no longer wants (its linked card is archived as dropped or has
     * vanished) and that task validity asks about. Approving it, or asking for a revised candidate to approve, would
     * revive the work the board dropped.
     * The same rule as WorkflowHumanDecisionService::availableActions(), checked here under the mutation lock for
     * every caller. A board whose card state cannot be read refuses too, naming the read error (fail closed).
     */
    private function assertCandidateDoesNotGiveTheTaskUp(TaskContract $contract, string $action): void
    {
        $code = TaskValidity::candidateGiveUpCode($this->rootPath, $contract);
        if ($code === null) {
            return;
        }
        if (str_starts_with($code, TaskValidity::BOARD_UNREADABLE)) {
            // Fail closed (#1482): an unread card may be one the board dropped.
            throw new RuntimeException(sprintf(
                '%s refused (%s): the board card of %s could not be read, so whether candidate revision %d gives the task up is unknown; repair the board and decide again, or reject it.',
                $action,
                $code,
                $contract->taskId,
                $contract->revision,
            ));
        }

        throw new RuntimeException(sprintf(
            '%s refused (%s): the board no longer wants %s (task validity), so candidate revision %d is only a step of giving the task up; reject it as printed, or restore or recreate the card and plan again.',
            $action,
            $code,
            $contract->taskId,
            $contract->revision,
        ));
    }

    /** @param Closure(): ?TaskContract $operation */
    private function withOptionalMutation(string $taskId, Closure $operation): ?TaskContract
    {
        $lock = $this->acquireMutationLock($taskId);
        try {
            return $operation();
        } finally {
            $this->releaseMutationLock($lock);
        }
    }

    /**
     * Serializes Contract writes so approval revision checks and replacements
     * cannot race with creation or supersession.
     *
     * @param Closure(): TaskContract $operation
     */
    private function withMutationLock(string $taskId, Closure $operation): TaskContract
    {
        $lock = $this->acquireMutationLock($taskId);
        try {
            return $operation();
        } finally {
            $this->releaseMutationLock($lock);
        }
    }

    /**
     * Take the Contract mutation lock and return its path, which releaseMutationLock() takes. The flock is held
     * per open file description, so a second acquisition in the same process would wait for itself: a nested
     * acquisition (an execution plan prepared inside withApprovedRevision(), for example) only counts a depth.
     */
    private function acquireMutationLock(string $taskId): string
    {
        $contractsRoot = (new ProjectLayout($this->rootPath))->contractsRoot();
        $this->makeDirectory($contractsRoot);
        $resolvedContractsRoot = realpath($contractsRoot);
        if (!is_string($resolvedContractsRoot)) {
            throw new RuntimeException('Unable to resolve Contract root for mutation lock: ' . $contractsRoot);
        }

        $path = $resolvedContractsRoot . DIRECTORY_SEPARATOR . '.contract-mutation-' . hash('sha256', $taskId) . '.lock';
        if (isset(self::$heldMutationLocks[$path])) {
            ++self::$heldMutationLocks[$path]['depth'];

            return $path;
        }
        $handle = fopen($path, 'c+b');
        if (!is_resource($handle)) {
            throw new RuntimeException('Unable to open Contract mutation lock: ' . $path);
        }
        clearstatcache(true, $path);
        $opened = fstat($handle);
        $current = lstat($path);
        if (!is_array($opened)
            || !is_array($current)
            || ($opened['mode'] & 0170000) !== 0100000
            || ($current['mode'] & 0170000) !== 0100000
            || $opened['dev'] !== $current['dev']
            || $opened['ino'] !== $current['ino']) {
            fclose($handle);
            throw new RuntimeException('Contract mutation lock is not a stable regular file: ' . $path);
        }
        if (!flock($handle, LOCK_EX)) {
            fclose($handle);
            throw new RuntimeException('Unable to acquire Contract mutation lock: ' . $path);
        }
        self::$heldMutationLocks[$path] = ['handle' => $handle, 'depth' => 1];

        return $path;
    }

    /** Release one acquisition of the lock at `$path`; the flock is released with the outermost one. */
    private function releaseMutationLock(string $path): void
    {
        $held = self::$heldMutationLocks[$path] ?? throw new RuntimeException('Contract mutation lock is not held: ' . $path);
        if ($held['depth'] > 1) {
            self::$heldMutationLocks[$path] = ['handle' => $held['handle'], 'depth' => $held['depth'] - 1];

            return;
        }
        unset(self::$heldMutationLocks[$path]);
        flock($held['handle'], LOCK_UN);
        fclose($held['handle']);
    }

    private function decode(string $json, string $path, string $expectedTaskId): TaskContract
    {
        try {
            $data = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new RuntimeException('Invalid Contract JSON in ' . $path . ': ' . $exception->getMessage(), 0, $exception);
        }
        if (!is_array($data) || ($data['schema_version'] ?? null) !== '1.0' || ($data['kind'] ?? null) !== 'task_contract') {
            throw new RuntimeException('Unsupported Contract schema in ' . $path . '.');
        }
        PrintedCommands::keep($data);
        $taskId = $this->requiredString($data, 'task_id', $path);
        if ($taskId !== $expectedTaskId) {
            throw new RuntimeException('Contract task id does not match its requested task: ' . $path);
        }
        $status = $this->requiredString($data, 'status', $path);
        if (!in_array($status, [TaskContract::CANDIDATE, TaskContract::APPROVED, TaskContract::REJECTED, TaskContract::SUPERSEDED], true)) {
            throw new RuntimeException('Unsupported Contract status in ' . $path . ': ' . InitConfigLoader::untrustedValue($status));
        }
        $revision = $data['revision'] ?? null;
        if (!is_int($revision) || $revision < 1) {
            throw new RuntimeException('Contract revision must be a positive integer in ' . $path . '.');
        }

        $scope = $this->listField($data, 'scope', $path, true);
        $nonGoals = $this->listField($data, 'non_goals', $path);
        $validation = $this->listField($data, 'validation', $path, true);
        // Absent on every Contract that declares none; written only non-empty, so an empty list is refused.
        $preReviewValidation = array_key_exists('pre_review_validation', $data)
            ? $this->listField($data, 'pre_review_validation', $path, true)
            : [];
        $acceptanceCriteria = $this->listField($data, 'acceptance_criteria', $path);
        $acceptanceObservations = $this->acceptanceObservationsField($data, $path, $acceptanceCriteria, $validation);
        $tags = $this->listField($data, 'tags', $path);
        $surfaces = $this->surfacesField($data, $path);
        $behaviorAnchors = $this->listField($data, 'behavior_anchors', $path);
        $operatingPrompts = $this->operatingPromptsField($data, $path);
        $manifest = $this->optionalStringField($data, 'operating_prompt_manifest', $path);
        if ($operatingPrompts !== [] && $manifest === null) {
            throw new RuntimeException('Contract operating prompts require operating_prompt_manifest in ' . $path . '.');
        }
        $approvedBy = $this->optionalStringField($data, 'approved_by', $path);
        $approvedAt = $this->optionalStringField($data, 'approved_at', $path);
        $rejectedBy = $this->optionalStringField($data, 'rejected_by', $path);
        $rejectedAt = $this->optionalStringField($data, 'rejected_at', $path);
        $rejectionReason = $this->optionalStringField($data, 'rejection_reason', $path);
        $rawRejectionKind = array_key_exists('rejection_kind', $data) ? $data['rejection_kind'] : null;
        $rejectionKind = match (true) {
            // Contracts written before rejection_kind existed recorded only rejections.
            $rawRejectionKind === null => $rejectedBy === null ? null : TaskContract::REJECTION,
            $rejectedBy !== null && $rawRejectionKind === TaskContract::REJECTION => TaskContract::REJECTION,
            $rejectedBy !== null && $rawRejectionKind === TaskContract::CHANGE_REQUEST => TaskContract::CHANGE_REQUEST,
            default => throw new RuntimeException('Contract has an unknown or orphaned rejection_kind in ' . $path . '.'),
        };
        if ($status === TaskContract::REJECTED && ($rejectedBy === null || $rejectedAt === null || $rejectionReason === null || $approvedBy !== null || $approvedAt !== null || str_starts_with($rejectedBy, 'standing:'))) {
            throw new RuntimeException('Rejected Contract has invalid rejection or approval metadata in ' . $path . '.');
        }
        if (in_array($status, [TaskContract::CANDIDATE, TaskContract::APPROVED], true) && ($rejectedBy !== null || $rejectedAt !== null || $rejectionReason !== null)) {
            throw new RuntimeException('Contract contains stale rejection metadata in ' . $path . '.');
        }
        if ($status === TaskContract::APPROVED && ($approvedBy === null || $approvedAt === null)) {
            throw new RuntimeException('Approved Contract is missing approval metadata in ' . $path . '.');
        }
        if ($status === TaskContract::APPROVED && str_starts_with($approvedBy, 'standing:')) {
            // Keep the artifact readable for audit and revise(), but make the
            // persisted pseudo-actor incapable of authorizing current work.
            $status = TaskContract::SUPERSEDED;
        }
        if ($status === TaskContract::CANDIDATE && ($approvedBy !== null || $approvedAt !== null)) {
            throw new RuntimeException('Candidate Contract contains stale approval metadata in ' . $path . '.');
        }
        $recordedBy = WorkflowActorAttribution::recorderFromRecord($data, $path);
        if ($recordedBy !== null && $approvedBy === null && $rejectedBy === null) {
            // A recorder only ever accompanies a recorded decision.
            throw new RuntimeException('Contract names a recorder without a recorded decision in ' . $path . '.');
        }
        if ($status === TaskContract::APPROVED && str_starts_with(trim($approvedBy), 'standing:')) {
            // A pre-upgrade pseudo-actor cannot authorize a current approval.
            // Keep the original artifact and actor metadata readable for audit and revise(),
            // but expose a non-approved state to all direct status consumers.
            $status = TaskContract::SUPERSEDED;
        }
        $approvalPolicy = null;
        if (array_key_exists('approval_policy', $data)) {
            // Only a recorded approval carries the policy it was recorded under, and only `delegated` is ever written.
            if ($data['approval_policy'] !== TaskContract::APPROVAL_POLICY_DELEGATED || $approvedBy === null) {
                throw new RuntimeException('Contract has an unknown or orphaned approval_policy in ' . $path . '.');
            }
            $approvalPolicy = TaskContract::APPROVAL_POLICY_DELEGATED;
        }
        [$carriedFrom, $scopeExtension] = $this->carriedApprovalFields($data, $path, $status, $revision, $scope, $approvedBy, $approvedAt, $acceptanceCriteria);
        [$retiredBy, $retiredAt, $retirementReason, $retirementRecordedBy] = $this->retirementFields($data, $path, $status, $rejectionKind);

        return new TaskContract(
            $taskId,
            $this->requiredString($data, 'goal', $path),
            $scope,
            $nonGoals,
            $validation,
            $status,
            $revision,
            $this->requiredString($data, 'created_at', $path),
            $this->requiredString($data, 'updated_at', $path),
            $path,
            $this->requiredString($data, 'planned_by', $path),
            $this->optionalStringField($data, 'base_commit', $path),
            $tags,
            $behaviorAnchors,
            $manifest,
            $operatingPrompts,
            $approvedBy,
            $approvedAt,
            $acceptanceCriteria,
            $acceptanceObservations,
            $rejectedBy,
            $rejectedAt,
            $rejectionReason,
            $rejectionKind,
            $recordedBy,
            $carriedFrom,
            $scopeExtension,
            $retiredBy,
            $retiredAt,
            $retirementReason,
            $retirementRecordedBy,
            $preReviewValidation,
            $surfaces,
            is_string($data['explanation_digest'] ?? null) && preg_match('/\Asha256:[a-f0-9]{64}\z/', $data['explanation_digest']) === 1 ? $data['explanation_digest'] : null,
            $approvalPolicy,
            $this->approvedContractSha256($data, $path, $approvedBy),
            $this->approvedProjectConfig($data, $path, $approvedBy),
        );
    }

    /**
     * The content digest a recorded approval was verified against. It only accompanies an approval, so a malformed or
     * orphaned value fails closed instead of reading as an unbound approval.
     *
     * @param array<string, mixed> $data
     */
    private function approvedContractSha256(array $data, string $path, ?string $approvedBy): ?string
    {
        if (!array_key_exists('approved_contract_sha256', $data)) {
            return null;
        }
        $digest = $data['approved_contract_sha256'];
        if ($approvedBy === null || !is_string($digest) || preg_match('/\Asha256:[a-f0-9]{64}\z/D', $digest) !== 1) {
            throw new RuntimeException('Contract has a malformed or orphaned approved_contract_sha256 in ' . $path . '.');
        }

        return $digest;
    }

    /**
     * The project config an approval was recorded with. Like the content digest it only accompanies an approval, and a
     * malformed value fails closed.
     *
     * @param array<string, mixed> $data
     *
     * @return array{working_tree: ?string, committed: ?string}|null
     */
    private function approvedProjectConfig(array $data, string $path, ?string $approvedBy): ?array
    {
        if (!array_key_exists('approved_project_config', $data)) {
            return null;
        }
        $config = is_array($data['approved_project_config']) ? $data['approved_project_config'] : [];
        $digest = static fn (string $key): ?string => is_string($config[$key] ?? null) && preg_match('/\Asha256:[a-f0-9]{64}\z/D', $config[$key]) === 1 ? $config[$key] : null;
        $read = ['working_tree' => $digest('working_tree'), 'committed' => $digest('committed')];
        ksort($config);
        if ($approvedBy === null || $config !== ['committed' => $read['committed'], 'working_tree' => $read['working_tree']]) {
            throw new RuntimeException('Contract has a malformed or orphaned approved_project_config in ' . $path . '.');
        }

        return $read;
    }

    /**
     * Read a Contract-level retirement, failing closed on any shape `retireRejected()` cannot write:
     * the fields belong only to a rejected revision whose rejection was not a change request.
     *
     * @param array<string, mixed> $data
     *
     * @return array{0: ?string, 1: ?string, 2: ?string, 3: ?string}
     */
    private function retirementFields(array $data, string $path, string $status, ?string $rejectionKind): array
    {
        $keys = ['retired_by', 'retired_at', 'retirement_reason', 'retirement_recorded_by'];
        if (array_intersect($keys, array_keys($data)) === []) {
            return [null, null, null, null];
        }
        $retiredBy = $this->optionalStringField($data, 'retired_by', $path);
        $retiredAt = $this->optionalStringField($data, 'retired_at', $path);
        $reason = $this->optionalStringField($data, 'retirement_reason', $path);
        $recordedBy = $this->optionalStringField($data, 'retirement_recorded_by', $path);
        if ($status !== TaskContract::REJECTED || $rejectionKind !== TaskContract::REJECTION
            || $retiredBy === null || $retiredAt === null || $reason === null
            || (array_key_exists('retirement_recorded_by', $data) && $recordedBy === null)) {
            throw new RuntimeException('Contract has invalid or orphaned retirement metadata in ' . $path . '; only a rejected (not change-requested) revision can be retired.');
        }
        try {
            WorkflowActorAttribution::normalize($retiredBy, 'retire a Task Contract');
            WorkflowActorAttribution::recorder($recordedBy);
        } catch (RuntimeException $exception) {
            throw new RuntimeException('Contract has a malformed retirement actor in ' . $path . ': ' . $exception->getMessage(), 0, $exception);
        }

        return [$retiredBy, $retiredAt, $reason, $recordedBy];
    }

    /**
     * Read the carried-approval pair and refuse any shape that could make a carried
     * approval look like more than it is.
     *
     * @param array<string, mixed> $data
     * @param list<string> $scope
     * @param list<string> $acceptanceCriteria
     *
     * @return array{0: int|null, 1: array{kind: string, paths: list<string>, patterns: list<string>, added_by: string, coverage_claims?: list<array{path: string, criterion_sha256: string}>}|array{kind: string, from_base_commit: string, to_base_commit: string, refreshed_by: string, after_validation_failures?: true}|null}
     */
    private function carriedApprovalFields(array $data, string $path, string $status, int $revision, array $scope, ?string $approvedBy, ?string $approvedAt, array $acceptanceCriteria): array
    {
        $hasFrom = array_key_exists('approval_carried_from_revision', $data);
        $hasExtension = array_key_exists('scope_extension', $data);
        if (!$hasFrom && !$hasExtension) {
            return [null, null];
        }
        $invalid = static fn (string $why): RuntimeException => new RuntimeException(
            'Contract has invalid carried-approval metadata (' . $why . ') in ' . $path . '.',
        );
        if (!$hasFrom || !$hasExtension) {
            throw $invalid('approval_carried_from_revision and scope_extension must appear together');
        }
        $from = $data['approval_carried_from_revision'];
        if (!is_int($from) || $from < 1 || $from >= $revision) {
            throw $invalid('approval_carried_from_revision must name an earlier revision');
        }
        if (!in_array($status, [TaskContract::APPROVED, TaskContract::SUPERSEDED], true) || $approvedBy === null || $approvedAt === null) {
            throw $invalid('only an approved or archived revision can carry an approval');
        }
        $extension = $data['scope_extension'];
        if (is_array($extension) && ($extension['kind'] ?? null) === TaskContract::SCOPE_EXTENSION_BASE_REFRESH) {
            return [$from, self::baseRefreshExtension($extension, $data['base_commit'] ?? null, $invalid)];
        }
        if (!is_array($extension) || ($extension['kind'] ?? null) !== TaskContract::SCOPE_EXTENSION_FOCUSED_TESTS) {
            throw $invalid('scope_extension.kind must be ' . TaskContract::SCOPE_EXTENSION_FOCUSED_TESTS . ' or ' . TaskContract::SCOPE_EXTENSION_BASE_REFRESH);
        }
        $paths = $extension['paths'] ?? null;
        $patterns = $extension['patterns'] ?? null;
        $addedBy = $extension['added_by'] ?? null;
        $isStringList = static fn (mixed $value): bool => is_array($value) && $value !== [] && array_is_list($value)
            && array_filter($value, static fn (mixed $item): bool => !is_string($item) || trim($item) === '') === [];
        if (!$isStringList($paths) || !$isStringList($patterns)) {
            throw $invalid('scope_extension.paths and scope_extension.patterns must be non-empty string lists');
        }
        if (!is_string($addedBy) || trim($addedBy) === '' || str_starts_with(trim($addedBy), 'standing:')) {
            throw $invalid('scope_extension.added_by must name a non-reserved actor');
        }
        /** @var list<string> $paths */
        /** @var list<string> $patterns */
        if (array_diff($paths, $scope) !== []) {
            throw $invalid('every scope_extension path must be an exact scope entry');
        }
        foreach ($paths as $extendedPath) {
            $matched = false;
            foreach ($patterns as $pattern) {
                try {
                    // Parse every recorded pattern, so an unusable one fails wherever it sits in the list.
                    $patternMatches = FocusedTestPathPattern::fromString($pattern)->matches($extendedPath);
                } catch (InvalidArgumentException) {
                    throw $invalid('scope_extension.patterns contains an unusable glob: ' . InitConfigLoader::untrustedValue($pattern));
                }
                $matched = $matched || $patternMatches;
            }
            if (!$matched) {
                throw $invalid('scope_extension path ' . InitConfigLoader::untrustedValue($extendedPath) . ' matches none of its recorded patterns');
            }
        }

        $claims = [];
        if (array_key_exists('coverage_claims', $extension)) {
            $raw = $extension['coverage_claims'];
            if (!is_array($raw) || $raw === [] || !array_is_list($raw)) {
                throw $invalid('scope_extension.coverage_claims must be a non-empty list');
            }
            foreach ($raw as $claim) {
                $keys = is_array($claim) ? array_keys($claim) : [];
                sort($keys);
                if (!is_array($claim) || $keys !== ['criterion_sha256', 'path']
                    || !is_string($claim['path']) || !is_string($claim['criterion_sha256'])) {
                    throw $invalid('every scope_extension.coverage_claims entry must hold exactly path and criterion_sha256 strings');
                }
                $claims[] = ['path' => $claim['path'], 'criterion_sha256' => $claim['criterion_sha256']];
            }
            try {
                FocusedTestCoverageClaims::assertValid($claims, $paths, $acceptanceCriteria);
            } catch (InvalidArgumentException $exception) {
                throw $invalid('scope_extension.coverage_claims: ' . $exception->getMessage());
            }
        }

        return [$from, [
            'kind' => TaskContract::SCOPE_EXTENSION_FOCUSED_TESTS,
            'paths' => $paths,
            'patterns' => $patterns,
            'added_by' => $addedBy,
            ...($claims === [] ? [] : ['coverage_claims' => $claims]),
        ]];
    }

    /**
     * The recorded base refresh, refused unless it names exactly two different full commit ids, the newer one being
     * this revision's own base, and a non-reserved actor.
     *
     * @param array<mixed> $extension
     * @param callable(string): RuntimeException $invalid
     *
     * @return array{kind: string, from_base_commit: string, to_base_commit: string, refreshed_by: string, after_validation_failures?: true}
     */
    private static function baseRefreshExtension(array $extension, mixed $baseCommit, callable $invalid): array
    {
        $afterValidationFailures = array_key_exists('after_validation_failures', $extension);
        if ($afterValidationFailures && $extension['after_validation_failures'] !== true) {
            throw $invalid('scope_extension.after_validation_failures is recorded only as true');
        }
        unset($extension['after_validation_failures']);
        $keys = array_keys($extension);
        sort($keys);
        if ($keys !== ['from_base_commit', 'kind', 'refreshed_by', 'to_base_commit']) {
            throw $invalid('a base_refresh scope_extension holds exactly kind, from_base_commit, to_base_commit and refreshed_by, and may add after_validation_failures');
        }
        $from = $extension['from_base_commit'];
        $to = $extension['to_base_commit'];
        $refreshedBy = $extension['refreshed_by'];
        $isCommit = static fn (mixed $value): bool => is_string($value) && preg_match('/^[0-9a-f]{40,64}$/D', $value) === 1;
        if (!$isCommit($from) || !$isCommit($to) || $from === $to || $to !== $baseCommit) {
            throw $invalid('a base_refresh scope_extension names two different full commit ids, the newer one being base_commit');
        }
        if (!is_string($refreshedBy) || trim($refreshedBy) === '' || str_starts_with(trim($refreshedBy), 'standing:')) {
            throw $invalid('scope_extension.refreshed_by must name a non-reserved actor');
        }
        /** @var string $from */
        /** @var string $to */

        return [
            'kind' => TaskContract::SCOPE_EXTENSION_BASE_REFRESH,
            'from_base_commit' => $from,
            'to_base_commit' => $to,
            'refreshed_by' => $refreshedBy,
            ...($afterValidationFailures ? ['after_validation_failures' => true] : []),
        ];
    }

    /**
     * @param array<string, mixed> $data
     */
    private function requiredString(array $data, string $key, string $path): string
    {
        $value = $data[$key] ?? null;
        if (!is_string($value) || trim($value) === '') {
            throw new RuntimeException('Contract ' . $path . ' requires non-empty ' . $key . '.');
        }

        return trim($value);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function optionalStringField(array $data, string $key, string $path): ?string
    {
        if (!array_key_exists($key, $data) || $data[$key] === null) {
            return null;
        }
        if (!is_string($data[$key])) {
            throw new RuntimeException('Contract ' . $path . ' field ' . $key . ' must be a string or null.');
        }

        return $this->optionalString($data[$key]);
    }

    /**
     * Fails closed on an unknown, repeated or reordered surface: a Contract records them canonical.
     *
     * @param array<string, mixed> $data
     *
     * @return list<string>
     */
    private function surfacesField(array $data, string $path): array
    {
        if (!array_key_exists('surfaces', $data)) {
            return [];
        }
        $value = $data['surfaces'];
        if (!is_array($value) || $value === [] || !array_is_list($value)) {
            throw new RuntimeException('Contract ' . $path . ' field surfaces must be a non-empty list.');
        }
        $surfaces = [];
        foreach ($value as $surface) {
            if (!is_string($surface)) {
                throw new RuntimeException('Contract ' . $path . ' field surfaces must contain only strings.');
            }
            $surfaces[] = $surface;
        }
        try {
            $canonical = ContractSurface::canonical($surfaces);
        } catch (InvalidArgumentException $exception) {
            throw new RuntimeException('Contract ' . $path . ': ' . $exception->getMessage(), 0, $exception);
        }
        if ($canonical !== $surfaces) {
            throw new RuntimeException('Contract ' . $path . ' field surfaces is not in canonical order.');
        }

        return $canonical;
    }

    /**
     * @param array<string, mixed> $data
     * @return list<string>
     */
    private function listField(array $data, string $key, string $path, bool $required = false): array
    {
        $value = $data[$key] ?? [];
        if (!is_array($value)) {
            throw new RuntimeException('Contract ' . $path . ' field ' . $key . ' must be an array.');
        }

        $items = [];
        foreach ($value as $item) {
            if (!is_string($item) || trim($item) === '') {
                throw new RuntimeException('Contract ' . $path . ' field ' . $key . ' must contain only non-empty strings.');
            }
            $items[] = trim($item);
        }
        $items = array_values(array_unique($items));
        if ($required && $items === []) {
            throw new RuntimeException('Contract ' . $path . ' field ' . $key . ' must not be empty.');
        }

        return $items;
    }

    /**
     * @param list<array{id: string, arguments: array<string, bool|int|string>}> $prompts
     * @return list<array{id: string, arguments: array<string, bool|int|string>}>
     */
    private function normalizedOperatingPrompts(array $prompts): array
    {
        $result = [];
        $seen = [];
        foreach ($prompts as $prompt) {
            $id = trim($prompt['id']);
            if (preg_match('/^[a-z][a-z0-9._-]*$/', $id) !== 1 || isset($seen[$id])) {
                throw new RuntimeException('Contract operating prompt ids must be unique and match [a-z][a-z0-9._-]*.');
            }
            $arguments = $prompt['arguments'];
            ksort($arguments);
            $result[] = ['id' => $id, 'arguments' => $arguments];
            $seen[$id] = true;
        }

        return $result;
    }

    /**
     * @param array<string, mixed> $data
     * @return list<array{id: string, arguments: array<string, bool|int|string>}>
     */
    private function operatingPromptsField(array $data, string $path): array
    {
        $value = $data['operating_prompts'] ?? [];
        if (!is_array($value)) {
            throw new RuntimeException('Contract ' . $path . ' operating_prompts must be an array.');
        }

        $prompts = [];
        foreach ($value as $entry) {
            if (!is_array($entry) || !is_string($entry['id'] ?? null) || !is_array($entry['arguments'] ?? null)) {
                throw new RuntimeException('Contract ' . $path . ' has an invalid operating prompt entry.');
            }
            $arguments = [];
            foreach ($entry['arguments'] as $key => $argument) {
                if (!is_string($key) || preg_match('/^[a-z][a-z0-9_]*$/', $key) !== 1 || (!is_bool($argument) && !is_int($argument) && !is_string($argument))) {
                    throw new RuntimeException('Contract ' . $path . ' has an invalid operating prompt argument.');
                }
                $arguments[$key] = $argument;
            }
            $prompts[] = ['id' => $entry['id'], 'arguments' => $arguments];
        }

        return $this->normalizedOperatingPrompts($prompts);
    }

    /**
     * @param list<array{acceptance: string, validations: list<string>}> $observations
     * @param list<string> $acceptanceCriteria
     * @param list<string> $validation
     * @return list<array{acceptance: string, validations: list<string>}>
     */
    private function normalizedAcceptanceObservations(array $observations, array $acceptanceCriteria, array $validation): array
    {
        $result = [];
        $seen = [];
        foreach ($observations as $observation) {
            $acceptance = trim($observation['acceptance']);
            $validations = $this->normalizedLines($observation['validations']);
            if ($acceptance === '' || !in_array($acceptance, $acceptanceCriteria, true)) {
                throw new RuntimeException('Contract acceptance observation references an unknown acceptance criterion: ' . InitConfigLoader::untrustedValue($acceptance));
            }
            if ($validations === []) {
                throw new RuntimeException('Contract acceptance observation requires at least one validation command.');
            }
            foreach ($validations as $command) {
                if (!in_array($command, $validation, true)) {
                    throw new RuntimeException('Contract acceptance observation references an unknown validation command: ' . InitConfigLoader::untrustedValue($command));
                }
            }
            if (isset($seen[$acceptance])) {
                throw new RuntimeException('Contract acceptance observation may declare each acceptance criterion only once: ' . InitConfigLoader::untrustedValue($acceptance));
            }
            $result[] = ['acceptance' => $acceptance, 'validations' => $validations];
            $seen[$acceptance] = true;
        }

        return $result;
    }

    /**
     * @param array<string, mixed> $data
     * @param list<string> $acceptanceCriteria
     * @param list<string> $validation
     * @return list<array{acceptance: string, validations: list<string>}>
     */
    private function acceptanceObservationsField(array $data, string $path, array $acceptanceCriteria, array $validation): array
    {
        $value = $data['acceptance_observations'] ?? [];
        if (!is_array($value)) {
            throw new RuntimeException('Contract ' . $path . ' acceptance_observations must be an array.');
        }

        $observations = [];
        foreach ($value as $entry) {
            if (!is_array($entry) || !is_string($entry['acceptance'] ?? null) || !is_array($entry['validations'] ?? null)) {
                throw new RuntimeException('Contract ' . $path . ' has an invalid acceptance observation entry.');
            }
            $validations = [];
            foreach ($entry['validations'] as $command) {
                if (!is_string($command)) {
                    throw new RuntimeException('Contract ' . $path . ' acceptance observation validations must contain strings.');
                }
                $validations[] = $command;
            }
            $observations[] = ['acceptance' => $entry['acceptance'], 'validations' => $validations];
        }

        return $this->normalizedAcceptanceObservations($observations, $acceptanceCriteria, $validation);
    }

    /**
     * @param list<string> $values
     * @return list<string>
     */
    private function normalizedLines(array $values): array
    {
        return array_values(array_unique(array_filter(
            array_map('trim', $values),
            static fn (string $value): bool => $value !== '',
        )));
    }

    private function optionalString(?string $value): ?string
    {
        $value = $value === null ? null : trim($value);

        return $value === '' ? null : $value;
    }

    private function now(): string
    {
        return (new DateTimeImmutable())->format(DateTimeInterface::ATOM);
    }

    private function makeDirectory(string $directory): void
    {
        if (!is_dir($directory) && !mkdir($directory, 0o775, true) && !is_dir($directory)) {
            throw new RuntimeException('Unable to create Contract directory: ' . $directory);
        }
    }

    private function atomicWrite(string $path, string $contents): void
    {
        $this->makeDirectory(dirname($path));
        $tmp = $path . '.tmp.' . bin2hex(random_bytes(6));
        if (file_put_contents($tmp, $contents) === false || !rename($tmp, $path)) {
            @unlink($tmp);
            throw new RuntimeException('Unable to write Contract artifact: ' . $path);
        }
    }
}
