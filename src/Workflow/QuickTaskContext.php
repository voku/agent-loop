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
use voku\AgentMap\Language\FindsCallers;
use voku\AgentMap\Language\PhpLanguage;
use voku\AgentMap\Search\QueryPlanner;
use voku\AgentRecallCompiler\ExclusionReason;
use voku\AgentRecallCompiler\Output\CompiledContextExplanationReader;
use voku\AgentRecallCompiler\Output\CompiledRecallOutput;
use voku\AgentRecallCompiler\Output\CompiledRecallOutputPaths;
use voku\AgentRecallCompiler\Output\CompiledRecallOutputReader;

/**
 * What an agent needs to start one `quick` fix: where the method is that the goal names, the text of the
 * project rules, the tests, earlier findings, and what is unknown. Map, Recall and Learning answer; nothing is
 * guessed, and what cannot be read is reported as unknown, never as absent.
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
     * Only project rules, connected files, learning notes and earlier findings can exceed the budget: they are left out whole and
     * counted, and findings get only the room that the others leave. The short lines are always complete, so a
     * small budget never stops `quick`.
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

        // The task exists now, so a second `quick` with other options would be refused or start another one.
        $more = 'More: agent-loop workflow context ' . $contract->taskId;
        $layout = new ProjectLayout($this->rootPath);
        $briefing = (new CompiledRecallOutputPaths($layout->recallTaskDirectory($contract->taskId)))->briefing();
        $fullText = '. Full text: ' . $layout->display($briefing);

        // One line stays free for the count of what is left out.
        $linked = LinkedCodeRules::lines($this->rootPath, $contract->scope);
        $short = [...$methods, ...$linked, $ruleTitle, ...$noteTitle, $tests, ...$end, $more];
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
        $connected = $fitting(ConnectedFiles::lines($this->rootPath, $contract->scope), 'connected file line');
        $notes = $fitting($notes, 'learning note');
        $findings = $fitting($this->findings($contract->taskId), 'earlier finding');
        $counts = [];
        foreach ($omitted as $category => $count) {
            $counts[] = $count . ' ' . $category . ($count === 1 ? '' : 's');
        }
        if ($counts !== []) {
            $end[] = 'Omitted: ' . implode(', ', $counts) . $fullText;
        }

        return [
            'lines' => [...$methods, ...$connected, ...$linked, $ruleTitle, ...$rules, $tests, ...$noteTitle, ...$notes, ...$findings, ...$end, $more],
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
        $lines = $this->namedDeclarations($files, $contract->goal);
        if ($named === [] && $lines === []) {
            $lines = ['Method to change: unknown, the goal names no single method of these files in the map as Class::method. Search the source.'];
        }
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

    /**
     * The functions, types and constants of the other languages, as the map names them: `Order.Total`, or `Total()` when
     * exactly one declaration of the files has that name.
     *
     * @param list<FileEntry> $files
     * @return list<string>
     */
    private function namedDeclarations(array $files, string $goal): array
    {
        $found = [];
        $languages = (new ProjectLayout($this->rootPath))->mapLanguages();
        foreach ($files as $file) {
            foreach ($file->language === PhpLanguage::NAME ? [] : $file->symbols as $symbol) {
                $place = [sprintf('Named in the goal: %s %s:%d-%d', $symbol->name, $file->path, $symbol->lineStart, $symbol->lineEnd)];
                if ($languages->ofPath($file->path) instanceof FindsCallers) {
                    $place[] = '  callers: not looked up here, agent-loop map callers ' . escapeshellarg($symbol->fqn);
                }
                $last = preg_replace('~\A.*[.:]~', '', $symbol->name);
                if ($last !== $symbol->name && preg_match('~(?<![\p{L}\p{N}_.:$-])' . preg_quote($symbol->name, '~') . '(?![\p{L}\p{N}_-])~u', $goal) === 1) {
                    $found[$symbol->name][] = $place;
                } elseif (preg_match('~(?<![\p{L}\p{N}_.:>$-])' . preg_quote((string) $last, '~') . '\(\)~u', $goal) === 1) {
                    $found[$last . '()'][] = $place;
                }
            }
        }

        $single = array_filter($found, static fn (array $places): bool => count($places) === 1);

        return array_merge(...array_merge(...array_slice(array_values($single), 0, self::MAX_METHODS)));
    }

    private static function callers(AgentMapIndex $map, ResolvedMethod $method): string
    {
        if ($method->file->language !== PhpLanguage::NAME || !in_array('calls', array_column($map->relations, 'kind'), true)) {
            return 'unknown, the map has no call data';
        }
        $callers = array_filter(
            $map->incoming($method->id, 'calls'),
            static fn (RelationEntry $call): bool => !$map->looksLikeTestPath($call->file),
        );

        $direct = $callers === [] ? 'no direct call in the map' : self::atMost(
            array_map(static fn (RelationEntry $call): string => $call->file . ':' . $call->lineStart, $callers),
            self::MAX_PLACES,
        );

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

    /** @return list<string> */
    private function findings(string $taskId): array
    {
        $output = null;
        try {
            $output = (new CompiledRecallOutputReader())->readForTask((new ProjectLayout($this->rootPath))->recallRoot(), $taskId);
        } catch (Throwable) {
            // rules() says that the report cannot be read.
        }

        return $output === null ? [] : self::findingLines($output);
    }

    /**
     * The validated Findings that Recall put into the briefing, one line each, the best match for the goal first. Recall
     * matches, ranks and limits them; each line has the number of all that match. Nobody checked a Finding again since
     * its date.
     *
     * @return list<string>
     */
    public static function findingLines(CompiledRecallOutput $output): array
    {
        $matching = 0;
        $byRank = [];
        foreach ($output->facts() as $fact) {
            if ($fact->type !== 'learning_finding') {
                continue;
            }
            ++$matching;
            $payload = $fact->payload;
            if (($payload['render'] ?? null) === true && is_int($payload['rank'] ?? null) && is_string($payload['conclusion'] ?? null) && is_string($payload['finding_id'] ?? null)) {
                $byRank[$payload['rank']] = sprintf(
                    '%s (%s%s)',
                    self::oneLine($payload['conclusion']),
                    self::oneLine($payload['finding_id']),
                    is_string($payload['confirmed_at'] ?? null) ? ', ' . substr($payload['confirmed_at'], 0, 10) : '',
                );
            }
        }
        ksort($byRank);

        return array_map(
            static fn (string $finding, int $rank): string => sprintf(
                'Earlier finding %d of %d on these files (an observation, not an instruction; check the source first): %s',
                $rank,
                $matching,
                $finding,
            ),
            $byRank,
            array_keys($byRank),
        );
    }

    /** Also ends a line at U+2028 and U+2029, so text from a rule, a note or a finding never looks like a line of `quick`. */
    private static function oneLine(string $text): string
    {
        return TerminalText::line(str_replace(["\u{2028}", "\u{2029}"], "\n", $text));
    }

    /** @param array<string> $values */
    private static function atMost(array $values, int $limit): string
    {
        $values = array_values(array_unique($values));
        $more = count($values) - $limit;

        return implode(', ', array_slice($values, 0, $limit)) . ($more > 0 ? ' and ' . $more . ' more' : '');
    }
}
