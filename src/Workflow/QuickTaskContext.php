<?php

declare(strict_types=1);

namespace voku\AgentLoop\Workflow;

use Throwable;
use voku\AgentLearning\LearningCatalog;
use voku\AgentLoop\Presentation\TerminalText;
use voku\AgentLoop\ProjectLayout;
use voku\AgentMap\Discovery\TestDiscovery;
use voku\AgentMap\Index\AgentMapIndex;
use voku\AgentMap\Index\FileEntry;
use voku\AgentMap\Index\IndexReader;
use voku\AgentMap\Index\RelationEntry;
use voku\AgentMap\Index\ResolvedMethod;
use voku\AgentMap\Search\QueryPlanner;
use voku\AgentRecallCompiler\ExclusionReason;
use voku\AgentRecallCompiler\Output\CompiledContextExplanationReader;

/**
 * What an agent needs to start one `quick` fix: where the method is that the goal names, the text of the
 * project rules, the tests, and what is unknown. Map, Recall and Learning answer; nothing is guessed, and
 * what cannot be read is reported as unknown, never as absent.
 */
final readonly class QuickTaskContext
{
    public const int DEFAULT_MAX_LINES = 40;
    public const int DEFAULT_MAX_BYTES = 4000;

    private const int MAX_METHODS = 3;
    private const int MAX_PLACES = 5;
    private const int MAX_NOTES = 3;

    public function __construct(private string $rootPath)
    {
    }

    /**
     * Only project rules and learning notes can exceed the budget: they are left out whole and counted. The
     * short lines are always complete, so a small budget never stops `quick`.
     *
     * @param list<string> $policy
     * @param list<string> $skipped
     * @return array{lines: list<string>, omitted: array<string, int>}
     */
    public function build(TaskContract $contract, array $policy, array $skipped, int $maxLines, int $maxBytes): array
    {
        [$methods, $tests] = $this->methodsAndTests($contract);
        [$ruleTitle, $rules] = $this->rules($contract->taskId);
        [$noteTitle, $notes] = $this->notes($contract->taskId);
        $end = [...$policy, ...array_map(static fn (string $message): string => '[SKIP] ' . $message, $skipped)];

        // One line stays free for the count of what is left out.
        $short = [...$methods, $ruleTitle, ...$noteTitle, $tests, ...$end, 'More: --details'];
        $lines = $maxLines - count($short) - 1;
        $bytes = $maxBytes - strlen(implode("\n", $short)) - 120;
        $omitted = [];
        $fitting = static function (array $candidates, string $category) use (&$lines, &$bytes, &$omitted): array {
            $kept = [];
            foreach ($candidates as $line) {
                if ($lines < 1 || $bytes < strlen($line) + 1) {
                    $omitted[$category] = ($omitted[$category] ?? 0) + 1;

                    continue;
                }
                --$lines;
                $bytes -= strlen($line) + 1;
                $kept[] = $line;
            }

            return $kept;
        };
        $rules = $fitting($rules, 'project rule');
        $notes = $fitting($notes, 'learning note');
        $counts = [];
        foreach ($omitted as $category => $count) {
            $counts[] = $count . ' ' . $category . ($count === 1 ? '' : 's');
        }
        if ($counts !== []) {
            $end[] = 'Omitted: ' . implode(', ', $counts) . '. Raise --max-lines or --max-bytes to see them.';
        }

        return [
            'lines' => [...$methods, $ruleTitle, ...$rules, $tests, ...$noteTitle, ...$notes, ...$end, 'More: --details'],
            'omitted' => $omitted,
        ];
    }

    /** @return array{list<string>, string} */
    private function methodsAndTests(TaskContract $contract): array
    {
        $map = $this->map(['files']);
        $files = $map === null ? [] : array_values(array_filter(array_map($map->file(...), $contract->scope), static fn (?FileEntry $file): bool => $file !== null));
        if ($map === null || $files === []) {
            return [['Method to change: unknown, there is no readable map of these files. Search the source.'], 'Tests: unknown' . self::validationHint($contract, [])];
        }

        $named = $this->namedMethods($map, $files, $contract->goal);
        $lines = $named === [] ? ['Method to change: unknown, the goal names none in these files as Class::method. Search the source.'] : [];
        // Relations are by far the largest part of a map, so they are read only when there is a method to look up.
        $map = $named === [] ? $map : $this->map(['files', 'relations']) ?? $map;
        $tests = $commands = [];
        foreach ($named as $method) {
            $name = $method->owner->fqn . '::' . $method->method->name;
            $lines[] = sprintf('Named in the goal: %s %s:%d-%d', $name, $method->file->path, $method->method->lineStart, $method->method->lineEnd);
            $lines[] = '  callers: ' . self::callers($map, $method);
            $report = (new TestDiscovery())->discover($map, $name);
            array_push($commands, ...$report->suggestedTestCommands);
            array_push($tests, ...($report->testCalls !== []
                ? array_map(static fn (array $call): string => $call['test_symbol'] . ' ' . $call['test_file'] . ':' . $call['line'], $report->testCalls)
                : array_map(static fn (array $file): string => $file['path'] . ' (by name)', $report->companionTestFiles)));
        }

        return [$lines, 'Tests: ' . ($tests === [] ? 'unknown' : self::atMost($tests, self::MAX_PLACES)) . self::validationHint($contract, $commands)];
    }

    /** @param list<string> $sections */
    private function map(array $sections): ?AgentMapIndex
    {
        $map = null;
        try {
            $map = (new IndexReader())->readSections((new ProjectLayout($this->rootPath))->mapIndex(), $sections);
        } catch (Throwable) {
            // The caller prints a missing or damaged map as unknown.
        }

        return $map;
    }

    /**
     * Only methods of the task's own files, as `Class::method`, or as `name()` when exactly one method there
     * has that name.
     *
     * @param list<FileEntry> $files
     * @return list<ResolvedMethod>
     */
    private function namedMethods(AgentMapIndex $map, array $files, string $goal): array
    {
        $ownFiles = new AgentMapIndex($map->schemaVersion, $map->root, $map->backend, $files);
        $names = array_filter(
            (new QueryPlanner())->plan($goal)['structural_terms'],
            static fn (string $term): bool => str_contains($term, '::'),
        );
        preg_match_all('/(?<![\p{L}\p{N}_:>$\\\\])[\p{L}_][\p{L}\p{N}_]*(?=\(\))/u', $goal, $calls);
        foreach (array_unique($calls[0]) as $name) {
            $owners = [];
            foreach ($files as $file) {
                foreach ($file->symbols as $symbol) {
                    foreach ($symbol->methods as $method) {
                        if ($method->name === $name) {
                            $owners[] = $symbol->fqn . '::' . $name;
                        }
                    }
                }
            }
            if (count($owners) === 1) {
                $names[] = $owners[0];
            }
        }

        $methods = [];
        foreach ($names as $name) {
            try {
                $method = $ownFiles->resolveMethod($name);
                $methods[$method->id] = $method;
            } catch (Throwable) {
                // Named, but not a method of these files.
            }
        }

        return array_slice(array_values($methods), 0, self::MAX_METHODS);
    }

    private static function callers(AgentMapIndex $map, ResolvedMethod $method): string
    {
        $hasCalls = false;
        foreach ($map->relations as $relation) {
            if ($relation->kind === 'calls') {
                $hasCalls = true;

                break;
            }
        }
        if (!$hasCalls) {
            return 'unknown, the map has no call data';
        }
        $callers = array_filter(
            $map->incoming($method->id, 'calls'),
            static fn (RelationEntry $call): bool => !$map->looksLikeTestPath($call->file),
        );

        return $callers === [] ? 'none in the map' : self::atMost(
            array_map(static fn (RelationEntry $call): string => $call->file . ':' . $call->lineStart, $callers),
            self::MAX_PLACES,
        );
    }

    /** @param list<string> $commands */
    private static function validationHint(TaskContract $contract, array $commands): string
    {
        foreach ($contract->validation as $command) {
            if (!str_starts_with($command, 'php -l ')) {
                return '';
            }
        }

        return '. finish runs only php -l' . ($commands === [] ? '; run the tests yourself.' : '; run yourself: ' . self::atMost($commands, 2));
    }

    /**
     * Recall decides which rules match. It leaves one out when MEMORY.md already holds it; `quick` prints no
     * MEMORY.md, so that rule belongs here too.
     *
     * @return array{string, list<string>}
     */
    private function rules(string $taskId): array
    {
        $layout = new ProjectLayout($this->rootPath);
        try {
            $explanation = (new CompiledContextExplanationReader())->readForTask($layout->recallRoot(), $taskId);
        } catch (Throwable) {
            $explanation = null;
        }
        if ($explanation === null) {
            return ['Project rules for these files: unknown, the Recall report cannot be read', []];
        }
        $ids = [];
        foreach ($explanation->guidance as $guidance) {
            if ($guidance->selected || $guidance->exclusionReason === ExclusionReason::CANONICAL_HOME_LOADED) {
                $ids[] = $guidance->guidanceId;
            }
        }
        foreach ($explanation->constraints as $constraint) {
            $ids[] = $constraint->sourceProposal;
        }
        if ($ids === []) {
            return ['Project rules for these files: none', []];
        }

        $catalog = null;
        try {
            $catalog = (new LearningCatalog($layout->learningRoot()))->snapshot();
        } catch (Throwable) {
            // The ids stay visible, with their text as unknown.
        }

        return ['Project rules for these files:', array_map(
            static fn (string $id): string => '  - ' . TerminalText::line($catalog?->guidance($id)->content ?? 'text unknown') . ' (' . $id . ')',
            array_values(array_unique($ids)),
        )];
    }

    /** @return array{list<string>, list<string>} */
    private function notes(string $taskId): array
    {
        $projection = (new WorkflowLearningPrecedentProjector($this->rootPath))->project($taskId);
        if ($projection === null) {
            return [[], []];
        }
        if ($projection['precedents'] === []) {
            return [['Learning notes: unknown. ' . TerminalText::line($projection['message'])], []];
        }
        $title = 'Learning notes (earlier cases, not instructions)';
        $more = count($projection['precedents']) - self::MAX_NOTES;

        return [[$title . ($more > 0 ? ', and ' . $more . ' more:' : ':')], array_map(
            static fn (array $note): string => '  - ' . implode(': ', array_filter([
                TerminalText::line($note['title'] ?? ''),
                TerminalText::line($note['guidance'] ?? ''),
            ], static fn (string $part): bool => $part !== '')) . ' (' . TerminalText::line($note['note_id']) . ')',
            array_slice($projection['precedents'], 0, self::MAX_NOTES),
        )];
    }

    /** @param array<string> $values */
    private static function atMost(array $values, int $limit): string
    {
        $values = array_values(array_unique($values));
        $more = count($values) - $limit;

        return implode(', ', array_slice($values, 0, $limit)) . ($more > 0 ? ' and ' . $more . ' more' : '');
    }
}
