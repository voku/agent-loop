<?php

declare(strict_types=1);

namespace voku\AgentLoop\Workflow;

use RuntimeException;
use Throwable;
use voku\AgentLoop\Presentation\TerminalText;

/** Count recorded events only. Repetition alone says nothing about avoidability. */
final readonly class ProcessReviewCommand
{
    public function __construct(private string $rootPath)
    {
    }

    /** @param list<string> $args */
    public function run(array $args): int
    {
        try {
            if (count($args) !== 1 && (count($args) !== 3 || $args[1] !== '--format' || $args[2] !== 'json')) {
                throw new RuntimeException('Expected workflow process-review <task-id> [--format json]');
            }
            $task = (new WorkflowTaskId($args[0]))->value;
            $rows = (new DecisionHistory($this->rootPath))->revisions($task);
            $counts = self::summarize($rows);
            $cost = self::cost($rows);
            if (count($args) === 3) {
                echo json_encode(['task' => $task, 'authority' => 'none', 'observations' => $counts, 'current_run_cost' => $cost], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT) . "\n";

                return 0;
            }
            echo 'Process review · ' . $task . " · informational\n";
            foreach ($counts as $label => $value) {
                echo '  ' . str_replace('_', ' ', $label) . ': ' . ($value ?? 'unknown') . "\n";
            }
            if ($cost !== null) {
                $seconds = static fn (?int $value): string => $value === null ? 'time unknown' : $value . ' s';
                echo '  current run, first to last accepted result: ' . $seconds($cost['seconds_first_to_last_accepted_result']) . "\n";
                foreach ($cost['stages'] as $stage) {
                    echo '    ' . $stage['stage'] . ': ' . $stage['accepted_results'] . ' accepted, ' . $seconds($stage['seconds'])
                        . ($stage['changes_required'] > 0 ? ', ' . $stage['changes_required'] . ' changes_required' : '') . "\n";
                }
                echo '  not recorded: ' . implode(', ', array_map(static fn (string $name): string => str_replace('_', ' ', $name), $cost['not_recorded'])) . "\n";
            }
            echo "Counts reflect retained records. A repeated check can be necessary. Learning effectiveness requires a later observation.\n";

            return 0;
        } catch (Throwable $error) {
            fwrite(STDERR, '[FAIL] process-review: ' . TerminalText::line($error->getMessage()) . "\n");

            return 1;
        }
    }

    /**
     * What the current Run's accepted results show about where its time went (#1868): per stage the accepted results,
     * the seconds they took and how many ended in changes_required. A result's seconds are the time since the previous
     * accepted result, so they hold the host's waiting too, and the Run's first result has none. Nothing is estimated:
     * a time that cannot be read makes the sums it belongs to unknown, and what a Run does not record is named.
     *
     * @param list<array<string, mixed>> $rows
     * @return array{seconds_first_to_last_accepted_result: int|null, stages: list<array{stage: string, accepted_results: int, seconds: int|null, changes_required: int}>, not_recorded: list<string>}|null
     *     null when no Run with accepted results is recorded
     */
    public static function cost(array $rows): ?array
    {
        $entries = self::currentRunStages($rows);

        // Per stage: [accepted results, changes_required, seconds, whether every counted time could be read, results timed].
        $stages = [];
        $first = null;
        $previous = null;
        $allReadable = true;
        foreach ($entries as $entry) {
            if (!is_array($entry) || !is_string($entry['stage'] ?? null)) {
                continue;
            }
            $acceptedAt = is_string($entry['accepted_at'] ?? null) ? strtotime($entry['accepted_at']) : false;
            $allReadable = $allReadable && $acceptedAt !== false;
            $stage = $stages[$entry['stage']] ?? [0, 0, 0, true, 0];
            ++$stage[0];
            $stage[1] += ($entry['outcome'] ?? null) === 'changes_required' ? 1 : 0;
            if ($previous !== null) {
                if ($acceptedAt === false || $previous === false) {
                    $stage[3] = false;
                } else {
                    $stage[2] += max(0, $acceptedAt - $previous);
                    ++$stage[4];
                }
            }
            $stages[$entry['stage']] = $stage;
            $first ??= $acceptedAt;
            $previous = $acceptedAt;
        }
        if ($stages === []) {
            return null;
        }

        $report = [];
        foreach ($stages as $id => [$accepted, $changesRequired, $seconds, $readable, $timed]) {
            $report[] = [
                'stage' => (string) $id,
                'accepted_results' => $accepted,
                'seconds' => $readable && $timed > 0 ? $seconds : null,
                'changes_required' => $changesRequired,
            ];
        }

        return [
            'seconds_first_to_last_accepted_result' => $allReadable && is_int($first) && is_int($previous) ? max(0, $previous - $first) : null,
            'stages' => $report,
            'not_recorded' => ['reviewer_tokens', 'reviewer_turns'],
        ];
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return array<string, int|null>
     */
    public static function summarize(array $rows): array
    {
        $choices = 0;
        $linked = 0;
        $scopeGrowth = 0;
        foreach ($rows as $row) {
            // `quick` approves its own Contract. The history keeps that as `approved`, but nobody decided.
            $automatic = $row['outcome'] === 'approved' && ($row['actor'] ?? null) === TaskContract::FAST_PATH_APPROVER;
            if (!$automatic && in_array($row['outcome'], ['approved', 'rejection', 'change_request'], true)) {
                ++$choices;
                if ($row['association'] === 'associated') {
                    ++$linked;
                }
            }
            $delta = $row['delta'];
            if (is_array($delta) && is_array($delta['scope'] ?? null) && !empty($delta['scope']['added'])) {
                ++$scopeGrowth;
            }
        }

        $stages = self::currentRunStages($rows);
        $retries = $stages === [] ? null : 0;
        $changes = $stages === [] ? null : 0;
        $seen = [];
        foreach ($stages as $entry) {
            if (!is_array($entry) || !is_string($entry['stage']) || !is_string($entry['candidate'])) {
                continue;
            }
            if ($entry['outcome'] === 'changes_required') {
                ++$changes;
            }
            if (in_array($entry['stage'], ['pre-review-validation', 'verify'], true)) {
                if (isset($seen[$entry['stage']][$entry['candidate']])) {
                    ++$retries;
                }
                $seen[$entry['stage']][$entry['candidate']] = true;
            }
        }

        return [
            'contract_revisions' => count($rows),
            'revisions_adding_scope_entries' => $scopeGrowth,
            'recorded_contract_decisions' => $choices,
            'decisions_with_available_explanation' => $linked,
            'current_run_changes_required' => $changes,
            'current_run_same_stage_candidate_validation_repeats' => $retries,
        ];
    }

    /**
     * The accepted results of the current revision's Run, the last row. The rows before it may hold those of the
     * Runs it replaced, which are no result of the current one.
     *
     * @param list<array<string, mixed>> $rows
     * @return array<mixed>
     */
    private static function currentRunStages(array $rows): array
    {
        $execution = $rows === [] ? null : $rows[array_key_last($rows)]['execution'] ?? null;

        return is_array($execution) && is_array($execution['stages'] ?? null) ? $execution['stages'] : [];
    }
}
