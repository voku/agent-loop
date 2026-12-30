<?php

declare(strict_types=1);

namespace voku\AgentLoop\Workflow;

use DateTimeImmutable;
use InvalidArgumentException;
use Throwable;
use voku\AgentLoop\AgentOutput;
use voku\AgentLoop\Presentation\MessageCatalog;
use voku\AgentLoop\Presentation\TerminalText;
use voku\AgentLoop\Run\CanonicalJson;
use voku\AgentLoop\Run\RunManifest;
use voku\AgentLoop\Run\RunManifestProjector;
use voku\AgentLoop\Run\RunManifestStore;
use voku\AgentLoop\Run\RunPolicyEvaluation;
use voku\AgentLoop\Run\RunPolicyEvaluator;

/** Read-only lifecycle view built from package-owned artifacts. */
final readonly class WorkflowStatusCommand
{
    /**
     * The error object echoes the arguments it refuses, which need not be valid UTF-8: their invalid bytes become
     * U+FFFD instead of an uncaught JsonException (exit 255, #1406).
     */
    private const int ERROR_JSON_FLAGS = JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR;

    public function __construct(private string $rootPath)
    {
    }

    /** @param list<string> $args */
    public function run(array $args): int
    {
        if (in_array('--all', $args, true)) {
            return $this->runAll(array_values(array_filter($args, static fn (string $arg): bool => $arg !== '--all')));
        }

        try {
            $taskId = new WorkflowTaskId($args[0] ?? '');
            $options = $this->parseOptions(array_slice($args, 1));
            // Read-only (#1406): a named human's board archive is projected as pending settlement
            // (board.task_card_archived_by_human, repair `finish`); enter, finish and pipeline writers settle it.
            $manifest = (new RunManifestProjector($this->rootPath))->project($taskId->value);
            $policy = (new RunPolicyEvaluator())->evaluateManifest($manifest);
            $storage = (new RunManifestStore($this->rootPath))->status($manifest);
            $decision = $this->pendingDecision($manifest);

            if ($options['format'] === 'json') {
                $answer = JsonAnswer::project($this->answer($manifest, $policy, $storage, $decision, $options['details']), $args);
                echo $options['details'] ? CanonicalJson::pretty($answer) : CanonicalJson::compact($answer);
            } elseif ($options['format'] === 'toon') {
                echo AgentOutput::toon(JsonAnswer::project($this->answer($manifest, $policy, $storage, $decision, $options['details']), $args));
            } else {
                $this->renderText($manifest, $policy, $storage, $decision);
            }

            if ($options['expect'] !== null && $manifest->state !== $options['expect']) {
                fwrite(
                    \STDERR,
                    sprintf(
                        "[FAIL] workflow status: expected state %s, actual state is %s.\n",
                        $options['expect'],
                        $manifest->state,
                    ),
                );

                return 1;
            }

            if ($options['expect'] !== null) {
                return 0;
            }

            return $manifest->state === 'blocked' ? 2 : 0;
        } catch (Throwable $exception) {
            if (self::wantsJson($args)) {
                $candidate = $args[0] ?? null;
                $taskIdVal = is_string($candidate) && !str_starts_with($candidate, '-') ? $candidate : null;
                echo json_encode([
                    'schema_version' => '1.0',
                    'command' => 'workflow status',
                    'task_id' => $taskIdVal,
                    'status' => 'error',
                    'error' => $exception->getMessage(),
                ], self::ERROR_JSON_FLAGS) . "\n";

                return 1;
            }

            fwrite(\STDERR, '[FAIL] workflow status: ' . $exception->getMessage() . "\n");

            return 1;
        }
    }

    /**
     * @param array<string, mixed> $storage
     * @param array<string, mixed> $decision
     * @return array<string, mixed>
     */
    private function answer(RunManifest $manifest, RunPolicyEvaluation $policy, array $storage, array $decision, bool $details): array
    {
        return [
            'schema_version' => '1.0',
            'command' => 'workflow status',
            'task_id' => $manifest->taskId,
            'policy' => $this->policyArray($policy),
            'manifest' => $manifest->toArray(),
            'storage' => $details ? $storage : array_intersect_key($storage, ['state' => true, 'reason' => true]),
            ...$decision,
            'human_actions' => (new WorkflowHumanActions($this->rootPath))->project($manifest->taskId),
        ];
    }

    /**
     * `workflow status --all`: the read-only coordination view over every task an owner knows of (#1406). It writes
     * nothing and exits 0 whatever the tasks' states; a task that cannot be read is listed as unknown.
     *
     * @param list<string> $args
     */
    private function runAll(array $args): int
    {
        try {
            $options = $this->parseOptions($args);
            if ($options['expect'] !== null) {
                throw new InvalidArgumentException('--expect asserts one task\'s state; it cannot be combined with --all.');
            }
            if ($options['details']) {
                throw new InvalidArgumentException('--details shows one task\'s manifest; it cannot be combined with --all.');
            }
            if ($options['format'] === 'toon') {
                throw new InvalidArgumentException('workflow status --all supports --format text|json.');
            }
            $view = (new WorkflowCoordinationProjector($this->rootPath))->project(new DateTimeImmutable());
            if ($options['format'] === 'json') {
                echo CanonicalJson::pretty($view);
            } else {
                $this->renderCoordination($view);
            }

            return 0;
        } catch (Throwable $exception) {
            if (self::wantsJson($args)) {
                echo json_encode([
                    'schema_version' => '1.0',
                    'command' => 'workflow status',
                    'scope' => 'project',
                    'status' => 'error',
                    'error' => $exception->getMessage(),
                ], self::ERROR_JSON_FLAGS) . "\n";

                return 1;
            }
            fwrite(\STDERR, '[FAIL] workflow status --all: ' . $exception->getMessage() . "\n");

            return 1;
        }
    }

    /**
     * Headings and detail words follow the resolved language; ids, states, codes, owner text, the next action and the
     * line that sends the agent to the full card stay English.
     *
     * @param array<string, mixed> $view
     */
    private function renderCoordination(array $view): void
    {
        $catalog = WorkflowPresentationLanguage::resolve($this->rootPath)->catalog();
        $labels = [
            WorkflowCoordinationProjector::HUMAN_DECISION => $catalog->text('Human decision required'),
            WorkflowCoordinationProjector::RUNNABLE_OR_REPAIRABLE => $catalog->text('Runnable or repairable'),
            WorkflowCoordinationProjector::BLOCKED => $catalog->text('Blocked'),
            WorkflowCoordinationProjector::COMPLETED => $catalog->text('Completed'),
            WorkflowCoordinationProjector::UNKNOWN => $catalog->text('Unknown'),
        ];
        echo sprintf($catalog->text('Workspace coordination (observed %s)'), $this->scalar($view['observed_at'] ?? null)) . "\n";
        echo '  ' . $catalog->text('Host runtime and workspace: unknown. A live claim or open Session is not proof of a running agent.') . "\n";
        $groups = is_array($view['groups'] ?? null) ? $view['groups'] : [];
        foreach ($labels as $group => $label) {
            $entries = is_array($groups[$group] ?? null) ? $groups[$group] : [];
            echo "\n" . sprintf($catalog->text('%s (%d):'), $label, count($entries)) . "\n";
            foreach ($entries as $entry) {
                if (is_array($entry)) {
                    $this->renderCoordinationEntry($entry, $catalog);
                }
            }
        }
        $unreadable = is_array($view['unreadable_sources'] ?? null) ? $view['unreadable_sources'] : [];
        if ($unreadable !== []) {
            echo "\n" . $catalog->text('Unreadable sources:') . "\n";
            foreach ($unreadable as $source) {
                if (is_array($source)) {
                    echo '  - ' . $this->scalar($source['source'] ?? null) . ': ' . $this->scalar($source['error'] ?? null) . "\n";
                }
            }
        }
    }

    /** @param array<mixed> $entry */
    private function renderCoordinationEntry(array $entry, MessageCatalog $catalog): void
    {
        $facts = [];
        if (is_string($entry['run_id'] ?? null) && $entry['run_id'] !== '') {
            $facts[] = sprintf($catalog->text('run %s'), $entry['run_id']);
        }
        if (is_int($entry['contract_revision'] ?? null)) {
            $facts[] = sprintf($catalog->text('revision %d'), $entry['contract_revision']);
        }
        $board = $entry['board'] ?? null;
        if (is_array($board)) {
            $facts[] = sprintf($catalog->text('card %s'), $this->scalar($board['lane'] ?? null));
        }
        echo '  - ' . $this->scalar($entry['task_id'] ?? null) . ($facts === [] ? '' : ' (' . implode(', ', $facts) . ')') . "\n";
        if (is_string($entry['error'] ?? null)) {
            echo '      ' . sprintf($catalog->text('error: %s'), $entry['error']) . "\n";
        }
        if (is_string($entry['next_action'] ?? null)) {
            echo '      ' . sprintf($catalog->text('next [%s]: %s'), $this->scalar($entry['next_action_kind'] ?? null), $entry['next_action']) . "\n";
        }
        foreach (is_array($entry['blockers'] ?? null) ? $entry['blockers'] : [] as $blocker) {
            if (is_array($blocker)) {
                echo '      ' . sprintf($catalog->text('blocker %s [%s]'), $this->scalar($blocker['code'] ?? null), $this->scalar($blocker['owner'] ?? null)) . "\n";
            }
        }
        $decision = $entry['human_decision'] ?? null;
        if (is_array($decision)) {
            // Only the question, with the rows it wraps to: the next brief line that is not indented starts another field.
            foreach ($this->briefLines($decision) as $index => $line) {
                if ($index > 0 && !str_starts_with($line, ' ')) {
                    break;
                }
                echo '      ' . $line . "\n";
            }
            // The choices stay off this summary: they are only valid next to the rest of the brief.
            // The read-only view of one task prints the same brief; its JSON carries it as human_decision.brief.
            echo '      ask from the brief: agent-loop workflow status ' . $this->scalar($entry['task_id'] ?? null) . " (--format=json: human_decision.brief)\n";
        }
        $claim = $entry['claim'] ?? null;
        if (is_array($claim)) {
            echo '      ' . sprintf(
                $catalog->text('claim: %s since %s'),
                json_encode($this->scalar($claim['actor'] ?? null), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                $this->scalar($claim['claimed_at'] ?? null),
            )
                . (is_string($claim['expires_at'] ?? null) ? sprintf($catalog->text(', expires %s'), $claim['expires_at']) : $catalog->text(', no expiry'))
                . (($claim['expired'] ?? false) === true ? $catalog->text(' (expired)') : '') . "\n";
        }
        foreach (is_array($entry['sessions'] ?? null) ? $entry['sessions'] : [] as $session) {
            if (is_array($session)) {
                echo '      ' . sprintf($catalog->text('session %s: %s'), $this->scalar($session['session_id'] ?? null), $this->scalar($session['status'] ?? null))
                    . (is_string($session['claimed_by'] ?? null) ? sprintf($catalog->text(', claimed by %s'), json_encode($session['claimed_by'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)) : '')
                    . sprintf($catalog->text(', updated %s'), $this->scalar($session['updated_at'] ?? null)) . "\n";
            }
        }
    }

    private function scalar(mixed $value): string
    {
        return is_string($value) || is_int($value) ? (string) $value : 'unknown';
    }

    /**
     * The decision a human has to answer next, as `enter`, `finish` and `workflow status --all` project it, brief
     * included; empty when no human decides next. A decision that cannot be read is named instead of guessed, and
     * the status itself still prints.
     *
     * @return array{human_decision?: array<string, mixed>, human_decision_error?: string}
     */
    private function pendingDecision(RunManifest $manifest): array
    {
        try {
            $decision = (new WorkflowHumanDecisionProjector($this->rootPath))->projectManifest($manifest);
        } catch (Throwable $exception) {
            return ['human_decision_error' => $exception->getMessage()];
        }

        return $decision === null ? [] : ['human_decision' => $decision];
    }

    /**
     * The owner's brief of a projected decision, row by row: printed as it is, never rebuilt here.
     *
     * @param array<mixed> $decision
     * @return list<string>
     */
    private function briefLines(array $decision): array
    {
        $brief = $decision['brief'] ?? null;
        $lines = is_array($brief) ? $brief['human']['lines'] ?? $brief['lines'] ?? null : null;

        return is_array($lines) ? array_values(array_filter($lines, is_string(...))) : [];
    }

    /**
     * @param array{state: 'missing'|'current'|'stale', path: string, current_sha256: string, stored_sha256: string|null, reason?: string, reference_drift?: non-empty-list<string>} $storage
     * @param array{human_decision?: array<string, mixed>, human_decision_error?: string} $decision
     */
    private function renderText(RunManifest $manifest, RunPolicyEvaluation $policy, array $storage, array $decision): void
    {
        // Labels and detail words follow the resolved language; states, tokens and the Next action stay English.
        $catalog = WorkflowPresentationLanguage::resolve($this->rootPath)->catalog();
        echo 'Task ' . $manifest->taskId . "\n";
        echo '  ' . $this->pad($catalog->text('Run:'), 19) . ' ' . $this->pad($manifest->runId, 22) . ' ' . $manifest->mode . "\n";
        echo '  ' . $this->pad($catalog->text('Overall:'), 19) . ' ' . $this->pad($policy->state, 22) . ' ' . $catalog->text('lifecycle policy result') . "\n";
        echo '  ' . $this->pad($catalog->text('Manifest:'), 19) . ' ' . $this->pad($storage['state'], 22) . ' ' . $storage['path'] . "\n";
        if (isset($storage['reference_drift'])) {
            echo '  ' . $this->pad('', 19) . ' ' . $catalog->text('moved after close: ') . implode(', ', $storage['reference_drift']) . "\n";
        }

        $pending = $decision['human_decision'] ?? [];
        $brief = $this->briefLines($pending);
        if ($brief !== []) {
            echo "\n" . implode("\n", $brief) . "\n";
        }
        if (isset($decision['human_decision_error'])) {
            echo "\n" . $catalog->text('The pending decision could not be read: ') . $decision['human_decision_error'] . "\n";
        }
        // The brief of a Contract approval states the goal and every acceptance criterion: the section would repeat both.
        if (($pending['type'] ?? null) !== 'contract_approval' || !is_array($pending['card'] ?? null)) {
            $this->renderContractSubject($manifest, $catalog);
        }

        echo "\n" . $catalog->text('Policy:') . "\n";
        echo '  ' . $this->pad($catalog->text('Mutation:'), 19) . ' ' . ($policy->mutationAllowed ? 'allowed' : 'not_allowed') . "\n";
        echo '  ' . $this->pad($catalog->text('Ordinary close:'), 19) . ' ' . ($policy->ordinaryCloseAllowed ? 'allowed' : 'not_allowed') . "\n";
        echo '  ' . $this->pad($catalog->text('Next kind:'), 19) . ' ' . $policy->nextActionKind . "\n";

        if ($policy->blockers !== []) {
            echo '  ' . $catalog->text('Blockers:') . "\n";
            foreach ($policy->blockers as $blocker) {
                echo sprintf(
                    "    - %s [%s]: %s\n",
                    $blocker['code'],
                    $blocker['owner'],
                    $blocker['message'],
                );
            }
        }

        echo "\n" . $catalog->text('Lifecycle:') . "\n";
        foreach ($this->orderedReferences($manifest) as $name => $reference) {
            $state = is_string($reference['state'] ?? null) ? $reference['state'] : 'unknown';
            echo '  ' . $this->pad($this->label($name, $catalog), 19) . ' ' . $this->pad($state, 22) . ' ' . TerminalText::line($this->detail($name, $reference, $catalog)) . "\n";
        }

        if ($manifest->disagreements !== []) {
            echo "\n" . $catalog->text('Disagreements:') . "\n";
            foreach ($manifest->disagreements as $disagreement) {
                echo sprintf(
                    "  - %s [%s]: %s\n",
                    $disagreement['code'],
                    $disagreement['owner'],
                    $disagreement['message'],
                );
            }
        }

        echo "\n" . $catalog->text('Next:') . "\n  " . TerminalText::line($policy->nextAction) . "\n";
        // A closed Run is frozen; changing it again needs the owner-projected amendment (#1237).
        $amendment = $manifest->references['closure']['amendment_action'] ?? null;
        if (is_string($amendment)) {
            echo "\n" . $catalog->text('Amend (closed Run):') . "\n  " . $amendment . "\n";
        }
    }

    /** Pads by characters, not bytes, so a translated label with umlauts keeps the columns aligned. */
    private function pad(string $text, int $width): string
    {
        return $text . str_repeat(' ', max(0, $width - mb_strlen($text, 'UTF-8')));
    }

    /**
     * @return array{
     *     state: string,
     *     mutation_allowed: bool,
     *     ordinary_close_allowed: bool,
     *     blockers: list<array{code: string, owner: string, message: string}>,
     *     next_action: string,
     *     next_action_kind: string,
     *     next_action_invocation: array{executable: non-empty-string, arguments: list<string>, template: bool}|null
     * }
     */
    private function policyArray(RunPolicyEvaluation $policy): array
    {
        return [
            'state' => $policy->state,
            'mutation_allowed' => $policy->mutationAllowed,
            'ordinary_close_allowed' => $policy->ordinaryCloseAllowed,
            'blockers' => $policy->blockers,
            'next_action' => $policy->nextAction,
            'next_action_kind' => $policy->nextActionKind,
            'next_action_invocation' => $policy->nextActionInvocation?->toArray(),
        ];
    }

    /** @return array<string, array<string, mixed>> */
    private function orderedReferences(RunManifest $manifest): array
    {
        $ordered = [];
        foreach ([
            'board',
            'session',
            'contract',
            'approval',
            'interview',
            'map',
            'search_index',
            'recall',
            'execution_contract',
            'edit',
            'verification',
            'review',
            'learning',
            'outcome_lineage',
            'retirement',
        ] as $name) {
            if (isset($manifest->references[$name])) {
                $ordered[$name] = $manifest->references[$name];
            }
        }

        return $ordered;
    }

    /** Each row label is a literal, so the catalog guard sees every one. */
    private function label(string $name, MessageCatalog $catalog): string
    {
        return match ($name) {
            'board' => $catalog->text('Board:'),
            'session' => $catalog->text('Session:'),
            'contract' => $catalog->text('Contract:'),
            'approval' => $catalog->text('Approval:'),
            'interview' => $catalog->text('Interview:'),
            'map' => $catalog->text('Map:'),
            'search_index' => $catalog->text('Search index:'),
            'recall' => $catalog->text('Recall:'),
            'execution_contract' => $catalog->text('Execution contract:'),
            'edit' => $catalog->text('Edit:'),
            'verification' => $catalog->text('Verification:'),
            'review' => $catalog->text('Review:'),
            'learning' => $catalog->text('Learning:'),
            'outcome_lineage' => $catalog->text('Outcome lineage:'),
            'retirement' => $catalog->text('Retirement:'),
            default => ucfirst($name) . ':',
        };
    }

    /** @param array<string, mixed> $reference */
    private function detail(string $name, array $reference, MessageCatalog $catalog): string
    {
        return match ($name) {
            'board' => $this->boardDetail($reference, $catalog),
            'session' => $this->value($reference, 'session_id', 'agent-session'),
            'contract' => $this->revisionDetail($reference, $catalog),
            'approval' => $this->approvalDetail($reference, $catalog),
            'interview' => $this->interviewDetail($reference),
            'recall' => $this->value($reference, 'compilation_id', $this->pathOrOwner($reference, $catalog)),
            'execution_contract' => $this->executionContractDetail($reference, $catalog),
            'learning' => $this->learningDetail($reference, $catalog),
            'retirement' => $this->retirementDetail($reference, $catalog),
            default => $this->pathOrOwner($reference, $catalog),
        };
    }

    /** @param array<string, mixed> $reference */
    private function interviewDetail(array $reference): string
    {
        $open = is_array($reference['open_question_ids'] ?? null) ? count($reference['open_question_ids']) : 0;
        $forAgent = is_array($reference['open_developer_question_ids'] ?? null) ? count($reference['open_developer_question_ids']) : 0;
        $total = is_array($reference['questions'] ?? null) ? count($reference['questions']) : 0;

        return sprintf(
            '%d question(s), %d open for the developer, %d open for the agent; policy %s',
            $total,
            $open,
            $forAgent,
            is_string($reference['policy'] ?? null) ? $reference['policy'] : 'unknown',
        );
    }

    /** @param array<string, mixed> $reference */
    private function retirementDetail(array $reference, MessageCatalog $catalog): string
    {
        $status = is_string($reference['status'] ?? null) ? $reference['status'] : 'unknown';
        $actor = is_string($reference['retired_by'] ?? null) ? $reference['retired_by'] : 'unknown';
        $reason = is_string($reference['reason'] ?? null) ? $reference['reason'] : 'unknown';

        return sprintf(
            $catalog->text('%s by %s; reason: %s'),
            $status,
            json_encode($actor, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            json_encode($reason, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
        );
    }

    /** @param array<string, mixed> $reference */
    private function executionContractDetail(array $reference, MessageCatalog $catalog): string
    {
        $promptIds = $reference['prompt_ids'] ?? null;
        if (is_array($promptIds)) {
            $ids = array_values(array_filter($promptIds, 'is_string'));
            if ($ids !== []) {
                return 'L2: ' . implode(', ', $ids) . $this->sourceSuffix($reference);
            }
        }

        return $this->pathOrOwner($reference, $catalog);
    }

    /**
     * The decision subject, shown wherever the manifest carries it.
     *
     * `Next:` can ask for an approval, so the goal and the acceptance criteria being
     * approved belong in the same view rather than one command away. The projector
     * already carries both; only this renderer used to drop them.
     */
    private function renderContractSubject(RunManifest $manifest, MessageCatalog $catalog): void
    {
        $contract = $manifest->references['contract'] ?? null;
        if (!is_array($contract)) {
            return;
        }

        $goal = $contract['goal'] ?? null;
        if (!is_string($goal) || trim($goal) === '') {
            return;
        }

        echo "\n" . $catalog->text('Contract:') . "\n";
        $changeRequest = TaskContract::changeRequest($contract);
        if ($changeRequest !== null) {
            echo implode("\n", WorkflowTextRows::wrap('  ' . (new WorkflowContextCard($catalog))->changeRequest($manifest->taskId, $changeRequest))) . "\n";
        }
        echo '  ' . $catalog->text('Goal:') . "\n";
        foreach ($this->wrap(trim($goal)) as $line) {
            echo '    ' . $line . "\n";
        }

        $criteria = $contract['acceptance_criteria'] ?? null;
        if (!is_array($criteria)) {
            return;
        }

        $criteria = array_values(array_filter(
            array_map(static fn (mixed $one): string => is_string($one) ? trim($one) : '', $criteria),
            static fn (string $one): bool => $one !== '',
        ));
        if ($criteria === []) {
            return;
        }

        echo '  ' . $catalog->text('Acceptance criteria:') . "\n";
        foreach ($criteria as $one) {
            $lines = $this->wrap($one, 74);
            echo '    - ' . array_shift($lines) . "\n";
            foreach ($lines as $line) {
                echo '      ' . $line . "\n";
            }
        }
    }

    /** @return non-empty-list<string> */
    private function wrap(string $text, int $width = 76): array
    {
        return explode("\n", wordwrap(TerminalText::sanitize($text), $width, "\n", true));
    }

    /** @param array<string, mixed> $reference */
    private function revisionDetail(array $reference, MessageCatalog $catalog): string
    {
        $revision = $reference['revision'] ?? $reference['contract_revision'] ?? null;
        if (!is_int($revision) && !is_string($revision)) {
            return $this->pathOrOwner($reference, $catalog);
        }

        return sprintf($catalog->text('revision %s'), $revision) . $this->sourceSuffix($reference);
    }

    /** @param array<string, mixed> $reference */
    private function approvalDetail(array $reference, MessageCatalog $catalog): string
    {
        $actor = $reference['approved_by'] ?? null;
        $revision = $reference['contract_revision'] ?? null;
        if (!is_string($actor) || (!is_int($revision) && !is_string($revision))) {
            return $this->pathOrOwner($reference, $catalog);
        }

        $recordedBy = $reference['recorded_by'] ?? null;
        $recorder = is_string($recordedBy)
            // Attribution only: nothing authenticated the decision-maker or the recorder.
            // Encoded like retirementDetail(), so a control character cannot fake a status row.
            ? sprintf($catalog->text(', recorded by %s (self-asserted, not verified)'), json_encode($recordedBy, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR))
            : '';

        $carriedFrom = $reference['approval_carried_from_revision'] ?? null;
        $carried = is_int($carriedFrom) ? sprintf($catalog->text(' (carried from revision %d)'), $carriedFrom) : '';

        $delegated = ($reference['approval_policy'] ?? null) === TaskContract::APPROVAL_POLICY_DELEGATED
            ? $catalog->text(' (delegated approval, not a human approval)')
            : '';

        return sprintf($catalog->text('revision %s by %s'), $revision, $actor) . $delegated . $carried . $recorder;
    }

    /** @param array<string, mixed> $reference */
    private function learningDetail(array $reference, MessageCatalog $catalog): string
    {
        $decision = $reference['decision'] ?? null;
        $actor = $reference['decided_by'] ?? null;
        if (is_string($decision) && is_string($actor)) {
            return sprintf($catalog->text('%s by %s'), $decision, $actor);
        }

        return $this->pathOrOwner($reference, $catalog);
    }

    /** @param array<string, mixed> $reference */
    private function boardDetail(array $reference, MessageCatalog $catalog): string
    {
        $cardId = $reference['card_id'] ?? null;
        if (!is_string($cardId)) {
            return $this->pathOrOwner($reference, $catalog);
        }

        $parts = [$cardId];
        if (is_string($reference['lane'] ?? null)) {
            $parts[] = $reference['lane'];
        }
        if (is_string($reference['status'] ?? null)) {
            $parts[] = $reference['status'];
        }

        return implode(' / ', $parts);
    }

    /** @param array<string, mixed> $reference */
    private function sourceSuffix(array $reference): string
    {
        $path = $this->sourcePath($reference);

        return $path === null ? '' : ' (' . $path . ')';
    }

    /** @param array<string, mixed> $reference */
    private function pathOrOwner(array $reference, MessageCatalog $catalog): string
    {
        $sourcePath = $this->sourcePath($reference);
        if ($sourcePath !== null) {
            return $sourcePath;
        }
        if (is_string($reference['path'] ?? null)) {
            return $reference['path'];
        }
        if (is_string($reference['reason'] ?? null)) {
            return $reference['reason'];
        }

        return is_string($reference['owner'] ?? null) ? $reference['owner'] : $catalog->text('no detail');
    }

    /** @param array<string, mixed> $reference */
    private function sourcePath(array $reference): ?string
    {
        $source = $reference['source'] ?? null;
        if (!is_array($source)) {
            return null;
        }
        $path = $source['path'] ?? null;

        return is_string($path) ? $path : null;
    }

    /** @param array<string, mixed> $reference */
    private function value(array $reference, string $key, string $fallback, string $prefix = ''): string
    {
        $value = $reference[$key] ?? null;

        return is_string($value) && $value !== '' ? $prefix . $value : $fallback;
    }

    /**
     * @param list<string> $tokens
     * @return array{
     *     format: 'text'|'json'|'toon',
     *     expect: 'blocked'|'experiment'|'incomplete'|'ready_to_close'|'complete'|'retired'|null,
     *     details: bool
     * }
     */
    private function parseOptions(array $tokens): array
    {
        $format = 'text';
        $expect = null;
        $details = false;
        for ($index = 0, $count = count($tokens); $index < $count; ++$index) {
            $token = $tokens[$index];
            if ($token === '--json') {
                $format = 'json';
                continue;
            }
            if ($token === '--toon') {
                $format = 'toon';
                continue;
            }
            if ($token === JsonAnswer::DETAILS) {
                $details = true;
                continue;
            }
            if (str_starts_with($token, '--format=')) {
                $format = $this->format(substr($token, strlen('--format=')));
                continue;
            }
            if (str_starts_with($token, '--expect=')) {
                $expect = $this->expectedState(substr($token, strlen('--expect=')));
                continue;
            }
            if (!in_array($token, ['--format', '--expect'], true)) {
                throw new InvalidArgumentException('Unknown option: ' . $token);
            }
            if (!isset($tokens[$index + 1])) {
                throw new InvalidArgumentException($token . ' requires a value.');
            }
            $value = $tokens[++$index];
            if ($token === '--format') {
                $format = $this->format($value);
            } else {
                $expect = $this->expectedState($value);
            }
        }

        return ['format' => $format, 'expect' => $expect, 'details' => $details];
    }

    /** @param list<string> $args */
    private static function wantsJson(array $args): bool
    {
        // Keep the last recognised format, as parseOptions does on successful requests.
        $format = 'text';
        foreach ($args as $index => $token) {
            if ($token === '--json') {
                $format = 'json';
                continue;
            }
            if ($token === '--toon') {
                $format = 'toon';
                continue;
            }
            $value = match (true) {
                str_starts_with($token, '--format=') => substr($token, strlen('--format=')),
                $token === '--format' => $args[$index + 1] ?? null,
                default => null,
            };
            if ($value !== null) {
                $value = strtolower(trim($value));
                if (in_array($value, ['text', 'json', 'toon'], true)) {
                    $format = $value;
                }
            }
        }

        return $format === 'json';
    }

    /** @return 'text'|'json'|'toon' */
    private function format(string $value): string
    {
        $format = strtolower(trim($value));
        if (!in_array($format, ['text', 'json', 'toon'], true)) {
            throw new InvalidArgumentException('--format must be text, json, or toon.');
        }

        return $format;
    }

    /** @return 'blocked'|'experiment'|'incomplete'|'ready_to_close'|'complete'|'retired' */
    private function expectedState(string $value): string
    {
        $state = strtolower(trim($value));
        if (!in_array($state, ['blocked', 'experiment', 'incomplete', 'ready_to_close', 'complete', 'retired'], true)) {
            throw new InvalidArgumentException(
                '--expect must be blocked, experiment, incomplete, ready_to_close, complete, or retired.',
            );
        }

        return $state;
    }
}
