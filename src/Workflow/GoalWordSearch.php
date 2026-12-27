<?php

declare(strict_types=1);

namespace voku\AgentLoop\Workflow;

use RuntimeException;
use voku\AgentLoop\Process\CommandProcessRunner;
use voku\AgentMap\Index\AgentMapIndex;
use voku\AgentMap\Search\ChunkExtractor;
use voku\AgentMap\Search\CodeChunk;
use voku\AgentMap\Search\SearchIndexStore;

/**
 * Where to look first when the goal of a task names no method: the methods and the tests that share most words
 * with it. agent-map searches, limited to the files of the task and the tests that name their classes. The
 * result is a reading order and no evidence.
 */
final readonly class GoalWordSearch
{
    /** More tests than this name a class only when the name is an ordinary word. */
    private const int MAX_TEST_FILES = 300;
    private const int GIT_TIMEOUT_SECONDS = 10;

    public function __construct(private string $rootPath)
    {
    }

    /**
     * @param list<string> $files
     * @return list<string> `Class::method path:start-end`
     */
    public function methods(AgentMapIndex $map, array $files, string $goal, int $limit): array
    {
        $bodies = array_values(array_filter(
            (new ChunkExtractor())->extract($map, $files),
            static fn (CodeChunk $chunk): bool => in_array($chunk->kind, [CodeChunk::KIND_METHOD_BODY, CodeChunk::KIND_FUNCTION_BODY], true),
        ));

        return array_map(
            static fn (array $row): string => sprintf('%s %s:%d-%d', $row['symbol_name'], $row['file_path'], $row['start_line'], $row['end_line']),
            $this->search($bodies, $goal, $limit),
        );
    }

    /**
     * All tests that name a class of the files: the test called like the class, then those with most words of
     * the goal.
     *
     * @param list<string> $files
     * @return list<string>
     */
    public function tests(AgentMapIndex $map, array $files, string $goal): array
    {
        $names = [];
        foreach ($files as $path) {
            foreach ($map->file($path)->symbols ?? [] as $symbol) {
                $name = substr($symbol->fqn, (int) strrpos('\\' . $symbol->fqn, '\\'));
                // `CartTest` names `Cart` also when it reaches it only through a helper.
                array_push($names, $name, $name . 'Test');
            }
        }
        if ($names === []) {
            return [];
        }

        $command = ['git', 'grep', '--untracked', '-l', '-z', '-w', '-F'];
        foreach (array_unique($names) as $name) {
            array_push($command, '-e', $name);
        }
        $result = (new CommandProcessRunner())->run([...$command, '--'], $this->rootPath, self::GIT_TIMEOUT_SECONDS);
        // 1 is no match.
        if ($result->exitCode > 1) {
            throw new RuntimeException('git grep cannot search the tests: ' . trim($result->stderr));
        }
        $tests = array_values(array_filter(
            explode("\0", $result->stdout),
            static fn (string $path): bool => $path !== '' && $map->looksLikeTestPath($path),
        ));
        if (count($tests) > self::MAX_TEST_FILES) {
            return [];
        }

        $chunks = [];
        foreach ($tests as $path) {
            $source = @file_get_contents($this->rootPath . '/' . $path);
            if ($source !== false) {
                $chunks[] = CodeChunk::create($path, CodeChunk::KIND_FILE_BODY, $path, basename($path), 1, 1, hash('sha256', $source), '', $source);
            }
        }

        $ownTests = array_filter($tests, static fn (string $path): bool => in_array(basename($path, '.php'), $names, true));

        return array_values(array_unique([...$ownTests, ...array_column($this->search($chunks, $goal, count($chunks)), 'file_path'), ...$tests]));
    }

    /**
     * @param list<CodeChunk> $chunks
     * @return list<array{symbol_name: string, file_path: string, start_line: int, end_line: int}>
     */
    private function search(array $chunks, string $goal, int $limit): array
    {
        if ($chunks === []) {
            return [];
        }

        $database = sys_get_temp_dir() . '/agent-loop-goal-words-' . bin2hex(random_bytes(8)) . '.sqlite';
        try {
            $store = new SearchIndexStore($database);
            $store->replaceChunks($chunks);

            return $store->searchLexical($goal, $limit);
        } finally {
            unset($store);
            @unlink($database);
        }
    }
}
