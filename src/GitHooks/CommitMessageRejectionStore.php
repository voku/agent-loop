<?php

declare(strict_types=1);

namespace voku\AgentLoop\GitHooks;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Throwable;

/**
 * Durable record of the last commit-msg refusal in a worktree, and its typed reader.
 *
 * A headless consumer (agent-loop-runner) sees only that `git commit` exited non-zero. This record
 * tells it, without parsing the hook's human output, which rule refused the message and what exactly
 * was staged at that moment. The `commit-msg` hook writes it on every rejection and removes it on
 * every other outcome, so a record never outlives a later accepted commit.
 *
 * The file lives in the repository's Git directory, resolved with `git rev-parse --git-path`. It is
 * therefore never committed, and a linked worktree has its own record. Writing is best effort: no
 * failure here may change the hook's exit code or output.
 */
final readonly class CommitMessageRejectionStore
{
    public const string SCHEMA = 'agent-loop.commit-msg-rejection';

    public const int SCHEMA_VERSION = 1;

    /** Path below the Git directory, as passed to `git rev-parse --git-path`. */
    public const string GIT_PATH = 'agent-loop-commit-msg-rejection.json';

    /**
     * Absolute path of the record for the worktree at $rootPath, or null outside a Git worktree.
     */
    public static function path(string $rootPath): ?string
    {
        $path = self::git($rootPath, ['rev-parse', '--git-path', self::GIT_PATH]);
        if ($path === null || $path === '') {
            return null;
        }

        return str_starts_with($path, '/') ? $path : rtrim($rootPath, '/') . '/' . $path;
    }

    /**
     * Record a rejection verdict. Never throws and never prints; returns whether the record was written.
     */
    public static function record(string $rootPath, CommitMessageVerdict $verdict): bool
    {
        if ($verdict->isAccepted()) {
            return false;
        }

        $temporary = null;

        try {
            $path = self::path($rootPath);
            if ($path === null) {
                return false;
            }

            $json = json_encode([
                'schema' => self::SCHEMA,
                'schema_version' => self::SCHEMA_VERSION,
                'verdict' => $verdict->kind->value,
                'required_section' => $verdict->requiredSection,
                'head' => self::objectId(self::git($rootPath, ['rev-parse', '--verify', '-q', 'HEAD'])),
                'staged_tree' => self::currentStagedTree($rootPath),
                'violations' => $verdict->violations,
                'recorded_at' => (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format(DateTimeInterface::ATOM),
            ], \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_INVALID_UTF8_SUBSTITUTE | \JSON_THROW_ON_ERROR);

            $temporary = $path . '.' . bin2hex(random_bytes(6)) . '.tmp';
            if (@file_put_contents($temporary, $json . "\n") === false || !@rename($temporary, $path)) {
                return false;
            }
            $temporary = null;

            return true;
        } catch (Throwable) {
            return false;
        } finally {
            if ($temporary !== null && is_file($temporary)) {
                @unlink($temporary);
            }
        }
    }

    /**
     * Remove any earlier record. Never throws and never prints.
     */
    public static function clear(string $rootPath): void
    {
        try {
            $path = self::path($rootPath);
            if ($path !== null && is_file($path)) {
                @unlink($path);
            }
        } catch (Throwable) {
            // Best effort: a stale record is caught by its HEAD and staged-tree identity.
        }
    }

    /**
     * The last recorded refusal, a typed unreadable state, or null when no record exists.
     *
     * An unknown schema or version, malformed JSON or a field of the wrong shape is reported as
     * {@see UnreadableCommitMessageRejection}; nothing in such a file is used.
     */
    public static function latest(string $rootPath): CommitMessageRejection|UnreadableCommitMessageRejection|null
    {
        $path = self::path($rootPath);
        if ($path === null || !file_exists($path)) {
            return null;
        }

        $content = is_file($path) ? @file_get_contents($path) : false;
        if (!is_string($content)) {
            return new UnreadableCommitMessageRejection(UnreadableCommitMessageRejection::UNREADABLE_FILE, 'The record is not a readable file.', $path);
        }

        $decoded = json_decode($content, true);
        if (!is_array($decoded) || array_is_list($decoded)) {
            return new UnreadableCommitMessageRejection(UnreadableCommitMessageRejection::MALFORMED_JSON, 'The record is not a JSON object.', $path);
        }

        if (($decoded['schema'] ?? null) !== self::SCHEMA || ($decoded['schema_version'] ?? null) !== self::SCHEMA_VERSION) {
            return new UnreadableCommitMessageRejection(
                UnreadableCommitMessageRejection::UNSUPPORTED_SCHEMA,
                'Expected schema ' . self::SCHEMA . ' version ' . self::SCHEMA_VERSION . '.',
                $path,
            );
        }

        $kind = is_string($decoded['verdict'] ?? null) ? CommitMessageVerdictKind::tryFrom($decoded['verdict']) : null;
        if ($kind === null || $kind === CommitMessageVerdictKind::ACCEPTED) {
            return self::invalid('verdict', $path);
        }

        $requiredSection = $decoded['required_section'] ?? null;
        if ($requiredSection !== null && !is_string($requiredSection)) {
            return self::invalid('required_section', $path);
        }
        if ($kind === CommitMessageVerdictKind::REASON_MISSING && ($requiredSection === null || $requiredSection === '')) {
            return self::invalid('required_section', $path);
        }

        $head = $decoded['head'] ?? null;
        if ($head !== null && (!is_string($head) || self::objectId($head) === null)) {
            return self::invalid('head', $path);
        }

        $stagedTree = $decoded['staged_tree'] ?? null;
        if ($stagedTree !== null && (!is_string($stagedTree) || self::objectId($stagedTree) === null)) {
            return self::invalid('staged_tree', $path);
        }

        $violations = $decoded['violations'] ?? null;
        if (!is_array($violations) || $violations === [] || !array_is_list($violations)) {
            return self::invalid('violations', $path);
        }
        $lines = [];
        foreach ($violations as $violation) {
            if (!is_string($violation)) {
                return self::invalid('violations', $path);
            }
            $lines[] = $violation;
        }

        $recordedAt = $decoded['recorded_at'] ?? null;
        if (!is_string($recordedAt) || DateTimeImmutable::createFromFormat(DateTimeInterface::ATOM, $recordedAt) === false) {
            return self::invalid('recorded_at', $path);
        }

        return new CommitMessageRejection(self::SCHEMA_VERSION, $kind, $requiredSection, $head, $stagedTree, $lines, $recordedAt, $path);
    }

    /**
     * `git write-tree` of the index Git uses for $rootPath, or null when it cannot be written
     * (for example with unmerged entries).
     *
     * Inside a hook, Git points `GIT_INDEX_FILE` at the index being committed, which this inherits.
     */
    public static function currentStagedTree(string $rootPath): ?string
    {
        return self::objectId(self::git($rootPath, ['write-tree']));
    }

    /**
     * Whether the current index still has the staged-tree identity recorded at the refusal.
     *
     * False, never a guess, when either side is unknown. HEAD is not compared; a consumer that needs
     * the same parent too compares {@see CommitMessageRejection::$head} itself.
     */
    public static function stagedTreeMatches(string $rootPath, CommitMessageRejection $rejection): bool
    {
        if ($rejection->stagedTree === null) {
            return false;
        }

        return self::currentStagedTree($rootPath) === $rejection->stagedTree;
    }

    private static function invalid(string $field, string $path): UnreadableCommitMessageRejection
    {
        return new UnreadableCommitMessageRejection(
            UnreadableCommitMessageRejection::INVALID_RECORD,
            'Field ' . $field . ' is missing or malformed.',
            $path,
        );
    }

    private static function objectId(?string $value): ?string
    {
        return $value !== null && preg_match('/^(?:[0-9a-f]{40}|[0-9a-f]{64})$/D', $value) === 1 ? $value : null;
    }

    /**
     * @param non-empty-list<string> $arguments
     */
    private static function git(string $rootPath, array $arguments): ?string
    {
        if (!is_dir($rootPath)) {
            return null;
        }

        $process = @proc_open(
            array_merge(['git', '-C', $rootPath], $arguments),
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        if (!is_resource($process)) {
            return null;
        }

        $stdout = stream_get_contents($pipes[1]);
        stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        if (proc_close($process) !== 0 || !is_string($stdout)) {
            return null;
        }

        return rtrim($stdout, "\r\n");
    }
}
