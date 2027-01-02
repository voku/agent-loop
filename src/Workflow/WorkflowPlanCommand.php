<?php

declare(strict_types=1);

namespace voku\AgentLoop\Workflow;

use InvalidArgumentException;
use JsonException;
use RuntimeException;
use Throwable;
use voku\AgentKanban\Domain\CardId;
use voku\AgentKanban\Repository\BoardContextResolver;
use voku\AgentLoop\Cli\OptionTokens;
use voku\AgentLoop\Execution\CandidateWorkspaceIdentity;
use voku\AgentLoop\GitWorkTree;
use voku\AgentLoop\Init\InitContractSettings;
use voku\AgentLoop\PathResolver;
use voku\AgentLoop\ProjectLayout;
use voku\AgentLoop\Run\GovernedRunStore;
use voku\AgentLoop\Run\RunManifestProjector;
use voku\AgentLoop\Run\RunPolicyEvaluation;
use voku\AgentLoop\Run\RunPolicyEvaluator;
use voku\AgentLoop\Workflow\Transparency\ApprovedScope;
use voku\AgentRecallCompiler\OperatingPromptCatalog;
use voku\AgentRecallCompiler\OperatingPromptRequest;
use voku\AgentSession\Session;
use voku\AgentSession\SessionStatus;
use voku\AgentSession\SessionStore;

/**
 * Creates or revises durable candidate Contract state.
 *
 * PLAN deliberately creates neither Session nor Run. Working memory starts only
 * after an exact Contract revision is approved and a governed Run is prepared.
 */
final readonly class WorkflowPlanCommand
{
    /**
     * @param WorkflowDecisionTerminalRenderer|false|null $terminal the terminal the approval decision is laid out
     *        for, false for the plain rows, null to find out where this process writes
     */
    public function __construct(private string $rootPath, private WorkflowDecisionTerminalRenderer|false|null $terminal = null)
    {
    }

    /**
     * @param list<string> $args
     *
     * @SuppressWarnings("PHPMD.StaticAccess")
     */
    public function run(array $args): int
    {
        $carryWarnings = [];
        $planNotes = [];
        try {
            $taskId = new WorkflowTaskId($args[0] ?? '');
            $options = $this->parse(array_slice($args, 1));
            $contracts = new TaskContractStore($this->rootPath);
            $existing = $contracts->find($taskId->value);
            if ($options['scopeOnly'] && $existing === null) {
                throw new RuntimeException('--add-scope requires an existing Contract to supersede.');
            }
            if ($options['clearSurfaces'] && $existing === null) {
                throw new RuntimeException('--clear-surfaces requires an existing Contract revision; a new Contract has no surfaces to clear.');
            }

            $activeSession = $existing !== null ? $this->activeSession($taskId->value) : null;
            if ($activeSession !== null && !$options['supersede']) {
                throw new RuntimeException(
                    'Cannot revise Contract for ' . $taskId->value . ' while governed Session ' . $activeSession->id
                    . ' is active. If durable intent is unchanged, continue the existing Run. If scope or policy changed, '
                    . 'rerun `agent-loop workflow plan ' . $taskId->value
                    . ' ... --supersede`; this retires the current working Session, creates a candidate Contract revision, '
                    . 'and still requires explicit approval before a replacement Run can start.',
                );
            }

            if ($options['operatingPrompts'] !== [] && $options['operatingPromptManifest'] !== null) {
                $this->assertOperatingPromptsResolve($options['operatingPromptManifest'], $options['operatingPrompts']);
            }
            $defaultBaseCommit = GitWorkTree::headCommit($this->rootPath);

            if ($existing === null) {
                if ($options['supersede']) {
                    throw new RuntimeException('--supersede requires an existing Contract revision.');
                }
                if ($options['replanRejected'] !== null) {
                    throw new RuntimeException('--replan-rejected requires an existing rejected Contract revision.');
                }
                $preReviewValidation = $this->resolvePreReviewValidation($options['preReviewValidation'], $options['noPreReviewValidation'], null, $options['baseCommit'] ?? $defaultBaseCommit, $planNotes);
                $contract = $contracts->create(
                    $taskId->value,
                    $options['goal'],
                    $options['scope'],
                    $options['nonGoals'],
                    $options['validation'],
                    $options['by'],
                    $options['baseCommit'] ?? $defaultBaseCommit,
                    $options['tags'],
                    $options['behaviorAnchors'],
                    $options['operatingPromptManifest'],
                    $options['operatingPrompts'],
                    $options['acceptanceCriteria'],
                    $options['acceptanceObservations'],
                    $preReviewValidation,
                    $options['surfaces'],
                );
                $action = 'created';
            } else {
                $preserve = $options['supersede'];
                $goal = $options['goal'];
                $scope = $options['scope'];
                $validation = $options['validation'];
                $preReviewValidation = $existing->preReviewValidation;
                $carried = null;
                if ($options['scopeOnly']) {
                    $approvedScope = ApprovedScope::fromContract($existing);
                    $additions = array_values(array_unique(array_filter(
                        $scope,
                        static fn (string $path): bool => !$approvedScope->contains($path),
                    )));
                    if ($additions === []) {
                        throw new InvalidArgumentException('All --add-scope paths are already inside the current Contract scope.');
                    }
                    $goal = $existing->goal;
                    $scope = [...$existing->scope, ...$additions];
                    $validation = $existing->validation;
                    $preReviewValidation = $existing->preReviewValidation;
                    $coverageClaims = [];
                    foreach ($options['coverageClaims'] as $coverage) {
                        $coverageClaims[] = FocusedTestCoverageClaims::parse($coverage, $existing->acceptanceCriteria);
                    }
                    // Refuse an invalid claim before anything is written, whether or not the approval is carried.
                    FocusedTestCoverageClaims::assertValid(
                        [...$existing->coverageClaims(), ...$coverageClaims],
                        array_values(array_unique([...$existing->focusedTestFilePaths(), ...$additions])),
                        $existing->acceptanceCriteria,
                    );
                    $carried = $contracts->carryApprovalForFocusedTests($taskId->value, $existing->revision, $additions, $options['by'], $carryWarnings, $coverageClaims);
                    if ($carried === null && $coverageClaims !== []) {
                        $carryWarnings[] = 'the --add-scope-covers coverage claims were not recorded: they are recorded only with a revision that carries a focused-test approval';
                    }
                }
                if ($carried === null && $existing->coverageClaims() !== []) {
                    // Any revision that does not carry the focused-test approval, after --add-scope or a plain
                    // --supersede, records no coverage claims; say so instead of dropping them silently.
                    $carryWarnings[] = sprintf(
                        'the %d coverage claim(s) of revision %d are not on the new revision: only a revision that carries a focused-test approval records coverage claims',
                        count($existing->coverageClaims()),
                        $existing->revision,
                    );
                }
                $preserveOperatingPrompts = $preserve && $options['operatingPrompts'] === [];
                $preserveAcceptance = $preserve && $options['acceptanceCriteria'] === [];
                // A plain revision must not lose the original evidence for scoped files deleted since its base.
                $baseCommit = $options['baseCommit'] ?? $existing->baseCommit ?? $defaultBaseCommit;
                if (!$options['scopeOnly']) {
                    $preReviewValidation = $this->resolvePreReviewValidation($options['preReviewValidation'], $options['noPreReviewValidation'], $existing, $baseCommit, $planNotes);
                }
                $tags = $preserve && $options['tags'] === [] ? TaskContract::tagsKeptOnRevision($existing->tags) : $options['tags'];
                $nonGoals = $preserve && $options['nonGoals'] === [] ? $existing->nonGoalsKeptOnRevision($tags) : $options['nonGoals'];
                $behaviorAnchors = $preserve && $options['behaviorAnchors'] === [] ? $existing->behaviorAnchors : $options['behaviorAnchors'];
                $operatingPromptManifest = $preserveOperatingPrompts ? $existing->operatingPromptManifest : $options['operatingPromptManifest'];
                $operatingPrompts = $preserveOperatingPrompts ? $existing->operatingPrompts : $options['operatingPrompts'];
                $acceptanceCriteria = $preserveAcceptance ? $existing->acceptanceCriteriaKeptOnRevision($tags) : $options['acceptanceCriteria'];
                $acceptanceObservations = $preserveAcceptance && $options['acceptanceObservations'] === []
                    ? array_values(array_filter(
                        $existing->acceptanceObservations,
                        static fn (array $observation): bool => in_array($observation['acceptance'], $acceptanceCriteria, true),
                    ))
                    : $options['acceptanceObservations'];
                $surfaces = self::revisedSurfaces($existing, $options);
                if ($carried === null && $options['supersede'] && !$options['scopeOnly'] && $options['baseCommit'] !== null && $baseCommit !== null
                    && $options['replanRejected'] === null && $existing->hasNonReservedApproval()
                    && GitWorkTree::resolveCommit($this->rootPath, $baseCommit) !== ($existing->baseCommit === null ? null : GitWorkTree::resolveCommit($this->rootPath, $existing->baseCommit))
                ) {
                    $changed = array_keys(array_filter([
                        'goal' => $goal !== $existing->goal,
                        'scope' => $scope !== $existing->scope,
                        'non-goals' => $nonGoals !== $existing->nonGoals,
                        'validation' => $validation !== $existing->validation,
                        'tags' => $tags !== $existing->tags,
                        'behavior anchors' => $behaviorAnchors !== $existing->behaviorAnchors,
                        'operating prompt manifest' => $operatingPromptManifest !== $existing->operatingPromptManifest,
                        'operating prompts' => $operatingPrompts !== $existing->operatingPrompts,
                        'acceptance criteria' => $acceptanceCriteria !== $existing->acceptanceCriteria,
                        'acceptance observations' => $acceptanceObservations !== $existing->acceptanceObservations,
                        'pre-review validation' => $preReviewValidation !== $existing->preReviewValidation,
                        'surfaces' => $surfaces !== $existing->surfaces,
                    ]));
                    // Only the base moved: a mechanical refresh may keep the human approval (#1518).
                    $carried = $changed === []
                        ? $contracts->carryApprovalForBaseRefresh($taskId->value, $existing->revision, $baseCommit, $options['by'], $carryWarnings)
                        : null;
                    if ($changed !== []) {
                        $carryWarnings[] = 'approval was not carried, so this revision needs a human approval: it changes '
                            . implode(', ', $changed) . ', not only the base commit';
                    }
                }
                $contract = $carried ?? $contracts->revise(
                    $taskId->value,
                    $goal,
                    $scope,
                    $nonGoals,
                    $validation,
                    $options['by'],
                    $baseCommit,
                    $tags,
                    $behaviorAnchors,
                    $operatingPromptManifest,
                    $operatingPrompts,
                    $acceptanceCriteria,
                    $acceptanceObservations,
                    $options['replanRejected'],
                    $preReviewValidation,
                    $surfaces,
                );
                if ($activeSession !== null && !$this->continuesInSession($carried, $activeSession)) {
                    // Persist the replacement intent first. If retiring working
                    // memory then fails, lifecycle policy sees a candidate revision
                    // and remains fail-closed; for a carried, already approved
                    // revision the Run binding no longer matches the Session and
                    // the next enter drops it.
                    (new SessionStore())->setStatus($activeSession, SessionStatus::DROPPED);
                }
                $action = $options['supersede'] ? 'superseded' : 'revised';
            }
        } catch (Throwable $exception) {
            $recovery = UnreadableSessionRecovery::fromThrowable($exception, ['agent-loop', 'workflow', 'plan', ...$args]);
            if (OptionTokens::wantsJson($args)) {
                $candidate = $args[0] ?? null;
                $taskIdVal = is_string($candidate) && !str_starts_with($candidate, '-') ? $candidate : null;
                $payload = [
                    'schema_version' => '1.0',
                    'command' => 'workflow plan',
                    'task_id' => $taskIdVal,
                    'status' => 'error',
                    'error' => $exception->getMessage(),
                    // A refused re-plan after a rejection is a human-only gate, as in status
                    // and enter; it is never host work an agent may complete (GH-1241).
                    'next_action_kind' => $exception->getCode() === TaskContractStore::REPLANNING_REQUIRES_HUMAN_DECISION
                        ? RunPolicyEvaluation::KIND_DECISION_REQUIRED
                        : 'host_work',
                ];
                if ($recovery !== null) {
                    // An unreadable Session is not cleared by planning again: name its repair and the rerun.
                    $payload['error_code'] = UnreadableSessionRecovery::CODE;
                    $payload['next_action'] = $recovery->nextAction();
                    $payload['next_action_kind'] = $recovery->nextActionKind();
                    $payload['unreadable_sessions'] = $recovery->unreadableSessions();
                }
                echo json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";

                return 1;
            }

            fwrite(STDERR, '[FAIL] workflow plan: ' . $exception->getMessage() . "\n");
            if ($recovery !== null) {
                fwrite(STDERR, implode("\n", $recovery->textLines()) . "\n");
            }

            return 1;
        }

        $guidance = (new ContractValidationGuidance($this->rootPath))->evaluate($contract->validation, $contract->baseCommit, $contract->preReviewValidation);
        $approvalPolicy = $contract->status === TaskContract::CANDIDATE ? (new ContractApprovalPolicy($this->rootPath))->evaluate($contract) : null;
        $warnings = [
            ...$carryWarnings,
            ...self::chainedValidationWarnings($contract->validation),
            ...ContractValidationGuidance::outputLines($guidance),
            ...array_map(static fn (string $warning): string => preg_replace('/\A\[WARN\] /', '', $warning) ?? $warning, $approvalPolicy['warnings'] ?? []),
            ...$this->sharedCheckoutExportWarnings($contract),
            ...$this->missingCommitWarnings($contract),
            ...$this->missingCardWarnings($contract),
        ];
        if ($contract->hasCarriedApproval()) {
            return $this->renderCarriedApproval($taskId->value, $contract, $action, $warnings, $options['format']);
        }
        if (
            $contract->status === TaskContract::CANDIDATE
            // The interview check reads only the committed policy and the interview record; the task-validity check
            // projects the Run manifest, so it runs only for a project that requires the round.
            && (new ContractInterviewGate($this->rootPath))->refusal($contract) !== null
            && $this->taskValidityDecision($taskId->value, $contract) === null
        ) {
            return $this->renderInterviewRound($taskId->value, $contract, $action, $warnings, $planNotes, $options['format']);
        }
        if (($approvalPolicy['delegated'] ?? false) && $this->taskValidityDecision($taskId->value, $contract) === null) {
            return $this->renderDelegatedApproval($taskId->value, $contract, $action, $warnings, $planNotes, $options['format']);
        }
        $learningPrecedentProjector = new WorkflowLearningPrecedentProjector($this->rootPath);
        $learningPrecedents = $learningPrecedentProjector->project($taskId->value);
        $nextAction = ContractApprovalCommand::render($taskId->value, (string) $contract->revision, $contract->contentSha256());
        $projector = new WorkflowHumanDecisionProjector($this->rootPath);
        $decisionKind = \voku\AgentLoop\Run\RunPolicyEvaluation::KIND_DECISION_REQUIRED;

        if ($options['format'] === 'json') {
            $decision = $projector->project($taskId->value, $nextAction, $decisionKind);
            if (
                ($decision['type'] ?? null) !== 'contract_approval'
                || ($decision['subject']['contract_revision'] ?? null) !== $contract->revision
            ) {
                $validity = $this->taskValidityDecision($taskId->value, $contract);
                if ($validity !== null) {
                    echo JsonAnswer::encode([
                        'schema_version' => '1.0',
                        'command' => 'workflow plan',
                        'task_id' => $taskId->value,
                        'action' => $action,
                        'revision' => $contract->revision,
                        'path' => PathResolver::relativeTo($this->rootPath, $contract->path),
                        'goal' => $contract->goal,
                        'scope' => $contract->scope,
                        'validation' => $contract->validation,
                        'warnings' => $warnings,
                        'next_action' => $validity['next_action'],
                        'next_action_kind' => $decisionKind,
                        'human_decision' => $validity['human_decision'],
                    ], $options['details'] ? [JsonAnswer::DETAILS] : []);

                    return 0;
                }
                echo json_encode([
                    'schema_version' => '1.0',
                    'command' => 'workflow plan',
                    'task_id' => $taskId->value,
                    'status' => 'error',
                    'error' => 'Candidate Contract persisted, but its approval presentation is unavailable. '
                        . 'Inspect current state with: agent-loop workflow status ' . $taskId->value . ' --format=json',
                    'next_action_kind' => 'host_work',
                ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";

                return 1;
            }

            echo JsonAnswer::encode([
                'schema_version' => '1.0',
                'command' => 'workflow plan',
                'task_id' => $taskId->value,
                'action' => $action,
                'revision' => $contract->revision,
                'path' => PathResolver::relativeTo($this->rootPath, $contract->path),
                'goal' => $contract->goal,
                'scope' => $contract->scope,
                'validation' => $contract->validation,
                ...($contract->preReviewValidation === [] ? [] : ['pre_review_validation' => $contract->preReviewValidation]),
                'warnings' => $warnings,
                ...($planNotes === [] ? [] : ['notes' => $planNotes]),
                'next_action' => $nextAction,
                'next_action_kind' => $decisionKind,
                'human_decision' => $decision,
                ...($learningPrecedents === null ? [] : ['learning_precedents' => $learningPrecedents]),
            ], $options['details'] ? [JsonAnswer::DETAILS] : []);

            return 0;
        }

        echo "[OK] workflow plan: candidate Contract {$action} for {$taskId->value} revision {$contract->revision}\n";
        echo "[OK] workflow plan: durable source {$contract->path}\n";
        foreach ($planNotes as $note) {
            echo '[NOTE] workflow plan: ' . $note . "\n";
        }
        foreach ($warnings as $warning) {
            echo '[WARN] workflow plan: ' . $warning . "\n";
        }
        $presentation = $projector->projectContractApprovalPresentation($taskId->value, $nextAction, $decisionKind);
        $validity = $presentation === null ? $this->taskValidityDecision($taskId->value, $contract) : null;
        // The text is the decision's brief and each choice's command; --details adds the full card.
        $details = $options['details'];
        $terminal = $this->terminal ?? WorkflowDecisionTerminalRenderer::detect() ?? false;
        if ($validity !== null) {
            echo "\n" . WorkflowHumanDecisionTextRenderer::renderBrief($validity['human_decision'], !$details, $terminal);
            if ($details) {
                $subject = $validity['human_decision']['subject'] ?? null;
                echo "\n" . (new WorkflowHumanDecisionTextRenderer($this->rootPath))->renderCard(WorkflowDecisionCardFactory::forRoot($this->rootPath)->forDecision(
                    'human_authority',
                    $taskId->value,
                    $validity['next_action'],
                    is_array($subject) ? $subject : [],
                ));
                echo "Next:\n  " . $validity['next_action'] . "\n";
            }

            return 0;
        }
        if (
            $presentation === null
            || $presentation->contract->revision !== $contract->revision
            || $presentation->contract->status !== TaskContract::CANDIDATE
        ) {
            fwrite(STDERR, "[FAIL] workflow plan: Candidate Contract persisted, but its approval presentation is unavailable. Inspect current state with: agent-loop workflow status {$taskId->value} --format=json\n");

            return 1;
        }
        $decision = $projector->project($taskId->value, $nextAction, $decisionKind);
        // On a terminal the brief is the last thing printed, so that the precedents do not scroll it off the screen.
        $precedents = $learningPrecedents === null ? '' : $learningPrecedentProjector->renderText($learningPrecedents);
        $decisionLast = $decision !== null && !$details && $terminal !== false;
        echo $decisionLast ? $precedents : '';
        if ($decision !== null) {
            echo "\n" . WorkflowHumanDecisionTextRenderer::renderBrief($decision, !$details, $terminal);
        }
        if ($details || $decision === null) {
            echo "\n" . (new WorkflowHumanDecisionTextRenderer($this->rootPath))->renderContractApproval($presentation);
        }
        echo $decisionLast ? '' : $precedents;
        // The brief ends with how to answer and each choice's command: the action is not printed twice.
        if ($details || $decision === null) {
            echo "Next:\n  " . $nextAction . "\n";
        }

        return 0;
    }

    /**
     * The task-validity decision (#1478) when the board no longer wants the task and the candidate just planned
     * is a throwaway step of giving it up: WorkflowHumanDecisionService offers it no approval (#1482), so plan
     * presents that decision with the remaining give-up steps instead of an approval card. Null for every other
     * candidate, whose approval presentation stays as it is.
     *
     * @return array{next_action: string, human_decision: array<string, mixed>}|null
     */
    private function taskValidityDecision(string $taskId, TaskContract $contract): ?array
    {
        if ($contract->status !== TaskContract::CANDIDATE) {
            return null;
        }
        $manifest = (new RunManifestProjector($this->rootPath))->project($taskId);
        if (!TaskValidity::blocks($manifest->disagreements)) {
            return null;
        }
        $policy = (new RunPolicyEvaluator())->evaluateManifest($manifest);
        $decision = (new WorkflowHumanDecisionProjector($this->rootPath))->project($taskId, $policy->nextAction, $policy->nextActionKind, $policy->blockers);
        if ($decision === null || ($decision['subject']['task_validity'] ?? null) === null) {
            return null;
        }

        return ['next_action' => $policy->nextAction, 'human_decision' => $decision];
    }

    /**
     * Every profile with a review compares the change with a commit. Enter said so only after the approval.
     *
     * @return list<string>
     */
    private function missingCommitWarnings(TaskContract $contract): array
    {
        $missing = $contract->baseCommit === null ? GitWorkTree::missingCommit($this->rootPath) : null;

        return $missing === null ? [] : [$missing . ' Only the manual profile, which has no review, starts without one.'];
    }

    /**
     * Enter stops at a task whose board has no card for it. That is known here, before anybody approves the Contract.
     *
     * @return list<string>
     */
    private function missingCardWarnings(TaskContract $contract): array
    {
        $cardId = CardId::tryFromString($contract->taskId);
        if ($cardId === null) {
            return [];
        }
        try {
            if (TaskValidity::startedWithoutBoard($this->rootPath, $contract->taskId)) {
                return [];
            }
            foreach ((new BoardContextResolver())->resolveAll((new ProjectLayout($this->rootPath))->boardRoot()) as $board) {
                if ($board->config->projectPrefix === $cardId->prefix && !$board->repository->exists($cardId) && $board->repository->findArchived($cardId) === null) {
                    return [sprintf('The board has no card %1$s, and enter stops until it has one: agent-loop board card create %1$s --title=<title>%2$s', $cardId->toString(), TaskValidity::boardSelector($this->rootPath, $contract->taskId))];
                }
            }
        } catch (Throwable) {
            // Enter reports a board that cannot be read.
        }

        return [];
    }

    /**
     * Whether enter will continue the governed Run in `$session` under the carried revision (#1263), so
     * its working memory stays open. A replacing successor drops it as before. The carry already passed
     * the same check, so a refusal here means the Run changed meanwhile; it is reported as enter would. A Run
     * that a concurrent enter already continued in `$session` to the carried revision keeps the Session too.
     * The decision reads run.json once, so such a continuation cannot change it between reads.
     */
    private function continuesInSession(?TaskContract $carried, Session $session): bool
    {
        if ($carried === null) {
            return false;
        }

        return (new GovernedRunStore($this->rootPath))->continuesInSession($carried, $session->id);
    }

    /**
     * The developer interview round has not finished (the project requires it through contract.interview, or the
     * developer asked the agent a question): approval waits, so the plan hands over to the interview step the run
     * policy routes to instead of an approval card.
     *
     * @param list<string> $warnings
     * @param list<string> $planNotes
     */
    private function renderInterviewRound(string $taskId, TaskContract $contract, string $action, array $warnings, array $planNotes, string $format): int
    {
        $manifest = (new RunManifestProjector($this->rootPath))->project($taskId);
        $policy = (new RunPolicyEvaluator())->evaluateManifest($manifest);
        $interview = $manifest->references['interview'] ?? [];
        $state = is_string($interview['state'] ?? null) ? $interview['state'] : 'unknown';
        if ($format === 'json') {
            echo json_encode([
                'schema_version' => '1.0',
                'command' => 'workflow plan',
                'task_id' => $taskId,
                'action' => $action,
                'revision' => $contract->revision,
                'path' => PathResolver::relativeTo($this->rootPath, $contract->path),
                'goal' => $contract->goal,
                'scope' => $contract->scope,
                'validation' => $contract->validation,
                ...($contract->preReviewValidation === [] ? [] : ['pre_review_validation' => $contract->preReviewValidation]),
                'warnings' => $warnings,
                ...($planNotes === [] ? [] : ['notes' => $planNotes]),
                'interview' => [
                    'state' => $state,
                    'evidence_command' => 'agent-loop workflow interview ' . $taskId . ' --format=json',
                ],
                'next_action' => $policy->nextAction,
                'next_action_kind' => $policy->nextActionKind,
                'human_decision' => (new WorkflowHumanDecisionProjector($this->rootPath))->projectManifest($manifest),
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";

            return 0;
        }
        echo "[OK] workflow plan: candidate Contract {$action} for {$taskId} revision {$contract->revision}\n";
        echo "[OK] workflow plan: durable source {$contract->path}\n";
        foreach ($planNotes as $note) {
            echo '[NOTE] workflow plan: ' . $note . "\n";
        }
        foreach ($warnings as $warning) {
            echo '[WARN] workflow plan: ' . $warning . "\n";
        }
        echo '[INFO] workflow plan: approval waits for the developer interview round (interview ' . $state . ');'
            . ' read the evidence with agent-loop workflow interview ' . $taskId . " --format=json\n";
        echo "Next:\n  " . $policy->nextAction . "\n";

        return 0;
    }

    /**
     * The committed delegated policy lets the acting agent approve this first revision under its own name: the plan
     * hands over the same agent command `enter` returns, and no human decision is projected.
     *
     * @param list<string> $warnings
     * @param list<string> $planNotes
     */
    private function renderDelegatedApproval(string $taskId, TaskContract $contract, string $action, array $warnings, array $planNotes, string $format): int
    {
        $learningPrecedentProjector = new WorkflowLearningPrecedentProjector($this->rootPath);
        $learningPrecedents = $learningPrecedentProjector->project($taskId);
        $nextAction = ContractApprovalPolicy::command($taskId, (string) $contract->revision, $contract->contentSha256());
        if ($format === 'json') {
            echo json_encode([
                'schema_version' => '1.0',
                'command' => 'workflow plan',
                'task_id' => $taskId,
                'action' => $action,
                'revision' => $contract->revision,
                'path' => PathResolver::relativeTo($this->rootPath, $contract->path),
                'goal' => $contract->goal,
                'scope' => $contract->scope,
                'validation' => $contract->validation,
                ...($contract->preReviewValidation === [] ? [] : ['pre_review_validation' => $contract->preReviewValidation]),
                'warnings' => $warnings,
                ...($planNotes === [] ? [] : ['notes' => $planNotes]),
                'delegated_approval' => ContractApprovalPolicy::AVAILABLE,
                'next_action' => $nextAction,
                'next_action_kind' => RunPolicyEvaluation::KIND_COMMAND_TEMPLATE,
                ...($learningPrecedents === null ? [] : ['learning_precedents' => $learningPrecedents]),
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";

            return 0;
        }
        echo "[OK] workflow plan: candidate Contract {$action} for {$taskId} revision {$contract->revision}\n";
        echo "[OK] workflow plan: durable source {$contract->path}\n";
        foreach ($planNotes as $note) {
            echo '[NOTE] workflow plan: ' . $note . "\n";
        }
        foreach ($warnings as $warning) {
            echo '[WARN] workflow plan: ' . $warning . "\n";
        }
        echo '[INFO] workflow plan: contract.approval is "delegated" as committed at the Contract base and at HEAD;'
            . " the acting agent approves this first revision under its own name (an agent approval, not a human approval)\n";
        if ($learningPrecedents !== null) {
            echo $learningPrecedentProjector->renderText($learningPrecedents);
        }
        echo "Next:\n  " . $nextAction . "\n";

        return 0;
    }

    /**
     * A focused-test scope extension or a base refresh needs no approval decision: say plainly whose
     * earlier approval it carries and what changed, then route to enter.
     *
     * @param list<string> $warnings
     */
    private function renderCarriedApproval(string $taskId, TaskContract $contract, string $action, array $warnings, string $format): int
    {
        $extension = $contract->scopeExtension ?? ['paths' => [], 'patterns' => [], 'added_by' => ''];
        $nextAction = 'agent-loop enter ' . $taskId;
        if ($format === 'json') {
            echo json_encode([
                'schema_version' => '1.0',
                'command' => 'workflow plan',
                'task_id' => $taskId,
                'action' => $action,
                'revision' => $contract->revision,
                'path' => PathResolver::relativeTo($this->rootPath, $contract->path),
                'goal' => $contract->goal,
                'scope' => $contract->scope,
                'validation' => $contract->validation,
                'warnings' => $warnings,
                'approval' => [
                    'state' => 'carried',
                    'carried_from_revision' => $contract->approvalCarriedFromRevision,
                    'approved_by' => $contract->approvedBy,
                    'approved_at' => $contract->approvedAt,
                    ...($contract->isDelegatedApproval() ? ['approval_policy' => TaskContract::APPROVAL_POLICY_DELEGATED] : []),
                    'scope_extension' => $extension,
                    'new_human_approval' => false,
                ],
                'next_action' => $nextAction,
                'next_action_kind' => \voku\AgentLoop\Run\RunPolicyEvaluation::KIND_COMMAND,
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";

            return 0;
        }

        echo "[OK] workflow plan: Contract {$action} for {$taskId} revision {$contract->revision}\n";
        echo "[OK] workflow plan: durable source {$contract->path}\n";
        echo sprintf(
            "[OK] workflow plan: approval carried from revision %d (approved by %s at %s%s); no new human approval was recorded\n",
            $contract->approvalCarriedFromRevision ?? 0,
            $contract->approvedBy ?? 'unknown',
            $contract->approvedAt ?? 'unknown',
            $contract->isDelegatedApproval() ? ', a delegated approval' : '',
        );
        if (($extension['kind'] ?? null) === TaskContract::SCOPE_EXTENSION_BASE_REFRESH) {
            echo '[OK] workflow plan: base refreshed by ' . ($extension['refreshed_by'] ?? '') . ' from ' . ($extension['from_base_commit'] ?? '')
                . ' to ' . ($extension['to_base_commit'] ?? '') . "; no approved scope path or committed .agent-loop/init.json changed in between, and enter starts a new Run on the new base\n";
        } else {
            echo '[OK] workflow plan: focused test files added by ' . ($extension['added_by'] ?? '') . ': ' . implode(', ', $extension['paths'] ?? [])
                . ' (matching ' . implode(', ', $extension['patterns'] ?? []) . " from the committed .agent-loop/init.json)\n";
        }
        foreach ($contract->coverageClaims() as $claim) {
            // An unverified assertion for the reviewers, not evidence.
            echo '[OK] workflow plan: coverage claim (unverified): ' . $claim['path'] . ' covers acceptance criterion ' . $claim['criterion_sha256'] . "\n";
        }
        foreach ($warnings as $warning) {
            echo '[WARN] workflow plan: ' . $warning . "\n";
        }
        echo "Next:\n  " . $nextAction . "\n";

        return 0;
    }

    /**
     * `finish` needs passing evidence for every validation entry on its own, so one entry that chains several
     * commands (`a; b`, `a && b`) can only be satisfied as a single unit and tends to fail late, at finish, and
     * force a Contract revision with a new human approval. Commands inside quotes are not chains.
     *
     * @param list<string> $validations
     *
     * @return list<string>
     */
    private static function chainedValidationWarnings(array $validations): array
    {
        $warnings = [];
        foreach ($validations as $index => $validation) {
            $quote = null;
            $chained = false;
            $length = strlen($validation);
            for ($i = 0; $i < $length; ++$i) {
                $char = $validation[$i];
                if ($char === '\\' && $quote !== "'") {
                    ++$i;

                    continue;
                }
                if ($quote !== null) {
                    $quote = $char === $quote ? null : $quote;

                    continue;
                }
                if ($char === "'" || $char === '"') {
                    $quote = $char;

                    continue;
                }
                $pair = substr($validation, $i, 2);
                if ($char === ';' || $pair === '&&' || $pair === '||') {
                    $chained = true;

                    break;
                }
            }
            if ($chained) {
                $warnings[] = sprintf(
                    'validation #%d chains several commands (; && or ||); finish expects passing evidence per entry, so give each command its own --validation: %s',
                    $index + 1,
                    $validation,
                );
            }
        }

        return $warnings;
    }

    /**
     * Pre-review validation runs on an exported copy of the accepted candidate (tracked files only) whenever the shared
     * checkout differs from the base outside the approved scope, so ignored files such as vendor/ are absent there. A
     * consumer that scaffolds without committing meets this only at the first validation, after approval, and pays
     * for it with a revised Contract. Saying so before approval uses the gateway's own predicate and blocks nothing.
     *
     * @return list<string>
     */
    private function sharedCheckoutExportWarnings(TaskContract $contract): array
    {
        if ($contract->validation === [] || $contract->scope === [] || $contract->baseCommit === null) {
            return [];
        }

        try {
            if ((new InitContractSettings($this->rootPath))->committedWorkspace($contract->baseCommit) !== InitContractSettings::WORKSPACE_SHARED) {
                return [];
            }
            $root = realpath($this->rootPath);
            $state = realpath((new ProjectLayout($this->rootPath))->stateRoot());
            $statePath = is_string($root) && is_string($state) && str_starts_with($state, $root . DIRECTORY_SEPARATOR)
                ? substr($state, strlen($root) + 1)
                : null;
            $differs = (new CandidateWorkspaceIdentity())->differsOutsideScope(
                $this->rootPath,
                $contract->baseCommit,
                $statePath,
                CandidateWorkspaceIdentity::normalizeScope($contract->scope),
            );
        } catch (RuntimeException $exception) {
            // The check only informs the approval; the validation gateway reports the real failure if it recurs.
            return ['could not check whether pre-review validation will run on an exported copy of tracked files only: ' . $exception->getMessage()];
        }

        return $differs
            ? ['the checkout differs from base commit ' . $contract->baseCommit . ' outside the Contract scope, so pre-review validation will run on an exported copy of tracked files only, without ignored files such as vendor/; commit those changes and re-plan with --base-commit set to the new HEAD before approval, or declare the dependency preparation (for example composer install) as validation']
            : [];
    }

    /**
     * The Session owner decides which Sessions are active: ephemeral exploration
     * Sessions never are, and more than one open governed Session is refused by
     * the owner itself (AmbiguousActiveSession).
     */
    private function activeSession(string $taskId): ?Session
    {
        $root = (new ProjectLayout($this->rootPath))->sessionsRoot();
        if (!is_dir($root)) {
            return null;
        }

        return (new SessionStore())->activeForTask($root, $taskId);
    }

    /**
     * Refuse a selection the declared manifest cannot resolve before any Contract is written.
     *
     * Recall owns the catalog, the arguments and their validation; `enter` asks Recall the same
     * question against the same manifest and would refuse only after approval (#1082).
     *
     * @param list<array{id: string, arguments: array<string, bool|int|string>}> $operatingPrompts
     */
    private function assertOperatingPromptsResolve(string $manifest, array $operatingPrompts): void
    {
        // The store keeps the trimmed path, so check that same location.
        $manifest = trim($manifest);
        try {
            $catalog = new OperatingPromptCatalog([PathResolver::join($this->rootPath, $manifest)]);
        } catch (RuntimeException $exception) {
            throw new InvalidArgumentException($exception->getMessage() . '. No Contract was written.', 0, $exception);
        }
        $errors = [];
        foreach ($operatingPrompts as $selection) {
            $result = $catalog->validate(new OperatingPromptRequest($selection['id'], $selection['arguments']));
            if (!$result->valid) {
                array_push($errors, ...$result->errors);
            }
        }
        if ($errors !== []) {
            throw new InvalidArgumentException('Operating prompt selection does not resolve against ' . $manifest . ': ' . implode('; ', $errors) . '. No Contract was written.');
        }
    }

    /**
     * The surfaces of a new revision (#1492). Like the pre-review list (#1518), a revision that names no
     * surface keeps the existing ones, with or without --supersede; --surface replaces them and
     * --clear-surfaces removes them. Either change makes an unapproved candidate whose card shows it;
     * only an unchanged list can be carried.
     *
     * @param array{scopeOnly: bool, surfaces: list<string>, clearSurfaces: bool} $options
     * @return list<string>
     */
    private static function revisedSurfaces(TaskContract $existing, array $options): array
    {
        if ($options['clearSurfaces']) {
            return [];
        }
        if ($options['scopeOnly'] || $options['surfaces'] === []) {
            return $existing->surfaces;
        }

        return $options['surfaces'];
    }

    /**
     * The pre-review list (#1518) of the revision being written, and a note on how it was chosen. An explicit list
     * replaces any default; --no-pre-review-validation plans none. Otherwise a later revision keeps the list of the
     * revision it replaces, so supersession never drops a policy or an earlier opt-out, and only a new Contract takes
     * `contract.validation.pre_review` from `.agent-loop/init.json` as committed at its base. An invalid project list
     * refuses planning (InitContractSettings throws). A list that differs from the previous revision's is noted.
     *
     * @param list<string> $explicit
     * @param list<string> $notes
     * @return list<string>
     */
    private function resolvePreReviewValidation(array $explicit, bool $optOut, ?TaskContract $existing, ?string $baseCommit, array &$notes): array
    {
        if ($explicit !== []) {
            $resolved = $explicit;
            $notes[] = 'pre-review validation as given with --pre-review-validation';
        } elseif ($optOut) {
            $resolved = [];
            $notes[] = 'no pre-review list (--no-pre-review-validation): every pre-review stage runs the full validation list';
        } elseif ($existing !== null) {
            $resolved = $existing->preReviewValidation;
            if ($resolved !== []) {
                $notes[] = sprintf('pre-review validation kept from revision %d', $existing->revision);
            }
        } else {
            $resolved = (new InitContractSettings($this->rootPath))->committedPreReviewValidation($baseCommit);
            if ($resolved !== []) {
                $notes[] = sprintf(
                    'pre-review validation copied from contract.validation.pre_review in .agent-loop/init.json at %s; it runs only once this revision is approved',
                    (string) $baseCommit,
                );
            }
        }
        if ($existing !== null && $resolved !== $existing->preReviewValidation) {
            $notes[] = sprintf(
                'the pre-review list differs from revision %d (was: %s; now: %s)',
                $existing->revision,
                $existing->preReviewValidation === [] ? 'none' : implode(' | ', $existing->preReviewValidation),
                $resolved === [] ? 'none' : implode(' | ', $resolved),
            );
        }

        return $resolved;
    }

    /**
     * @param list<string> $tokens
     * @return array{by: string, files: list<string>, goal: string, scope: list<string>, scopeOnly: bool, coverageClaims: list<string>, nonGoals: list<string>, validation: list<string>, preReviewValidation: list<string>, noPreReviewValidation: bool, acceptanceCriteria: list<string>, acceptanceObservations: list<array{acceptance: string, validations: list<string>}>, tags: list<string>, surfaces: list<string>, clearSurfaces: bool, behaviorAnchors: list<string>, operatingPromptManifest: string|null, operatingPrompts: list<array{id: string, arguments: array<string, bool|int|string>}>, baseCommit: string|null, supersede: bool, replanRejected: int|null, format: string, details: bool}
     */
    private function parse(array $tokens): array
    {
        $by = null;
        $files = [];
        $goal = null;
        $scope = [];
        $scopeAdditions = [];
        $coverageClaims = [];
        $nonGoals = [];
        $validation = [];
        $preReviewValidation = [];
        $noPreReviewValidation = false;
        $acceptanceCriteria = [];
        $acceptanceObservations = [];
        $tags = [];
        $surfaces = [];
        $clearSurfaces = false;
        $behaviorAnchors = [];
        $operatingPromptManifest = null;
        $operatingPrompts = [];
        $operatingPromptIds = [];
        $baseCommit = null;
        $supersede = false;
        $replanRejected = null;
        $format = 'text';
        $details = false;

        for ($i = 0, $count = count($tokens); $i < $count; ++$i) {
            $token = $tokens[$i];
            if ($token === '--supersede') {
                if ($supersede) {
                    throw new InvalidArgumentException('--supersede may be provided only once.');
                }
                $supersede = true;
                continue;
            }
            if ($token === '--clear-surfaces') {
                if ($clearSurfaces) {
                    throw new InvalidArgumentException('--clear-surfaces may be provided only once.');
                }
                $clearSurfaces = true;
                continue;
            }
            if ($token === '--replan-rejected') {
                if ($replanRejected !== null) {
                    throw new InvalidArgumentException('--replan-rejected may be provided only once.');
                }
                $value = $tokens[$i + 1] ?? '';
                if (preg_match('/^[1-9][0-9]*$/', $value) !== 1) {
                    throw new InvalidArgumentException('--replan-rejected requires the positive rejected Contract revision.');
                }
                $replanRejected = (int) $value;
                ++$i;
                continue;
            }
            if ($token === '--no-pre-review-validation') {
                $noPreReviewValidation = true;
                continue;
            }
            if ($token === '--json') {
                $format = 'json';
                continue;
            }
            if ($token === '--details') {
                $details = true;
                continue;
            }
            if ($token === '--format=json' || $token === '--format=text') {
                $format = substr($token, 9);
                continue;
            }
            if ($token === '--format') {
                if (!isset($tokens[$i + 1]) || str_starts_with($tokens[$i + 1], '--')) {
                    throw new InvalidArgumentException('--format requires a value.');
                }
                $formatVal = trim($tokens[++$i]);
                if (!in_array($formatVal, ['text', 'json'], true)) {
                    throw new InvalidArgumentException('--format must be "text" or "json".');
                }
                $format = $formatVal;
                continue;
            }
            if (!in_array($token, ['--by', '--file', '--goal', '--scope', '--add-scope', '--add-scope-covers', '--non-goal', '--validation', '--pre-review-validation', '--acceptance', '--acceptance-observation', '--tag', '--surface', '--behavior-anchor', '--operating-prompt-manifest', '--operating-prompt', '--base-commit'], true)) {
                throw new InvalidArgumentException('Unknown option: ' . $token);
            }
            if (!isset($tokens[$i + 1]) || str_starts_with($tokens[$i + 1], '--')) {
                throw new InvalidArgumentException($token . ' requires a value.');
            }

            $value = trim($tokens[++$i]);
            if ($value === '') {
                throw new InvalidArgumentException($token . ' requires a non-empty value.');
            }

            switch ($token) {
                case '--by':
                    $by = $value;
                    break;
                case '--file':
                    $files[] = $value;
                    break;
                case '--goal':
                    $goal = $value;
                    break;
                case '--scope':
                    $scope[] = $value;
                    break;
                case '--add-scope':
                    $scopeAdditions[] = $value;
                    break;
                case '--add-scope-covers':
                    $coverageClaims[] = $value;
                    break;
                case '--non-goal':
                    $nonGoals[] = $value;
                    break;
                case '--validation':
                    $validation[] = $value;
                    break;
                case '--pre-review-validation':
                    $preReviewValidation[] = $value;
                    break;
                case '--acceptance':
                    $acceptanceCriteria[] = $value;
                    break;
                case '--acceptance-observation':
                    $acceptanceObservations[] = $this->acceptanceObservation($value);
                    break;
                case '--tag':
                    $tags[] = $value;
                    break;
                case '--surface':
                    $surfaces[] = $value;
                    break;
                case '--behavior-anchor':
                    $behaviorAnchors[] = $value;
                    break;
                case '--operating-prompt-manifest':
                    if ($operatingPromptManifest !== null) {
                        throw new InvalidArgumentException('--operating-prompt-manifest may be provided only once.');
                    }
                    $operatingPromptManifest = $value;
                    break;
                case '--operating-prompt':
                    $selection = $this->operatingPrompt($value);
                    if (isset($operatingPromptIds[$selection['id']])) {
                        throw new InvalidArgumentException('Operating prompt selected more than once: ' . $selection['id']);
                    }
                    $operatingPromptIds[$selection['id']] = true;
                    $operatingPrompts[] = $selection;
                    break;
                case '--base-commit':
                    $baseCommit = $value;
                    break;
            }
        }

        if ($by === null) {
            throw new InvalidArgumentException('--by is required.');
        }
        $scopeOnly = $scopeAdditions !== [];
        if ($coverageClaims !== [] && !$scopeOnly) {
            throw new InvalidArgumentException('--add-scope-covers requires --add-scope.');
        }
        if ($scopeOnly) {
            if (!$supersede) {
                throw new InvalidArgumentException('--add-scope requires --supersede.');
            }
            if ($files !== [] || $goal !== null || $scope !== [] || $validation !== [] || $preReviewValidation !== [] || $noPreReviewValidation
                || $nonGoals !== [] || $acceptanceCriteria !== [] || $acceptanceObservations !== []
                || $tags !== [] || $surfaces !== [] || $clearSurfaces || $behaviorAnchors !== [] || $operatingPromptManifest !== null
                || $operatingPrompts !== [] || $baseCommit !== null) {
                throw new InvalidArgumentException('--add-scope is a scope-only amendment; do not mix it with other Contract fields.');
            }
        } else {
            if ($files === []) {
                throw new InvalidArgumentException('--file is required.');
            }
            if ($goal === null) {
                throw new InvalidArgumentException('--goal is required.');
            }
            if ($validation === []) {
                throw new InvalidArgumentException('--validation is required.');
            }
        }
        if ($clearSurfaces && $surfaces !== []) {
            throw new InvalidArgumentException('--clear-surfaces removes every surface; do not combine it with --surface.');
        }
        if ($noPreReviewValidation && $preReviewValidation !== []) {
            throw new InvalidArgumentException('--no-pre-review-validation cannot be combined with --pre-review-validation.');
        }
        if ($operatingPrompts !== [] && $operatingPromptManifest === null) {
            throw new InvalidArgumentException('--operating-prompt requires --operating-prompt-manifest.');
        }
        if ($operatingPromptManifest !== null && $operatingPrompts === []) {
            throw new InvalidArgumentException('--operating-prompt-manifest requires at least one --operating-prompt.');
        }

        $normalizedScope = $this->normalizeScope($scopeOnly ? $scopeAdditions : ($scope === [] ? $files : $scope));
        if (!$scopeOnly && $scope !== []) {
            $outside = ApprovedScope::fromEntries($normalizedScope)
                ->partition($this->normalizeScope($files))['outside'];
            if ($outside !== []) {
                throw new InvalidArgumentException(
                    '--scope excludes --file path(s): ' . implode(', ', $outside)
                    . '. Include them in --scope or omit --scope.',
                );
            }
        }

        return [
            'by' => $by,
            'files' => $files,
            'goal' => $goal ?? '',
            'scope' => $normalizedScope,
            'scopeOnly' => $scopeOnly,
            'coverageClaims' => $coverageClaims,
            'nonGoals' => $nonGoals,
            'validation' => $validation,
            'preReviewValidation' => $preReviewValidation,
            'noPreReviewValidation' => $noPreReviewValidation,
            'acceptanceCriteria' => $acceptanceCriteria,
            'acceptanceObservations' => $acceptanceObservations,
            'tags' => $tags,
            // Refused before anything is written: an unknown or repeated surface (#1492).
            'surfaces' => ContractSurface::canonical($surfaces),
            'clearSurfaces' => $clearSurfaces,
            'behaviorAnchors' => $behaviorAnchors,
            'operatingPromptManifest' => $operatingPromptManifest,
            'operatingPrompts' => $operatingPrompts,
            'baseCommit' => $baseCommit,
            'supersede' => $supersede,
            'replanRejected' => $replanRejected,
            'format' => $format,
            'details' => $details,
        ];
    }

    /**
     * @param list<string> $scope
     * @return list<string>
     */
    private function normalizeScope(array $scope): array
    {
        $normalized = [];
        foreach ($scope as $path) {
            $normalized[] = TaskContractStore::normalizeScopePath($path);
        }

        return $normalized;
    }

    /** @return array{acceptance: string, validations: list<string>} */
    private function acceptanceObservation(string $json): array
    {
        try {
            $data = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new InvalidArgumentException('Acceptance observation must be valid JSON: ' . $exception->getMessage(), 0, $exception);
        }
        if (!is_array($data) || !is_string($data['acceptance'] ?? null) || !is_array($data['validations'] ?? null)) {
            throw new InvalidArgumentException('Acceptance observation requires string acceptance and array validations.');
        }
        $acceptance = trim($data['acceptance']);
        if ($acceptance === '') {
            throw new InvalidArgumentException('Acceptance observation requires a non-empty acceptance criterion.');
        }
        $validations = [];
        foreach ($data['validations'] as $validation) {
            if (!is_string($validation) || trim($validation) === '') {
                throw new InvalidArgumentException('Acceptance observation validations must contain non-empty strings.');
            }
            $validations[] = trim($validation);
        }
        $validations = array_values(array_unique($validations));
        if ($validations === []) {
            throw new InvalidArgumentException('Acceptance observation requires at least one validation command.');
        }

        return ['acceptance' => $acceptance, 'validations' => $validations];
    }

    /** @return array{id: string, arguments: array<string, bool|int|string>} */
    private function operatingPrompt(string $json): array
    {
        try {
            $data = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new InvalidArgumentException('Operating prompt selection must be valid JSON: ' . $exception->getMessage(), 0, $exception);
        }
        if (!is_array($data) || !is_string($data['id'] ?? null) || !is_array($data['arguments'] ?? [])) {
            throw new InvalidArgumentException('Operating prompt selection requires string id and object arguments.');
        }
        $id = trim($data['id']);
        if ($id === '' || preg_match('/^[a-z][a-z0-9._-]*$/', $id) !== 1) {
            throw new InvalidArgumentException('Operating prompt id must match [a-z][a-z0-9._-]*.');
        }
        $arguments = [];
        foreach ($data['arguments'] ?? [] as $name => $argument) {
            if (!is_string($name) || preg_match('/^[a-z][a-z0-9_]*$/', $name) !== 1 || (!is_bool($argument) && !is_int($argument) && !is_string($argument))) {
                throw new InvalidArgumentException('Operating prompt arguments must use valid names and bool, int, or string values.');
            }
            $arguments[$name] = $argument;
        }
        ksort($arguments);

        return ['id' => $id, 'arguments' => $arguments];
    }
}
