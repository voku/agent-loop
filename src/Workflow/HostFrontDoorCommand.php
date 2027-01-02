<?php

declare(strict_types=1);

namespace voku\AgentLoop\Workflow;

use ItpContext\Attribute\Rule;
use voku\AgentLoop\Context\ArchitectureRules;
use voku\AgentLoop\Init\InitReviewPolicySettings;
use voku\AgentLoop\Workflow\Explanation\DecisionBinding;
use voku\AgentLoop\Workflow\Explanation\HostDecisionVisual;
use voku\AgentLoop\Workflow\Explanation\WorkflowExplainCommand;
use voku\AgentLoop\Workflow\Transparency\ApprovedScope;
use Closure;
use InvalidArgumentException;
use RuntimeException;
use Throwable;
use voku\AgentKanban\ExternalIssue\ExternalIssueProvider;
use voku\AgentLearning\FindingParser;
use voku\AgentLearning\FindingTransitionManager;
use voku\AgentLoop\AgentLoopVerifier;
use voku\AgentLoop\Execution\CandidateWorkspaceIdentity;
use voku\AgentLoop\Execution\ExecutionGateway;
use voku\AgentLoop\Execution\ExecutionPlanStore;
use voku\AgentLoop\Execution\ExecutionProfileName;
use voku\AgentLoop\Execution\ExecutionProfileSelectionStore;
use voku\AgentLearning\LearningClassification;
use voku\AgentLearning\LearningNoteEvidenceState;
use voku\AgentLearning\LearningNoteRepositoryEvidenceReview;
use voku\AgentLearning\LearningNoteService;
use voku\AgentLearning\RunLearningDecision;
use voku\AgentLearning\RunLearningDecisionStore;
use voku\AgentLoop\Cli\OptionTokens;
use voku\AgentLoop\GitWorkTree;
use voku\AgentLoop\Init\InitContractSettings;
use voku\AgentLoop\Init\RepositoryActivation;
use voku\AgentLoop\Init\RepositorySetupService;
use voku\AgentLoop\LineNotes\LineNoteStore;
use voku\AgentLoop\PathResolver;
use voku\AgentLoop\Presentation\MessageCatalog;
use voku\AgentLoop\Presentation\TerminalText;
use voku\AgentLoop\ProjectLayout;
use voku\AgentLoop\Run\RunCommandInvocation;
use voku\AgentLoop\Run\ClosedRunRecord;
use voku\AgentLoop\Run\GovernedRun;
use voku\AgentLoop\Run\GovernedRunStore;
use voku\AgentLoop\Run\CanonicalJson;
use voku\AgentLoop\Run\MapReadinessObservation;
use voku\AgentLoop\Run\RunManifest;
use voku\AgentLoop\Run\RunManifestProjector;
use voku\AgentLoop\Run\RunManifestTransitionWriter;
use voku\AgentLoop\Run\RunRetirementStore;
use voku\AgentLoop\Run\RunVerificationReceiptStore;
use voku\AgentLoop\Run\RunPolicyEvaluation;
use voku\AgentLoop\Run\RunPolicyEvaluator;
use voku\AgentRecallCompiler\CompileRequest;
use voku\AgentRecallCompiler\CompileResult;
use voku\AgentRecallCompiler\Output\CompiledRecallOutput;
use voku\AgentRecallCompiler\Output\CompiledRecallOutputReader;
use voku\AgentRecallCompiler\Output\RenderedLearningPrecedent;
use voku\AgentRecallCompiler\Output\SuppressedLearningPrecedent;
use voku\AgentRecallCompiler\OutcomeCloseOutService;
use voku\AgentRecallCompiler\OutcomeLoggingConfig;
use voku\AgentRecallCompiler\RecallRootResolver;
use voku\AgentSession\Session;
use voku\AgentSession\SessionStore;
use voku\AgentSession\UnreadableSessionMetadata;
use voku\AgentSession\ValidationStatus;

/**
 * Host-facing lifecycle front door for governed coding work.
 *
 * `enter` reconciles deterministic post-approval preparation. `finish` collects
 * deterministic close-out evidence and accepts only explicit authority-bearing
 * review / Learning inputs. Neither command invents approval, judgment, or risk.
 *
 * @phpstan-type LearningMaintenance array{note_id: string, pattern_key: string|null, evidence_state: string, matching_task_files: list<string>, note_scope: list<string>, matching_note_scope: list<string>, message: string, review_command: string}
 */
final readonly class HostFrontDoorCommand
{
    /** How a planning host turns the committed planning choices into a proposal; JSON keeps this English text. */
    private const string PLANNING_INSTRUCTION = 'Advisory only: classify from the actual changes, never file extension alone. Templates, commands and agent instructions are not automatically pure prose; if uncertain, keep the normal path. Never remove a required reviewer or approved check. prose_review_profile: propose this profile in the approval message for confirmed pure prose. blindspot_policy when_evidence, for any other task: without concrete evidence propose the correctness review alone (--reviewers replaces a configured review.reviewers list, so name its other reviewers too), with evidence add the blind-spot reviewer; a change to what a safeguard enforces keeps both reviews. project_default proposes nothing. Select after approval and before the next enter: workflow execution-profile <task-id> --profile <profile> [--reviewers <id,...>] --by <actor>. Under delegated approval select only prose_review_profile without the developer\'s word. When proposing blind-spot review, put the candidate-specific reason, a concrete question and any already-found finding summary and reference in the Contract goal so reviewers receive it; do not copy the whole history.';

    /** What a planning host does with the checks the project leaves to external CI; JSON keeps this English text. */
    private const string EXTERNAL_CI_INSTRUCTION = "The project's external CI runs these checks, and a task finishes without waiting for them. Leave them out of --validation and list the focused commands that prove this change. List such a check only when this task must have its result before it finishes; it then blocks like any other validation command.";
    private const string PREPARE_INSTRUCTION = "Before a command from a Git-ignored path such as vendor/bin, list the project's prepare command it needs.";

    private const string DETAILS_HELP = "--details: while a human decision is pending, the text output is the decision brief and each choice's command; --details adds the full decision card and the context. JSON names the next step, the problems, the decision and one state per owner; --details adds the whole manifest and the context.\n";

    private string $rootPath;

    private ?Closure $recallCompiler;

    private Closure $recallOutcomeCloser;

    private Closure $targetEvidenceProjector;

    /** Set only when an embedding host injects an external issue provider (#1478); Loop never configures one. */
    private ?TaskValidity $remoteTaskValidity;
    /**
     * @param null|callable(CompileRequest): CompileResult $recallCompiler
     * @param null|callable(OutcomeLoggingConfig): string $recallOutcomeCloser
     * @param null|callable(list<string>, ?TaskContract): array<string, mixed> $targetEvidenceProjector
     * @param ExternalIssueProvider|null $externalIssueProvider an embedding host's tracker adapter; with it, enter
     *        and finish also ask it, once per command and with $externalIssueQuery, whether the task's issue is still
     *        active remotely (#1478); see HostFrontDoorApplication for how agent-kanban matches cards to issues
     * @param WorkflowDecisionTerminalRenderer|false|null $terminal the terminal a pending decision is laid out for,
     *        false for the plain rows, null to find out where this process writes
     */
    public function __construct(
        string $rootPath,
        ?callable $recallCompiler = null,
        ?callable $recallOutcomeCloser = null,
        ?callable $targetEvidenceProjector = null,
        ?ExternalIssueProvider $externalIssueProvider = null,
        string $externalIssueQuery = '',
        private WorkflowDecisionTerminalRenderer|false|null $terminal = null,
    ) {
        $this->rootPath = $rootPath;
        $this->remoteTaskValidity = $externalIssueProvider === null
            ? null
            : new TaskValidity($rootPath, $externalIssueProvider, $externalIssueQuery);
        $this->targetEvidenceProjector = $targetEvidenceProjector === null
            ? (new WorkflowTargetEvidenceProjector($rootPath))->project(...)
            : Closure::fromCallable($targetEvidenceProjector);
        $this->recallCompiler = $recallCompiler === null ? null : Closure::fromCallable($recallCompiler);
        $this->recallOutcomeCloser = $recallOutcomeCloser === null
            ? (new OutcomeCloseOutService())->close(...)
            : Closure::fromCallable($recallOutcomeCloser);
    }

    /**
     * @param list<string> $args
     * @param list<string>|null $rerunCommand the invocation an unreadable-Session repair names for the rerun;
     *        defaults to `agent-loop <command> <args>` (a wrapping adapter passes the command it was given, so
     *        finish also names an answer in it that was not recorded)
     * @param null|Closure(Throwable): void $unreadableSessionFailureHandler in text mode, receives an
     *        unreadable-Session failure instead of it being printed (the command then returns 1); a wrapping
     *        adapter that reports that failure itself passes one
     */
    public function run(
        string $command,
        array $args,
        bool $showDecisionPresentation = true,
        ?array $rerunCommand = null,
        ?Closure $unreadableSessionFailureHandler = null,
    ): int {
        try {
            return match ($command) {
                'enter' => MapReadinessObservation::during($this->rootPath, fn (): int => $this->enter($args, $showDecisionPresentation)),
                'finish' => MapReadinessObservation::during($this->rootPath, fn (): int => $this->finish($args, $showDecisionPresentation, array_slice($rerunCommand ?? ['agent-loop', $command, ...$args], 3))),
                'quick' => $this->quick($args),
                'repair' => (new WorkflowRepairCommand($this->rootPath))->run($args),
                'pipeline' => (new WorkflowPipelineCommand($this->rootPath))->run($args),
                default => throw new InvalidArgumentException('Unknown host front-door command: ' . $command),
            };
        } catch (Throwable $exception) {
            return $this->refuse($command, $args, $exception, $rerunCommand, $unreadableSessionFailureHandler);
        }
    }

    /**
     * #1487: refuse `finish --workspace` before a caller outside this class (the Finding-ID adapter) records
     * anything for it, rendered as finish renders the refusal. Null when finish may observe that workspace: no
     * --workspace, a closed Run, or a registered worktree holding exactly the reviewed candidate.
     *
     * @param list<string> $args
     */
    public function refuseUnobservableFinishWorkspace(array $args): ?int
    {
        try {
            $taskId = new WorkflowTaskId($args[0] ?? '');
            $workspace = $this->finishWorkspace($taskId->value, array_slice($args, 1));
            if ($workspace === null || ClosedRunRecord::find($this->rootPath, $taskId->value) !== null) {
                return null;
            }
            if ($this->boundRunAcceptedNoCandidate($taskId->value, $workspace)) {
                return null;
            }
            $this->assertFinishWorkspaceHoldsReviewedCandidate($taskId->value, $workspace);

            return null;
        } catch (Throwable $exception) {
            return $this->refuse('finish', $args, $exception, null, null);
        }
    }

    /**
     * @param list<string> $args
     * @param list<string>|null $rerunCommand
     */
    private function refuse(string $command, array $args, Throwable $exception, ?array $rerunCommand, ?Closure $unreadableSessionFailureHandler): int
    {
        if (OptionTokens::wantsJson($args)) {
            $taskId = $this->extractTaskIdQuietly($args);
            $error = [
                'code' => $command . '.failed',
                'owner' => 'agent-loop',
                'message' => $exception->getMessage(),
            ];
            $payload = [
                'schema_version' => '1.0',
                'command' => $command,
                'task_id' => $taskId,
                'status' => 'error',
                'mutation_status' => 'refused',
                'error' => $error,
                'blockers' => [$error],
                'next_action' => $exception->getMessage(),
                'next_action_kind' => RunPolicyEvaluation::KIND_HOST_WORK,
                'next_action_invocation' => null,
            ];
            if ($taskId !== null) {
                try {
                    // A refused quick that created no Contract says itself what to do; the manifest of a task without a
                    // Contract only knows the way to a governed one. An unreadable Contract throws here.
                    if ($command !== 'quick' || (new TaskContractStore($this->rootPath))->find($taskId) !== null) {
                        $manifest = (new RunManifestProjector($this->rootPath))->project($taskId);
                        $policy = (new RunPolicyEvaluator())->evaluateManifest($manifest);
                        $payload['next_action'] = $policy->nextAction;
                        $payload['next_action_kind'] = $policy->nextActionKind;
                        $payload['next_action_invocation'] = $policy->nextActionInvocation?->toArray();
                        $payload['manifest'] = $manifest->toArray();
                    }
                } catch (Throwable) {
                    // Projecting manifest failed, keep minimal payload
                }
            }
            // An unreadable Session blocks every task-scoped Session lookup, even when the task's own
            // manifest looks healthy (the Session may belong to another task), so its repair outranks
            // the manifest's next action: rerunning the command or a pipeline step cannot clear it.
            $recovery = self::rerunnable($command)
                ? UnreadableSessionRecovery::fromThrowable($exception, $rerunCommand ?? ['agent-loop', $command, ...$args])
                : null;
            if ($recovery !== null) {
                $payload['error'] = $recovery->error();
                $payload['blockers'] = [$recovery->error()];
                $payload['next_action'] = $recovery->nextAction();
                $payload['next_action_kind'] = $recovery->nextActionKind();
                $payload['next_action_invocation'] = null;
                $payload['unreadable_sessions'] = $recovery->unreadableSessions();
            }
            echo json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";

            return $this->failureExitCode($command, $args, $exception);
        }

        if ($unreadableSessionFailureHandler !== null && UnreadableSessionRecovery::fromThrowable($exception, []) !== null) {
            $unreadableSessionFailureHandler($exception);

            return 1;
        }
        fwrite(STDERR, '[FAIL] ' . $command . ': ' . $exception->getMessage() . "\n");
        $recovery = self::rerunnable($command)
            ? UnreadableSessionRecovery::fromThrowable($exception, $rerunCommand ?? ['agent-loop', $command, ...$args])
            : null;
        if ($recovery !== null) {
            fwrite(STDERR, implode("\n", $recovery->textLines()) . "\n");
        }

        return $this->failureExitCode($command, $args, $exception);
    }

    /**
     * The Session repair when the close is blocked by the verify gate while Session metadata is unreadable.
     * The rerun is a plain `finish`: decisions recorded by this call (acknowledgement, Learning) stay recorded.
     */
    private function unreadableSessionsBlockingVerify(RunPolicyEvaluation $policy, string $taskId, string $format): ?UnreadableSessionRecovery
    {
        if (!in_array('verification.verify', array_column($policy->blockers, 'code'), true)) {
            return null;
        }
        $root = (new ProjectLayout($this->rootPath))->sessionsRoot();
        $unreadable = is_dir($root) ? (new SessionStore())->unreadable($root) : [];
        if ($unreadable === []) {
            return null;
        }

        return UnreadableSessionRecovery::fromThrowable(
            new UnreadableSessionMetadata($unreadable),
            $format === 'json' ? ['agent-loop', 'finish', $taskId, '--format=json'] : ['agent-loop', 'finish', $taskId],
        );
    }

    /**
     * Whether rerunning `$command` unchanged is the right step after a Session repair. `quick` is not: it has
     * already created and approved its Contract when Run preparation fails, so its rerun would be refused or
     * create a second Contract. `pipeline` and `repair` report their own failures.
     */
    private static function rerunnable(string $command): bool
    {
        return in_array($command, ['enter', 'finish'], true);
    }

    /**
     * The advisory hints for a complete finish. They name no reviewer, stage, blocker or Learning input,
     * and nothing runs their entry points.
     *
     * @return list<array{surface: string, activity: string, entry_points: list<string>, authority: 'advisory'}>
     */
    private function developerHints(string $taskId): array
    {
        try {
            return ContractSurface::developerHintsForTask($this->rootPath, $taskId);
        } catch (Throwable) {
            // Hints are advisory; an unreadable Contract only means none are offered.
            return [];
        }
    }

    /** Whether `$exception` is agent-session's unreadable-metadata refusal, which run() turns into its repair. */
    private static function isUnreadableSession(Throwable $exception): bool
    {
        return UnreadableSessionRecovery::fromThrowable($exception, []) !== null;
    }

    /** @param list<string> $args */
    private function extractTaskIdQuietly(array $args): ?string
    {
        $candidate = $args[0] ?? null;
        if (!is_string($candidate) || $candidate === '' || str_starts_with($candidate, '-')) {
            return null;
        }

        try {
            return (new WorkflowTaskId($candidate))->value;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @param list<string> $args
     * @SuppressWarnings("PHPMD.StaticAccess")
     */
    private function enter(array $args, bool $showDecisionPresentation): int
    {
        if ($this->helpRequested($args)) {
            echo "Usage: agent-loop enter <task-id> [--details] [--visual] [--request TEXT] [--target SYMBOL ...] [--format text|json] [--max-lines N] [--max-bytes N]\n";
            echo "Prepare deterministic post-approval workflow state and project bounded context before host mutation.\n";
            echo self::DETAILS_HELP;
            echo "On the initial PLAN path, --request may project existing current Map/Search evidence; it never builds indexes or chooses scope.\n";
            echo "--visual writes a local offline HTML snapshot when a human decision is pending. JSON exposes decision_visual.path.\n";
            echo "--target (Class, Class::method, Class::\$property or function; repeatable) lists files that structurally reference it in the current Map; evidence only, never scope.\n";
            echo "Example: agent-loop enter ABC-123 --format=json\n";

            return 0;
        }

        [$taskId, $tokens, $format, $maxLines, $maxBytes] = $this->enterArguments($args);
        // First, so that every later check of the board and its issue sees the card.
        $restoredCard = (new KanbanLaneSynchronizer($this->rootPath))->restoreForAmendment($taskId->value);
        // The board wins (#1406): the board and the open Run are brought in step before anything else reads them.
        (new BoardRunSync($this->rootPath))->beforeCommand($taskId->value);

        $manifest = $this->withRemoteTaskValidity((new RunManifestProjector($this->rootPath))->project($taskId->value));
        $preparationFailure = null;
        $preparationResult = null;
        if ($this->needsPreparation($manifest)) {
            try {
                $preparationResult = $this->prepareApprovedRun($taskId->value);
            } catch (Throwable $exception) {
                if ($format !== 'json' || self::isUnreadableSession($exception)) {
                    throw $exception;
                }
                $preparationFailure = $exception;
            }
            // A card a named human archived before the Run existed ends the Run this preparation just opened.
            if ($preparationFailure === null) {
                (new BoardArchiveSettlement($this->rootPath))->settle($taskId->value);
            }
            $manifest = (new RunManifestProjector($this->rootPath))->project($taskId->value);
        } elseif ($this->ownsPreparedRun($manifest) && !TaskValidity::blocks($manifest->disagreements)) {
            // A Run prepared earlier keeps its execution plan and its isolated worktree (#1724): one removed meanwhile
            // is created again, but not while a human has to decide whether the task goes on.
            try {
                if (($manifest->references['execution_plan']['state'] ?? null) === RunManifestProjector::PLAN_MISSING) {
                    (new RunManifestTransitionWriter($this->rootPath))->write($taskId->value);
                    $manifest = (new RunManifestProjector($this->rootPath))->project($taskId->value);
                }
                (new WorkflowRunPreparer($this->rootPath, $this->recallCompiler))->prepareIsolatedWorkspace($taskId->value);
            } catch (Throwable $exception) {
                if ($format !== 'json') {
                    throw $exception;
                }
                $preparationFailure = $exception;
            }
        }

        if ($preparationFailure !== null) {
            // Preparation refused deterministically. Re-running `enter` unchanged
            // cannot clear it, so the refusal is carried as a disagreement and
            // routed by the same canonical rule every other owner-reported
            // breakage uses, rather than letting the manifest name `enter` again.
            // Its message names what to fix first (for example the board).
            $manifest = $this->withPreparationDisagreement($manifest, $preparationFailure);
        }

        $policy = (new RunPolicyEvaluator())->evaluateManifest($manifest);
        // An isolated Run (#1724): every edit and command of this Run belongs in its own worktree.
        $boundWorkspace = (new ExecutionPlanStore($this->rootPath))->boundWorkspace($taskId->value);
        $fastPathRefusal = null;
        if ($boundWorkspace === null) {
            $fastPathRefusal = $this->repeatedFastPathRefusal($manifest, $policy);
        } elseif ($manifest->disagreements === [] && is_dir($boundWorkspace) && in_array('fast_path', (new TaskContractStore($this->rootPath))->load($taskId->value)->tags, true)) {
            // finish refuses the change it finds in that worktree, so this check looks there as well.
            ObservedWorkspace::during($this->rootPath, $boundWorkspace, function () use ($taskId, &$manifest, &$policy, &$fastPathRefusal): int {
                $observed = (new RunManifestProjector($this->rootPath))->project($taskId->value);
                $observedPolicy = (new RunPolicyEvaluator())->evaluateManifest($observed);
                $fastPathRefusal = $this->repeatedFastPathRefusal($observed, $observedPolicy);
                if ($fastPathRefusal !== null) {
                    [$manifest, $policy] = [$observed, $observedPolicy];
                }

                return 0;
            });
        }
        if ($fastPathRefusal !== null) {
            $policy = self::leaveFastPath($policy, $taskId->value);
        }
        $context = (new WorkflowContextCommand($this->rootPath))->build($taskId->value, $maxLines, $maxBytes, $fastPathRefusal === null ? null : $policy);
        $request = OptionTokens::value($tokens, 'request');
        $discovery = $request !== null && $this->isPlanTemplate($policy)
            ? (new WorkflowPrePlanDiscoveryProjector($this->rootPath))->project($request)
            : null;
        $criteriaPrompt = $this->isPlanTemplate($policy) ? AcceptanceCriteriaPrompt::project() : null;
        $planning = null;
        $planningWarning = null;
        $externalCi = ['checks' => [], 'warnings' => []];
        $prepare = [];
        if ($this->isPlanTemplate($policy)) {
            $head = GitWorkTree::headCommit($this->rootPath);
            $settings = new InitContractSettings($this->rootPath);
            $externalCi = $settings->committedExternalChecks($head);
            $prepare = $externalCi['checks'] === [] ? [] : $settings->committedValidation($head)['prepare'];
            try {
                $choices = (new InitReviewPolicySettings($this->rootPath))->committedPlanningRecommendations($head);
                if ($choices !== []) {
                    $planning = [
                        'source' => 'committed_project_config',
                        'commit' => $head,
                        'choices' => $choices,
                        'instruction' => self::PLANNING_INSTRUCTION,
                    ];
                }
            } catch (Throwable $exception) {
                $planningWarning = 'Committed planning recommendations are unavailable: ' . $exception->getMessage();
            }
        }
        $targets = OptionTokens::values($tokens, 'target');
        $targetEvidence = null;
        if ($targets !== []) {
            // Loop's own Contract store stays outside the agent-map guard: its failure is a Loop
            // failure and takes enter's agent-loop error path, like the manifest's earlier read.
            $contract = (new TaskContractStore($this->rootPath))->find($taskId->value);
            $targetEvidence = WorkflowTargetEvidenceProjector::abstainOnFailure(fn (): array => ($this->targetEvidenceProjector)($targets, $contract));
        }
        $warnings = [];
        if ($fastPathRefusal !== null) {
            $warnings[] = ['code' => 'enter.fast_path_refused', 'owner' => 'agent-loop', 'message' => $fastPathRefusal];
        }
        if ($planningWarning !== null) {
            $warnings[] = ['code' => 'enter.planning_unavailable', 'owner' => 'agent-loop', 'message' => $planningWarning];
        }
        foreach ($externalCi['warnings'] as $warning) {
            $warnings[] = ['code' => 'enter.external_ci_invalid', 'owner' => 'agent-loop', 'message' => substr($warning, strlen('[WARN] '))];
        }
        $baseCommit = $boundWorkspace === null || $policy->state !== 'incomplete' ? null : (new TaskContractStore($this->rootPath))->load($taskId->value)->baseCommit;
        foreach ($boundWorkspace === null || $baseCommit === null ? [] : (new ExecutionPlanStore($this->rootPath))->earlierWork($boundWorkspace, $baseCommit) as $earlier) {
            $warnings[] = [
                'code' => 'enter.earlier_worktree_holds_work',
                'owner' => 'agent-loop',
                'message' => 'An earlier Run of this task left changes in ' . $earlier . '. This Run started without them: take over what the approved Contract still needs.',
            ];
        }
        if ($preparationResult?->searchWarning !== null) {
            $warnings[] = [
                'code' => 'enter.ranked_search_unavailable',
                'owner' => 'agent-map',
                'message' => $preparationResult->searchWarning,
            ];
        }
        if ($preparationResult?->kanbanWarning !== null) {
            $warnings[] = [
                'code' => 'enter.kanban_sync_failed',
                'owner' => 'agent-kanban',
                'message' => $preparationResult->kanbanWarning,
            ];
        }
        if ($restoredCard !== null) {
            $warnings[] = [
                'code' => $restoredCard->warning === null ? 'enter.kanban_card_restored' : 'enter.kanban_sync_failed',
                'owner' => 'agent-kanban',
                'message' => $restoredCard->warning ?? sprintf('Board card %s, archived when the earlier Run closed, is back on the board in %s.', $taskId->value, $restoredCard->currentLane),
            ];
        }
        if ($preparationResult?->unindexedScopeWarning !== null) {
            $warnings[] = [
                'code' => 'enter.scope_not_indexed',
                'owner' => 'agent-map',
                'message' => $preparationResult->unindexedScopeWarning,
            ];
        }
        if ($preparationResult?->learningWarning !== null) {
            $warnings[] = [
                'code' => 'enter.learning_not_read',
                'owner' => 'agent-learning',
                'message' => $preparationResult->learningWarning,
            ];
        }
        if ($policy->mutationAllowed) {
            array_push($warnings, ...$this->withheldNoteWarnings('enter', $taskId->value));
        }
        array_push($warnings, ...$this->openLineNoteWarnings('enter', $taskId->value));
        array_push($warnings, ...$this->hostSetupDriftWarnings('enter'));

        $hookResults = [];
        if ($preparationFailure === null && $policy->mutationAllowed) {
            try {
                $hookResults = (new WorkflowHookRunner($this->rootPath))->run('enter', $taskId->value);
            } catch (Throwable $exception) {
                if ($format !== 'json' || self::isUnreadableSession($exception)) {
                    throw $exception;
                }
                $preparationFailure = $exception;
                $manifest = $this->withPreparationDisagreement($manifest, $preparationFailure);
                $policy = (new RunPolicyEvaluator())->evaluateManifest($manifest);
            }
        }

        $payload = [
            'schema_version' => '1.0',
            'command' => 'enter',
            'task_id' => $taskId->value,
            'mutation_ready' => $preparationFailure === null && $policy->mutationAllowed,
            'next_action' => $policy->nextAction,
            'next_action_kind' => $policy->nextActionKind,
            'next_action_invocation' => $policy->nextActionInvocation?->toArray(),
            'warnings' => $warnings,
            'manifest' => $manifest->toArray(),
            'context' => $context,
        ];
        if ($preparationResult !== null) {
            $payload['run_transition'] = $preparationResult->transition;
        }
        if ($boundWorkspace !== null) {
            $payload['workspace'] = $boundWorkspace;
        }
        if ($context['interaction']['question'] !== null) {
            $payload['session_question'] = $context['interaction']['question'];
        }
        if ($discovery !== null) {
            $payload['references']['discovery'] = $discovery;
        }
        if ($criteriaPrompt !== null) {
            $payload['references']['acceptance_criteria_prompt'] = $criteriaPrompt;
        }
        if ($planning !== null) {
            $payload['references']['project_planning'] = $planning;
        }
        if ($externalCi['checks'] !== []) {
            $payload['references']['external_ci'] = $prepare === []
                ? ['checks' => $externalCi['checks'], 'instruction' => self::EXTERNAL_CI_INSTRUCTION]
                : ['checks' => $externalCi['checks'], 'prepare' => $prepare, 'instruction' => self::EXTERNAL_CI_INSTRUCTION . ' ' . self::PREPARE_INSTRUCTION];
        }
        if ($targetEvidence !== null) {
            $payload['references']['target_evidence'] = $targetEvidence;
        }
        $learningPrecedents = (new WorkflowLearningPrecedentProjector($this->rootPath))->project($taskId->value);
        if ($learningPrecedents !== null) {
            $payload['learning_precedents'] = $learningPrecedents;
        }
        if ($hookResults !== []) {
            $payload['hooks'] = $hookResults;
        }
        if ($preparationFailure !== null) {
            $payload['blockers'] = [[
                'code' => 'enter.preparation_failed',
                'owner' => 'agent-loop',
                'message' => $preparationFailure->getMessage(),
            ]];
        } elseif ($policy->blockers !== []) {
            // Same blockers as finish, so both build the same decision card (GH-1325).
            $payload['blockers'] = $policy->blockers;
        }

        if ($format === 'json') {
            echo json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
        } else {
            // The labels follow the resolved language; values, tokens and the agent-facing lines stay English.
            $catalog = WorkflowPresentationLanguage::resolve($this->rootPath)->catalog();
            // While a human decision is pending the text is its brief; --details gives the full output.
            $short = $policy->nextActionKind === RunPolicyEvaluation::KIND_DECISION_REQUIRED && !OptionTokens::hasFlag($tokens, 'details');
            echo 'agent-loop enter ' . $taskId->value . "\n";
            echo $catalog->text('Run: ') . $manifest->runId . "\n";
            if (!$short) {
                echo $catalog->text('Mode: ') . $manifest->mode . "\n";
            }
            echo $catalog->text('State: ') . $policy->state . "\n";
            if (!$short) {
                echo $catalog->text('Mutation: ') . ($policy->mutationAllowed ? 'ready' : 'not_ready') . "\n";
            }
            if ($boundWorkspace !== null && !$short) {
                echo $catalog->text('Workspace: ') . $boundWorkspace . " (this Run's own worktree: make every edit and run the project's commands there; run agent-loop itself from this checkout)\n";
            }
            $continuation = $preparationResult?->transition === WorkflowRunPreparationResult::CONTINUED
                ? $preparationResult->run->currentContinuation()
                : null;
            if ($continuation !== null) {
                echo sprintf(
                    "Governed Run %s continues under revision %d; approval carried from revision %d (by %s at %s%s); no new human approval was recorded\n",
                    $preparationResult->run->runId,
                    $continuation['to_contract_revision'],
                    $continuation['approval']['revision'],
                    $continuation['approval']['approved_by'],
                    $continuation['approval']['approved_at'],
                    isset($continuation['approval']['approval_policy']) ? ' under the delegated policy' : '',
                );
            }
            [$decision, $decisionLast] = $this->humanDecisionText($taskId->value, $policy, $showDecisionPresentation, !$short);
            $briefShown = $decision !== null;
            echo $decisionLast ? '' : $decision ?? '';
            if ($policy->nextActionKind === RunPolicyEvaluation::KIND_DECISION_REQUIRED && OptionTokens::hasFlag($tokens, 'visual')) {
                // Optional presentation failure must never replace the policy exit code or canonical action.
                // The page of the saved explanation when there is one, as in the JSON answer, else the card.
                $visual = (new HostDecisionVisual($this->rootPath))->project($taskId->value, DecisionBinding::pendingDecision($this->rootPath, $taskId->value) ?? [], true)['decision_visual'];
                if (($visual['source'] ?? null) === 'saved' && is_string($visual['path'] ?? null)) {
                    echo WorkflowExplainCommand::written($this->rootPath, PathResolver::join($this->rootPath, $visual['path']));
                } else {
                    (new WorkflowExplainCommand($this->rootPath))->run([$taskId->value, '--card']);
                }
            }
            if ($learningPrecedents !== null) {
                echo (new WorkflowLearningPrecedentProjector($this->rootPath))->renderText($learningPrecedents);
            }
            // The brief ends with how to answer and each choice's command: the action is not printed twice.
            if (!$short || !$briefShown) {
                echo self::terminalLines([($policy->nextActionKind === RunPolicyEvaluation::KIND_HOST_WORK ? $catalog->text('Next (your change): ') : $catalog->text('Next: ')) . $policy->nextAction]);
            }
            // The session question waits until the pending decision is answered; the JSON keeps it.
            if ($context['interaction']['question'] !== null && !$short) {
                echo WorkflowContextCommand::questionLine($context['interaction']['question']) . "\n";
            }
            if ($planning !== null) {
                echo sprintf($catalog->text('Project planning recommendations (advisory; committed at %s):'), $planning['commit']) . "\n";
                echo '  ' . json_encode($planning['choices'], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
                echo '  ' . $catalog->text(self::PLANNING_INSTRUCTION) . "\n";
            }
            if ($externalCi['checks'] !== []) {
                echo $catalog->text('Checks the project leaves to external CI:') . "\n";
                foreach (ContractValidationGuidance::externalCiEntries(['external_ci' => $externalCi['checks']]) as $entry) {
                    echo '  - ' . TerminalText::line($entry) . "\n";
                }
                echo '  ' . $catalog->text(self::EXTERNAL_CI_INSTRUCTION) . "\n";
                if ($prepare !== []) {
                    echo '  ' . $catalog->text(self::PREPARE_INSTRUCTION) . "\n";
                    foreach ($prepare as $command) {
                        echo '  - ' . TerminalText::line($command) . "\n";
                    }
                }
            }
            if ($discovery !== null) {
                echo sprintf($catalog->text('Pre-PLAN discovery (agent-map, %s):'), $discovery['status']) . "\n";
                if (($discovery['status'] ?? null) === 'ready') {
                    foreach ($discovery['candidates'] ?? [] as $candidate) {
                        if (!is_array($candidate)) {
                            continue;
                        }
                        $range = is_int($candidate['start_line'] ?? null)
                            ? ':' . $candidate['start_line'] . (is_int($candidate['end_line'] ?? null) && $candidate['end_line'] > $candidate['start_line']
                                ? '-' . $candidate['end_line']
                                : '')
                            : '';
                        echo sprintf(
                            "  rank %d %s — %s%s [unverified]\n",
                            is_int($candidate['rank'] ?? null) ? $candidate['rank'] : 0,
                            is_string($candidate['symbol_id'] ?? null) ? $candidate['symbol_id'] : 'unknown',
                            is_string($candidate['file_path'] ?? null) ? $candidate['file_path'] : 'unknown',
                            $range,
                        );
                    }
                } else {
                    echo '  ' . $catalog->text('Abstained: ') . (is_string($discovery['reason'] ?? null) ? $discovery['reason'] : 'unavailable') . "\n";
                }
            }
            foreach ($warnings as $warning) {
                echo '[WARN] ' . $warning['message'] . "\n";
            }
            if ($criteriaPrompt !== null && $criteriaPrompt['content'] !== null) {
                // Identifiers only, so the line needs no translation; the recipe text is Recall's own.
                echo $criteriaPrompt['owner'] . ' recipe ' . $criteriaPrompt['recipe'] . " (authority none):\n";
                foreach (explode("\n", $criteriaPrompt['content']) as $line) {
                    echo ($line === '' ? '' : '  ' . $line) . "\n";
                }
            }
            if ($targetEvidence !== null) {
                echo WorkflowTargetEvidenceProjector::renderText($targetEvidence);
            }
            foreach ($hookResults as $hookResult) {
                echo '[HOOK] ' . $hookResult['hook'] . ': exit ' . $hookResult['exit_code'] . "\n";
            }
            if ($manifest->disagreements !== []) {
                echo $catalog->text('Disagreements: ') . count($manifest->disagreements) . "\n";
            }
            if (!$short) {
                echo "\nContext:\n";
                echo self::terminalLines($context['lines']);
            }
            echo $decisionLast ? $decision : '';
        }

        return self::exitCode(
            $policy,
            $preparationFailure !== null,
            $policy->mutationAllowed || in_array($policy->state, ['ready_to_close', 'complete'], true),
        );
    }

    /**
     * Context rows carry planner-written text (goal, validation commands):
     * strip control and escape sequences and show a line break inside a row
     * as `\n`, so no value can forge a row of its own.
     *
     * @param list<string> $lines
     */
    private static function terminalLines(array $lines): string
    {
        $out = '';
        foreach ($lines as $line) {
            $out .= str_replace("\n", '\n', TerminalText::sanitize($line)) . "\n";
        }

        return $out;
    }

    /**
     * The one exit code of `enter` and `finish` (#1482), derived from the authoritative policy: a pending human
     * decision exits 2 whether or not a Run exists, a failure 1, success or a retired task 0, any other blocked
     * state 2, and remaining agent work 1. `$succeeded` is the command's own success: mutation-ready (or nothing
     * left to prepare) for enter, a complete close for finish.
     */
    private static function exitCode(RunPolicyEvaluation $policy, bool $failed, bool $succeeded): int
    {
        if ($policy->nextActionKind === RunPolicyEvaluation::KIND_DECISION_REQUIRED) {
            return 2;
        }
        if ($failed) {
            return 1;
        }
        if ($succeeded || $policy->state === 'retired') {
            return 0;
        }

        return $policy->state === 'blocked' ? 2 : 1;
    }

    /**
     * The parsed arguments of `enter`; throws for a usage or argument error, before anything is read or written.
     *
     * @param list<string> $args
     * @return array{0: WorkflowTaskId, 1: list<string>, 2: string, 3: int, 4: int}
     */
    private function enterArguments(array $args): array
    {
        $taskId = new WorkflowTaskId($args[0] ?? '');
        $tokens = array_slice($args, 1);
        $this->validateEnterTokens($tokens);
        $format = $this->format($tokens);
        $maxLines = $this->positiveOption($tokens, 'max-lines', WorkflowContextCommand::DEFAULT_MAX_LINES);
        $maxBytes = $this->positiveOption($tokens, 'max-bytes', WorkflowContextCommand::DEFAULT_MAX_BYTES);
        if ($maxLines < 12 || $maxBytes < 512) {
            throw new InvalidArgumentException('Context budgets require at least --max-lines=12 and --max-bytes=512.');
        }

        return [$taskId, $tokens, $format, $maxLines, $maxBytes];
    }

    /**
     * The parsed arguments of `finish`; throws for a usage or argument error, before anything is read or written.
     *
     * @param list<string> $args
     * @return array{0: WorkflowTaskId, 1: list<string>, 2: string, 3: array{reviewedReportSha256: string|null, by: string|null, recordedBy: string|null, learning: string|null, learningReason: string|null, findingInputs: list<FinishFindingInput>, followUpRef: string|null, recallOutcomeDraft: string|null, commit: string|null}}
     */
    private function finishArguments(array $args): array
    {
        $taskId = new WorkflowTaskId($args[0] ?? '');
        $tokens = array_slice($args, 1);
        $this->validateFinishTokens($tokens);

        return [$taskId, $tokens, $this->format($tokens), $this->finishOptions($tokens)];
    }

    /**
     * The exit code of an `enter` or `finish` that failed with `$exception`, in either format: the shared exit code
     * of the task's projected policy, so a failure while a human decision is pending exits 2 in JSON and text alike.
     * 1 for a usage or argument error (rejected before any policy is projected), when no policy can be projected,
     * for an unreadable Session (its repair is the next step) and for every other command.
     *
     * @param list<string> $args
     */
    private function failureExitCode(string $command, array $args, Throwable $exception): int
    {
        if (!in_array($command, ['enter', 'finish'], true)) {
            return 1;
        }
        try {
            // Parsing is pure, so parsing again tells a usage or argument error apart from a later failure.
            $command === 'enter' ? $this->enterArguments($args) : $this->finishArguments($args);
        } catch (Throwable) {
            return 1;
        }
        $taskId = $this->extractTaskIdQuietly($args);
        if ($taskId === null) {
            return 1;
        }

        return $this->failureExitCodeForTask($taskId, $exception);
    }

    /**
     * The exit code of an `enter` or `finish` that failed after its arguments were accepted (#1526): 1 for an
     * unreadable Session or a manifest that cannot be projected, otherwise the policy's code for a failed command, so
     * a failure while a human decision is pending exits 2. It projects the manifest and applies
     * failureExitCodeForPolicy(), the one rule every finish entry point that refuses after parsing uses (#1530).
     */
    private function failureExitCodeForTask(string $taskId, Throwable $exception): int
    {
        if (self::isUnreadableSession($exception)) {
            return 1;
        }
        try {
            $policy = (new RunPolicyEvaluator())->evaluateManifest((new RunManifestProjector($this->rootPath))->project($taskId));
        } catch (Throwable) {
            return 1;
        }

        return self::failureExitCodeForPolicy($policy, $exception);
    }

    /**
     * The same rule for a caller that already projected the manifest, so its exit code and the next action it prints
     * come from one projection; null means the manifest could not be projected.
     */
    public static function failureExitCodeForPolicy(?RunPolicyEvaluation $policy, Throwable $exception): int
    {
        if ($policy === null || self::isUnreadableSession($exception)) {
            return 1;
        }

        return self::exitCode($policy, true, false);
    }

    /**
     * Outdated projected guidance does not change Run state, so drift is reported, never blocking (#1427); `enter`
     * and `quick` report it under their own warning-code prefix (#1431).
     *
     * @param 'enter'|'quick' $command
     *
     * @return list<array{code:string,owner:string,message:string}>
     */
    private function hostSetupDriftWarnings(string $command): array
    {
        try {
            $drift = (new RepositorySetupService($this->rootPath))->projectedHostSetup();
        } catch (Throwable $exception) {
            return [[
                'code' => $command . '.host_setup_unverifiable',
                'owner' => 'agent-loop',
                'message' => 'Projected host setup could not be checked: ' . $exception->getMessage(),
            ]];
        }

        $warnings = [];
        $inactive = (new RepositoryActivation($this->rootPath))->uncheckedCommitRules();
        if ($inactive !== null) {
            $warnings[] = [
                'code' => $command . '.git_hooks_inactive',
                'owner' => 'agent-loop',
                'message' => $inactive,
            ];
        }
        foreach ($drift as $host) {
            if ($host['error'] !== null) {
                $warnings[] = [
                    'code' => $command . '.host_setup_unverifiable',
                    'owner' => 'agent-loop',
                    'message' => 'Projected ' . $host['host'] . ' setup could not be checked: ' . $host['error']->getMessage(),
                ];

                continue;
            }

            $message = 'Projected ' . $host['host'] . ' ' . implode(' and ', $host['kinds'])
                . ' do not match the installed agent-loop guidance; ';
            if (!$host['installable']) {
                // Only entries install-assets refuses to replace remain: advising it again would loop (#1431, #1440).
                $warnings[] = [
                    'code' => $command . '.host_setup_decision_required',
                    'owner' => 'agent-loop',
                    'message' => $message . ($host['decision'] ?? 'install-assets would change nothing here.'),
                ];

                continue;
            }
            if ($host['unmanaged'] !== []) {
                // install-assets refuses these without --adopt-existing, which the action then carries (#1431).
                $message .= '`' . $host['action'] . '` records the unmanaged existing ' . implode(', ', $host['unmanaged'])
                    . ' without touching their content (install-assets stops at them without `--adopt-existing`;'
                    . ($host['unestablished']
                        ? ' outside this project a later install-assets never replaces them); '
                        : ' a later install-assets replaces them); ');
            }
            // install-assets has no keep-local mode: name what it replaces, or say when that is unknown.
            $preview = '`' . $host['action'] . ' --dry-run`';
            $message .= match (true) {
                $host['overwrites'] !== [] => '`' . $host['action'] . '` replaces or deletes the local content of '
                    . implode(', ', $host['overwrites']) . '; keep what you need elsewhere first and preview with ' . $preview . '.',
                $host['unverified'] => 'local edits cannot be verified for this projection, so preview with ' . $preview
                    . ' before running `' . $host['action'] . '`.',
                default => 'run `' . $host['action'] . '`.',
            };
            if ($host['decision'] !== null) {
                $message .= ' ' . $host['decision'];
            }
            $warnings[] = ['code' => $command . '.host_setup_drift', 'owner' => 'agent-loop', 'message' => $message];
        }

        return $warnings;
    }

    private function isPlanTemplate(RunPolicyEvaluation $policy): bool
    {
        $invocation = $policy->nextActionInvocation;

        return $policy->nextActionKind === RunPolicyEvaluation::KIND_COMMAND_TEMPLATE
            && $invocation !== null
            && $invocation->template
            && ($invocation->arguments[0] ?? null) === 'workflow'
            && ($invocation->arguments[1] ?? null) === 'plan';
    }

    /**
     * The pending human decision as text: the owner's brief with each choice's command, and with $details the
     * full card after it.
     *
     * @return array{?string, bool} the text, null when there is none to print (the caller then prints the action
     *         itself), and whether it is the last thing the command prints: on a terminal the brief is, so that no
     *         row below it scrolls it off the screen
     */
    private function humanDecisionText(
        string $taskId,
        RunPolicyEvaluation $policy,
        bool $showDecisionPresentation,
        bool $details,
    ): array {
        if (!$showDecisionPresentation || $policy->nextActionKind !== RunPolicyEvaluation::KIND_DECISION_REQUIRED) {
            return [null, false];
        }

        // The projection the JSON carries as human_decision: #1479 keeps a task-validity decision in front of
        // an approval card there, and the text follows it.
        $projector = new WorkflowHumanDecisionProjector($this->rootPath);
        $projection = $projector->project($taskId, $policy->nextAction, $policy->nextActionKind, $policy->blockers);
        if ($projection === null) {
            return [null, false];
        }
        $terminal = $this->terminal ?? WorkflowDecisionTerminalRenderer::detect() ?? false;
        $card = $details && is_array($projection['card'] ?? null);
        $text = "\n" . WorkflowHumanDecisionTextRenderer::renderBrief($projection, !$card, $terminal);
        if (!$card) {
            return [$text, !$details && $terminal !== false];
        }

        $renderer = new WorkflowHumanDecisionTextRenderer($this->rootPath);
        $approval = $projection['type'] === 'contract_approval'
            ? $projector->projectContractApprovalPresentation($taskId, $policy->nextAction, $policy->nextActionKind)
            : null;

        return [$text . "\n" . ($approval !== null
            ? $renderer->renderContractApproval($approval)
            : $renderer->renderCard(WorkflowDecisionCardFactory::forRoot($this->rootPath)->forDecision(
                (string) $projection['type'],
                $taskId,
                $policy->nextAction,
                is_array($projection['subject'] ?? null) ? $projection['subject'] : [],
            ))), false];
    }

    /**
     * @param list<string> $args
     * @param list<string> $given the options the caller gave; a wrapping adapter leaves out some of them in $args
     */
    private function finish(array $args, bool $showDecisionPresentation, array $given): int
    {
        if ($this->helpRequested($args)) {
            echo "Usage: agent-loop finish <task-id> [--details] [--format text|json] [--reviewed-report-sha256 SHA --by ACTOR [--recorded-by ACTOR]] [--learning no_durable_learning --by ACTOR] [--learning-reason TEXT] [--finding-observation TEXT --finding-hypothesis TEXT --finding-conclusion TEXT --finding-confidence LEVEL --finding-sensitivity VALUE] [--follow-up-ref REF] [--recall-outcome-draft PATH --by ACTOR --commit COMMIT] [--revalidate] [--workspace <registered worktree>]\n";
            echo "Reconcile deterministic validation/review evidence, bind explicit judgments, create Learning Findings through their owner, and close when canonical policy permits.\n";
            echo "Finding input or --finding implies findings_recorded and --follow-up-ref implies follow_up_required; --learning-reason is optional context, except that no_durable_learning needs it when the reviews recorded observations.\n";
            echo "--revalidate re-runs the Contract's declared validation for the current implementation after a failure whose cause was not the code (environment, missing tool); without it a failed result is not re-run.\n";
            echo self::DETAILS_HELP;
            echo "--workspace observes the reviewed content in a registered worktree (snapshot, declared validation, close-gate drift) while every record stays in this checkout, so a squash-merged checkout is never switched; it is refused unless that worktree holds exactly the reviewed candidate. An isolated Run (contract.workspace) observes its own worktree when --workspace is omitted.\n";
            echo "Example: agent-loop finish ABC-123 --format=json\n";

            return 0;
        }

        [$taskId, $tokens, $format, $options] = $this->finishArguments($args);
        // The board wins (#1406): the board and the open Run are brought in step before anything else reads them.
        (new BoardRunSync($this->rootPath))->beforeCommand($taskId->value);
        $workspace = $this->finishWorkspace($taskId->value, $tokens);
        if ($workspace === null) {
            return $this->finishTask($taskId, $tokens, $format, $options, $showDecisionPresentation, $given);
        }
        // A closed Run is final (#1237), and so is a retired one (#1406: the board may just have ended it): finish
        // reports it without observing any workspace.
        if (ClosedRunRecord::find($this->rootPath, $taskId->value) !== null || $this->currentRunIsRetired($taskId->value)) {
            return $this->finishTask($taskId, $tokens, $format, $options, $showDecisionPresentation, $given);
        }
        // #1487: finish observes the reviewed content in a registered worktree instead of the owner checkout,
        // which keeps its HEAD; every store stays at the owner checkout.
        if (!$this->boundRunAcceptedNoCandidate($taskId->value, $workspace)) {
            $this->assertFinishWorkspaceHoldsReviewedCandidate($taskId->value, $workspace);
        }

        return ObservedWorkspace::during(
            $this->rootPath,
            $workspace,
            fn (): int => $this->finishTask($taskId, $tokens, $format, $options, $showDecisionPresentation, $given),
        );
    }

    /**
     * True when finish observes an isolated Run's own worktree (#1724) for a Run that has accepted no candidate:
     * a manual profile, or a pipeline before its first submit. There is no reviewed candidate to hold, but the
     * declared validation and the implementation snapshot still belong to that worktree, never the owner checkout.
     * finishWorkspace() has already refused a --workspace other than the bound one, so finish's own follow-up
     * actions, which name the bound worktree, take this path too.
     */
    private function boundRunAcceptedNoCandidate(string $taskId, string $workspace): bool
    {
        if ((new ExecutionPlanStore($this->rootPath))->boundWorkspace($taskId) === null
            || (new ExecutionGateway($this->rootPath))->observeCandidateDrift($taskId, $workspace)[0] !== 'none') {
            return false;
        }
        (new CandidateWorkspaceIdentity())->assertSameRepository($this->rootPath, $workspace);

        return true;
    }

    /**
     * The workspace finish observes: `--workspace`, or else the worktree an isolated Run is bound to (#1724), which
     * also refuses any other --workspace so finish sees what the Run built, reviewed and verified.
     *
     * @param list<string> $tokens
     */
    private function finishWorkspace(string $taskId, array $tokens): ?string
    {
        $named = OptionTokens::value($tokens, 'workspace');
        $bound = (new ExecutionPlanStore($this->rootPath))->boundWorkspace($taskId);
        if ($bound === null || $named === null) {
            return $named ?? $bound;
        }
        if (realpath($named) === false || realpath($named) !== realpath($bound)) {
            throw new InvalidArgumentException(sprintf(
                'WORKSPACE_BOUND: the isolated Run of %s works in %s; omit --workspace or name that worktree.',
                $taskId,
                $bound,
            ));
        }

        return $named;
    }

    /**
     * The worktree that holds a closed isolated Run's result (#1724), while it still exists: agent-loop never commits
     * or removes it, so the host is told where the reviewed change is; whether the host already integrated it is
     * not agent-loop's to know. Null for a Run in the owner checkout.
     */
    private function isolatedRunResult(string $taskId): ?string
    {
        $path = (new ExecutionPlanStore($this->rootPath))->find($taskId)?->boundWorkspace();

        return $path !== null && is_dir($path) ? $path : null;
    }

    private function isolatedResultHostWork(string $worktree): string
    {
        return 'the Run worktree ' . $worktree . ' holds the reviewed change, which agent-loop never commits; integrate it, then remove the worktree (git worktree remove ' . escapeshellarg($worktree) . ').';
    }

    private function currentRunIsRetired(string $taskId): bool
    {
        $run = (new GovernedRunStore($this->rootPath))->find($taskId);

        return $run !== null && (new RunRetirementStore($this->rootPath))->find($taskId)?->runId === $run->runId;
    }

    /**
     * Refuse, before finish records anything, a --workspace that is not a registered worktree of this repository
     * or that does not hold exactly the reviewed candidate (ExecutionGateway::observeCandidateDrift() is not
     * `unchanged` there), so no evidence is ever bound to other content.
     */
    private function assertFinishWorkspaceHoldsReviewedCandidate(string $taskId, string $workspace): void
    {
        try {
            [$kind] = (new ExecutionGateway($this->rootPath))->observeCandidateDrift($taskId, $workspace);
        } catch (RuntimeException $exception) {
            throw new RuntimeException('STALE_CANDIDATE: finish --workspace ' . $workspace . ' cannot be compared with the reviewed candidate: ' . $exception->getMessage(), 0, $exception);
        }
        if ($kind === 'none') {
            // No accepted candidate (#1487): no execution has started, or its plan has no mutating agent stage
            // (the manual profile), so there is nothing a worktree could hold.
            throw new RuntimeException(sprintf(
                'STALE_CANDIDATE: finish --workspace %s has no reviewed candidate to observe: this Run has accepted no candidate (no execution has started, or its plan has no mutating agent stage); finish without --workspace.',
                $workspace,
            ));
        }
        if ($kind !== 'unchanged' && (new ExecutionPlanStore($this->rootPath))->boundWorkspace($taskId) !== null) {
            throw new RuntimeException(sprintf(
                'STALE_CANDIDATE: the Run worktree %s no longer holds the last accepted candidate (%s); submit the current stage first (agent-loop pipeline stage %s), then finish.',
                $workspace,
                $kind,
                $taskId,
            ));
        }
        if ($kind !== 'unchanged') {
            throw new RuntimeException(sprintf(
                'STALE_CANDIDATE: finish --workspace %s does not hold the reviewed candidate (%s); add a worktree at the commit the close gate names, or finish without --workspace.',
                $workspace,
                $kind,
            ));
        }
    }

    /**
     * While finish observes a registered worktree (#1487), the next finish step must observe the same worktree:
     * without it, the owner checkout's merged content would block that step again. Only this task's own finish
     * command gains `--workspace`; every other action is left as projected.
     */
    private function keepObservedWorkspace(RunPolicyEvaluation $policy, string $taskId): RunPolicyEvaluation
    {
        $workspace = ObservedWorkspace::bound($this->rootPath);
        $prefix = 'agent-loop finish ' . $taskId;
        if ($workspace === null
            || !($policy->nextAction === $prefix || str_starts_with($policy->nextAction, $prefix . ' '))
            || str_contains($policy->nextAction, ' --workspace ')) {
            return $policy;
        }
        $invocation = $policy->nextActionInvocation;
        if ($invocation !== null && ($invocation->arguments[0] ?? null) === 'finish' && ($invocation->arguments[1] ?? null) === $taskId) {
            $invocation = new RunCommandInvocation($invocation->executable, [...$invocation->arguments, '--workspace', $workspace], $invocation->template);
        }

        return new RunPolicyEvaluation(
            $policy->state,
            $policy->mutationAllowed,
            $policy->ordinaryCloseAllowed,
            $policy->blockers,
            $policy->nextAction . ' --workspace ' . escapeshellarg($workspace),
            $policy->nextActionKind,
            $invocation,
        );
    }

    /**
     * @param list<string> $tokens
     * @param array{
     *   reviewedReportSha256: string|null,
     *   by: string|null,
     *   recordedBy: string|null,
     *   learning: string|null,
     *   learningReason: string|null,
     *   findingInputs: list<FinishFindingInput>,
     *   followUpRef: string|null,
     *   recallOutcomeDraft: string|null,
     *   commit: string|null
     * } $options
     * @param list<string> $given {@see finish()}
     */
    private function finishTask(WorkflowTaskId $taskId, array $tokens, string $format, array $options, bool $showDecisionPresentation, array $given): int
    {
        $closeoutFailure = null;
        $answersHandled = false;
        $outcomesLogged = false;
        $board = null;

        $manifest = $this->withRemoteTaskValidity((new RunManifestProjector($this->rootPath))->project($taskId->value));
        $policy = (new RunPolicyEvaluator())->evaluateManifest($manifest);
        $terminalBefore = in_array($policy->state, ['complete', 'retired'], true);

        // #1478: while the board no longer wants the task, finish validates, prepares no review, records no
        // judgment and closes nothing; the human decision comes first.
        // A retired task is terminal like a closed one (#1482): finish validates, drafts, records and closes nothing.
        if (!$terminalBefore && !TaskValidity::blocks($manifest->disagreements)) {
            try {
                // A failed result for the current snapshot is not re-run on every finish, so
                // finish stays idempotent. --revalidate is the explicit re-run after a failure
                // whose cause was outside the code (environment, missing tool, flaky service):
                // the declared command runs again and its real result is recorded.
                // It also runs when a review report exists already: the report closes mutation, but
                // the next action still names --revalidate.
                $revalidate = OptionTokens::hasFlag($tokens, 'revalidate') && $this->hasCurrentFailedValidation($manifest);
                if ($revalidate || (($policy->mutationAllowed || $this->needsValidationReconciliation($manifest)) && !$this->hasCurrentFailedValidation($manifest))) {
                    [$contract, $run, $session] = $this->currentRunContext($taskId->value);
                    MapReadinessObservation::forget($this->rootPath);
                    (new WorkflowValidationRunner($this->rootPath))->run($contract, $run, $session);
                    $boundary = PostExecutionEvidenceBoundary::inspect($this->rootPath, $contract, $session);
                    if ($this->validationComplete($boundary)) {
                        (new WorkflowReviewPreparer($this->rootPath))->prepare($contract);
                    }
                    $manifest = (new RunManifestProjector($this->rootPath))->project($taskId->value);
                    $policy = (new RunPolicyEvaluator())->evaluateManifest($manifest);
                } elseif (($manifest->references['review']['state'] ?? null) === 'invalid') {
                    // An unreadable persisted report blocks the Run, but reconciling
                    // the review report is finish's own job. Let the review preparer
                    // refuse to replace it so the failure names the report instead of
                    // dead-ending in a generic blocked state nothing can act on.
                    [$contract] = $this->currentRunContext($taskId->value);
                    (new WorkflowReviewPreparer($this->rootPath))->prepare($contract);
                }

                // A card dropped while validation ran blocks the refreshed manifest (#1479): no judgment is
                // recorded, and finish reports the task-validity decision instead. The same holds while a human
                // decides about the changed project config.
                $decisions = new WorkflowHumanDecisionService($this->rootPath);
                if (
                    !TaskValidity::blocks($manifest->disagreements)
                    && !ContractApprovalPolicy::waitsForConfigDecision($manifest->references)
                    && $this->hasCurrentFinishBoundary($manifest)
                ) {
                    [$contract, $run, $session] = $this->currentRunContext($taskId->value);
                    // The stored report can be older than the passed pipeline review. It stays when this call confirms
                    // it, when a Learning decision names it, and while a human decision or an Attention is pending.
                    if (
                        $options['reviewedReportSha256'] === null
                        && ($manifest->references['review']['state'] ?? null) === 'unacknowledged'
                        && ($manifest->references['learning']['state'] ?? null) !== 'decided'
                        && $policy->nextActionKind !== RunPolicyEvaluation::KIND_DECISION_REQUIRED
                        && (new RunPolicyEvaluator())->pendingAttention($manifest) === null
                        && (new WorkflowReviewPreparer($this->rootPath))->prepareAfterPassedReview($contract)
                    ) {
                        $manifest = (new RunManifestProjector($this->rootPath))->project($taskId->value);
                        $policy = (new RunPolicyEvaluator())->evaluateManifest($manifest);
                    }
                    $boundary = PostExecutionEvidenceBoundary::inspect($this->rootPath, $contract, $session);
                    $reviewSha256 = $boundary->reviewEvidenceSha256();
                    $review = (new WorkflowReviewReportReader($this->rootPath))->read($taskId->value);

                    if (in_array('fast_path', $contract->tags, true)) {
                        $refusal = $this->fastPathRefusal($contract);
                        if ($refusal !== null) {
                            throw new RuntimeException($refusal);
                        }

                        // A pending human decision is not the host's to settle: the micro-task closes on its
                        // own only once nothing awaits a human. A pending execution Attention keeps that
                        // authority even when a blocker outranks it as the next action (#1482).
                        if (
                            $policy->nextActionKind !== RunPolicyEvaluation::KIND_DECISION_REQUIRED
                            && (new RunPolicyEvaluator())->pendingAttention($manifest) === null
                            && $this->validationComplete($boundary)
                            && $reviewSha256 !== null
                            && !$review['invalid']
                            && in_array($review['report_status'], ['ok', 'warn'], true)
                        ) {
                            $ackStore = new ReviewAcknowledgementStore($this->rootPath);
                            $explicitSha256 = $options['reviewedReportSha256'];
                            if ($ackStore->find($run->taskId) === null) {
                                if ($explicitSha256 === null) {
                                    $decisions->acknowledgeReview($taskId->value, $reviewSha256, ReviewAcknowledgement::FAST_PATH_ACTOR);
                                } elseif ($options['by'] !== null && hash_equals($reviewSha256, $explicitSha256)) {
                                    // An explicit acknowledgement in this call takes the automatic one's
                                    // place, keeping its own actor and recorder; anything else is refused
                                    // by the explicit acknowledgement step below.
                                    $decisions->acknowledgeReview($taskId->value, $reviewSha256, $options['by'], $options['recordedBy']);
                                }
                            }
                            $learningRoot = WorkflowLearningRoot::forRun($this->rootPath, $run);
                            $learningStore = new RunLearningDecisionStore($learningRoot);
                            // Auto-close only decides for the host when the host chose nothing
                            // and no passing review recorded observations that contradict it.
                            $recorder = new WorkflowLearningRecorder($this->rootPath);
                            if (
                                $learningStore->find($run->runId) === null
                                && $options['learning'] === null
                                && $ackStore->find($run->taskId) !== null
                                && $recorder->reviewObservations($run) === []
                            ) {
                                $decisions->recordLearning(
                                    $taskId->value,
                                    'no_durable_learning',
                                    'fast-path-auto-close',
                                    'Fast-path micro-task completed within declared surgical bounds.',
                                );
                            }
                            $manifest = (new RunManifestProjector($this->rootPath))->project($taskId->value);
                            $policy = (new RunPolicyEvaluator())->evaluateManifest($manifest);
                        }
                    }

                    if ($options['reviewedReportSha256'] !== null) {
                        if (
                            $reviewSha256 === null
                            || $review['invalid']
                            || !in_array($review['report_status'], ['ok', 'warn'], true)
                        ) {
                            throw new RuntimeException('Review acknowledgement requires a current non-failing blind-spot report.');
                        }
                        if (!hash_equals($reviewSha256, $options['reviewedReportSha256'])) {
                            throw new RuntimeException('Provided review report identity does not match the exact current blind-spot report.');
                        }
                        if ($options['by'] === null) {
                            throw new RuntimeException('--reviewed-report-sha256 requires --by <actor>.');
                        }
                        if (!$this->rerunsRecordedAcknowledgement($manifest, $run, $contract, $boundary, $reviewSha256, $options['by'], $options['recordedBy'])) {
                            $decisions->acknowledgeReview($taskId->value, $reviewSha256, $options['by'], $options['recordedBy']);
                        }
                        $manifest = (new RunManifestProjector($this->rootPath))->project($taskId->value);
                        $policy = (new RunPolicyEvaluator())->evaluateManifest($manifest);
                    }

                    if ($options['learning'] !== null) {
                        if (!$this->validationComplete($boundary)) {
                            throw new RuntimeException('Learning disposition requires passing current validation evidence.');
                        }
                        if ($options['by'] === null) {
                            throw new RuntimeException('A learning decision requires --by <actor>.');
                        }
                        if (!in_array($manifest->references['review']['state'] ?? null, ['ok', 'warn'], true)) {
                            throw new RuntimeException('Learning disposition requires acknowledgement of the exact current review report first.');
                        }
                        if (!$this->rerunsRecordedLearning(
                            $taskId->value,
                            $options['learning'],
                            $options['by'],
                            $options['learningReason'],
                            $options['findingInputs'] !== [],
                            $options['followUpRef'],
                        )) {
                            $decisions->recordLearning(
                                $taskId->value,
                                $options['learning'],
                                $options['by'],
                                $options['learningReason'],
                                $options['findingInputs'],
                                $options['followUpRef'],
                            );
                        }
                        $manifest = (new RunManifestProjector($this->rootPath))->project($taskId->value);
                        $policy = (new RunPolicyEvaluator())->evaluateManifest($manifest);
                    }
                    $answersHandled = true;
                }

                if ($options['recallOutcomeDraft'] !== null) {
                    $this->logRecallOutcome(
                        $options['recallOutcomeDraft'],
                        $options['by'],
                        $options['commit'],
                    );
                    $outcomesLogged = true;
                    $manifest = (new RunManifestProjector($this->rootPath))->project($taskId->value);
                    $policy = (new RunPolicyEvaluator())->evaluateManifest($manifest);
                }

                if ($policy->ordinaryCloseAllowed && $policy->state !== 'complete') {
                    $board = $this->closeOrdinaryRun($taskId->value);
                    $manifest = (new RunManifestProjector($this->rootPath))->project($taskId->value);
                    $policy = (new RunPolicyEvaluator())->evaluateManifest($manifest);
                }
            } catch (Throwable $exception) {
                // An unreadable Session is no closeout failure the manifest can route: run() names its repair.
                if ($format !== 'json' || self::isUnreadableSession($exception)) {
                    throw $exception;
                }
                $closeoutFailure = $exception;
                $manifest = (new RunManifestProjector($this->rootPath))->project($taskId->value);
                $policy = (new RunPolicyEvaluator())->evaluateManifest($manifest);
                if ($this->repeatedFastPathRefusal($manifest, $policy) !== null) {
                    $policy = self::leaveFastPath($policy, $taskId->value);
                } elseif ($policy->mutationAllowed && $policy->nextActionInvocation?->arguments === ['finish', $taskId->value]) {
                    // The policy still asks for what finish just could not do: it must not name itself.
                    $policy = new RunPolicyEvaluation(
                        $policy->state,
                        $policy->mutationAllowed,
                        $policy->ordinaryCloseAllowed,
                        $policy->blockers,
                        'resolve why finish stopped: ' . rtrim($exception->getMessage(), '.') . '; then repeat finish',
                        RunPolicyEvaluation::KIND_HOST_WORK,
                    );
                }
            }
        }

        $notRecorded = $closeoutFailure === null ? $this->answersNotRecorded(
            $taskId->value,
            $given,
            $answersHandled && $options['reviewedReportSha256'] !== null,
            $answersHandled && $options['learning'] !== null,
            $outcomesLogged,
        ) : [];
        $complete = $closeoutFailure === null && $policy->state === 'complete';
        $hookResults = [];
        if ($complete) {
            try {
                $contract = (new TaskContractStore($this->rootPath))->load($taskId->value);
                (new WorkflowRunPreparer($this->rootPath))->reconcileDiscovery($contract);
            } catch (Throwable) {
                // Discovery reconciliation on finish is best-effort
            }
            $manifest = (new RunManifestProjector($this->rootPath))->withCurrentMap($manifest);

            try {
                $hookResults = (new WorkflowHookRunner($this->rootPath))->run('finish', $taskId->value);
                if ($hookResults !== []) {
                    MapReadinessObservation::forget($this->rootPath);
                }
            } catch (Throwable $exception) {
                // An unreadable Session is no closeout failure the manifest can route: run() names its repair.
                if ($format !== 'json' || self::isUnreadableSession($exception)) {
                    throw $exception;
                }
                $closeoutFailure = $exception;
                $complete = false;
            }
        }

        $policy = $this->keepObservedWorkspace($policy, $taskId->value);
        $payload = [
            'schema_version' => '1.0',
            'command' => 'finish',
            'task_id' => $taskId->value,
            'complete' => $complete,
            'next_action' => $policy->nextAction,
            'next_action_kind' => $policy->nextActionKind,
            'next_action_invocation' => $policy->nextActionInvocation?->toArray(),
            'manifest' => $manifest->toArray(),
            // What the board did when this finish closed the Run; null when it closed nothing.
            'board' => WorkflowCloseCommand::boardPayload($board),
        ];
        // A board warning never changes the closed Run. Its repair is the next step only when the
        // lifecycle has none, as `workflow close` names it.
        $boardRepair = $complete && $policy->nextActionKind === RunPolicyEvaluation::KIND_NONE ? $board?->repairAction : null;
        if ($boardRepair !== null) {
            $payload['next_action'] = $boardRepair;
            $payload['next_action_kind'] = RunPolicyEvaluation::KIND_COMMAND;
            $payload['next_action_invocation'] = null;
        }
        if ($hookResults !== []) {
            $payload['hooks'] = $hookResults;
        }
        $isolatedResult = $complete ? $this->isolatedRunResult($taskId->value) : null;
        if ($isolatedResult !== null) {
            $payload['isolated_workspace'] = ['path' => $isolatedResult, 'host_work' => $this->isolatedResultHostWork($isolatedResult)];
        }
        $notReviewed = $complete && (new ReviewAcknowledgementStore($this->rootPath))->find($taskId->value)?->acknowledgedBy === ReviewAcknowledgement::FAST_PATH_ACTOR
            // A governed Contract with the fast_path tag closes the same way, after its reviews.
            && (new RunPipelineLines((new RunPipelineReport($this->rootPath))->project($taskId->value)))->withoutReviews()
            ? 'No person and no other agent reviewed this change; only its validation ran. Say so when you report it.'
            : null;
        if ($notReviewed !== null) {
            $payload['not_reviewed'] = $notReviewed;
        }
        // Advisory only (#1492): read after every routing field above is final and never fed back into them.
        $developerHints = $complete ? $this->developerHints($taskId->value) : [];
        if ($developerHints !== []) {
            $payload['developer_hints'] = $developerHints;
        }
        $warnings = $this->openLineNoteWarnings('finish', $taskId->value);
        if ($warnings !== []) {
            $payload['warnings'] = $warnings;
        }
        $learningMaintenance = $this->learningMaintenance($taskId->value);
        if ($complete) {
            array_push($learningMaintenance, ...$this->notesMadeStale($taskId->value, $isolatedResult !== null));
        }
        if ($learningMaintenance !== []) {
            $payload['learning_maintenance'] = $learningMaintenance;
        }
        if ($closeoutFailure !== null) {
            $payload['blockers'] = [[
                'code' => 'finish.closeout_failed',
                'owner' => 'agent-loop',
                'message' => $closeoutFailure->getMessage(),
            ]];
        } elseif ($policy->blockers !== []) {
            $payload['blockers'] = $policy->blockers;
        }
        if ($notRecorded !== []) {
            $payload['mutation_status'] = 'refused';
            $payload['error'] = [
                'code' => 'finish.answer_not_recorded',
                'owner' => 'agent-loop',
                'message' => self::notRecordedText($notRecorded, $policy, MessageCatalog::forLanguage(MessageCatalog::SOURCE_LANGUAGE)),
            ];
        }
        // The close verify gate lists every Session, so any unreadable one (another task's too) fails it, and
        // `agent-loop verify` would only fail again: name the Session repair instead.
        $verifyRecovery = $closeoutFailure === null
            ? $this->unreadableSessionsBlockingVerify($policy, $taskId->value, $format)
            : null;
        if ($verifyRecovery !== null) {
            $payload['next_action'] = $verifyRecovery->nextAction();
            $payload['next_action_kind'] = $verifyRecovery->nextActionKind();
            $payload['next_action_invocation'] = null;
            $payload['blockers'] = [$verifyRecovery->error(), ...$policy->blockers];
            $payload['unreadable_sessions'] = $verifyRecovery->unreadableSessions();
        }

        if ($format === 'json') {
            if ($complete && !$terminalBefore) {
                // The finish that closes the Run carries the review summary its text prints.
                try {
                    $payload['review_presentation'] = ['schema_version' => '1.0', 'summary' => (new ReviewResultSummary($this->rootPath))
                        ->forFinish($taskId->value, ReviewResultSummary::routed($policy->nextActionKind, $policy->nextActionInvocation?->arguments))];
                } catch (Throwable $exception) {
                    $payload['review_presentation'] = ['schema_version' => '1.0', 'summary' => null, 'summary_error' => $exception->getMessage()];
                }
            }
            echo json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
        } else {
            // The labels follow the resolved language; values, tokens and the agent-facing lines stay English.
            $catalog = WorkflowPresentationLanguage::resolve($this->rootPath)->catalog();
            // While a human decision is pending the text is its brief; --details gives the full output.
            $short = $policy->nextActionKind === RunPolicyEvaluation::KIND_DECISION_REQUIRED && !OptionTokens::hasFlag($tokens, 'details');
            echo 'agent-loop finish ' . $taskId->value . "\n";
            echo $catalog->text('Run: ') . $manifest->runId . "\n";
            echo $catalog->text('State: ') . $policy->state . "\n";
            if (!$short) {
                echo $catalog->text('Complete: ') . ($complete ? 'yes' : 'no') . "\n";
            }
            if ($notReviewed !== null) {
                echo $catalog->text($notReviewed) . "\n";
            }
            if ($notRecorded !== []) {
                echo self::terminalLines([self::notRecordedText($notRecorded, $policy, $catalog)]);
            }
            $reviewLines = $terminalBefore ? [] : $this->reviewResultLines($taskId->value, $policy, $complete, $catalog);
            $decisionPending = $policy->nextActionKind === RunPolicyEvaluation::KIND_DECISION_REQUIRED;
            if ($reviewLines !== [] && !$decisionPending) {
                echo "\n" . implode("\n", $reviewLines) . "\n\n";
            }
            [$decision, $decisionLast] = $this->humanDecisionText($taskId->value, $policy, $showDecisionPresentation, !$short);
            $briefShown = $decision !== null;
            echo $decisionLast ? '' : $decision ?? '';
            if ($reviewLines !== [] && $decisionPending) {
                // What the reviewers recorded is the evidence for the decision: under it, or above it on a terminal.
                echo "\n" . implode("\n", $reviewLines) . "\n";
            }
            foreach (WorkflowCloseCommand::boardLines($taskId->value, $board) as $line) {
                echo $line . "\n";
            }
            if ($developerHints !== []) {
                echo $catalog->text('Developer hints (advisory; not run, not required, not evidence):') . "\n";
                foreach ($developerHints as $hint) {
                    echo '  - ' . $hint['surface'] . ': ' . $hint['activity'] . ' (entry points: ' . implode(', ', $hint['entry_points']) . ")\n";
                }
            }
            if ($verifyRecovery !== null) {
                echo implode("\n", $verifyRecovery->textLines()) . "\n";
            } elseif ($boardRepair !== null) {
                echo $catalog->text('Next: ') . $boardRepair . "\n";
            } elseif (!$short || !$briefShown) {
                // The brief ends with how to answer and each choice's command: the action is not printed twice.
                echo self::terminalLines([($policy->nextActionKind === RunPolicyEvaluation::KIND_HOST_WORK ? $catalog->text('Next (your change): ') : $catalog->text('Next: ')) . $policy->nextAction]);
            }
            if ($isolatedResult !== null) {
                echo $catalog->text('Result: ') . $this->isolatedResultHostWork($isolatedResult) . "\n";
            }
            foreach ($hookResults as $hookResult) {
                echo '[HOOK] ' . $hookResult['hook'] . ': exit ' . $hookResult['exit_code'] . "\n";
            }
            if ($complete) {
                // Human-facing only. In the JSON contract an optional prompt reads
                // as a required step, and agents dutifully answered it with Findings
                // that almost never became guidance.
                echo "\n" . self::terminalLines($this->findingLines($taskId->value, $catalog));
            }
            foreach ($warnings as $warning) {
                echo '[WARN] ' . $warning['message'] . "\n";
            }
            foreach ($learningMaintenance as $item) {
                echo "\n" . $catalog->text('Learning maintenance (advisory): ') . $item['message'] . "\n  " . $item['review_command'] . "\n";
            }
            echo $decisionLast ? $decision : '';
        }

        return self::exitCode($policy, $closeoutFailure !== null, $complete);
    }

    /**
     * The review result block of the text output (ReviewResultSummary): while the acknowledgement is pending, and
     * once more on the finish that closes the Run. A Run that was already complete or retired prints none. The
     * JSON carries the same lines in review_presentation.summary, while the acknowledgement is pending and on the
     * finish that closes the Run.
     *
     * @return list<string>
     */
    private function reviewResultLines(string $taskId, RunPolicyEvaluation $policy, bool $closedNow, MessageCatalog $catalog): array
    {
        if (
            !$closedNow
            && !(new WorkflowHumanDecisionService($this->rootPath))->availableActions($taskId)->allows(WorkflowHumanDecisionProjection::ACKNOWLEDGE_REVIEW)
        ) {
            return [];
        }

        try {
            return (new ReviewResultSummary($this->rootPath, $catalog))
                ->forFinish($taskId, ReviewResultSummary::routed($policy->nextActionKind, $policy->nextActionInvocation?->arguments))['lines'];
        } catch (Throwable $exception) {
            // Presentation never fails a finish that already recorded its step; the failure is named, not shown
            // as a review without reviewer results.
            return [$catalog->text('Review result summary unavailable: ') . $exception->getMessage()];
        }
    }

    /**
     * The Findings this Run recorded and how to classify them, or how to record one when it has none.
     *
     * @return list<string>
     */
    private function findingLines(string $taskId, MessageCatalog $catalog): array
    {
        $projector = new HostLearningNoteFollowUpProjector($this->rootPath);
        try {
            $recorded = $projector->recordedFindingIds($taskId);
            $followUps = $projector->project($taskId);
        } catch (Throwable $exception) {
            // The Run is closed; as in the JSON (follow_up_warnings) this names the failure and changes nothing.
            return [$catalog->text('The Findings of this Run could not be read: ') . $exception->getMessage()];
        }
        if ($recorded !== []) {
            $lines = [$catalog->text('Recorded as Finding: ') . implode(', ', $recorded)];
            foreach ($followUps as $followUp) {
                if ($followUp['kind'] !== 'finding_classify') {
                    continue;
                }
                $lines[] = sprintf(
                    $catalog->text('Optional: classify it, so that Learning can make a skill or a note of it, or drop it (%s):'),
                    implode(', ', array_column(LearningClassification::cases(), 'value')),
                );
                foreach ($followUp['finding_ids'] as $findingId) {
                    $lines[] = '  ' . str_replace('<finding-id>', $findingId, $followUp['command_template']);
                }
            }

            return $lines;
        }

        try {
            $scope = (new TaskContractStore($this->rootPath))->find($taskId)->scope ?? [];
        } catch (Throwable) {
            $scope = [];
        }
        // `quick` adds the changelog by itself, and a Finding with that path would reach nearly every later task.
        $paths = array_filter($scope, static fn (string $path): bool => !self::isChangelog($path));
        $options = $paths === [] ? ' --scope PATH' : implode('', array_map(static fn (string $path): string => ' --scope ' . escapeshellarg($path), $paths));

        return [
            $catalog->text('Optional: if this run exposed a reusable lesson, record a Finding:'),
            '  agent-loop learn capture --task ' . $taskId . ' --by <actor> --observation TEXT --hypothesis TEXT --evidence TEXT' . $options,
            '  ' . $catalog->text('Only later tasks on the files in --scope get the Finding. Change it to where the lesson applies.'),
        ];
    }

    /**
     * Relevant LearningNotes that Recall withheld from this task's briefing
     * because their repository evidence needs review.
     *
     * Withholding is correct fail-closed behavior but was silent: in real use a
     * relevant note was dropped from eight of nine matching tasks and nobody was
     * told. The session that just touched the drifted files is best placed to
     * judge whether the lesson still holds. This is advisory only: it changes
     * no lifecycle state and carries no authority to republish or retire.
     *
     * @return list<LearningMaintenance>
     */
    private function learningMaintenance(string $taskId): array
    {
        $items = [];
        foreach ($this->compiledRecall($taskId)?->suppressedLearningPrecedents() ?? [] as $precedent) {
            $files = $precedent->matchingTaskFiles === [] ? 'this task' : implode(', ', $precedent->matchingTaskFiles);
            $items[] = self::maintenanceItem($precedent, $precedent->evidenceState, sprintf(
                'LearningNote %s matched %s but was withheld from Recall (%s). If you know whether its lesson still holds after this change, republish it with current evidence or retire it through the Learning owner.',
                $precedent->noteId,
                $files,
                $precedent->evidenceState,
            ));
        }

        return $items;
    }

    /**
     * The LearningNotes that this task got and whose recorded evidence in its scope is no longer the same. Recall renders
     * only current notes, so the files changed since then; outside the scope another task may have changed them.
     *
     * @return list<LearningMaintenance>
     */
    private function notesMadeStale(string $taskId, bool $isolated): array
    {
        $items = [];
        foreach ($this->compiledRecall($taskId)?->renderedLearningPrecedents() ?? [] as $precedent) {
            $id = $precedent->noteId;
            try {
                $run = (new GovernedRunStore($this->rootPath))->find($taskId) ?? throw new RuntimeException('No governed Run.');
                $review = (new LearningNoteService())->reviewEvidence(WorkflowLearningRoot::forRun($this->rootPath, $run), $id, ObservedWorkspace::contentRoot($this->rootPath));
                $scope = ApprovedScope::fromContract((new TaskContractStore($this->rootPath))->find($taskId));
            } catch (Throwable) {
                continue; // Retired, removed or unreadable: the Run is closed, and a hint must not fail its finish.
            }
            $changed = array_column(array_filter(
                $review->repositoryEvidence,
                static fn (LearningNoteRepositoryEvidenceReview $evidence): bool => $evidence->state !== LearningNoteEvidenceState::CURRENT && $scope->contains($evidence->sourceRef),
            ), 'sourceRef');
            if ($changed === []) {
                continue;
            }
            $state = $review->evidenceState->value;
            // `publish` adds evidence and never removes a source, so a missing one needs its own commands.
            $next = $review->evidenceState === LearningNoteEvidenceState::SOURCE_MISSING
                ? "Recall blocks later tasks that match the note until this is repaired. If a missing file was only moved, run agent-learning-note reanchor {$id} --from <old-path> --to <new-path>. If the lesson still holds with other evidence, publish the note with that evidence, then run agent-learning-note drop-evidence {$id} --source-ref <missing-path>. If it no longer holds, retire the note through the Learning owner."
                : 'Recall withholds the note from later tasks until it is republished or retired. If its lesson still holds, republish it with current evidence; if not, retire it through the Learning owner.';
            $items[] = self::maintenanceItem($precedent, $state, sprintf('%s changed since this task started. LearningNote %s records this as evidence (%s). ', implode(', ', $changed), $id, $state)
                . ($isolated ? 'Integrate the change first. ' : '') . $next);
        }

        return $items;
    }

    /** @return LearningMaintenance */
    private static function maintenanceItem(SuppressedLearningPrecedent|RenderedLearningPrecedent $note, string $evidenceState, string $message): array
    {
        return [
            'note_id' => $note->noteId,
            'pattern_key' => $note->patternKey,
            'evidence_state' => $evidenceState,
            'matching_task_files' => $note->matchingTaskFiles,
            'note_scope' => $note->noteScope,
            'matching_note_scope' => $note->matchingNoteScope,
            'message' => $message,
            'review_command' => 'agent-learning-note review ' . $note->noteId,
        ];
    }

    /**
     * Names the LearningNotes that match the task and that Recall withholds, before the code is written. Without their
     * guidance: nobody has checked yet that it still holds.
     *
     * @return list<array{code: string, owner: string, message: string}>
     */
    private function withheldNoteWarnings(string $command, string $taskId): array
    {
        $notes = array_map(
            static fn (SuppressedLearningPrecedent $note): string => TerminalText::line(($note->title === null ? '' : $note->title . ' ') . '(' . $note->noteId . ', ' . $note->evidenceState . ')'),
            $this->compiledRecall($taskId)?->suppressedLearningPrecedents() ?? [],
        );
        $more = count($notes) - 5;

        return $notes === [] ? [] : [[
            'code' => $command . '.learning_note_withheld',
            'owner' => 'agent-learning',
            'message' => 'Recall withholds LearningNotes that match this task, because their evidence needs a review: ' . implode('; ', array_slice($notes, 0, 5)) . ($more > 0 ? '; and ' . $more . ' more' : '') . '. They are no guidance for this task until then.',
        ]];
    }

    /**
     * Tells the agent that the developer wrote on lines of this task's change. It blocks nothing. Notes that cannot be
     * read are reported too, because the developer expects an answer to them.
     *
     * @return list<array{code: string, owner: string, message: string}>
     */
    private function openLineNoteWarnings(string $command, string $taskId): array
    {
        try {
            $open = count((new LineNoteStore($this->rootPath))->openForTask($taskId));
        } catch (Throwable $exception) {
            return [['code' => $command . '.line_notes_unreadable', 'owner' => 'agent-loop', 'message' => 'The line notes of the developer cannot be read: ' . $exception->getMessage()]];
        }

        return $open === 0 ? [] : [[
            'code' => $command . '.line_notes_open',
            'owner' => 'agent-loop',
            'message' => sprintf('The developer left %d open note(s) on lines of this change. Read them with `agent-loop line-notes list --task %s` and mark each one done when it is dealt with.', $open, $taskId),
        ]];
    }

    /** Null also when it cannot be read: the Recall close gate reports that, and a hint must not fail a second time. */
    private function compiledRecall(string $taskId): ?CompiledRecallOutput
    {
        try {
            $layout = new ProjectLayout($this->rootPath);
            $layout->recallTaskDirectory($taskId);

            return (new CompiledRecallOutputReader())->readForTask($layout->recallRoot(), $taskId);
        } catch (RuntimeException) {
            return null;
        }
    }

    private function needsValidationReconciliation(RunManifest $manifest): bool
    {
        if (!$this->hasCurrentFinishBoundary($manifest)) {
            return false;
        }

        $verification = $manifest->references['verification'] ?? [];

        if (($verification['state'] ?? null) !== 'blocked') {
            return false;
        }
        if (($verification['gate'] ?? null) === 'validation') {
            return ($verification['validation_failed'] ?? false) !== true;
        }
        if (($verification['gate'] ?? null) !== 'integrity') {
            return false;
        }

        [$contract, , $session] = $this->currentRunContext($manifest->taskId);
        $boundary = PostExecutionEvidenceBoundary::inspect($this->rootPath, $contract, $session);
        return $boundary->staleValidationCommands !== []
            || ($boundary->review['exists'] && !$boundary->review['invalid'] && $boundary->reviewEvidenceSha256() === null);
    }

    private function hasCurrentFailedValidation(RunManifest $manifest): bool
    {
        if (!$this->hasCurrentFinishBoundary($manifest)) {
            return false;
        }
        [$contract, , $session] = $this->currentRunContext($manifest->taskId);
        $boundary = PostExecutionEvidenceBoundary::inspect($this->rootPath, $contract, $session);
        foreach ($boundary->validationEvidence as $evidence) {
            if ($evidence !== null && $evidence->status !== ValidationStatus::PASSED) {
                return true;
            }
        }

        return false;
    }

    /** An open governed Run that enter prepared earlier and that still builds, reviews or validates its candidate. */
    private function ownsPreparedRun(RunManifest $manifest): bool
    {
        return $manifest->mode === 'governed' && !in_array($manifest->state, ['ready_to_close', 'complete', 'retired'], true);
    }

    private function needsPreparation(RunManifest $manifest): bool
    {
        if (in_array($manifest->state, ['blocked', 'experiment', 'ready_to_close', 'complete', 'retired'], true)) {
            return false;
        }
        if (($manifest->references['contract']['state'] ?? null) !== TaskContract::APPROVED) {
            return false;
        }
        if (($manifest->references['approval']['state'] ?? null) !== 'current') {
            return false;
        }

        $contractRevision = $manifest->references['contract']['revision'] ?? null;
        $runRevision = $manifest->references['contract']['run_revision'] ?? null;
        $runBindingStale = is_int($contractRevision)
            && is_int($runRevision)
            && $contractRevision !== $runRevision;

        return $manifest->mode !== 'governed'
            || $runBindingStale
            || ($manifest->references['session']['state'] ?? null) !== 'active'
            || ($manifest->references['recall']['state'] ?? null) !== 'compiled';
    }

    private function prepareApprovedRun(string $taskId): WorkflowRunPreparationResult
    {
        $contract = (new TaskContractStore($this->rootPath))->load($taskId);
        if ($contract->status !== TaskContract::APPROVED) {
            throw new RuntimeException('agent-loop enter cannot prepare a Contract that is not approved.');
        }

        $this->assertTaskBoardHolds($taskId);

        $preparer = new WorkflowRunPreparer($this->rootPath, $this->recallCompiler);
        $mapReadiness = $preparer->reconcileDiscovery($contract);
        // Read before the Run exists: a path that cannot be recorded stops here, and enter tries again once it is gone.
        $baseline = $this->fastPathScopeBaseline($contract);
        $result = $preparer->prepare($contract, $mapReadiness);

        $this->captureFastPathScopeBaseline($contract, $result->run, $baseline);

        return $result;
    }

    /**
     * A board card that verify rejects (#1233: a READY card without its Agent Task Brief) cannot be
     * repaired by the candidate, because board state is not in its scope. Refusing before a Run (and,
     * for quick, before a Contract) exists lets a human fix the card before any stage is spent.
     */
    private function assertTaskBoardHolds(string $taskId): void
    {
        ob_start();
        try {
            $boardHolds = (new AgentLoopVerifier($this->rootPath))->verifyTaskBoard($taskId);
        } finally {
            $boardReport = trim((string) ob_get_clean());
        }
        if (!$boardHolds) {
            throw new RuntimeException(
                'agent-loop enter refused: the board fails the check verify runs for this task. Fix the board, then run enter again.'
                . "\n" . $boardReport,
            );
        }
    }

    /** Why finish does not close this fast-path change; null while it keeps the declared scope and the line limit. */
    #[Rule(ArchitectureRules::EveryUncommittedLineCounts)]
    private function fastPathRefusal(TaskContract $contract): ?string
    {
        $escalation = 'to standard contract: ' . implode(' ', ['agent-loop', ...self::fastPathEscalation($contract->taskId)])
            . ' drops the fast-path tags; then approve the new revision.';
        $diff = (new HumanReviewDiffCollector($this->rootPath))->collect($contract);
        if (!$diff->available) {
            // The scope and line ceilings are what make auto-review
            // and auto-close safe; unverifiable evidence must not
            // pass as a clean micro-task.
            return sprintf(
                'Fast-path auto-close requires diff evidence: %s Escalate %s',
                $diff->unavailableReason ?? 'Git diff is unavailable.',
                $escalation,
            );
        }
        $unexpected = $this->unexpectedFastPathTouchedFiles($contract, $diff);
        ['brought' => $brought, 'shared' => $shared, 'base' => $theirBase, 'rest' => $rest] = $this->whatOthersBrought($contract, $unexpected, $diff);
        $own = array_values(array_diff($unexpected, $brought));
        if ($own !== []) {
            return sprintf('Fast-path scope violated: modified undeclared file(s): %s. Undo your change there and run finish again, or escalate %s', implode(', ', $own), $escalation)
                . ($brought === [] ? '' : ' Keep what came from another branch: ' . implode(', ', $brought) . '.')
                . ($shared === [] ? '' : ' Another branch changed ' . implode(', ', $shared) . ' too: undo only lines of your own there, never the whole file.');
        }
        if ($brought !== []) {
            // Undoing a file that came from another branch takes that work out of the result, and no later merge brings
            // it back.
            return sprintf(
                'The fast path compares with the commit the task started on, so it counts what came from another branch since then (undeclared: %s). Do not undo that. Escalate to standard contract on the commit of that branch: %s --base-commit %s drops the fast-path tags; then approve the new revision.',
                implode(', ', $brought),
                implode(' ', ['agent-loop', ...self::fastPathEscalation($contract->taskId)]),
                $theirBase,
            ) . ($rest === [] ? '' : ' Compared with that commit this branch also has other work in ' . implode(', ', $rest) . ': name each with --file.');
        }
        $uncounted = array_keys($diff->lineCounts, null, true);
        if ($uncounted !== []) {
            return sprintf('Fast-path auto-close requires a line count, and Git has none for: %s (binary, or marked -diff). Undo your change there and run finish again, or escalate %s', implode(', ', $uncounted), $escalation);
        }
        $lineCount = array_sum($diff->lineCounts);
        // The entries of earlier fixes that were not committed when this one began are not its lines. Never more than
        // the changelog has changed now, so that they make no room for code.
        foreach ($this->fastPathBaseline()->read($contract)['changelog_lines'] ?? [] as $file => $linesBefore) {
            $lineCount -= min($linesBefore, $diff->lineCounts[$file] ?? 0);
        }

        if ($lineCount <= 60) {
            return null;
        }
        // Counted all the same: agent-loop cannot tell who wrote them.
        $earlier = [];
        foreach ($this->fastPathBaseline()->read($contract)['earlier_lines'] ?? [] as $file => $linesBefore) {
            $earlier[$file] = min($linesBefore, $diff->lineCounts[$file] ?? 0);
        }
        $earlier = array_filter($earlier);
        if ($earlier === []) {
            return sprintf('Fast-path line limit exceeded: %d modified lines (limit: 60). Undo the lines that the task does not need and run finish again, or escalate %s', $lineCount, $escalation);
        }

        return sprintf(
            'Fast-path line limit exceeded: %d modified lines (limit: 60). Up to %d of them were there when the task started (%s): keep those. Undo only lines of your own that the task does not need and run finish again. If that is not enough, undo your change, ask the developer to commit the earlier lines and start a new quick task, or escalate %s',
            $lineCount,
            array_sum($earlier),
            implode(', ', array_keys($earlier)),
            $escalation,
        );
    }

    /**
     * Which undeclared files came from another branch since the task began. Git does not say whose work a commit is, so a
     * commit from elsewhere counts as the work of others only while it leaves the files of the task alone. Otherwise it
     * may be the task's own branch.
     *
     * @param list<string> $unexpected
     * @return array{brought: list<string>, shared: list<string>, base: string, rest: list<string>} brought: files that
     *     are exactly as in such a commit. shared: other files that a commit from elsewhere changed as well. base: the
     *     commit to go on from, which leaves the task's own change in the diff. rest: what else differs from it
     */
    private function whatOthersBrought(TaskContract $contract, array $unexpected, HumanReviewDiff $diff): array
    {
        $brought = $shared = $rest = [];
        $base = '';
        $files = array_filter($contract->scope, static fn (string $path): bool => !self::isChangelog($path));
        foreach ($contract->baseCommit === null ? [] : GitWorkTree::joinedSince($this->rootPath, $contract->baseCommit) as $commit) {
            $theirs = GitWorkTree::changedSince($this->rootPath, $commit, $contract->baseCommit);
            $changed = GitWorkTree::changedSince($this->rootPath, $commit);
            if ($theirs === null || $changed === null) {
                continue;
            }
            array_push($shared, ...$theirs);
            if ($files === [] || array_intersect($files, $theirs) !== []) {
                continue;
            }
            array_push($brought, ...array_diff(array_intersect($unexpected, $theirs), $changed, $diff->untrackedFiles));
            $others = array_values(array_diff($changed, $contract->scope));
            if ($base === '' || count($others) < count($rest)) {
                [$base, $rest] = [$commit, $others];
            }
        }
        $brought = array_values(array_intersect($unexpected, $brought));

        return ['brought' => $brought, 'shared' => array_values(array_diff(array_intersect($unexpected, $shared), $brought)), 'base' => $base, 'rest' => $rest];
    }

    /**
     * The route that leaves the fast path: a superseding revision that does not restate the fast-path tags (#1296).
     *
     * @return list<string>
     */
    private static function fastPathEscalation(string $taskId): array
    {
        return ['workflow', 'plan', $taskId, '--supersede', '--by', '<named-actor>', '--goal', '<goal>', '--file', '<path>', '--validation', '<command>'];
    }

    /**
     * The refusal that finish repeats for this change when the policy asks for finish; null when finish can go on, or
     * when another step or a human decision comes first.
     */
    private function repeatedFastPathRefusal(RunManifest $manifest, RunPolicyEvaluation $policy): ?string
    {
        if (($policy->nextActionInvocation?->arguments[0] ?? null) !== 'finish' || !$this->hasCurrentFinishBoundary($manifest)) {
            return null;
        }
        $contract = (new TaskContractStore($this->rootPath))->load($manifest->taskId);

        return in_array('fast_path', $contract->tags, true) ? $this->fastPathRefusal($contract) : null;
    }

    /** The policy with the way out of the fast path as its next action, because finish would only refuse again. */
    private static function leaveFastPath(RunPolicyEvaluation $policy, string $taskId): RunPolicyEvaluation
    {
        $invocation = new RunCommandInvocation('agent-loop', self::fastPathEscalation($taskId), true);

        return new RunPolicyEvaluation(
            $policy->state,
            $policy->mutationAllowed,
            $policy->ordinaryCloseAllowed,
            $policy->blockers,
            implode(' ', [$invocation->executable, ...$invocation->arguments]),
            RunPolicyEvaluation::KIND_COMMAND_TEMPLATE,
            $invocation,
        );
    }

    /** @return list<string> */
    private function unexpectedFastPathTouchedFiles(TaskContract $contract, HumanReviewDiff $diff): array
    {
        $allTouched = array_values(array_unique([...$diff->changedFiles, ...$diff->untrackedFiles]));
        sort($allTouched, SORT_STRING);
        $baseline = $this->fastPathBaseline()->read($contract)['entries'] ?? null;
        if ($baseline === null) {
            return array_values(array_diff($allTouched, $contract->scope));
        }

        $current = [];
        foreach ($allTouched as $path) {
            if (in_array($path, $contract->scope, true)) {
                continue;
            }
            $fingerprint = $this->fastPathBaseline()->fingerprint($path);
            if ($fingerprint === null) {
                return array_values(array_diff($allTouched, $contract->scope));
            }
            $current[$path] = $fingerprint;
        }

        $unexpected = [];
        foreach ($current as $path => $fingerprint) {
            if (($baseline[$path] ?? null) !== $fingerprint) {
                $unexpected[] = $path;
            }
        }
        foreach ($baseline as $path => $fingerprint) {
            if (!array_key_exists($path, $current)) {
                if ($this->fastPathBaseline()->fingerprint($path) !== $fingerprint) {
                    $unexpected[] = $path;
                }
            }
        }
        $unexpected = array_values(array_unique($unexpected));
        sort($unexpected, SORT_STRING);

        return $unexpected;
    }

    /**
     * What exists before the task starts: the changes outside the scope, by their fingerprint, and how many lines of the
     * files in the scope are already changed, those of a changelog on their own. Null when there is nothing to record.
     *
     * @return array{entries: array<string, string>, changelog_lines: array<string, int>, earlier_lines: array<string, int>}|null
     */
    private function fastPathScopeBaseline(TaskContract $contract): ?array
    {
        if (!in_array('fast_path', $contract->tags, true) || is_file($this->fastPathBaseline()->path($contract))) {
            return null;
        }

        $diff = (new HumanReviewDiffCollector($this->rootPath))->collect($contract);
        if (!$diff->available) {
            return null;
        }

        $allTouched = array_values(array_unique([...$diff->changedFiles, ...$diff->untrackedFiles]));
        sort($allTouched, SORT_STRING);
        $entries = [];
        foreach ($allTouched as $changedPath) {
            if (in_array($changedPath, $contract->scope, true)) {
                continue;
            }
            $fingerprint = $this->fastPathBaseline()->fingerprint($changedPath);
            if ($fingerprint === null) {
                throw new RuntimeException('Unable to capture fast-path scope baseline for: ' . $changedPath);
            }
            $entries[$changedPath] = $fingerprint;
        }
        ksort($entries, SORT_STRING);
        $changelogLines = $earlierLines = [];
        foreach ($contract->scope as $file) {
            $lines = $diff->lineCounts[$file] ?? 0;
            self::isChangelog($file) ? $changelogLines[$file] = $lines : $earlierLines[$file] = $lines;
        }

        return ['entries' => $entries, 'changelog_lines' => array_filter($changelogLines), 'earlier_lines' => array_filter($earlierLines)];
    }

    /** @param array{entries: array<string, string>, changelog_lines: array<string, int>, earlier_lines: array<string, int>}|null $baseline */
    private function captureFastPathScopeBaseline(TaskContract $contract, GovernedRun $run, ?array $baseline): void
    {
        if (!in_array('fast_path', $contract->tags, true)) {
            return;
        }

        $path = $this->fastPathBaseline()->path($contract);
        if (is_file($path)) {
            $this->rebindContinuedFastPathScopeBaseline($contract, $run, $path);

            return;
        }
        if ($baseline === null) {
            return;
        }

        $directory = dirname($path);
        if (!is_dir($directory) && !mkdir($directory, 0o775, true) && !is_dir($directory)) {
            throw new RuntimeException('Unable to create fast-path scope baseline directory: ' . $directory);
        }
        $payload = CanonicalJson::pretty([
            'schema_version' => '1.0',
            'task_id' => $contract->taskId,
            'contract_revision' => $contract->revision,
            'base_commit' => $contract->baseCommit,
            ...$baseline,
        ]);
        $tmp = $path . '.tmp.' . bin2hex(random_bytes(6));
        if (file_put_contents($tmp, $payload) === false || !rename($tmp, $path)) {
            @unlink($tmp);
            throw new RuntimeException('Unable to write fast-path scope baseline: ' . $path);
        }
    }

    /**
     * A Run that continued under a carried approval (#1263) keeps the baseline captured when its work began:
     * capturing it again would accept every out-of-scope edit made since. Its entries are re-bound to the
     * carried revision instead, without the paths the carries added to the scope. An enter interrupted after
     * run.json can leave the baseline of any revision the Run continued from, so each of them is re-bound; a
     * baseline of any other revision is left alone and stops being usable.
     */
    private function rebindContinuedFastPathScopeBaseline(TaskContract $contract, GovernedRun $run, string $path): void
    {
        $continuedFrom = array_column($run->carriedRevisions, 'from_contract_revision');
        if ($continuedFrom === []) {
            return;
        }
        $contents = file_get_contents($path);
        $data = is_string($contents) ? json_decode($contents, true) : null;
        if (!is_array($data) || !in_array($data['contract_revision'] ?? null, $continuedFrom, true)) {
            return;
        }
        $data['contract_revision'] = $contract->revision;
        // A path the carry added to the scope is no longer out of scope, so its pre-carry fingerprint must not
        // make a later edit of it look like an undeclared change.
        if (is_array($data['entries'] ?? null)) {
            $data['entries'] = array_diff_key($data['entries'], array_flip($contract->scope));
        }
        $tmp = $path . '.tmp.' . bin2hex(random_bytes(6));
        if (file_put_contents($tmp, CanonicalJson::pretty($data)) === false || !rename($tmp, $path)) {
            @unlink($tmp);
            throw new RuntimeException('Unable to re-bind fast-path scope baseline: ' . $path);
        }
    }

    private function fastPathBaseline(): FastPathScopeBaseline
    {
        return new FastPathScopeBaseline($this->rootPath);
    }

    private function withPreparationDisagreement(RunManifest $manifest, Throwable $failure): RunManifest
    {
        return $this->withDisagreement($manifest, [
            'code' => 'enter.preparation_failed',
            'owner' => 'agent-loop',
            'message' => $failure->getMessage(),
        ]);
    }

    /**
     * The owners' projection plus the remote task-validity disagreement, when the host's injected provider
     * reports one (#1478). Without a provider nothing is asked.
     */
    private function withRemoteTaskValidity(RunManifest $manifest): RunManifest
    {
        $disagreement = TaskValidity::blocks($manifest->disagreements) ? null : $this->remoteTaskValidity?->remote($manifest);

        return $disagreement === null ? $manifest : $this->withDisagreement($manifest, $disagreement);
    }

    /** @param array{code: string, owner: string, message: string} $disagreement */
    private function withDisagreement(RunManifest $manifest, array $disagreement): RunManifest
    {
        $disagreements = $manifest->disagreements;
        $disagreements[] = $disagreement;
        $policy = (new RunPolicyEvaluator())->evaluate(
            $manifest->taskId,
            $manifest->mode,
            $manifest->references,
            $disagreements,
        );

        return new RunManifest(
            $manifest->taskId,
            $manifest->runId,
            $manifest->mode,
            $policy->state,
            $manifest->references,
            $disagreements,
            $policy->nextAction,
            $policy->nextActionKind,
            $policy->nextActionInvocation,
        );
    }

    /**
     * Whether this finish reruns the review acknowledgement already recorded for the current evidence. The decision
     * service records only a pending judgment, so finish answers its own rerun: the identical acknowledgement writes
     * nothing, and another actor or recorder is refused as {@see ReviewAcknowledgementStore::record()} refuses it.
     */
    private function rerunsRecordedAcknowledgement(
        RunManifest $manifest,
        GovernedRun $run,
        TaskContract $contract,
        PostExecutionEvidenceBoundary $boundary,
        string $reviewSha256,
        string $acknowledgedBy,
        ?string $recordedBy,
    ): bool {
        $recorded = (new ReviewAcknowledgementStore($this->rootPath))->find($run->taskId);
        if (
            $recorded === null
            || !in_array($manifest->references['review']['state'] ?? null, ['ok', 'warn'], true)
            || str_starts_with($recorded->acknowledgedBy, 'standing:')
            || $recorded->runId !== $run->runId
            || $recorded->contractRevision !== $contract->revision
            || !hash_equals($recorded->implementationSnapshot, $boundary->implementation->digest)
            || !hash_equals($recorded->reportSha256, $reviewSha256)
        ) {
            return false;
        }
        if ($recorded->acknowledgedBy !== trim($acknowledgedBy)) {
            throw new RuntimeException('The current review report is already acknowledged by ' . $recorded->acknowledgedBy . '.');
        }
        if ($recorded->recordedBy !== WorkflowActorAttribution::recorder($recordedBy)) {
            throw new RuntimeException('The current review report is already acknowledged with a different recorder; the existing record is kept unchanged.');
        }

        return true;
    }

    /**
     * Whether this finish reruns the Learning decision already recorded for the current evidence. The decision
     * service records only a pending judgment, so finish answers its own rerun before it is called: the identical
     * decision writes nothing, and a different one is refused as {@see RunLearningDecisionStore::record()} refuses
     * it. Inline Finding input always differs, because its Findings would be new, and none is created.
     * `finish --finding` answers its rerun through this method too.
     *
     * @param list<string> $findingIds
     */
    public function rerunsRecordedLearning(
        string $taskId,
        string $decision,
        string $decidedBy,
        ?string $reason,
        bool $createsFindings,
        ?string $followUpRef,
        array $findingIds = [],
    ): bool {
        $manifest = (new RunManifestProjector($this->rootPath))->project($taskId);
        $run = (new GovernedRunStore($this->rootPath))->find($taskId);
        if ($run === null || ($manifest->references['learning']['state'] ?? null) !== 'decided') {
            return false;
        }
        $recorded = (new RunLearningDecisionStore(WorkflowLearningRoot::forRun($this->rootPath, $run)))->find($run->runId);
        // On an open Run, a legacy decision recorded without its evidence binding (before GH-1252) is not recorded for
        // the current evidence: the decision service records the new one and the store archives the legacy record.
        // A Run with its own verification receipt (closed) or retirement keeps the decision it concluded with.
        if (
            $recorded === null
            || (
                $recorded->contractRevision === null
                && $recorded->implementationSnapshot === null
                && (new RunVerificationReceiptStore($this->rootPath))->find($run->taskId)?->runId !== $run->runId
                && (new RunRetirementStore($this->rootPath))->findForRun($run) === null
            )
        ) {
            return false;
        }
        if (!$createsFindings && self::sameLearning($recorded, $decision, $decidedBy, $reason, $followUpRef, $findingIds)) {
            return true;
        }

        throw new RuntimeException('Run ' . $run->runId . ' already has a different durable learning decision.');
    }

    /**
     * The answers in this `finish` that neither it nor an earlier call recorded: another decision comes first, or the
     * Run is over. The caller hears that instead of taking a silent `finish` for a recorded answer.
     *
     * @param list<string> $given the options the caller gave
     * @return list<string> source texts of the message catalog
     */
    private function answersNotRecorded(string $taskId, array $given, bool $acknowledged, bool $learned, bool $outcomesLogged): array
    {
        $answers = [];
        if (!$acknowledged && !$this->acknowledgementIsRecorded($taskId, $given)) {
            $answers[] = 'your review acknowledgement';
        }
        if (!$learned && !$this->learningIsRecorded($taskId, $given)) {
            $answers[] = 'your Learning decision';
        }
        if (!$outcomesLogged && !$this->recallOutcomesAreRecorded($taskId, $given)) {
            $answers[] = 'your Recall outcomes';
        }

        return $answers;
    }

    /**
     * Whether Recall has logged the outcome draft in these options; true when they have none. Recall logs all events of
     * a draft or none, so the draft is recorded when its compilation was logged and each of its judgments stands there.
     *
     * @param list<string> $given
     */
    private function recallOutcomesAreRecorded(string $taskId, array $given): bool
    {
        $path = OptionTokens::value($given, 'recall-outcome-draft');
        if ($path === null) {
            return true;
        }
        $draft = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;
        $compilationId = is_array($draft) ? $draft['compilation_id'] ?? null : null;
        if (!is_array($draft) || !is_string($compilationId) || ($draft['task_id'] ?? null) !== $taskId) {
            return false;
        }
        if ($this->recallHistory('recall-selections.jsonl', $compilationId) === []) {
            return false;
        }
        $call = [
            'task_id' => $taskId,
            'recorded_by' => OptionTokens::value($given, 'by'),
            'commit' => OptionTokens::value($given, 'commit'),
        ];
        foreach (['guidance_outcomes' => 'outcomes.jsonl', 'operating_prompt_outcomes' => 'operating-prompt-outcomes.jsonl'] as $list => $file) {
            $recorded = $this->recallHistory($file, $compilationId);
            foreach (is_array($draft[$list] ?? null) ? $draft[$list] : [] as $judgment) {
                // The history does not repeat these two: the selection event has them.
                $judgment = is_array($judgment) ? array_diff_key($judgment, ['guidance_type' => true, 'selected' => true]) + $call : [];
                $same = array_filter($recorded, static function (array $event) use ($judgment): bool {
                    foreach ($judgment as $key => $value) {
                        // Loose, so the order of the keys in `attribution` does not count.
                        if (is_array($value) ? $value != ($event[$key] ?? null) : $value !== ($event[$key] ?? null)) {
                            return false;
                        }
                    }

                    return $judgment !== [];
                });
                if ($same === []) {
                    return false;
                }
            }
        }

        return true;
    }

    /** @return list<array<array-key, mixed>> the logged Recall events of a compilation */
    private function recallHistory(string $file, string $compilationId): array
    {
        $path = (new ProjectLayout($this->rootPath))->learningRoot() . '/history/' . $file;
        $events = [];
        foreach (is_file($path) ? file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] : [] as $line) {
            $event = json_decode($line, true);
            if (is_array($event) && ($event['compilation_id'] ?? null) === $compilationId) {
                $events[] = $event;
            }
        }

        return $events;
    }

    /**
     * Whether the review acknowledgement in these options is recorded; true when they have none.
     *
     * @param list<string> $given
     */
    public function acknowledgementIsRecorded(string $taskId, array $given): bool
    {
        $reviewSha256 = OptionTokens::value($given, 'reviewed-report-sha256');
        if ($reviewSha256 === null) {
            return true;
        }
        try {
            $recorded = (new ReviewAcknowledgementStore($this->rootPath))->find($taskId);
            $recordedBy = WorkflowActorAttribution::recorder(OptionTokens::value($given, 'recorded-by'));
        } catch (RuntimeException) {
            return false;
        }

        return $recorded !== null
            && $recorded->reportSha256 === $reviewSha256
            && $recorded->acknowledgedBy === trim(OptionTokens::value($given, 'by') ?? '')
            && $recorded->recordedBy === $recordedBy;
    }

    /**
     * Whether the Learning decision in these options is recorded for the Run; true when they have none. Inline Finding
     * input is recorded when the Findings of the decision say the same.
     *
     * @param list<string> $given
     */
    private function learningIsRecorded(string $taskId, array $given): bool
    {
        $findingIds = OptionTokens::values($given, 'finding');
        $inputs = $this->findingInputs($given);
        $followUpRef = OptionTokens::value($given, 'follow-up-ref');
        $learning = WorkflowLearningRecorder::resolveDecision(OptionTokens::value($given, 'learning'), $findingIds !== [] || $inputs !== [], $followUpRef);
        if ($learning === null) {
            return true;
        }
        try {
            $run = (new GovernedRunStore($this->rootPath))->find($taskId);
            if ($run === null) {
                return false;
            }
            $learningRoot = WorkflowLearningRoot::forRun($this->rootPath, $run);
            $recorded = (new RunLearningDecisionStore($learningRoot))->find($run->runId);
            if ($recorded === null) {
                return false;
            }
            if ($inputs !== []) {
                if (!self::findingsSay($learningRoot, $recorded->findingIds, $inputs)) {
                    return false;
                }
                $findingIds = $recorded->findingIds;
            }
        } catch (RuntimeException) {
            return false;
        }

        return self::sameLearning($recorded, $learning, OptionTokens::value($given, 'by') ?? '', OptionTokens::value($given, 'learning-reason'), $followUpRef, $findingIds);
    }

    /**
     * Whether these Findings, whatever became of them since, have exactly the content of the inline input.
     *
     * @param list<string> $findingIds
     * @param list<FinishFindingInput> $inputs
     */
    private static function findingsSay(string $learningRoot, array $findingIds, array $inputs): bool
    {
        $stored = array_map(static function (string $id) use ($learningRoot): array {
            $finding = (new FindingParser())->parseFile((new FindingTransitionManager())->resolveFindingPath($id, $learningRoot));

            return array_map(trim(...), [$finding->observation, $finding->hypothesis, $finding->validatedConclusion ?? '', $finding->confidence, $finding->sensitivity]);
        }, $findingIds);
        $asked = array_map(static fn (FinishFindingInput $input): array => array_map(trim(...), [$input->observation, $input->hypothesis, $input->validatedConclusion, $input->confidence, $input->sensitivity]), $inputs);
        sort($stored);
        sort($asked);

        return $stored === $asked;
    }

    /** @param list<string> $findingIds */
    private static function sameLearning(RunLearningDecision $recorded, string $decision, string $decidedBy, ?string $reason, ?string $followUpRef, array $findingIds): bool
    {
        $findingIds = array_values(array_unique(array_map('trim', $findingIds)));
        sort($findingIds, SORT_STRING);

        return $recorded->decision->value === $decision
            && $recorded->decidedBy === trim($decidedBy)
            && $recorded->reason === ($reason === null || trim($reason) === '' ? null : trim($reason))
            && $recorded->findingIds === $findingIds
            && $recorded->followUpRef === ($followUpRef === null ? null : trim($followUpRef));
    }

    /** @param non-empty-list<string> $answers from {@see answersNotRecorded()} */
    private static function notRecordedText(array $answers, RunPolicyEvaluation $policy, MessageCatalog $catalog): string
    {
        return sprintf($catalog->text('Not recorded: %s.'), implode(', ', array_map(static fn (string $answer): string => $catalog->text($answer), $answers)))
            . ' ' . $catalog->text(match ($policy->state) {
                'complete' => 'The Run is already closed.',
                'retired' => 'The Run is already retired.',
                default => 'Another step comes first. Give the answer again after it if it still applies.',
            });
    }

    /** @return array{0: TaskContract, 1: GovernedRun, 2: Session} */
    private function currentRunContext(string $taskId): array
    {
        $contract = (new TaskContractStore($this->rootPath))->load($taskId);
        $run = (new GovernedRunStore($this->rootPath))->find($taskId)
            ?? throw new RuntimeException('agent-loop finish requires a governed Run.');
        $session = $this->sessionForRun($run)
            ?? throw new RuntimeException('agent-loop finish requires the active Session bound to the governed Run.');

        if ($contract->status !== TaskContract::APPROVED || $contract->revision !== $run->contractRevision) {
            throw new RuntimeException('agent-loop finish requires the governed Run to match the current approved Contract.');
        }

        return [$contract, $run, $session];
    }

    private function sessionForRun(GovernedRun $run): ?Session
    {
        $root = (new ProjectLayout($this->rootPath))->sessionsRoot();
        if (!is_dir($root)) {
            return null;
        }
        $store = new SessionStore();
        if (!$store->exists($root, $run->sessionId)) {
            return null;
        }
        $session = $store->load($root, $run->sessionId);
        if ($session->taskId !== $run->taskId) {
            throw new RuntimeException('Governed Run Session belongs to another task.');
        }

        return $session;
    }

    private function validationComplete(PostExecutionEvidenceBoundary $boundary): bool
    {
        foreach ($boundary->validationEvidence as $evidence) {
            if ($evidence === null || $evidence->status !== ValidationStatus::PASSED) {
                return false;
            }
        }

        return true;
    }

    private function hasCurrentFinishBoundary(RunManifest $manifest): bool
    {
        if ($manifest->mode !== 'governed') {
            return false;
        }
        if (($manifest->references['contract']['state'] ?? null) !== TaskContract::APPROVED) {
            return false;
        }
        if (($manifest->references['approval']['state'] ?? null) !== 'current') {
            return false;
        }
        $contractRevision = $manifest->references['contract']['revision'] ?? null;
        $runRevision = $manifest->references['contract']['run_revision'] ?? null;
        if (is_int($contractRevision) && is_int($runRevision) && $contractRevision !== $runRevision) {
            return false;
        }

        return ($manifest->references['session']['state'] ?? null) === 'active'
            && ($manifest->references['recall']['state'] ?? null) === 'compiled'
            && in_array($manifest->references['execution_contract']['state'] ?? null, ['ready', 'not_required'], true);
    }

    /**
     * Hand an already-completed Recall outcome draft to its owner so the same
     * finish invocation can reach close. Recall stays the outcome logger: this
     * only delegates an explicitly supplied draft and relays a refusal, so a
     * rejected judgment leaves the Run open with the owner's own reason.
     */
    private function logRecallOutcome(string $draft, ?string $by, ?string $commit): void
    {
        if ($by === null || $commit === null) {
            throw new RuntimeException('--recall-outcome-draft requires --by <actor> and --commit <commit>.');
        }
        if (!is_file($draft)) {
            throw new RuntimeException('--recall-outcome-draft must name an existing Recall outcome draft: ' . $draft);
        }

        ($this->recallOutcomeCloser)(new OutcomeLoggingConfig(
            rootConfig: (new RecallRootResolver())->resolve((new ProjectLayout($this->rootPath))->learningRoot()),
            draftPath: $draft,
            actor: $by,
            commit: $commit,
        ));
    }

    /**
     * Close the Run as `workflow close --status done` does and return what the board did.
     *
     * The board result is reported, never routed: a card the board refused leaves the Run closed.
     */
    private function closeOrdinaryRun(string $taskId): ?KanbanLaneSyncResult
    {
        $result = (new WorkflowCloseCommand($this->rootPath))->close($taskId, null, null);

        return match ($result['outcome']) {
            'closed', 'already_closed' => $result['board'],
            default => throw new RuntimeException('Canonical ordinary close failed after lifecycle policy reported ready_to_close: ' . $result['outcome'] . '.'),
        };
    }

    /**
     * @param list<string> $tokens
     * @return array{
     *   reviewedReportSha256: string|null,
     *   by: string|null,
     *   recordedBy: string|null,
     *   learning: string|null,
     *   learningReason: string|null,
     *   findingInputs: list<FinishFindingInput>,
     *   followUpRef: string|null,
     *   recallOutcomeDraft: string|null,
     *   commit: string|null
     * }
     */
    private function finishOptions(array $tokens): array
    {
        $reviewedReportSha256 = OptionTokens::value($tokens, 'reviewed-report-sha256');
        if ($reviewedReportSha256 !== null && preg_match('/^sha256:[a-f0-9]{64}$/', $reviewedReportSha256) !== 1) {
            throw new InvalidArgumentException('--reviewed-report-sha256 must be a sha256:<64 lowercase hex> digest.');
        }

        $learning = OptionTokens::value($tokens, 'learning');
        if ($learning !== null && !in_array($learning, ['no_durable_learning', 'findings_recorded', 'follow_up_required'], true)) {
            throw new InvalidArgumentException('--learning must be no_durable_learning, findings_recorded, or follow_up_required.');
        }

        $findingInputs = $this->findingInputs($tokens);
        $followUpRef = OptionTokens::value($tokens, 'follow-up-ref');
        $recordedBy = OptionTokens::value($tokens, 'recorded-by');
        if ($recordedBy !== null && $reviewedReportSha256 === null) {
            // Only the review acknowledgement records a recorder in this slice.
            throw new InvalidArgumentException('--recorded-by requires --reviewed-report-sha256.');
        }

        return [
            'reviewedReportSha256' => $reviewedReportSha256,
            'by' => OptionTokens::value($tokens, 'by'),
            'recordedBy' => $recordedBy,
            'learning' => WorkflowLearningRecorder::resolveDecision($learning, $findingInputs !== [], $followUpRef),
            'learningReason' => OptionTokens::value($tokens, 'learning-reason'),
            'findingInputs' => $findingInputs,
            'followUpRef' => $followUpRef,
            'recallOutcomeDraft' => OptionTokens::value($tokens, 'recall-outcome-draft'),
            'commit' => OptionTokens::value($tokens, 'commit'),
        ];
    }

    /**
     * @param list<string> $tokens
     * @return list<FinishFindingInput>
     */
    private function findingInputs(array $tokens): array
    {
        $observations = $this->optionValues($tokens, 'finding-observation');
        $hypotheses = $this->optionValues($tokens, 'finding-hypothesis');
        $conclusions = $this->optionValues($tokens, 'finding-conclusion');
        $confidences = $this->optionValues($tokens, 'finding-confidence');
        $sensitivities = $this->optionValues($tokens, 'finding-sensitivity');
        $counts = array_unique([
            count($observations),
            count($hypotheses),
            count($conclusions),
            count($confidences),
            count($sensitivities),
        ]);
        if ($counts === [0]) {
            return [];
        }
        if (count($counts) !== 1 || $observations === []) {
            throw new InvalidArgumentException(
                'Each finish Finding requires one aligned --finding-observation, --finding-hypothesis, --finding-conclusion, --finding-confidence, and --finding-sensitivity.',
            );
        }

        $inputs = [];
        foreach ($observations as $index => $observation) {
            $inputs[] = new FinishFindingInput(
                $observation,
                $hypotheses[$index],
                $conclusions[$index],
                $confidences[$index],
                $sensitivities[$index],
            );
        }

        return $inputs;
    }

    /**
     * @param list<string> $tokens
     * @return list<string>
     */
    private function optionValues(array $tokens, string $name): array
    {
        $values = [];
        $prefix = '--' . $name . '=';
        for ($index = 0, $count = count($tokens); $index < $count; ++$index) {
            $token = $tokens[$index];
            if ($token === '--' . $name) {
                $value = $tokens[$index + 1] ?? null;
                if (is_string($value) && $value !== '') {
                    $values[] = $value;
                }
                ++$index;
                continue;
            }
            if (str_starts_with($token, $prefix)) {
                $values[] = substr($token, strlen($prefix));
            }
        }

        return $values;
    }

    /** @param list<string> $tokens */
    private function format(array $tokens): string
    {
        if (OptionTokens::hasFlag($tokens, 'json')) {
            return 'json';
        }
        $format = OptionTokens::value($tokens, 'format') ?? 'text';
        if (!in_array($format, ['text', 'json'], true)) {
            throw new InvalidArgumentException('--format must be text or json.');
        }

        return $format;
    }

    /** @param list<string> $tokens */
    private function positiveOption(array $tokens, string $name, int $default): int
    {
        $value = OptionTokens::value($tokens, $name);
        if ($value === null) {
            return $default;
        }
        if (!ctype_digit($value) || (int) $value < 1) {
            throw new InvalidArgumentException('--' . $name . ' must be a positive integer.');
        }

        return (int) $value;
    }

    /** @param list<string> $args */
    private function helpRequested(array $args): bool
    {
        if (count($args) === 1 && $args[0] === 'help') {
            return true;
        }

        foreach ($args as $arg) {
            if ($arg === '--help' || $arg === '-h') {
                return true;
            }
        }

        return false;
    }

    /** @param list<string> $tokens */
    private function validateEnterTokens(array $tokens): void
    {
        $this->validateTokens($tokens, ['format', 'max-lines', 'max-bytes', 'request', 'target'], ['json', 'visual', 'details']);
    }

    /**
     * Why `finish` refuses these options before it does anything; null when it takes them.
     *
     * @param list<string> $tokens
     */
    public function finishOptionError(array $tokens): ?InvalidArgumentException
    {
        try {
            $this->validateFinishTokens($tokens);
            $this->format($tokens);
            $this->finishOptions($tokens);
        } catch (InvalidArgumentException $exception) {
            return $exception;
        }

        return null;
    }

    /** @param list<string> $tokens */
    private function validateFinishTokens(array $tokens): void
    {
        $this->validateTokens($tokens, [
            'format',
            'reviewed-report-sha256',
            'by',
            'recorded-by',
            'learning',
            'learning-reason',
            'finding',
            'finding-observation',
            'finding-hypothesis',
            'finding-conclusion',
            'finding-confidence',
            'finding-sensitivity',
            'follow-up-ref',
            'recall-outcome-draft',
            'commit',
            'workspace',
        ], ['json', 'revalidate', 'details']);
    }

    /**
     * @param list<string> $tokens
     * @param list<string> $valueOptions
     * @param list<string> $flagOptions
     */
    private function validateTokens(array $tokens, array $valueOptions, array $flagOptions = []): void
    {
        $count = count($tokens);
        for ($index = 0; $index < $count; ++$index) {
            $token = $tokens[$index];
            if (!str_starts_with($token, '--')) {
                throw new InvalidArgumentException('Unknown argument: ' . $token);
            }

            $name = strtok(substr($token, 2), '=');
            if (!is_string($name) || (!in_array($name, $valueOptions, true) && !in_array($name, $flagOptions, true))) {
                throw new InvalidArgumentException('Unknown option: --' . (is_string($name) ? $name : ''));
            }

            if (in_array($name, ['visual', 'details'], true) && $token !== '--' . $name) {
                throw new InvalidArgumentException('--' . $name . ' takes no value.');
            }
            if (in_array($name, $flagOptions, true)) {
                continue;
            }

            if (str_contains($token, '=')) {
                if ($name !== 'learning-reason' && substr($token, strlen('--' . $name . '=')) === '') {
                    throw new InvalidArgumentException('--' . $name . ' requires a non-empty value.');
                }
                continue;
            }

            $value = $tokens[$index + 1] ?? null;
            if (!is_string($value) || str_starts_with($value, '--')) {
                throw new InvalidArgumentException('--' . $name . ' requires a value.');
            }
            ++$index;
        }
    }

    /** @param list<string> $args */
    private function quick(array $args): int
    {
        if ($this->helpRequested($args)) {
            echo <<<'HELP'
                Usage: agent-loop quick "<goal>" --file=<path> [--file=<path2>] [--verify="<command>"]

                For one small fix that the developer asked for in this conversation. Nobody approves or reviews it.
                Only if all this holds, else use agent-loop workflow plan:
                  - at most 2 existing files and the CHANGELOG (added for you), 60 lines added plus removed
                  - nothing left to decide
                  - no change, even if requested, to a public interface (names, parameters, types), dependency,
                    persisted data or what a safeguard enforces
                  - the fix keeps security, compatibility requirements and unrelated results, exceptions and side effects

                1. Run quick as soon as you know the file, before you read the code. It prints project rules and, for
                   Class::method in the goal, its place and tests. You need no skill.
                2. Read the code. If a point above does not hold or is unclear, do not edit:
                   use agent-loop workflow plan <task-id> --supersede.
                3. Edit, then run agent-loop finish <task-id>.

                  --verify   Tests for finish. PHP default: php -l.
                  --details  Full context.
                Also: [task-id] before goal, --format text|json, --max-lines N, --max-bytes N, --recorded-by=<name>,
                --actor=<name> (leave it out: nobody approved).

                HELP;

            return 0;
        }

        $tokens = $args;
        $positional = $this->extractPositionalTokens($tokens);
        $taskIdString = null;
        $goal = null;
        if (count($positional) >= 2) {
            $taskIdString = $positional[0];
            $goal = $positional[1];
        } elseif (count($positional) === 1) {
            $goal = $positional[0];
            $taskIdString = 'QUICK-' . gmdate('Ymd-His') . '-' . bin2hex(random_bytes(2));
        } else {
            throw new InvalidArgumentException('agent-loop quick requires a goal description.');
        }

        $files = [];
        $rawFiles = OptionTokens::values($tokens, 'file');
        foreach ($rawFiles as $rawFile) {
            foreach (explode(',', $rawFile) as $f) {
                $f = trim($f);
                if ($f !== '') {
                    $files[] = $f;
                }
            }
        }
        $files = array_values(array_unique($files));
        if ($files === []) {
            throw new InvalidArgumentException('agent-loop quick requires at least one --file=<path>.');
        }
        // An entry in the changelog belongs to the fix; without room for it, fixes went out without one.
        $changelogs = array_values(array_filter($files, self::isChangelog(...)));
        if (count($files) - min(1, count($changelogs)) > 2) {
            throw new InvalidArgumentException('agent-loop quick allows at most 2 files and one CHANGELOG. For larger changes, use the standard workflow.');
        }

        $resolvedFiles = [];
        foreach ($files as $file) {
            $clean = ltrim($file, '/');
            $abs = PathResolver::join($this->rootPath, $clean);
            if (!is_file($abs)) {
                throw new InvalidArgumentException('Target file does not exist: ' . $clean);
            }
            $resolvedFiles[] = PathResolver::relativeTo($this->rootPath, $abs);
        }
        $changelog = $changelogs === [] ? $this->projectChangelog() : ['file' => null, 'left_out' => null];
        if ($changelog['file'] !== null) {
            $resolvedFiles[] = $changelog['file'];
        }

        $taskId = new WorkflowTaskId($taskIdString);
        $format = $this->format($tokens);
        $maxLines = $this->positiveOption($tokens, 'max-lines', WorkflowContextCommand::DEFAULT_MAX_LINES);
        $maxBytes = $this->positiveOption($tokens, 'max-bytes', WorkflowContextCommand::DEFAULT_MAX_BYTES);
        // The same floor as enter, checked before any Contract is created or approved.
        if ($maxLines < 12 || $maxBytes < 512) {
            throw new InvalidArgumentException('Context budgets require at least --max-lines=12 and --max-bytes=512.');
        }
        $details = JsonAnswer::detailed($args);
        $actor = OptionTokens::value($tokens, 'actor') ?? OptionTokens::value($tokens, 'by') ?? TaskContract::FAST_PATH_APPROVER;
        $recordedBy = WorkflowActorAttribution::recorder(OptionTokens::value($tokens, 'recorded-by'));

        $validations = OptionTokens::values($tokens, 'verify');
        if ($validations === []) {
            $validations = $this->defaultQuickValidations($resolvedFiles);
        }

        $contractStore = new TaskContractStore($this->rootPath);
        if ($contractStore->find($taskId->value) !== null) {
            // quick approves the Contract before it builds the context, so a context that did not fit leaves the task
            // approved and prepared: continue it with enter rather than running quick again.
            throw new InvalidArgumentException('Task ' . $taskId->value . ' already has a Contract. Continue it with `agent-loop enter ' . $taskId->value . '` (with a larger --max-bytes if its context did not fit); quick only starts a new task.');
        }

        // Checked before the Contract exists, so a refusal leaves nothing behind to block a retry.
        if ((new ContractApprovalPolicy($this->rootPath))->coversProjectConfig($resolvedFiles)) {
            throw new InvalidArgumentException(ContractApprovalPolicy::fastPathRefusal($taskId->value));
        }
        foreach (OptionTokens::values($tokens, 'verify') as $command) {
            // Nobody reviews this command, and the Contract keeps it.
            if (ContractValidationGuidance::hasPipeInsideAWord($command)) {
                throw new InvalidArgumentException(sprintf(
                    "The shell reads the unquoted | in --verify as a pipe, and only the last command of a pipe decides the result: %s\n"
                    . "Quote a pattern: --verify=\"phpunit --filter 'A|B'\". Write a pipe that you mean with spaces: a | b.\n"
                    . 'quick created no Contract. Correct --verify, then run the same command again.',
                    $format === 'json' ? $command : rtrim(self::terminalLines([$command])),
                ));
            }
        }
        $this->assertTaskBoardHolds($taskId->value);
        $unlisted = TaskValidity::unlistedCardCode($this->rootPath, $taskId->value);
        if ($unlisted !== null) {
            throw new InvalidArgumentException(sprintf(
                'agent-loop quick refused (%s): %s is a card id of a configured board, but that card is %s. quick creates '
                . 'no Contract or Run for it. Restore or create the card through agent-kanban first, or use a task id that '
                . 'is no card id.',
                $unlisted,
                $taskId->value,
                $unlisted === TaskValidity::CARD_DROPPED ? 'archived as dropped' : 'neither on the board nor archived',
            ));
        }

        $baseCommit = GitWorkTree::headCommit($this->rootPath);
        if ($baseCommit === null) {
            // finish reads the change from Git: without a commit it refused after the work was done.
            throw new InvalidArgumentException(GitWorkTree::missingCommit($this->rootPath) . ' quick created no Contract; run the same command again afterwards.');
        }
        // quick selects manual; a committed required reviewer, or a review section that cannot be read, forbids
        // that, so refuse here, while a retry still finds no Contract.
        $required = (new InitReviewPolicySettings($this->rootPath))->committedRequiredReviewers($baseCommit);
        if ($required !== null) {
            throw new InvalidArgumentException(sprintf(
                'REVIEW_POLICY_REQUIRED: agent-loop quick runs the manual profile, which has no review stages, and %s requires reviewer %s for every Run. quick created no Contract; use the governed workflow (agent-loop workflow plan %s ...), whose Run includes the required reviews.',
                InitReviewPolicySettings::REQUIRED_REVIEWERS_KEY,
                implode(', ', $required),
                $taskId->value,
            ));
        }
        // Also before the Contract exists, because the Contract would keep the base commit that holds the wrong value.
        (new InitContractSettings($this->rootPath))->committedRemoteAcceptance($baseCommit, $validations);
        // And a file that agent-map cannot read is fixed first.
        try {
            (new WorkflowRunPreparer($this->rootPath))->reconcileDiscoveryForScope($resolvedFiles);
        } catch (Throwable $exception) {
            throw new RuntimeException($exception->getMessage() . "\nquick created no Contract. Fix the cause, then run the same command again.", 0, $exception);
        }
        $contract = $contractStore->create(
            taskId: $taskId->value,
            goal: $goal,
            scope: $resolvedFiles,
            nonGoals: TaskContract::FAST_PATH_NON_GOALS,
            validation: $validations,
            plannedBy: $actor,
            baseCommit: $baseCommit,
            tags: TaskContract::FAST_PATH_TAGS,
            acceptanceCriteria: TaskContract::FAST_PATH_ACCEPTANCE_CRITERIA,
        );
        $contractStore->approve($taskId->value, $actor, $contract->revision, recordedBy: $recordedBy);
        try {
            // Invoking `quick` is the explicit manual-profile choice for this bounded fast path.
            (new ExecutionProfileSelectionStore($this->rootPath))->select(
                $taskId->value,
                ExecutionProfileName::MANUAL,
                $actor,
            );

            $preparationResult = $this->prepareApprovedRun($taskId->value);
            $manifest = (new RunManifestProjector($this->rootPath))->project($taskId->value);
            $policy = (new RunPolicyEvaluator())->evaluateManifest($manifest);
            $contextCommand = new WorkflowContextCommand($this->rootPath);
            // Without --details only what it skipped is shown, so the caller's budget applies to the short context.
            $context = $details
                ? $contextCommand->build($taskId->value, $maxLines, $maxBytes)
                : $contextCommand->build($taskId->value, WorkflowContextCommand::DEFAULT_MAX_LINES, WorkflowContextCommand::DEFAULT_MAX_BYTES);
            $short = (new QuickTaskContext($this->rootPath))->build(
                $contract,
                $contextCommand->notablePolicyLines($taskId->value, $manifest),
                $context['skipped'],
                $this->positiveOption($tokens, 'max-lines', QuickTaskContext::DEFAULT_MAX_LINES),
                $this->positiveOption($tokens, 'max-bytes', QuickTaskContext::DEFAULT_MAX_BYTES),
            );
            $context = [
                'lines' => $details ? [...$short['lines'], '', ...$context['lines']] : $short['lines'],
                'omitted' => $details ? $short['omitted'] + $context['omitted'] : $short['omitted'],
            ] + $context;
        } catch (Throwable $exception) {
            // The task id may be generated, so without it the caller could not find the approved Contract again.
            return $this->refuse('quick', [$taskId->value, ...$args], new RuntimeException(sprintf(
                "%s\nTask %s has an approved Contract. Fix the cause, then continue it with `agent-loop enter %2\$s`; do not run quick for it again.",
                $exception->getMessage(),
                $taskId->value,
            ), 0, $exception), null, null);
        }
        $warnings = [];
        if ($preparationResult->searchWarning !== null) {
            $warnings[] = [
                'code' => 'quick.ranked_search_unavailable',
                'owner' => 'agent-map',
                'message' => $preparationResult->searchWarning,
            ];
        }
        if ($preparationResult->kanbanWarning !== null) {
            $warnings[] = [
                'code' => 'quick.kanban_sync_failed',
                'owner' => 'agent-kanban',
                'message' => $preparationResult->kanbanWarning,
            ];
        }
        if ($preparationResult->unindexedScopeWarning !== null) {
            $warnings[] = [
                'code' => 'quick.scope_not_indexed',
                'owner' => 'agent-map',
                'message' => $preparationResult->unindexedScopeWarning,
            ];
        }
        if ($preparationResult->learningWarning !== null) {
            $warnings[] = [
                'code' => 'quick.learning_not_read',
                'owner' => 'agent-learning',
                'message' => $preparationResult->learningWarning,
            ];
        }
        array_push($warnings, ...$this->withheldNoteWarnings('quick', $taskId->value));
        // quick approves its own Contract, so a gap against the project's declared validation guidance is
        // reported here, where the host still reads it (GH-1208 slice B, #1142 item 7). It changes no command.
        $guidance = (new ContractValidationGuidance($this->rootPath))->evaluate($validations, $baseCommit);
        foreach (ContractValidationGuidance::outputLines($guidance) as $line) {
            $warnings[] = [
                'code' => 'quick.validation_guidance',
                'owner' => 'agent-loop',
                'message' => $line,
            ];
        }
        if ($changelog['left_out'] !== null) {
            $warnings[] = ['code' => 'quick.changelog_left_out', 'owner' => 'agent-loop', 'message' => $changelog['left_out']];
        }
        $earlier = (new ExecutionPlanStore($this->rootPath))->boundWorkspace($taskId->value) === null ? $this->fastPathBaseline()->read($contract)['earlier_lines'] ?? [] : [];
        if ($earlier !== []) {
            $warnings[] = ['code' => 'quick.earlier_lines', 'owner' => 'agent-loop', 'message' => sprintf(
                'Already changed and not committed: %s. These lines count towards the 60 of this fix, so %s. Keep them. If the fix needs more, change nothing yet: ask the developer to commit them, then start a new quick task.',
                implode(', ', array_map(static fn (string $file, int $lines): string => sprintf('%s (%d lines)', $file, $lines), array_keys($earlier), $earlier)),
                array_sum($earlier) > 60 ? 'finish will refuse it' : sprintf('%d are left', 60 - array_sum($earlier)),
            )];
        }
        array_push($warnings, ...$this->hostSetupDriftWarnings('quick'));

        // Host work only when the change may be made; otherwise the owners' route stands.
        $nextAction = $policy->mutationAllowed
            ? 'Apply surgical edit within declared scope and run agent-loop finish ' . $taskId->value
            : $policy->nextAction;
        $payload = [
            'schema_version' => '1.0',
            'command' => 'quick',
            'task_id' => $taskId->value,
            'goal' => $goal,
            'scope' => $resolvedFiles,
            'validation' => $validations,
            'mutation_ready' => $policy->mutationAllowed,
            'next_action' => $nextAction,
            'next_action_kind' => $policy->mutationAllowed ? RunPolicyEvaluation::KIND_HOST_WORK : $policy->nextActionKind,
            'next_action_invocation' => $policy->mutationAllowed ? null : $policy->nextActionInvocation?->toArray(),
            'warnings' => $warnings,
            'manifest' => $manifest->toArray(),
            'context' => $context,
        ];

        if ($format === 'json') {
            echo json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
        } else {
            // The labels follow the resolved language, as for enter and finish; values and the Context block stay English.
            $catalog = WorkflowPresentationLanguage::resolve($this->rootPath)->catalog();
            echo 'agent-loop quick ' . $taskId->value . "\n";
            echo self::terminalLines([
                $catalog->text('Goal: ') . $goal,
                $catalog->text('Scope: ') . implode(', ', $resolvedFiles),
                $catalog->text('Validation: ') . implode('; ', $validations),
            ]);
            echo $catalog->text('Mutation: ') . ($policy->mutationAllowed ? 'ready' : 'not_ready') . "\n";
            echo ($policy->mutationAllowed ? $catalog->text('Next (your change): ') : $catalog->text('Next: ')) . $nextAction . "\n";
            foreach ($warnings as $warning) {
                echo '[WARN] ' . $warning['message'] . "\n";
            }
            echo "\nContext:\n";
            echo self::terminalLines($context['lines']);
        }

        return $policy->mutationAllowed ? 0 : 1;
    }

    /**
     * The changelog of the project, which `quick` puts into the scope unasked, or why it does not. Agents write the entry
     * after the fix, when the scope is fixed: finish refused it and they took it out again.
     *
     * @return array{file: string|null, left_out: string|null}
     */
    private function projectChangelog(): array
    {
        $files = array_values(array_filter(
            scandir($this->rootPath) ?: [],
            fn (string $name): bool => self::isChangelog($name) && is_file(PathResolver::join($this->rootPath, $name)),
        ));
        $file = $files[0] ?? null;
        $head = GitWorkTree::headCommit($this->rootPath);
        if ($file === null || $head === null) {
            return ['file' => null, 'left_out' => null];
        }
        $reason = match (true) {
            count($files) > 1 => 'there is more than one',
            is_link(PathResolver::join($this->rootPath, $file)) => 'it is a link to another file',
            !GitWorkTree::tracksPathAt($this->rootPath, $head, './' . $file) => 'it is not committed yet',
            default => null,
        };

        return $reason === null
            ? ['file' => $file, 'left_out' => null]
            : ['file' => null, 'left_out' => sprintf('quick did not add %s to the scope: %s. If this fix gets an entry there, run quick again with a --file for that file before you edit.', implode(' and ', $files), $reason)];
    }

    private function hasConflictMarker(string $file): bool
    {
        return preg_match('/^(?:<{7}|>{7})(?: |\r?$)/m', (string) file_get_contents(PathResolver::join($this->rootPath, $file))) === 1;
    }

    /** By its extension: a script named `changelog` is code. */
    private static function isChangelog(string $file): bool
    {
        return preg_match('/^changelog\.(md|markdown|rst|txt)$/i', basename($file)) === 1;
    }

    /**
     * The validation `quick` uses when no `--verify` is given (#1142 item 14).
     *
     * - A PHP file gets `php -l`.
     * - Other files get the project's declared `contract.validation.checks`, as committed at HEAD.
     * - Without declared checks, they get a check of their own: a JSON parse for `.json` (a deleted file
     *   passes), `git diff --check` against the base commit for a file that commit tracks, with git's
     *   whitespace rules switched off so it fails only on left-over conflict markers, and for a changelog or
     *   a file it does not track a scan for an opening or closing conflict marker line.
     *
     * Before this, every non-PHP file got `git status --porcelain`, which proves nothing about the change.
     *
     * A changelog beside PHP files gets only the check for conflict markers: its entry is no reason to run the
     * project's declared checks for a fix that would run without them.
     *
     * @param list<string> $files
     * @return list<string>
     */
    private function defaultQuickValidations(array $files): array
    {
        $validations = [];
        $other = [];
        foreach ($files as $file) {
            if (str_ends_with($file, '.php')) {
                $validations[] = 'php -l ' . escapeshellarg($file);
            } else {
                $other[] = $file;
            }
        }
        if ($other === []) {
            return $validations;
        }

        $baseCommit = GitWorkTree::headCommit($this->rootPath);
        $settings = new InitContractSettings($this->rootPath);
        // A check the project leaves to external CI is no default Loop check.
        $declared = array_diff($settings->committedValidation($baseCommit)['checks'], array_column($settings->committedExternalChecks($baseCommit)['checks'], 'command'));
        $onlyChangelogBesidePhp = $validations !== [] && array_filter($other, self::isChangelog(...)) === $other;
        if ($declared !== [] && !$onlyChangelogBesidePhp) {
            return array_values(array_unique([...$validations, ...$declared]));
        }
        if ($baseCommit === null) {
            // Without a commit to compare with, nothing better than the old default can be stated.
            return [...$validations, 'git status --porcelain'];
        }
        foreach ($other as $file) {
            if (str_ends_with(strtolower($file), '.json')) {
                // A file deleted by the change has nothing left to parse; that deletion is a valid change.
                $validations[] = 'php -r ' . escapeshellarg('if (is_file($argv[1])) { json_decode((string) file_get_contents($argv[1]), flags: JSON_THROW_ON_ERROR); }') . ' -- ' . escapeshellarg($file);
            } elseif ((!self::isChangelog($file) || $this->hasConflictMarker($file)) && GitWorkTree::tracksPathAt($this->rootPath, $baseCommit, './' . $file)) {
                // `./` resolves the path from the project root, which can be a repository subdirectory.
                // Whitespace rules are switched off: a Markdown hard line break or a CRLF file is a valid change.
                $validations[] = 'git -c core.whitespace=-trailing-space,-space-before-tab,cr-at-eol diff --check ' . escapeshellarg($baseCommit) . ' -- ' . escapeshellarg($file);
            } else {
                // git diff never sees a file the base commit does not track, so scan it for an opening or closing
                // conflict marker. `=======` alone is left out: it is also a Markdown heading underline, which is common
                // in a changelog (`v1.10.0`) and which `git diff --check` refuses. A changelog that already quotes a
                // marker gets that check nevertheless, because it looks at new lines only.
                $validations[] = 'php -r ' . escapeshellarg('exit(is_file($argv[1]) && preg_match(\'/^(<{7}|>{7})( |\\r?$)/m\', (string) file_get_contents($argv[1])) === 1 ? 1 : 0);') . ' -- ' . escapeshellarg($file);
            }
        }

        return $validations;
    }

    /**
     * @param list<string> $tokens
     * @return list<string>
     */
    private function extractPositionalTokens(array $tokens): array
    {
        $positional = [];
        $count = count($tokens);
        $valuedOptions = ['file', 'verify', 'actor', 'by', 'recorded-by', 'format', 'max-lines', 'max-bytes'];
        for ($i = 0; $i < $count; ++$i) {
            $token = $tokens[$i];
            if (str_starts_with($token, '--')) {
                $name = substr($token, 2);
                $eqPos = strpos($name, '=');
                if ($eqPos !== false) {
                    continue;
                }
                if (in_array($name, $valuedOptions, true)) {
                    $next = $tokens[$i + 1] ?? null;
                    if (is_string($next) && !str_starts_with($next, '--')) {
                        ++$i;
                    }
                }
                continue;
            }
            $positional[] = $token;
        }

        return $positional;
    }
}
