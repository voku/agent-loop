<?php

declare(strict_types=1);

namespace voku\AgentLoop\Workflow;

use RuntimeException;
use voku\AgentLoop\Execution\CandidateWorkspaceIdentity;
use voku\AgentLoop\Process\CommandProcessResult;
use voku\AgentLoop\Process\CommandProcessRunner;
use voku\AgentLoop\Process\GitLocationEnvironment;
use voku\AgentLoop\ProjectLayout;

final readonly class HumanReviewDiffCollector
{
    private const int COMMAND_TIMEOUT_SECONDS = 30;

    public function __construct(private string $rootPath)
    {
    }

    public function collect(TaskContract $contract): HumanReviewDiff
    {
        if ($contract->baseCommit === null) {
            return HumanReviewDiff::unavailable(
                null,
                'Contract has no base commit; Git change orientation cannot be derived without guessing a baseline.',
            );
        }

        // The diff shows the content finish observes: a bound registered worktree under finish --workspace (#1487).
        $root = realpath(ObservedWorkspace::contentRoot($this->rootPath));
        if ($root === false || !is_dir($root)) {
            return HumanReviewDiff::unavailable($contract->baseCommit, 'Project root is unavailable.');
        }

        $base = $contract->baseCommit;
        $runner = new CommandProcessRunner();
        // Git discovers the repository from $root: an inherited GIT_DIR or GIT_WORK_TREE would diff another one (#1487).
        $environment = GitLocationEnvironment::withoutRepositoryLocation();
        try {
            $verified = $runner->run(
                ['git', 'rev-parse', '--verify', $base . '^{commit}'],
                $root,
                self::COMMAND_TIMEOUT_SECONDS,
                environment: $environment,
            );
        } catch (RuntimeException) {
            return HumanReviewDiff::unavailable($base, 'Git could not verify the Contract base commit.');
        }
        if ($verified->exitCode !== 0) {
            return HumanReviewDiff::unavailable($base, 'Contract base commit is not available in this Git checkout.');
        }

        $scope = $contract->scope;
        $layout = new ProjectLayout($root);
        $stateRoot = $layout->display($layout->stateRoot());
        try {
            $changedBefore = (new FastPathScopeBaseline($this->rootPath))->unchangedSinceStart($contract);
        } catch (RuntimeException) {
            return HumanReviewDiff::unavailable($base, 'The execution plan, which says in which worktree the task worked, is unreadable.');
        }
        try {
            // A moved file counts under its old name, too: `--find-renames` would list only the new one.
            $allTrackedNames = $runner->run(
                ['git', 'diff', '--name-only', '-z', '--no-ext-diff', '--no-renames', $base, '--'],
                $root,
                self::COMMAND_TIMEOUT_SECONDS,
                environment: $environment,
            );
            // A staged or committed change counts, too, when the working tree no longer has it. HEAD can stand before the
            // base, for example between `git reset --soft HEAD~1` and the next commit; then it holds no change of the task.
            $descends = $runner->run(['git', 'merge-base', '--is-ancestor', $base, 'HEAD'], $root, self::COMMAND_TIMEOUT_SECONDS, environment: $environment);
            $recordedNames = array_map(
                static fn (array $side): CommandProcessResult => $runner->run(
                    ['git', 'diff', '--name-only', '-z', '--no-ext-diff', '--no-renames', ...$side, '--'],
                    $root,
                    self::COMMAND_TIMEOUT_SECONDS,
                    environment: $environment,
                ),
                $descends->exitCode === 0 ? [['--cached', $base], [$base, 'HEAD']] : [['--cached', $base]],
            );
            // The files whose working tree content is not the one that is staged, and not the one of HEAD.
            $differingNames = $changedBefore === [] ? [] : array_map(
                static fn (array $side): CommandProcessResult => $runner->run(
                    ['git', 'diff', '--name-only', '-z', '--no-ext-diff', '--no-renames', ...$side, '--'],
                    $root,
                    self::COMMAND_TIMEOUT_SECONDS,
                    environment: $environment,
                ),
                $descends->exitCode === 0 ? [[], ['HEAD']] : [[]],
            );
            $allUntrackedNames = $runner->run(
                ['git', 'ls-files', '--others', '--exclude-standard', '-z', '--'],
                $root,
                self::COMMAND_TIMEOUT_SECONDS,
                environment: $environment,
            );
            $trackedPatch = $runner->run(
                ['git', 'diff', '--no-ext-diff', '--no-color', '--find-renames', $base, '--', ...$scope],
                $root,
                self::COMMAND_TIMEOUT_SECONDS,
                environment: $environment,
            );
            // The patch is for reading: a project's `-diff` or `textconv` hides lines in it. These counts are the content's.
            $trackedCounts = $runner->run(
                ['git', 'diff', '--numstat', '-z', '--no-ext-diff', '--no-textconv', '--find-renames', $base, '--', ...$scope],
                $root,
                self::COMMAND_TIMEOUT_SECONDS,
                environment: $environment,
            );
            $scopedUntrackedNames = $runner->run(
                ['git', 'ls-files', '--others', '--exclude-standard', '-z', '--', ...$scope],
                $root,
                self::COMMAND_TIMEOUT_SECONDS,
                environment: $environment,
            );
        } catch (RuntimeException) {
            return HumanReviewDiff::unavailable($base, 'Git could not derive the review change orientation.');
        }

        if (
            $allTrackedNames->exitCode !== 0
            || array_filter([...$recordedNames, ...$differingNames], static fn (CommandProcessResult $names): bool => $names->exitCode !== 0) !== []
            || $allUntrackedNames->exitCode !== 0
            || $trackedPatch->exitCode !== 0
            || $trackedCounts->exitCode !== 0
            || $scopedUntrackedNames->exitCode !== 0
        ) {
            return HumanReviewDiff::unavailable($base, 'Git could not derive the review change orientation.');
        }

        $names = array_map(static fn (CommandProcessResult $names): array => self::nulList($names->stdout), [$allTrackedNames, ...$recordedNames]);
        $tracked = self::visibleChangedPaths(array_values(array_unique(array_merge(...$names))), $scope, $stateRoot);
        $untracked = self::visibleChangedPaths(self::nulList($allUntrackedNames->stdout), $scope, $stateRoot);
        $scopedUntracked = self::nulList($scopedUntrackedNames->stdout);
        $changed = array_values(array_unique([...$tracked, ...$untracked]));
        sort($changed, SORT_STRING);
        sort($untracked, SORT_STRING);

        // A recorded change that the working tree does not show was not there before the task, as far as agent-loop knows.
        foreach ($recordedNames as $index => $recorded) {
            if (isset($differingNames[$index])) {
                $changedBefore = array_diff($changedBefore, array_intersect(
                    self::nulList($recorded->stdout),
                    [...self::nulList($differingNames[$index]->stdout), ...self::nulList($allUntrackedNames->stdout)],
                ));
            }
        }

        $patch = rtrim($trackedPatch->stdout, "\n");
        $lineCounts = self::numstat($trackedCounts->stdout);
        foreach ($scopedUntracked as $path) {
            $lineCounts[$path] = self::untrackedLines($root . '/' . $path);
            $untrackedPatch = $this->untrackedPatch($root, $path);
            if ($untrackedPatch === '') {
                continue;
            }
            $patch .= ($patch === '' ? '' : "\n\n") . $untrackedPatch;
        }

        return new HumanReviewDiff(
            available: true,
            baseCommit: $base,
            changedFiles: $changed,
            untrackedFiles: $untracked,
            patch: $patch,
            lineCounts: $lineCounts,
            changedBeforeTask: array_values(array_intersect($changed, $changedBefore)),
        );
    }

    /**
     * The files of `git diff --numstat -z`: `added TAB removed TAB path NUL`, and for a renamed file an empty path that
     * its old and its new name follow. Git writes `-` for a file that it does not compare line by line.
     *
     * @return array<string, int|null>
     */
    private static function numstat(string $output): array
    {
        $fields = explode("\0", $output);
        $counts = [];
        for ($index = 0, $length = count($fields); $index < $length; ++$index) {
            if ($fields[$index] === '') {
                continue;
            }
            [$added, $removed, $path] = array_pad(explode("\t", $fields[$index], 3), 3, '');
            if ($path === '') {
                $path = $fields[$index += 2] ?? '';
            }
            $counts[$path] = ctype_digit($added) && ctype_digit($removed) ? (int) $added + (int) $removed : null;
        }

        return $counts;
    }

    /** The lines Git would count for a new file; null when it is binary or cannot be read. */
    private static function untrackedLines(string $path): ?int
    {
        if (is_link($path)) {
            return 1;
        }
        $content = is_file($path) ? file_get_contents($path) : false;
        if ($content === false || str_contains($content, "\0")) {
            return null;
        }

        return substr_count($content, "\n") + ($content === '' || str_ends_with($content, "\n") ? 0 : 1);
    }

    /** @return list<string> */
    private static function nulList(string $value): array
    {
        $items = array_values(array_filter(
            explode("\0", $value),
            static fn (string $item): bool => $item !== '',
        ));
        sort($items, SORT_STRING);

        return $items;
    }

    /**
     * Workflow-generated state is not an application change and must not make
     * the review projection observe itself on a second render. A Contract can
     * still explicitly review a state-root path by naming that path directly;
     * broad scope such as `.` does not promote generated workflow state into
     * implementation content. The repository configuration below the state root
     * is no generated state: a change to it is always shown
     * ({@see CandidateWorkspaceIdentity::REPOSITORY_CONFIGURATION}).
     *
     * The task-transparency scope coverage applies the same rule, so both views
     * count the same changed files against the Contract scope.
     *
     * @param list<string> $paths
     * @param list<string> $scope
     * @return list<string>
     */
    public static function visibleChangedPaths(array $paths, array $scope, string $stateRoot): array
    {
        return array_values(array_filter(
            $paths,
            static fn (string $path): bool => in_array($path, CandidateWorkspaceIdentity::REPOSITORY_CONFIGURATION, true)
                || !self::inside($path, $stateRoot)
                || self::explicitStateScopeContains($path, $scope, $stateRoot),
        ));
    }

    /** @param list<string> $scope */
    private static function explicitStateScopeContains(string $path, array $scope, string $stateRoot): bool
    {
        foreach ($scope as $entry) {
            $entry = trim(str_replace('\\', '/', $entry), '/');
            if ($entry === '' || $entry === '.' || !self::inside($entry, $stateRoot)) {
                continue;
            }
            if ($path === $entry || str_starts_with($path, $entry . '/')) {
                return true;
            }
        }

        return false;
    }

    private static function inside(string $path, string $root): bool
    {
        $normalizedRoot = str_replace('\\', '/', $root);
        if (
            $normalizedRoot === ''
            || str_starts_with($normalizedRoot, '/')
            || preg_match('/^[A-Za-z]:\//', $normalizedRoot) === 1
        ) {
            return false;
        }

        $path = trim(str_replace('\\', '/', $path), '/');
        $root = trim($normalizedRoot, '/');

        return $path === $root || str_starts_with($path, $root . '/');
    }

    private function untrackedPatch(string $root, string $path): string
    {
        $absolute = $root . '/' . $path;
        if (!is_file($absolute) || is_link($absolute)) {
            return '';
        }

        $content = file_get_contents($absolute);
        if ($content === false) {
            return '';
        }

        $displayPath = self::patchPath($path);
        $header = "diff --git a/{$displayPath} b/{$displayPath}\n"
            . "new file mode untracked\n"
            . "--- /dev/null\n"
            . "+++ b/{$displayPath}\n";

        if (str_contains($content, "\0") || preg_match('//u', $content) !== 1) {
            return $header . "Binary files /dev/null and b/{$displayPath} differ";
        }

        $normalized = str_replace(["\r\n", "\r"], "\n", $content);
        $lines = $normalized === '' ? [] : explode("\n", $normalized);
        $endsWithNewline = $normalized !== '' && str_ends_with($normalized, "\n");
        if ($endsWithNewline) {
            array_pop($lines);
        }

        $body = $header . sprintf("@@ -0,0 +1,%d @@\n", count($lines));
        foreach ($lines as $line) {
            $body .= '+' . $line . "\n";
        }
        if (!$endsWithNewline && $normalized !== '') {
            $body .= "\\ No newline at end of file\n";
        }

        return rtrim($body, "\n");
    }

    private static function patchPath(string $path): string
    {
        if (preg_match('/^[A-Za-z0-9._\/-]+$/', $path) === 1) {
            return $path;
        }

        $encoded = json_encode($path, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return is_string($encoded) ? $encoded : '[unprintable-path]';
    }
}
