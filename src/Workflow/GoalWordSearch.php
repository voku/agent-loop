<?php

declare(strict_types=1);

namespace voku\AgentLoop\Workflow;

use RuntimeException;
use Throwable;
use voku\AgentLoop\Process\CommandProcessRunner;
use voku\AgentMap\Index\AgentMapIndex;
use voku\AgentMap\IO\SourceLanguage;
use voku\AgentMap\Search\ChunkExtractor;
use voku\AgentMap\Search\CodeChunk;
use voku\AgentMap\Search\SearchIndexStore;

/**
 * Where to look first when the goal of a task names no method: the methods and the tests that match its words
 * best. agent-map searches, limited to the files of the task and the tests that name their classes. The result
 * is a reading order and no evidence. Names come from the repository, so print them as untrusted text.
 */
final readonly class GoalWordSearch
{
    /** More tests than this name a class only when the name is an ordinary word. */
    private const int MAX_TEST_FILES = 300;
    private const int MAX_TEST_BYTES = 256 * 1024;
    private const int GIT_TIMEOUT_SECONDS = 10;

    /** @param string $rootPath where the files of the map and the tests are read */
    public function __construct(private string $rootPath)
    {
    }

    /**
     * Methods of a test only when the task has no other file.
     *
     * @param list<string> $files
     * @return list<string> `Class::method path:start-end`
     */
    public function methods(AgentMapIndex $map, array $files, string $goal, int $limit): array
    {
        $sources = array_values(array_filter($files, static fn (string $path): bool => !$map->looksLikeTestPath($path)));
        // The extractor skips a file whose text is not the one that the map read.
        $here = new AgentMapIndex($map->schemaVersion, $this->rootPath, $map->backend, $map->files);
        $bodies = array_values(array_filter(
            (new ChunkExtractor())->extract($here, $sources === [] ? $files : $sources),
            static fn (CodeChunk $chunk): bool => in_array($chunk->kind, [CodeChunk::KIND_METHOD_BODY, CodeChunk::KIND_FUNCTION_BODY], true),
        ));

        return array_map(
            static fn (array $row): string => sprintf('%s %s:%d-%d', $row['symbol_name'], $row['file_path'], $row['start_line'], $row['end_line']),
            $this->search($bodies, $goal, $limit),
        );
    }

    /**
     * All tests that name a class of the files: the test called like the class, then the best matches with the
     * goal.
     *
     * @param list<string> $files
     * @return list<string>
     */
    public function tests(AgentMapIndex $map, array $files, string $goal): array
    {
        $names = $ownNames = $types = [];
        foreach ($files as $path) {
            $file = $map->file($path);
            if ($file === null) {
                continue;
            }
            foreach ($file->symbols as $symbol) {
                // `Shop\Cart` in PHP, `src/cart.ts#Cart` in TypeScript.
                $name = (string) preg_replace('/^.*[\\\\#]/s', '', $symbol->fqn);
                if ($name !== '' && $name !== 'default') {
                    // `CartTest` names `Cart` also when it reaches it only through a helper.
                    array_push($names, $name, $name . 'Test');
                    $ownNames[] = $name . 'Test';
                    array_push($types, ...SourceLanguage::EXTENSIONS[$file->language] ?? []);
                }
            }
        }
        if ($names === []) {
            return [];
        }

        $command = ['git', 'grep', '--untracked', '--no-recurse-submodules', '--no-full-name', '--no-color', '-l', '-z', '-w', '-F'];
        foreach (array_unique($names) as $name) {
            array_push($command, '-e', $name);
        }
        $types = array_map(static fn (string $extension): string => '*' . $extension, array_values(array_unique($types)));
        $result = (new CommandProcessRunner())->run([...$command, '--', ...$types], $this->rootPath, self::GIT_TIMEOUT_SECONDS);
        // 1 is no match.
        if ($result->exitCode > 1 || $result->timedOut) {
            throw new RuntimeException('git grep cannot search the tests: ' . trim($result->stderr));
        }
        $tests = array_values(array_filter(
            explode("\0", $result->stdout),
            static fn (string $path): bool => $path !== '' && $map->looksLikeTestPath($path),
        ));
        $ownTests = array_values(array_filter($tests, static fn (string $path): bool => in_array(pathinfo($path, PATHINFO_FILENAME), $ownNames, true)));
        if (count($tests) > self::MAX_TEST_FILES) {
            return $ownTests;
        }

        $chunks = [];
        foreach ($tests as $path) {
            $source = @file_get_contents($this->rootPath . '/' . $path, length: self::MAX_TEST_BYTES);
            if ($source !== false) {
                $chunks[] = CodeChunk::create($path, CodeChunk::KIND_FILE_BODY, $path, basename($path), 1, 1, hash('sha256', $source), '', $source);
            }
        }
        $ranked = [];
        try {
            $ranked = array_column($this->search($chunks, $goal, count($chunks)), 'file_path');
        } catch (Throwable) {
            // Git found the tests; only their order is by path then.
        }

        return array_values(array_unique([...$ownTests, ...$ranked, ...$tests]));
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

        // tempnam() creates the file readable for this user only: it will hold source text.
        $directory = sys_get_temp_dir();
        $database = is_dir($directory) && is_writable($directory) ? tempnam($directory, 'agent-loop-goal-words-' . getmypid() . '-') : false;
        if ($database === false) {
            throw new RuntimeException('No temporary file for the search in ' . $directory);
        }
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
