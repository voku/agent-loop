<?php

declare(strict_types=1);

namespace voku\AgentLoop\Workflow;

use Throwable;
use voku\AgentLoop\Presentation\TerminalText;
use voku\AgentLoop\ProjectLayout;
use voku\AgentLoop\RecallOutputRoot;
use voku\AgentRecallCompiler\Output\CompiledConstraintSelection;
use voku\AgentRecallCompiler\Output\CompiledContextExplainItem;
use voku\AgentRecallCompiler\Output\CompiledContextExplanation;
use voku\AgentRecallCompiler\Output\CompiledContextExplanationReader;
use voku\AgentRecallCompiler\Output\CompiledGuidanceDecision;
use voku\AgentRecallCompiler\Output\CompiledRecallOutputReader;

/**
 * Why the agent of a task got its context: what Recall took and left out and for which reason, and what agent-loop could
 * not read or had no room for. It reads what Recall stored for the task and never compiles anything.
 *
 * @phpstan-type Constraint array{id: string, engine: string, rule: string, source: ?string, scope: ?list<string>, validation: ?list<string>}
 * @phpstan-type Guidance array{id: string, type: string, selected: bool, reason: ?string, source: ?string, files: list<string>, outcomes: ?array{selected_count: int, helpful_count: int, irrelevant_count: int, harmful_count: int}}
 * @phpstan-type Fact array{id: string, kind: string, state: string, selected: bool, what: string, why: ?string, use: string, authority: string, source: ?string}
 * @phpstan-type Recalled array{compilation: ?string, constraints: list<Constraint>, guidance: list<Guidance>, facts: list<Fact>, warnings: list<string>, integrity_failures: list<string>}
 * @phpstan-type Explained array{authority: 'none', recall: 'available'|'outdated'|'missing'|'invalid', problem: ?string, compilation: ?string, constraints: list<Constraint>, guidance: list<Guidance>, facts: list<Fact>, warnings: list<string>, integrity_failures: list<string>, skipped: ?list<string>, omitted: ?list<array{category: string, count: int}>}
 */
final readonly class WorkflowContextExplanation
{
    public function __construct(private string $rootPath)
    {
    }

    /**
     * `recall` is `available`, `outdated` (compiled for another revision of the Contract), `missing` (nothing compiled for
     * the task yet) or `invalid` with the reason in `problem`. An empty list is an answer only when it is `available`. `skipped` and `omitted` are null when they are unknown.
     *
     * @return Explained
     */
    public function forTask(string $taskId): array
    {
        $problem = null;
        $explanation = null;
        $current = false;
        try {
            $current = $this->isForCurrentRevision($taskId);
            $explanation = (new CompiledContextExplanationReader())->readForTask(RecallOutputRoot::resolve($this->rootPath), $taskId);
        } catch (Throwable $error) {
            $problem = $error->getMessage();
        }
        $coverage = null;
        try {
            $coverage = (new WorkflowContextCommand($this->rootPath))->coverage($taskId)->toArray();
        } catch (Throwable $error) {
            $problem ??= $error->getMessage();
        }

        return [
            'authority' => 'none',
            'recall' => match (true) {
                $explanation === null => $problem === null ? 'missing' : 'invalid',
                $current => 'available',
                default => 'outdated',
            },
            'problem' => $problem,
            ...self::recall($explanation),
            'skipped' => $coverage['skipped'] ?? null,
            'omitted' => $coverage['omitted'] ?? null,
        ];
    }

    private function isForCurrentRevision(string $taskId): bool
    {
        $contract = (new TaskContractStore($this->rootPath))->find($taskId);
        $output = (new CompiledRecallOutputReader())->read((new ProjectLayout($this->rootPath))->recallTaskDirectory($taskId));

        return $contract !== null && $output !== null && $output->bindsTo($taskId, $contract->revision);
    }

    /** @return Recalled */
    private static function recall(?CompiledContextExplanation $explanation): array
    {
        $stats = $explanation->outcomeStats ?? [];

        return [
            'compilation' => $explanation?->compilationId,
            'constraints' => array_map(static fn (CompiledConstraintSelection $constraint): array => [
                'id' => $constraint->id,
                'engine' => $constraint->engine,
                'rule' => $constraint->ruleIdentifier,
                'source' => $constraint->sourceProposal,
                'scope' => $constraint->scope,
                'validation' => $constraint->validationCommands,
            ], $explanation->constraints ?? []),
            'guidance' => array_map(static fn (CompiledGuidanceDecision $guidance): array => [
                'id' => $guidance->guidanceId,
                'type' => $guidance->guidanceType->value,
                'selected' => $guidance->selected,
                'reason' => ($guidance->selected ? $guidance->selectionReason : $guidance->exclusionReason)?->value,
                'source' => $guidance->sourceProposal,
                'files' => $guidance->taskFiles,
                'outcomes' => $stats[$guidance->guidanceId] ?? null,
            ], $explanation->guidance ?? []),
            'facts' => array_map(static fn (CompiledContextExplainItem $item): array => [
                'id' => $item->id,
                'kind' => $item->kind,
                'state' => $item->state->value,
                'selected' => $item->selected,
                'what' => $item->what,
                'why' => $item->selected ? $item->why : $item->whyNot,
                'use' => $item->use,
                'authority' => $item->authority,
                'source' => $item->sourceRef,
            ], $explanation->items ?? []),
            'warnings' => $explanation->warnings ?? [],
            'integrity_failures' => $explanation->integrityFailures ?? [],
        ];
    }

    /** The same facts for a person at a terminal. */
    public function text(string $taskId): string
    {
        $facts = $this->forTask($taskId);
        $lines = ['Why ' . $taskId . ' got this context'];
        $lines[] = match ($facts['recall']) {
            'available' => 'Recall: ' . TerminalText::line($facts['compilation'] ?? 'available'),
            'outdated' => 'Recall compiled this for another revision of the Contract. `agent-loop enter` compiles it again once the current one is approved.',
            'missing' => 'Recall has compiled nothing for this task yet. `agent-loop enter` does it once the Contract is approved.',
            default => 'What Recall stored cannot be used: ' . TerminalText::line($facts['problem'] ?? 'unknown'),
        };
        if ($facts['recall'] === 'available' && $facts['constraints'] === [] && $facts['guidance'] === [] && $facts['facts'] === []) {
            $lines[] = '  Recall found no rule, guidance or earlier case to decide about.';
        }
        foreach ($facts['integrity_failures'] as $line) {
            $lines[] = 'Damaged: ' . TerminalText::line($line);
        }
        foreach ($facts['warnings'] as $line) {
            $lines[] = 'Warning: ' . TerminalText::line($line);
        }
        foreach ($facts['constraints'] as $row) {
            $lines[] = '  [rule] ' . TerminalText::line($row['rule'] . ' (' . $row['engine'] . ', from ' . $row['source'] . ')');
        }
        foreach ([true, false] as $selected) {
            $mark = $selected ? '  [in]  ' : '  [out] ';
            foreach ($facts['guidance'] as $row) {
                if ($row['selected'] === $selected) {
                    $lines[] = $mark . TerminalText::line($row['id'] . ': ' . str_replace('_', ' ', $row['reason'] ?? 'no reason recorded'));
                }
            }
            foreach ($facts['facts'] as $row) {
                if ($row['selected'] === $selected) {
                    $lines[] = $mark . TerminalText::line($row['what'] . ': ' . ($row['why'] ?? 'no reason recorded'));
                }
            }
        }
        foreach ($facts['skipped'] ?? [] as $line) {
            $lines[] = '  [not read] ' . TerminalText::line($line);
        }
        foreach ($facts['omitted'] ?? [] as $row) {
            $lines[] = '  [no room] ' . TerminalText::line($row['category'] . ': ' . $row['count']);
        }

        return implode("\n", $lines) . "\n";
    }
}
