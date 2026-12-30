<?php

declare(strict_types=1);

namespace voku\AgentLoop\Workflow;

use InvalidArgumentException;
use JsonException;
use Throwable;
use voku\AgentKanban\ExternalIssue\ExternalIssueProvider;
use voku\AgentLoop\Cli\OptionTokens;
use voku\AgentLoop\Init\InitConfigLoader;
use voku\AgentLoop\Init\ProjectMigration;
use voku\AgentLoop\Init\ProjectMigrationPlan;
use voku\AgentLoop\PathResolver;
use voku\AgentLoop\Presentation\MessageCatalog;
use voku\AgentLoop\ProjectLayout;
use voku\AgentLoop\Run\RunCommandInvocation;
use voku\AgentLoop\Run\RunManifestProjector;
use voku\AgentLoop\Run\RunPolicyEvaluation;

/**
 * CLI-facing presentation layer around HostFrontDoorCommand.
 *
 * Lifecycle authority stays in HostFrontDoorCommand and its owners. This layer
 * enriches JSON with exact human decision subjects and selects the configured
 * human-facing decision view while keeping both outside lifecycle legality.
 */
final readonly class HostFrontDoorApplication
{
    private HostFrontDoorCommand $command;

    private HostFinishFindingIdAdapter $findingIdAdapter;

    private HostLearningNoteFollowUpProjector $learningNoteFollowUps;

    private ControlPlanePresentationProjector $controlPlane;

    /**
     * @param ExternalIssueProvider|null $externalIssueProvider an embedding host's tracker adapter; with it, enter
     *        and finish also ask it, once per command, whether the task's issue is still active remotely (#1478).
     *        Loop never configures one itself, so the CLI makes no network call. agent-kanban matches a card without
     *        an explicit External issue reference by its card id, so such a card whose id the provider does not
     *        report active for $externalIssueQuery (a local-only card, or one outside the query) blocks the task as
     *        no longer active remotely; a provider failure blocks too (fail closed).
     */
    public function __construct(
        private string $rootPath,
        ?ExternalIssueProvider $externalIssueProvider = null,
        string $externalIssueQuery = '',
    ) {
        $this->command = new HostFrontDoorCommand($rootPath, externalIssueProvider: $externalIssueProvider, externalIssueQuery: $externalIssueQuery);
        $this->findingIdAdapter = new HostFinishFindingIdAdapter($rootPath, $externalIssueProvider, $externalIssueQuery);
        $this->learningNoteFollowUps = new HostLearningNoteFollowUpProjector($rootPath);
        $this->controlPlane = new ControlPlanePresentationProjector($rootPath);
    }

    /** @param list<string> $args */
    public function run(string $command, array $args): int
    {
        // Saved files of an earlier version are never half read: starting or finishing work stops until they are migrated.
        $asksForHelp = $args === ['help'] || array_intersect(['--help', '-h'], $args) !== [];
        $pending = $asksForHelp || !in_array($command, ['enter', 'finish', 'quick'], true) ? null : ProjectMigration::pending($this->rootPath);
        if ($pending !== null) {
            return $this->refuseUntilMigrated($command, $args, $pending);
        }

        if ($command !== 'finish') {
            return $this->respond($command, $args);
        }

        // #1487: finish --workspace binds the reviewed worktree; the presentation built below after finish
        // returns (review page, decision card) observes it as well.
        return ObservedWorkspace::retaining($this->rootPath, fn (): int => $this->respond($command, $args));
    }

    /** @param list<string> $args */
    private function refuseUntilMigrated(string $command, array $args, ProjectMigrationPlan $pending): int
    {
        if (!OptionTokens::wantsJson($args)) {
            fwrite(STDERR, '[FAIL] ' . $command . ': ' . InitConfigLoader::oneLine($pending->summary()) . "\n"
                . 'Next: ' . ProjectMigration::COMMAND . " (--check lists every change)\n");

            return 1;
        }

        $automatic = $pending->conflicts === [];
        $error = ['code' => $command . '.migration_required', 'owner' => 'agent-loop', 'message' => $pending->summary()];
        echo JsonAnswer::encode([
            'schema_version' => '1.0',
            'command' => $command,
            'task_id' => $command === 'quick' ? null : $this->taskIdFromArgs($args),
            'status' => 'error',
            'mutation_status' => 'refused',
            'error' => $error,
            'blockers' => [$error],
            'next_action' => $automatic ? ProjectMigration::COMMAND : $pending->summary(),
            'next_action_kind' => $automatic ? RunPolicyEvaluation::KIND_COMMAND : RunPolicyEvaluation::KIND_HOST_WORK,
            'next_action_invocation' => $automatic ? (new RunCommandInvocation('agent-loop', ['setup', 'migrate']))->toArray() : null,
        ], $args);

        return 1;
    }

    /** @param list<string> $args */
    private function respond(string $command, array $args): int
    {
        if (!OptionTokens::wantsJson($args)) {
            if (!in_array($command, ['enter', 'finish'], true)) {
                return $this->runFrontDoor($command, $args);
            }

            $taskId = $this->taskIdFromArgs($args);
            $config = (new InitConfigLoader($this->rootPath))->load((new ProjectLayout($this->rootPath))->configPath());
            $presentationMode = $config['interaction']['decision_presentation'];
            $htmlPresentation = null;
            try {
                $htmlDecisionAvailable = $taskId !== null
                    && $command === 'enter'
                    && $presentationMode === 'html'
                    && $this->htmlContractApprovalAvailable($taskId);
                if ($taskId !== null) {
                    $htmlPresentation = $this->controlPlane->project($taskId);
                }
            } catch (Throwable $exception) {
                // An unreadable Session blocks these presentation probes as well; the front door itself
                // then fails on it and names its repair, so the probes report no HTML presentation.
                if (UnreadableSessionRecovery::fromThrowable($exception, []) === null) {
                    throw $exception;
                }
                $htmlDecisionAvailable = false;
                $htmlPresentation = null;
            }
            $htmlReady = ($htmlPresentation['status'] ?? null) === 'ready'
                && is_string($htmlPresentation['url'] ?? null);
            // The CLI renders the decision in the developer's resolved language; agent-ui reports its own.
            $catalog = WorkflowPresentationLanguage::resolve($this->rootPath)->catalog();
            $htmlLanguage = $htmlPresentation['language'] ?? MessageCatalog::SOURCE_LANGUAGE;
            $htmlLanguageMatches = $htmlLanguage === $catalog->language;
            // --details asks for the full card in the CLI, whatever view agent-ui offers.
            $showDecisionPresentation = !($htmlDecisionAvailable && $htmlReady && $htmlLanguageMatches)
                || in_array('--details', $args, true);
            $exitCode = $this->runFrontDoor($command, $args, $showDecisionPresentation);
            if ($htmlDecisionAvailable) {
                $this->printHtmlDecisionPresentation($htmlPresentation, $catalog, $htmlLanguage);
            } else {
                $this->printControlPlanePresentation($htmlPresentation, $catalog);
            }

            return $exitCode;
        }

        $level = ob_get_level();
        ob_start();
        try {
            $exitCode = $this->runFrontDoor($command, $args);
            $stdout = (string) ob_get_contents();
        } finally {
            while (ob_get_level() > $level) {
                ob_end_clean();
            }
        }

        try {
            $payload = json_decode($stdout, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            echo $stdout;

            return $exitCode;
        }
        if (!is_array($payload)) {
            echo $stdout;

            return $exitCode;
        }
        if (!in_array($command, ['enter', 'finish', 'quick'], true)) {
            // `pipeline` and `repair` already say only what their one step needs.
            $args[] = JsonAnswer::DETAILS;
        }

        $taskId = $payload['task_id'] ?? null;
        $nextAction = $payload['next_action'] ?? null;
        $nextActionKind = $payload['next_action_kind'] ?? null;
        $blockers = $this->blockers($payload['blockers'] ?? null);

        // A Finding-ID refusal without a manifest already explains why projection failed (#1603).
        // Do not read the broken owner state again to decorate it. A routed refusal with a manifest
        // still needs its human-decision card.
        if (
            ($payload['status'] ?? null) === 'error'
            || ($command === 'finish'
                && $exitCode === 1
                && ($payload['mutation_status'] ?? null) === 'refused'
                && !isset($payload['manifest']))
        ) {
            echo JsonAnswer::encode($payload, $args);

            return $exitCode;
        }
        if ($command === 'finish') {
            $finishFailure = $this->finishFailure($blockers);
            if ($finishFailure !== null) {
                $payload['mutation_status'] = 'refused';
                $payload['error'] = $finishFailure;
            } elseif (!isset($payload['mutation_status'])) {
                $payload['mutation_status'] = 'accepted';
            }

            if (($payload['complete'] ?? false) === true && is_string($taskId)) {
                try {
                    $payload['optional_follow_ups'] = $this->learningNoteFollowUps->project($taskId);
                } catch (Throwable $exception) {
                    $payload['optional_follow_ups'] = [];
                    $payload['follow_up_warnings'] = [[
                        'code' => 'learning_note.follow_up_projection_failed',
                        'owner' => 'agent-learning',
                        'message' => $exception->getMessage(),
                    ]];
                }
            }
        }

        if (is_string($taskId) && $this->materializeReviewPresentationWhenRequired($taskId)) {
            $review = (new WorkflowReviewReportReader($this->rootPath))->detail($taskId);
            $html = new WorkflowHumanReviewCommand($this->rootPath);
            $payload['review_presentation'] = [
                'schema_version' => '1.0',
                'kind' => 'html',
                'path' => PathResolver::relativeTo($this->rootPath, $html->path($taskId)),
                'exists' => is_file($html->path($taskId)),
                'review_sha256' => $review->sha256,
                'report_status' => $review->reportStatus,
                'contract_revision' => $review->contractRevision,
                'implementation_snapshot' => $review->implementationSnapshot,
                'findings' => array_map(static fn ($finding): array => $finding->toArray(), $review->findings),
            ];
            // What the reviewers recorded is Run history outside review_sha256; `lines` is the block to relay.
            try {
                $invocation = $payload['next_action_invocation'] ?? null;
                $arguments = is_array($invocation) && is_array($invocation['arguments'] ?? null) ? array_values(array_filter($invocation['arguments'], is_string(...))) : null;
                $payload['review_presentation']['summary'] = (new ReviewResultSummary($this->rootPath))->forFinish(
                    $taskId,
                    ReviewResultSummary::routed(is_string($nextActionKind) ? $nextActionKind : '', $arguments),
                );
            } catch (Throwable $exception) {
                // Presentation never costs the payload of a finish that already ran; the failure is named, not
                // shown as a review without reviewer results.
                $payload['review_presentation']['summary'] = null;
                $payload['review_presentation']['summary_error'] = $exception->getMessage();
            }
        }
        if (
            is_string($taskId)
            && is_string($nextAction)
            && $nextActionKind === RunPolicyEvaluation::KIND_DECISION_REQUIRED
        ) {
            $decision = (new WorkflowHumanDecisionProjector($this->rootPath))->project(
                $taskId,
                $nextAction,
                $nextActionKind,
                $blockers,
            );
            if ($decision !== null) {
                $payload = (new Explanation\HostDecisionVisual($this->rootPath))->project(
                    $taskId,
                    $decision,
                    $command === 'enter' && in_array('--visual', $args, true),
                ) + $payload;
            }
        }

        if (is_string($taskId)) {
            $controlPlane = $this->controlPlane->project($taskId);
            if ($controlPlane !== null) {
                $payload['control_plane_presentation'] = $controlPlane;
                $payload = self::withServedDecisionVisual($payload, $controlPlane);
            }
        }

        echo JsonAnswer::encode($payload, $args);

        return $exitCode;
    }

    /** @param list<string> $args */
    private function runFrontDoor(string $command, array $args, bool $showDecisionPresentation = true): int
    {
        if ($command === 'finish' && $this->findingIdAdapter->supports($args)) {
            // #1487: the adapter records Learning between two finish runs, so a workspace finish refuses is
            // refused here first, before anything is recorded.
            $refused = $this->command->refuseUnobservableFinishWorkspace($args);
            if ($refused !== null) {
                return $refused;
            }

            return $this->findingIdAdapter->run($args);
        }

        return $this->command->run($command, $args, $showDecisionPresentation);
    }

    private function htmlContractApprovalAvailable(string $taskId): bool
    {
        $available = (new WorkflowHumanDecisionService($this->rootPath))->availableActions($taskId);

        // #1479: a task-validity decision stays in front of the approval presentation.
        return $available->allows(WorkflowHumanDecisionProjection::APPROVE_CONTRACT)
            && !TaskValidity::blocks((new RunManifestProjector($this->rootPath))->project($taskId)->disagreements);
    }

    private function materializeReviewPresentationWhenRequired(string $taskId): bool
    {
        $available = (new WorkflowHumanDecisionService($this->rootPath))->availableActions($taskId);
        if (!$available->allows(WorkflowHumanDecisionProjection::ACKNOWLEDGE_REVIEW)) {
            return false;
        }

        $level = ob_get_level();
        ob_start(static fn (string $buffer): string => '');
        try {
            (new WorkflowHumanReviewCommand($this->rootPath))->run([$taskId]);
        } finally {
            while (ob_get_level() > $level) {
                ob_end_clean();
            }
        }

        return true;
    }

    /**
     * Adds the page agent-ui serves for a ready decision view. decision_visual.path is relative to the
     * project root of the process that ran agent-loop, which a developer in another environment (a
     * container, a WSL distribution seen from Windows) may not be able to open. The URL names the same
     * archived document by its digest, so it shows exactly the view the path points at.
     *
     * @param array<string, mixed> $payload
     * @param array<string, mixed> $controlPlane
     * @return array<string, mixed>
     */
    private static function withServedDecisionVisual(array $payload, array $controlPlane): array
    {
        $visual = $payload['decision_visual'] ?? null;
        $taskUrl = $controlPlane['url'] ?? null;
        if (
            !is_array($visual)
            || ($visual['status'] ?? null) !== 'ready'
            || ($visual['reference_status'] ?? null) !== 'archived'
            || !is_string($visual['explanation_digest'] ?? null)
            || ($controlPlane['status'] ?? null) !== 'ready'
            || !is_string($taskUrl)
        ) {
            return $payload;
        }

        $visual['url'] = $taskUrl . '/explanation.html?digest=' . rawurlencode($visual['explanation_digest']);
        $payload['decision_visual'] = $visual;

        return $payload;
    }

    /** @param list<string> $args */
    private function taskIdFromArgs(array $args): ?string
    {
        $candidate = $args[0] ?? null;
        if (!is_string($candidate) || $candidate === '' || str_starts_with($candidate, '-')) {
            return null;
        }

        try {
            return (new WorkflowTaskId($candidate))->value;
        } catch (InvalidArgumentException) {
            // HostFrontDoorCommand already reports the canonical invalid-task refusal.
        }

        return null;
    }

    /**
     * @param array{
     *     status: string,
     *     url: string|null,
     *     detail: string|null,
     *     start_command?: non-empty-list<string>|null,
     *     language?: string|null
     * }|null $presentation
     */
    private function printControlPlanePresentation(?array $presentation, MessageCatalog $catalog): void
    {
        if ($presentation === null) {
            return;
        }

        $status = $presentation['status'];
        $url = $presentation['url'];
        if ($status === 'ready' && is_string($url)) {
            echo "\n" . $catalog->text('Open in agent-ui: ') . $url . "\n";

            return;
        }

        echo "\n" . $catalog->text('agent-ui: ', 'control-plane status') . $status;
        $detail = $presentation['detail'];
        if (is_string($detail) && $detail !== '') {
            echo ' (' . $detail . ')';
        }
        echo "\n";
        if ($status === 'unreachable' && is_array($presentation['start_command'] ?? null)) {
            echo $catalog->text('Start agent-ui manually: ') . implode(' ', array_map(escapeshellarg(...), $presentation['start_command'])) . "\n";
        }
    }

    /**
     * @param array{status: string, url: string|null, detail: string|null, start_command?: non-empty-list<string>|null, language?: string|null}|null $presentation
     */
    private function printHtmlDecisionPresentation(
        ?array $presentation,
        MessageCatalog $catalog,
        string $htmlLanguage,
    ): void {
        if (($presentation['status'] ?? null) === 'ready' && is_string($presentation['url'] ?? null)) {
            if ($htmlLanguage !== $catalog->language) {
                echo "\n" . sprintf(
                    $catalog->text('agent-ui shows this decision in "%s", not in "%s"; the CLI shows the overview.'),
                    $htmlLanguage,
                    $catalog->language,
                ) . "\n";
                echo sprintf($catalog->text('agent-ui view (%s): '), $htmlLanguage)
                    . $presentation['url'] . "\n";

                return;
            }

            echo "\n" . $catalog->text('Decision overview in agent-ui: ')
                . $presentation['url'] . "\n";

            return;
        }

        echo "\n" . $catalog->text('agent-ui is unavailable; the decision is shown in the CLI.') . "\n";
        $this->printControlPlanePresentation($presentation, $catalog);
    }

    /**
     * @param list<array{code: string, owner: string, message: string}> $blockers
     * @return array{code: string, owner: string, message: string}|null
     */
    private function finishFailure(array $blockers): ?array
    {
        foreach ($blockers as $blocker) {
            if (str_starts_with($blocker['code'], 'finish.')) {
                return $blocker;
            }
        }

        return null;
    }

    /**
     * @return list<array{code: string, owner: string, message: string}>
     */
    private function blockers(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }

        $blockers = [];
        foreach ($value as $blocker) {
            if (
                !is_array($blocker)
                || !is_string($blocker['code'] ?? null)
                || !is_string($blocker['owner'] ?? null)
                || !is_string($blocker['message'] ?? null)
            ) {
                continue;
            }
            $blockers[] = [
                'code' => $blocker['code'],
                'owner' => $blocker['owner'],
                'message' => $blocker['message'],
            ];
        }

        return $blockers;
    }
}
