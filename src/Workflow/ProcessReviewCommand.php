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
            if (count($args) === 3) {
                echo json_encode(['task' => $task, 'authority' => 'none', 'observations' => $counts], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT) . "\n";

                return 0;
            }
            echo 'Process review · ' . $task . " · informational\n";
            foreach ($counts as $label => $value) {
                echo '  ' . str_replace('_', ' ', $label) . ': ' . ($value ?? 'unknown') . "\n";
            }
            echo "Counts reflect retained records. A repeated check can be necessary. Learning effectiveness requires a later observation.\n";

            return 0;
        } catch (Throwable $error) {
            fwrite(STDERR, '[FAIL] process-review: ' . TerminalText::line($error->getMessage()) . "\n");

            return 1;
        }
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
        $retries = null;
        $changes = null;
        foreach ($rows as $row) {
            if (in_array($row['outcome'], ['approved', 'rejection', 'change_request'], true)) {
                ++$choices;
                if ($row['association'] === 'associated') {
                    ++$linked;
                }
            }
            $delta = $row['delta'];
            if (is_array($delta) && is_array($delta['scope'] ?? null) && !empty($delta['scope']['added'])) {
                ++$scopeGrowth;
            }
            $execution = $row['execution'];
            if (!is_array($execution) || !is_array($execution['stages'] ?? null) || $execution['stages'] === []) {
                continue;
            }
            $retries = 0;
            $changes = 0;
            $seen = [];
            foreach ($execution['stages'] as $entry) {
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
}
