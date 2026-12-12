<?php

declare(strict_types=1);

namespace voku\AgentLoop\Workflow;

use Throwable;

/** Advisory context for re-entry. Never put superseded text or prompt arguments back in the prompt. */
final readonly class ContractRevisionContext
{
    /** @param list<TaskContract> $history Oldest first, as returned by the Contract store. */
    public static function baseline(array $history): ?TaskContract
    {
        // An intervening draft or a carried approval must not mask a change since human approval.
        foreach (array_reverse($history) as $revision) {
            if ($revision->hasRecordedNonReservedApproval() && !$revision->hasCarriedApproval()) {
                return $revision;
            }
        }

        return $history === [] ? null : $history[count($history) - 1];
    }

    /** @return array<string, array<string, list<string>>> */
    public static function changes(TaskContract $previous, TaskContract $current): array
    {
        $delta = [];
        foreach (['goal', 'scope', 'nonGoals', 'acceptanceCriteria', 'validation', 'preReviewValidation', 'behaviorAnchors', 'baseCommit', 'surfaces', 'tags'] as $field) {
            $before = (array) $previous->$field;
            $after = (array) $current->$field;
            if ($before !== $after) {
                $delta[$field] = [
                    'added' => array_values(array_diff($after, $before)),
                    'removed' => array_values(array_diff($before, $after)),
                    'current' => $after,
                ];
            }
        }

        return $delta;
    }

    /** @return list<string> */
    public static function lines(string $rootPath, string $taskId, int $revision): array
    {
        if ($revision < 2) {
            return [];
        }

        $unavailable = ['Contract comparison unavailable. Re-read the current Contract before relying on prior context.'];
        try {
            $store = new TaskContractStore($rootPath);
            $current = $store->load($taskId);
            if ($current->revision !== $revision || !$current->hasNonReservedApproval()) {
                return $unavailable;
            }
            $history = $store->supersededRevisions($taskId);
            if (count($history) !== $revision - 1) {
                return $unavailable;
            }
            foreach ($history as $index => $entry) {
                if ($entry->revision !== $index + 1) {
                    return $unavailable;
                }
            }
            $previous = self::baseline($history);
        } catch (Throwable) {
            // An optional comparison never changes the lifecycle or its canonical action.
            return $unavailable;
        }
        if ($previous === null) {
            return $unavailable;
        }

        $changes = [];
        $comparison = self::changes($previous, $current);
        foreach ([
            'goal' => 'goal',
            'scope' => 'scope',
            'nonGoals' => 'non-goals',
            'acceptanceCriteria' => 'acceptance criteria',
            'validation' => 'validation',
            'preReviewValidation' => 'pre-review checks',
            'behaviorAnchors' => 'behavior anchors',
            'operatingPromptManifest' => 'prompt manifest',
            'operatingPrompts' => 'operating prompts',
            'acceptanceObservations' => 'acceptance observations',
            'baseCommit' => 'base commit',
            'surfaces' => 'surfaces',
            'tags' => 'tags',
        ] as $field => $label) {
            if ($previous->$field !== $current->$field) {
                if (isset($comparison[$field]) && is_array($current->$field)) {
                    $added = count($comparison[$field]['added']);
                    $removed = count($comparison[$field]['removed']);
                    $label .= $added + $removed === 0 ? ' (order or repetition)' : sprintf(' (+%d -%d)', $added, $removed);
                }
                $changes[] = $label;
            }
        }
        $baseline = $previous->hasRecordedNonReservedApproval() ? 'last named approval' : 'unapproved draft';
        $summary = sprintf('Contract r%d (%s) -> approved r%d. ', $previous->revision, $baseline, $revision);
        if ($changes === []) {
            return [$summary . 'No changes in compared requirements or execution settings.'];
        }

        return [
            $summary . 'Changed: ' . implode(', ', $changes) . '.',
            'Current Contract supersedes older chat. Before reusing plans, tests or reviews, check their revision. Details: agent-loop workflow history ' . $taskId . '.',
        ];
    }
}
