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
use voku\AgentMap\IO\SourceLanguage;
use voku\AgentMap\Search\QueryPlanner;
use voku\AgentRecallCompiler\ExclusionReason;
use voku\AgentRecallCompiler\Output\CompiledContextExplanationReader;
use voku\AgentRecallCompiler\Output\CompiledRecallOutputPaths;
use voku\AgentRecallCompiler\Output\CompiledRecallOutputReader;

/**
 * What an agent needs to start one `quick` fix: where the method is that the goal names, the text of the
 * project rules, the tests, and what is unknown. Map, Recall and Learning answer. When the goal names no
 * method, a word search says where to read first, and it is labelled as that. What cannot be read is reported
 * as unknown, never as absent.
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
        [$methods, $tests, $validationHint] = $this->methodsAndTests($contract, $this->rootPath);
        $tests .= $validationHint;
        [$ruleTitle, $rules] = $this->rules($contract->taskId);
        [$noteTitle, $notes] = $this->notes($contract->taskId);
        $end = [...$policy, ...array_map(static fn (string $message): string => '[SKIP] ' . $message, $skipped)];

        // The task exists now, so a second `quick` with other options would be refused or start another one.
        $more = 'More: agent-loop workflow context ' . $contract->taskId;
        $layout = new ProjectLayout($this->rootPath);
        $briefing = (new CompiledRecallOutputPaths($layout->recallTaskDirectory($contract->taskId)))->briefing();
        $fullText = '. Full text: ' . $layout->display($briefing);

        // One line stays free for the count of what is left out.
        $short = [...$methods, $ruleTitle, ...$noteTitle, $tests, ...$end, $more];
        $lines = $maxLines - count($short) - 1;
        $bytes = $maxBytes - strlen(implode("\n", $short)) - strlen($fullText) - 60;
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
            $end[] = 'Omitted: ' . implode(', ', $counts) . $fullText;
        }

        return [
            'lines' => [...$methods, $ruleTitle, ...$rules, $tests, ...$noteTitle, ...$notes, ...$end, $more],
            'omitted' => $omitted,
        ];
    }

    /**
     * The same methods and tests for the first stages of a governed Run, as they are in the workspace of the Run.
     * Empty when the map knows none of the files, for example when the scope is a directory, or when it read one
     * of them in another state: its line numbers would be wrong.
     *
     * @return list<string>
     */
    public function places(TaskContract $contract, string $workspace): array
    {
        $map = $this->map(['files']);
        foreach ($contract->scope as $path) {
            if ($map?->file($path) !== null && !self::isAsMapped($map, $workspace, $path)) {
                return [];
            }
        }
        [$methods, $tests] = $this->methodsAndTests($contract, $workspace);

        return $tests === 'Tests: unknown' && count($methods) === 1 ? [] : [...$methods, $tests];
    }

    private static function isAsMapped(AgentMapIndex $map, string $workspace, string $path): bool
    {
        return 'sha256:' . @hash_file('sha256', $workspace . '/' . $path) === $map->file($path)?->sha256;
    }

    /**
     * `path:line` of each call in the workspace: without the line when the file is no longer as the map read it,
     * and no entry when the file is not there.
     *
     * @param list<array{string, string, int}> $calls text before the path, path, line
     * @return list<string>
     */
    private static function calls(AgentMapIndex $map, string $workspace, array $calls): array
    {
        $states = [];
        foreach (array_unique(array_column($calls, 1)) as $path) {
            $states[$path] = match (true) {
                $map->file($path) === null, self::isAsMapped($map, $workspace, $path) => 'as mapped',
                is_file($workspace . '/' . $path) => 'changed',
                default => 'missing',
            };
        }
        $places = [];
        foreach ($calls as [$prefix, $path, $line]) {
            if ($states[$path] !== 'missing') {
                $places[] = $prefix . $path . ($states[$path] === 'changed' ? '' : ':' . $line);
            }
        }

        return $places;
    }

    /** @return array{list<string>, string, string} methods, tests, and what to run when finish runs only a lint */
    private function methodsAndTests(TaskContract $contract, string $workspace): array
    {
        $map = $this->map(['files']);
        $files = $map === null ? [] : array_values(array_filter(array_map($map->file(...), $contract->scope), static fn (?FileEntry $file): bool => $file !== null));
        if ($map === null || $files === []) {
            return [['Method to change: unknown, there is no readable map of these files. Search the source.'], 'Tests: unknown', self::validationHint($contract, [])];
        }

        $named = $this->namedMethods($map, $files, $contract->goal);
        $lines = $tests = $commands = [];
        // Relations are by far the largest part of a map, so they are read only when there is a method to look up.
        $map = $named === [] ? $map : $this->map(['files', 'relations']) ?? $map;
        foreach ($named as $method) {
            $name = $method->owner->fqn . '::' . $method->method->name;
            $lines[] = sprintf('Named in the goal: %s %s:%d-%d', $name, $method->file->path, $method->method->lineStart, $method->method->lineEnd);
            $lines[] = '  callers: ' . self::callers($map, $workspace, $method);
            $report = (new TestDiscovery())->discover($map, $name);
            array_push($commands, ...$report->suggestedTestCommands);
            $calls = self::calls($map, $workspace, array_map(static fn (array $call): array => [$call['test_symbol'] . ' ', $call['test_file'], $call['line']], $report->testCalls));
            $byName = array_filter($report->companionTestFiles, static fn (array $file): bool => is_file($workspace . '/' . $file['path']));
            array_push($tests, ...($calls !== [] ? $calls : array_map(static fn (array $file): string => $file['path'] . ' (by name)', $byName)));
        }

        $read = $found = [];
        $paths = array_map(static fn (FileEntry $file): string => $file->path, $files);
        $search = new GoalWordSearch($workspace);
        try {
            $read = $named === [] ? $search->methods($map, $paths, $contract->goal, self::MAX_METHODS) : [];
        } catch (Throwable) {
            // The place stays unknown.
        }
        try {
            $found = $tests === [] ? $search->tests($map, $paths, $contract->goal) : [];
        } catch (Throwable) {
            // The tests stay unknown, for example without Git.
        }
        if ($named === []) {
            $lines = [
                'Method to change: unknown, the goal names no single method of these files in the map as Class::method. '
                    . ($read === [] ? 'Search the source.' : 'Best word matches with the goal, so read these first:'),
                ...array_map(static fn (string $method): string => '  - ' . $method, $read),
            ];
        }
        $tests = match (true) {
            $tests !== [] => self::atMost($tests, self::MAX_PLACES),
            $found !== [] => self::atMost($found, self::MAX_PLACES) . ' (tests that name a class of these files, the most likely first)',
            default => 'unknown',
        };

        // File names come from the repository.
        return [array_map(self::line(...), $lines), self::line('Tests: ' . $tests), self::validationHint($contract, $commands)];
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

    private static function callers(AgentMapIndex $map, string $workspace, ResolvedMethod $method): string
    {
        if ($method->file->language !== SourceLanguage::PHP || !in_array('calls', array_column($map->relations, 'kind'), true)) {
            return 'unknown, the map has no call data';
        }
        $calls = array_filter(
            $map->incoming($method->id, 'calls'),
            static fn (RelationEntry $call): bool => !$map->looksLikeTestPath($call->file),
        );
        $callers = self::calls($map, $workspace, array_values(array_map(static fn (RelationEntry $call): array => ['', $call->file, $call->lineStart], $calls)));

        $direct = $callers === [] ? 'no direct call in the map' : self::atMost($callers, self::MAX_PLACES);

        // Which calls reach a method through a parent, an interface or `new` is agent-map's own analysis.
        return $direct . ". Indirect or unresolved calls: agent-loop map callers '" . $method->owner->fqn . '::' . $method->method->name . "'";
    }

    /** @param list<string> $commands */
    private static function validationHint(TaskContract $contract, array $commands): string
    {
        foreach ($contract->validation as $command) {
            if (preg_match('/^php -l (?:\'[^\']*\'|[^\s;&|]+)$/D', $command) !== 1) {
                return '';
            }
        }

        // A filter can name a data provider or a helper; PHPUnit then runs no test and still succeeds.
        $commands = array_filter($commands, static fn (string $command): bool => !str_contains($command, ' --filter '));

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
            $output = (new CompiledRecallOutputReader())->readForTask($layout->recallRoot(), $taskId);
        } catch (Throwable) {
            $explanation = $output = null;
        }
        if ($explanation === null) {
            return ['Project rules for these files: unknown, the Recall report cannot be read', []];
        }
        $generalRules = is_file($this->rootPath . '/MEMORY.md') ? '. General rules: MEMORY.md' : '';
        if ($output !== null && StaleLearningProof::leftLearningOutOf($output)) {
            return ['Project rules for these files: unknown, learning was not read' . $generalRules, []];
        }
        $ids = [];
        foreach ($explanation->guidance as $guidance) {
            if ($guidance->selected || $guidance->exclusionReason === ExclusionReason::CANONICAL_HOME_LOADED) {
                // A constraint is the compiled form of a proposal, and the proposal holds the text.
                $ids[] = $guidance->sourceProposal ?? $guidance->guidanceId;
            }
        }
        if ($ids === []) {
            return ['Project rules for these files: none recorded' . $generalRules, []];
        }

        $catalog = null;
        try {
            $catalog = (new LearningCatalog($layout->learningRoot()))->snapshot();
        } catch (Throwable) {
            // The ids stay visible, with their text as unknown.
        }

        return ['Project rules for these files:', array_map(
            static fn (string $id): string => '  - ' . self::oneLine($catalog?->proposal($id)->proposedChange ?? 'text unknown') . ' (' . $id . ')',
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
            return [['Learning notes: unknown. ' . self::oneLine($projection['message'])], []];
        }
        $title = 'Learning notes (earlier cases, not instructions)';
        $more = count($projection['precedents']) - self::MAX_NOTES;

        return [[$title . ($more > 0 ? ', and ' . $more . ' more:' : ':')], array_map(
            static fn (array $note): string => '  - ' . implode(': ', array_filter([
                self::oneLine($note['title'] ?? ''),
                self::oneLine($note['guidance'] ?? ''),
            ], static fn (string $part): bool => $part !== '')) . ' (' . self::oneLine($note['note_id']) . ')',
            array_slice($projection['precedents'], 0, self::MAX_NOTES),
        )];
    }

    /** Also ends a line at U+2028 and U+2029, so text from a rule or a note never looks like a line of `quick`. */
    private static function oneLine(string $text): string
    {
        return TerminalText::line(str_replace(["\u{2028}", "\u{2029}"], "\n", $text));
    }

    /** The same, and an indent stays. */
    private static function line(string $text): string
    {
        return str_repeat(' ', strspn($text, ' ')) . self::oneLine($text);
    }

    /** @param array<string> $values */
    private static function atMost(array $values, int $limit): string
    {
        $values = array_values(array_unique($values));
        $more = count($values) - $limit;

        return implode(', ', array_slice($values, 0, $limit)) . ($more > 0 ? ' and ' . $more . ' more' : '');
    }
}
