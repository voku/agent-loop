<?php

declare(strict_types=1);

namespace voku\AgentLoop\GitHooks;

use InvalidArgumentException;

/**
 * Configuration for the package-owned `pre-commit`, `commit-msg` and `post-commit` runners.
 *
 * The mechanics - which files Git staged, how to batch them, when to skip a merge
 * commit, how a commit header is shaped - are the same in every repository and live
 * in this package. What differs per project is the list of check commands and the
 * exact commit convention, so those are data in `.agent-loop/githooks.json`.
 */
final readonly class GitHookConfig
{
    public const string DEFAULT_PATH = '.agent-loop/githooks.json';

    /**
     * @param list<string>                                                 $filePatterns
     * @param list<string>                                                 $excludePaths
     * @param list<array{name: string, command: string, optional: bool, per_file: bool}> $checks
     * @param list<array{pattern: string, message: string}>                $forbiddenPatterns
     * @param list<string>                                                 $vaguePhrases
     * @param list<string>                                                 $sectionHeaders
     * @param array{pass: list<string>, fail: list<string>}                $commitMessageExamples
     * @param list<array<string, mixed>>                                   $postCommitCheckEntries raw `post_commit.checks`, parsed only by postCommitChecks()
     * @param int<1, max>                                                  $batchSize
     */
    private function __construct(
        public bool $skipMergeCommits,
        public array $filePatterns,
        public array $excludePaths,
        public int $batchSize,
        public array $checks,
        public string $headerPattern,
        public string $headerHint,
        public ?string $trivialHeaderPattern,
        public array $forbiddenPatterns,
        public ?string $requiredSection,
        public array $vaguePhrases,
        public int $vagueWordThreshold,
        public array $commitMessageExamples,
        public array $sectionHeaders,
        public array $postCommitCheckEntries = [],
    ) {
    }

    public static function load(string $rootPath, ?string $configPath = null): self
    {
        $path = $configPath ?? self::DEFAULT_PATH;
        $absolutePath = str_starts_with($path, '/') ? $path : rtrim($rootPath, '/') . '/' . $path;
        if (!is_file($absolutePath)) {
            return self::fromArray([]);
        }

        $content = file_get_contents($absolutePath);
        if (!is_string($content)) {
            throw new InvalidArgumentException('Unable to read git hook configuration: ' . $absolutePath);
        }

        $decoded = json_decode($content, true);
        if (!is_array($decoded)) {
            throw new InvalidArgumentException('Git hook configuration is not valid JSON: ' . $absolutePath);
        }

        /** @var array<string, mixed> $decoded */
        return self::fromArray($decoded);
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $preCommit = is_array($data['pre_commit'] ?? null) ? $data['pre_commit'] : [];
        $commitMessage = is_array($data['commit_msg'] ?? null) ? $data['commit_msg'] : [];
        $postCommit = is_array($data['post_commit'] ?? null) ? $data['post_commit'] : [];

        return new self(
            (bool) ($preCommit['skip_merge_commits'] ?? true),
            self::stringList($preCommit['file_patterns'] ?? ['*.php']),
            self::stringList($preCommit['exclude_paths'] ?? []),
            max(1, (int) ($preCommit['batch_size'] ?? 500)),
            self::checks($preCommit['checks'] ?? []),
            is_string($commitMessage['header_pattern'] ?? null) ? $commitMessage['header_pattern'] : '',
            is_string($commitMessage['header_hint'] ?? null) ? $commitMessage['header_hint'] : '',
            is_string($commitMessage['trivial_header_pattern'] ?? null) ? $commitMessage['trivial_header_pattern'] : null,
            self::forbiddenPatterns($commitMessage['forbidden_patterns'] ?? []),
            is_string($commitMessage['required_section'] ?? null) ? $commitMessage['required_section'] : null,
            self::stringList($commitMessage['vague_phrases'] ?? []),
            max(0, (int) ($commitMessage['vague_word_threshold'] ?? 8)),
            self::commitMessageExamples($commitMessage['examples'] ?? []),
            // The other headers of the commit template: one of them ends the required section even when
            // it carries text on the same line. Unset means the shipped template's `EVIDENCE`.
            self::stringList($commitMessage['section_headers'] ?? ['EVIDENCE']),
            // Same shape as pre_commit.checks; run once after each commit and only reported.
            self::rawEntries($postCommit['checks'] ?? []),
        );
    }

    /**
     * The declared post-commit checks, parsed on demand. Only the post-commit hook calls this, so a malformed
     * `post_commit` entry cannot change what the pre-commit, commit-msg or verify commands read.
     *
     * @throws InvalidArgumentException when an entry is not a valid check
     *
     * @return list<array{name: string, command: string, optional: bool, per_file: bool}>
     */
    public function postCommitChecks(): array
    {
        return self::checks($this->postCommitCheckEntries);
    }

    /**
     * Whether the configuration at the default path declares post-commit checks, which is when the setup commands
     * install the managed `post-commit` wrapper. An unreadable or invalid configuration throws: which hooks to install
     * is then unknown, so the sync refuses with the configuration error instead of guessing.
     *
     * @throws InvalidArgumentException when the configuration cannot be read or is not valid JSON
     */
    public static function declaresPostCommitChecks(string $rootPath): bool
    {
        return self::load($rootPath)->postCommitCheckEntries !== [];
    }

    /**
     * @return list<string>
     */
    private static function stringList(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }

        $entries = [];
        foreach ($value as $entry) {
            if (is_string($entry) && $entry !== '') {
                $entries[] = $entry;
            }
        }

        return $entries;
    }

    /** @return list<array<string, mixed>> the array entries of a check list, unparsed */
    private static function rawEntries(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }

        /** @var list<array<string, mixed>> $entries */
        $entries = array_values(array_filter($value, is_array(...)));

        return $entries;
    }

    /**
     * @return list<array{name: string, command: string, optional: bool, per_file: bool}>
     */
    private static function checks(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }

        $checks = [];
        foreach ($value as $entry) {
            if (!is_array($entry)) {
                continue;
            }

            /** @var array<string, mixed> $entry */
            $resolved = CheckCommandFactory::create($entry);

            $name = $entry['name'] ?? null;
            $checks[] = [
                'name' => is_string($name) && $name !== '' ? $name : $resolved['command'],
                'command' => $resolved['command'],
                'optional' => (bool) ($entry['optional'] ?? false),
                'per_file' => $resolved['per_file'],
            ];
        }

        return $checks;
    }

    /**
     * Messages the commit convention must accept (`pass`) and reject (`fail`), kept next to the rules
     * so that `githooks verify` can prove the rules still do what the project says they do.
     *
     * @return array{pass: list<string>, fail: list<string>}
     */
    private static function commitMessageExamples(mixed $value): array
    {
        if (!is_array($value)) {
            return ['pass' => [], 'fail' => []];
        }

        return [
            'pass' => self::stringList($value['pass'] ?? []),
            'fail' => self::stringList($value['fail'] ?? []),
        ];
    }

    /**
     * @return list<array{pattern: string, message: string}>
     */
    private static function forbiddenPatterns(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }

        $patterns = [];
        foreach ($value as $entry) {
            if (!is_array($entry)) {
                continue;
            }

            $pattern = $entry['pattern'] ?? null;
            if (!is_string($pattern) || $pattern === '') {
                continue;
            }

            $message = $entry['message'] ?? null;
            $patterns[] = [
                'pattern' => $pattern,
                'message' => is_string($message) && $message !== '' ? $message : 'forbidden pattern found: ' . $pattern,
            ];
        }

        return $patterns;
    }
}
