<?php

declare(strict_types=1);

namespace voku\AgentLoop\Edit\Refactor;

use InvalidArgumentException;
use Throwable;
use voku\AgentEdit\Cli\ApplyCommand;
use voku\AgentEdit\EditEngine;
use voku\AgentLoop\Edit\EditMutationLock;
use voku\AgentLoop\Edit\EditRunResult;
use voku\AgentLoop\ProjectLayout;
use voku\AgentLoop\Workflow\GovernedOverlap;
use voku\AgentLoop\Workflow\ExecutionContractStore;

/**
 * Governance facade for `agent-loop edit refactor PLAN`.
 *
 * Loop owns only the task id, the `<state root>/edit/<task>` bundle and map-index defaults, the execution-contract
 * gate and the shared project mutation lock. Plan decoding, preflight, the transactional apply, receipt writing
 * and the stdout contract are owned by `voku/agent-edit`.
 */
final readonly class RefactorEditCommand
{
    public function __construct(
        private string $projectRoot,
        private ?EditEngine $engine = null,
        private EditMutationLock $mutationLock = new EditMutationLock(),
    ) {
    }

    /** @param list<string> $tokens */
    public function run(array $tokens): int
    {
        if ($tokens === [] || in_array($tokens[0], ['help', '--help', '-h'], true)) {
            return $this->help();
        }

        try {
            [$arguments, $dryRun, $task, $bundle] = $this->resolve($tokens);
        } catch (InvalidArgumentException $exception) {
            fwrite(STDERR, '[ERROR] ' . $exception->getMessage() . "\n");

            return 1;
        }

        $root = $this->projectRoot;
        $command = new ApplyCommand(
            $root,
            $this->engine ?? new EditEngine(),
            static function (string $taskId) use ($root): void {
                (new ExecutionContractStore($root))->assertReadyForMutation($taskId);
            },
        );
        if ($dryRun) {
            $exit = $command->run($arguments);

            return $exit === 0 ? $this->recordOverlap($task, $bundle, true) : $exit;
        }

        $exit = 1;
        try {
            $this->mutationLock->synchronized($root, static function () use ($command, $arguments, &$exit): EditRunResult {
                $exit = $command->run($arguments);

                return new EditRunResult($exit === 0 ? 'runner_succeeded' : 'runner_failed', $exit);
            });
        } catch (Throwable $exception) {
            fwrite(STDERR, '[ERROR] ' . $exception->getMessage() . "\n");

            return 1;
        }

        return $exit === 0 ? $this->recordOverlap($task, $bundle, false) : $exit;
    }

    /**
     * Records, never refuses (#1483): files this refactor touched that another open governed task's Contract scopes.
     * The line goes after agent-edit's output, whose first line hosts parse.
     */
    private function recordOverlap(string $task, string $bundle, bool $dryRun): int
    {
        $overlaps = [];
        try {
            $overlaps = (new GovernedOverlap($this->projectRoot))->record($task, $bundle);
        } catch (\JsonException|\RuntimeException $exception) {
            // Recording is evidence, not a gate: the applied refactor stays a success and the warning says why.
            fwrite(STDERR, '[WARN] edit refactor: the governed-task overlap could not be recorded: ' . $exception->getMessage() . "\n");
        }
        if ($overlaps !== []) {
            echo '- governed overlap' . ($dryRun ? ' (would touch)' : '') . ': ' . GovernedOverlap::describe($overlaps)
                . '; recorded in ' . GovernedOverlap::FILE . ", not enforced\n";
        }

        return 0;
    }

    /**
     * Applies Loop's CLI contract (explicit task id, project-layout defaults) to the raw tokens.
     *
     * @param list<string> $tokens
     * @return array{0: list<string>, 1: bool, 2: string, 3: string} agent-edit apply arguments, the dry-run flag, the task
     *         id and the absolute bundle directory
     */
    private function resolve(array $tokens): array
    {
        $task = null;
        $hasMapIndex = false;
        $output = null;
        $dryRun = false;
        for ($index = 0, $count = count($tokens); $index < $count; ++$index) {
            $token = $tokens[$index];
            if ($token === '--dry-run') {
                $dryRun = true;
            } elseif (str_starts_with($token, '--task=')) {
                $task = substr($token, strlen('--task='));
            } elseif ($token === '--task') {
                $task = $tokens[++$index] ?? '';
            } elseif ($token === '--map-index' || str_starts_with($token, '--map-index=')) {
                $hasMapIndex = true;
            } elseif (str_starts_with($token, '--output-dir=')) {
                $output = substr($token, strlen('--output-dir='));
            } elseif ($token === '--output-dir') {
                $output = $tokens[$index + 1] ?? '';
            }
        }

        $task = trim((string) $task);
        if ($task === '' || preg_match('/\A[A-Za-z0-9][A-Za-z0-9._-]*\z/', $task) !== 1 || str_contains($task, '..')) {
            throw new InvalidArgumentException('edit refactor requires a valid explicit --task ID.');
        }

        $layout = new ProjectLayout($this->projectRoot);
        if (!$hasMapIndex) {
            $tokens[] = '--map-index=' . $layout->mapIndex();
        }
        if ($output === null) {
            $output = $layout->editBundle($task);
            $tokens[] = '--output-dir=' . $output;
        }
        $bundle = str_starts_with($output, '/') || preg_match('/\A[A-Za-z]:[\\\\\/]/', $output) === 1 ? $output : $this->projectRoot . '/' . $output;

        return [$tokens, $dryRun, $task, $bundle];
    }

    /** Prints the supported governed refactor CLI contract. */
    private function help(): int
    {
        echo <<<'TXT'
Usage:
  agent-loop edit refactor PLAN [options]

Consumes one safe versioned agent-map refactor plan through agent-loop's governance boundary; plan
validation, the transactional apply and the receipt are executed by voku/agent-edit
(`agent-edit capabilities` lists the supported contracts; unknown plan types or contract versions are
rejected, as are arbitrary edit plans and Rector execution).

`agent-loop map plan-capabilities` lists the plans that `map <kind>-plan --format json` can build. Try a plan
with --dry-run first. After the apply, run `map refresh` and then `edit refactor verify`.
Never override a `blocked` or `review_required` plan. Never move a governed task's work to a local label.

Options:
  --task ID            Required. The governed task ID, or a short local label for a refactor outside
                       any governed task.
  --map-index PATH     Current agent-map JSON/TOON. Default: ProjectLayout::mapIndex()
                       (umbrella map root .agent-loop/map, or paths.map_root when configured).
  --map-root PATH      Runtime source root for hash/currentness checks. Default: project root.
  --output-dir PATH    Evidence bundle. Default: edit/<task-id> under the configured state root
                       (.agent-loop unless paths.state_root says otherwise).
  --dry-run            Validate the complete plan and current source without mutation.

The bundle path is printed as "Refactor execution bundle prepared: PATH"; pass exactly that path to
`agent-loop edit refactor verify --bundle=PATH`.

A governed task's execution contract must be ready before mutation; a local label has no contract.
The gate reads only --task. When the refactor touches files that another open governed task's Contract
scopes, it is not refused: the overlap is printed as "- governed overlap: ..." and recorded in
governed-overlap.json in the bundle, and `edit refactor verify` repeats it.
Mutation runs under the shared project mutation lock. Every source hash, inclusive byte range, expected token and plan provenance is
revalidated before publication; all rewritten PHP is staged and syntax-checked, and every source is
restored on any publication failure. A file of another language gets no syntax check: run its compiler.

TXT;

        return 0;
    }
}
