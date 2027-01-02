<?php

declare(strict_types=1);

namespace voku\AgentLoop\Workflow;

use RuntimeException;
use voku\AgentLoop\GitWorkTree;
use voku\AgentLoop\ProjectLayout;
use voku\AgentSession\ValidationEvidence;
use voku\AgentSession\ValidationStatus;

/**
 * What commits changed outside the approved scope since a validation passed.
 *
 * The implementation snapshot identifies the files of the scope only. A merge or a commit of another task can change
 * a file the command reads and break it while that snapshot stays the same, so such a pass does not count and finish
 * runs the command again. What is not committed is not looked at: in a shared checkout it belongs to other tasks that
 * are still being worked on, and it would end every pass.
 */
final class PassOutsideScope
{
    /** Read on first use: most tasks have no pass to compare. Null without Git or without a commit. */
    private string|false|null $headCommit = false;

    public function __construct(private readonly string $rootPath, private readonly TaskContract $contract)
    {
    }

    /**
     * Why this pass does not describe the checked-out commit, or null when it does or when the result is no pass.
     *
     * A pass without its own commit was recorded by an older version or by a host. All that is known is that it is
     * younger than the Contract, so it counts while nothing else was committed since the Contract's base commit.
     *
     * @param ValidationEvidence       $evidence the latest result of its command on the current snapshot
     * @param list<ValidationEvidence> $all      every result of the Session, oldest first
     */
    public function outdated(ValidationEvidence $evidence, array $all): ?string
    {
        if ($evidence->status !== ValidationStatus::PASSED) {
            return null;
        }
        $repeated = $this->earlierCommandRunSince($evidence, $all);
        if ($repeated !== null) {
            return 'finish ran `' . $repeated . '` after its pass, and it may depend on that command';
        }
        $observed = $evidence->headCommit ?? $this->contract->baseCommit;
        if ($observed === null) {
            return null;
        }
        $contentRoot = ObservedWorkspace::contentRoot($this->rootPath);
        if ($this->headCommit === false) {
            $this->headCommit = GitWorkTree::headCommit($contentRoot);
        }
        if ($this->headCommit === $observed || ($this->headCommit === null && $evidence->headCommit === null)) {
            return null;
        }
        $changed = $this->headCommit === null ? null : GitWorkTree::changedPathsBetween($contentRoot, $observed, $this->headCommit, [...$this->contract->scope, ...$this->bookkeeping()]);
        if ($changed === null) {
            return 'it cannot be compared with commit ' . $observed . ', on which it passed';
        }
        if ($changed === []) {
            return null;
        }

        return sprintf(
            'commits after its pass changed %d file%s outside the approved scope: %s%s',
            count($changed),
            count($changed) === 1 ? '' : 's',
            mb_scrub(implode(', ', array_slice($changed, 0, 3)), 'UTF-8'),
            count($changed) > 3 ? ', ...' : '',
        );
    }

    /**
     * The command declared before this one that finish ran after this pass. finish runs the commands in the declared
     * order, so that happens only when it repeated the earlier one, such as `composer install` after another branch
     * changed the lock file. A pass that a host recorded has no such order.
     *
     * @param list<ValidationEvidence> $all
     */
    private function earlierCommandRunSince(ValidationEvidence $pass, array $all): ?string
    {
        if (!in_array($pass->recordedBy, [WorkflowValidationRunner::RECORDED_BY, WorkflowValidationRunner::RECORDED_BY_REUSED], true)) {
            return null;
        }
        $earlier = array_slice($this->contract->validation, 0, (int) array_search($pass->command, $this->contract->validation, true));
        foreach (array_reverse($all) as $later) {
            if ($later->contractRevision !== $pass->contractRevision || $later->implementationSnapshot !== $pass->implementationSnapshot) {
                continue;
            }
            if ($later->command === $pass->command) {
                return null;
            }
            if ($later->recordedBy === WorkflowValidationRunner::RECORDED_BY && in_array($later->command, $earlier, true)) {
                return $later->command;
            }
        }

        return null;
    }

    /**
     * Cards, learnings and the state of Agent Loop, which the workflow itself writes while a task is open.
     *
     * @return list<string>
     */
    private function bookkeeping(): array
    {
        $root = rtrim(str_replace('\\', '/', (string) realpath($this->rootPath)), '/');
        $layout = new ProjectLayout($root);
        $paths = [$layout->stateRoot(), $layout->learningRoot()];
        try {
            $paths[] = $layout->boardRoot() . '/todo';
        } catch (RuntimeException) {
            // An unreadable board is reported by its own check; its cards then count as other files.
        }
        $relative = [];
        foreach ($paths as $path) {
            // Git refuses a path outside the repository, also one that is written as "../".
            $path = str_replace('\\', '/', realpath($path) ?: $path);
            if (str_starts_with($path, $root . '/') && $path !== $root . '/' && !str_contains($path, '/../')) {
                $relative[] = substr($path, strlen($root) + 1);
            }
        }

        return $relative;
    }
}
