<?php

declare(strict_types=1);

namespace voku\AgentLoop\Workflow;

use InvalidArgumentException;
use Throwable;
use voku\AgentLoop\AgentOutput;
use voku\AgentLoop\Run\CanonicalJson;
use voku\AgentLoop\Run\RunManifest;
use voku\AgentLoop\Run\RunManifestProjector;
use voku\AgentLoop\Run\RunManifestStore;
use voku\AgentLoop\Run\RunPolicyEvaluation;
use voku\AgentLoop\Run\RunPolicyEvaluator;

/** Read-only lifecycle view built from package-owned artifacts. */
final readonly class WorkflowStatusCommand
{
    public function __construct(private string $rootPath)
    {
    }

    /** @param list<string> $args */
    public function run(array $args): int
    {
        try {
            $taskId = new WorkflowTaskId($args[0] ?? '');
            $options = $this->parseOptions(array_slice($args, 1));
            $manifest = (new RunManifestProjector($this->rootPath))->project($taskId->value);
            $policy = (new RunPolicyEvaluator())->evaluateManifest($manifest);
            $storage = (new RunManifestStore($this->rootPath))->status($manifest);

            if ($options['format'] === 'json') {
                echo CanonicalJson::pretty([
                    'policy' => $this->policyArray($policy),
                    'manifest' => $manifest->toArray(),
                    'storage' => $storage,
                ]);
            } elseif ($options['format'] === 'toon') {
                echo AgentOutput::toon([
                    'policy' => $this->policyArray($policy),
                    'manifest' => $manifest->toArray(),
                    'storage' => $storage,
                ]);
            } else {
                $this->renderText($manifest, $policy, $storage);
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
            if ($this->isJsonRequested($args)) {
                $candidate = $args[0] ?? null;
                $taskIdVal = is_string($candidate) && !str_starts_with($candidate, '-') ? $candidate : null;
                echo json_encode([
                    'schema_version' => '1.0',
                    'command' => 'workflow status',
                    'task_id' => $taskIdVal,
                    'status' => 'error',
                    'error' => $exception->getMessage(),
                ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";

                return 1;
            }

            fwrite(\STDERR, '[FAIL] workflow status: ' . $exception->getMessage() . "\n");

            return 1;
        }
    }

    /**
     * @param array{state: 'missing'|'current'|'stale', path: string, current_sha256: string, stored_sha256: string|null} $storage
     */
    private function renderText(RunManifest $manifest, RunPolicyEvaluation $policy, array $storage): void
    {
        echo 'Task ' . $manifest->taskId . "\n";
        printf("  %-19s %-22s %s\n", 'Run:', $manifest->runId, $manifest->mode);
        printf("  %-19s %-22s %s\n", 'Overall:', $policy->state, 'lifecycle policy result');
        printf("  %-19s %-22s %s\n", 'Manifest:', $storage['state'], $storage['path']);

        $this->renderContractSubject($manifest);

        echo "\nPolicy:\n";
        printf("  %-19s %s\n", 'Mutation:', $policy->mutationAllowed ? 'allowed' : 'not_allowed');
        printf("  %-19s %s\n", 'Ordinary close:', $policy->ordinaryCloseAllowed ? 'allowed' : 'not_allowed');
        printf("  %-19s %s\n", 'Next kind:', $policy->nextActionKind);

        if ($policy->blockers !== []) {
            echo "  Blockers:\n";
            foreach ($policy->blockers as $blocker) {
                echo sprintf(
                    "    - %s [%s]: %s\n",
                    $blocker['code'],
                    $blocker['owner'],
                    $blocker['message'],
                );
            }
        }

        echo "\nLifecycle:\n";
        foreach ($this->orderedReferences($manifest) as $name => $reference) {
            $state = is_string($reference['state'] ?? null) ? $reference['state'] : 'unknown';
            printf(
                "  %-19s %-22s %s\n",
                $this->label($name) . ':',
                $state,
                $this->detail($name, $reference),
            );
        }

        if ($manifest->disagreements !== []) {
            echo "\nDisagreements:\n";
            foreach ($manifest->disagreements as $disagreement) {
                echo sprintf(
                    "  - %s [%s]: %s\n",
                    $disagreement['code'],
                    $disagreement['owner'],
                    $disagreement['message'],
                );
            }
        }

        echo "\nNext:\n  " . $policy->nextAction . "\n";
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

    private function label(string $name): string
    {
        return match ($name) {
            'search_index' => 'Search index',
            'execution_contract' => 'Execution contract',
            'outcome_lineage' => 'Outcome lineage',
            default => ucfirst($name),
        };
    }

    /** @param array<string, mixed> $reference */
    private function detail(string $name, array $reference): string
    {
        return match ($name) {
            'board' => $this->boardDetail($reference),
            'session' => $this->value($reference, 'session_id', 'agent-session'),
            'contract' => $this->revisionDetail($reference),
            'approval' => $this->approvalDetail($reference),
            'recall' => $this->value($reference, 'compilation_id', $this->pathOrOwner($reference)),
            'execution_contract' => $this->executionContractDetail($reference),
            'learning' => $this->learningDetail($reference),
            'retirement' => $this->retirementDetail($reference),
            default => $this->pathOrOwner($reference),
        };
    }

    /** @param array<string, mixed> $reference */
    private function retirementDetail(array $reference): string
    {
        $status = is_string($reference['status'] ?? null) ? $reference['status'] : 'unknown';
        $actor = is_string($reference['retired_by'] ?? null) ? $reference['retired_by'] : 'unknown';
        $reason = is_string($reference['reason'] ?? null) ? $reference['reason'] : 'unknown';

        return sprintf(
            '%s by %s; reason: %s',
            $status,
            json_encode($actor, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            json_encode($reason, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
        );
    }

    /** @param array<string, mixed> $reference */
    private function executionContractDetail(array $reference): string
    {
        $promptIds = $reference['prompt_ids'] ?? null;
        if (is_array($promptIds)) {
            $ids = array_values(array_filter($promptIds, 'is_string'));
            if ($ids !== []) {
                return 'L2: ' . implode(', ', $ids) . $this->sourceSuffix($reference);
            }
        }

        return $this->pathOrOwner($reference);
    }

    /**
     * The decision subject, shown wherever the manifest carries it.
     *
     * `Next:` can ask for an approval, so the goal and the acceptance criteria being
     * approved belong in the same view rather than one command away. The projector
     * already carries both; only this renderer used to drop them.
     */
    private function renderContractSubject(RunManifest $manifest): void
    {
        $contract = $manifest->references['contract'] ?? null;
        if (!is_array($contract)) {
            return;
        }

        $goal = $contract['goal'] ?? null;
        if (!is_string($goal) || trim($goal) === '') {
            return;
        }

        echo "\nContract:\n";
        echo "  Goal:\n";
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

        echo "  Acceptance criteria:\n";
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
        return explode("\n", wordwrap($text, $width, "\n", true));
    }

    /** @param array<string, mixed> $reference */
    private function revisionDetail(array $reference): string
    {
        $revision = $reference['revision'] ?? $reference['contract_revision'] ?? null;
        if (!is_int($revision) && !is_string($revision)) {
            return $this->pathOrOwner($reference);
        }

        return 'revision ' . $revision . $this->sourceSuffix($reference);
    }

    /** @param array<string, mixed> $reference */
    private function approvalDetail(array $reference): string
    {
        $actor = $reference['approved_by'] ?? null;
        $revision = $reference['contract_revision'] ?? null;
        if (!is_string($actor) || (!is_int($revision) && !is_string($revision))) {
            return $this->pathOrOwner($reference);
        }

        $recordedBy = $reference['recorded_by'] ?? null;
        $recorder = is_string($recordedBy)
            // Attribution only: nothing authenticated the decision-maker or the recorder.
            // Encoded like retirementDetail(), so a control character cannot fake a status row.
            ? ', recorded by ' . json_encode($recordedBy, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . ' (self-asserted, not verified)'
            : '';

        $carriedFrom = $reference['approval_carried_from_revision'] ?? null;
        $carried = is_int($carriedFrom) ? ' (carried from revision ' . $carriedFrom . ')' : '';

        return 'revision ' . $revision . ' by ' . $actor . $carried . $recorder;
    }

    /** @param array<string, mixed> $reference */
    private function learningDetail(array $reference): string
    {
        $decision = $reference['decision'] ?? null;
        $actor = $reference['decided_by'] ?? null;
        if (is_string($decision) && is_string($actor)) {
            return $decision . ' by ' . $actor;
        }

        return $this->pathOrOwner($reference);
    }

    /** @param array<string, mixed> $reference */
    private function boardDetail(array $reference): string
    {
        $cardId = $reference['card_id'] ?? null;
        if (!is_string($cardId)) {
            return $this->pathOrOwner($reference);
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
    private function pathOrOwner(array $reference): string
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

        return is_string($reference['owner'] ?? null) ? $reference['owner'] : 'no detail';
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
     *     expect: 'blocked'|'experiment'|'incomplete'|'ready_to_close'|'complete'|'retired'|null
     * }
     */
    private function parseOptions(array $tokens): array
    {
        $format = 'text';
        $expect = null;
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

        return ['format' => $format, 'expect' => $expect];
    }

    /** @param list<string> $args */
    private function isJsonRequested(array $args): bool
    {
        foreach ($args as $index => $arg) {
            if ($arg === '--format=json' || $arg === '--json') {
                return true;
            }
            if ($arg === '--format' && ($args[$index + 1] ?? null) === 'json') {
                return true;
            }
        }

        return false;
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
