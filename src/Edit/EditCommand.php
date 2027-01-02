<?php

declare(strict_types=1);

namespace voku\AgentLoop\Edit;

use Throwable;
use voku\AgentEdit\EditEngine;
use voku\AgentLoop\Edit\Refactor\RefactorEditCommand;
use voku\AgentLoop\Edit\Refactor\RefactorVerifyDispatchCommand;
use voku\AgentLoop\Edit\Verify\EditVerifyCommand;
use voku\AgentLoop\Init\RepositoryActivation;
use voku\AgentLoop\Workflow\ExecutionContractStore;

final readonly class EditCommand
{
    public function __construct(
        private string $projectRoot,
        private EditRequestParser $parser = new EditRequestParser(),
        // Built only when an edit runs: it needs the optional package voku/agent-edit.
        private ?EditOrchestrator $orchestrator = null,
    ) {
    }

    /** @param list<string> $tokens */
    public function run(array $tokens): int
    {
        if ($tokens === []) {
            return $this->help();
        }
        if (in_array($tokens[0], ['help', '--help', '-h'], true)) {
            return $this->help();
        }
        // Refactor plans have their own non-method target contract and must be routed before the
        // ordinary edit request parser enforces CLASS::METHOD. Their deterministic post-apply
        // verifier is routed here too, so it never inherits method-target parsing by accident.
        if ($tokens[0] === 'refactor') {
            $verify = ($tokens[1] ?? null) === 'verify';
            $arguments = array_slice($tokens, $verify ? 2 : 1);
            // Help works without the package. Only `edit refactor verify` without arguments is not a call for help.
            if (!in_array($arguments[0] ?? ($verify ? '' : 'help'), ['help', '--help', '-h'], true) && !$this->agentEditInstalled()) {
                return 1;
            }

            return $verify
                ? (new RefactorVerifyDispatchCommand($this->projectRoot))->run($arguments)
                : (new RefactorEditCommand($this->projectRoot))->run($arguments);
        }
        // `verify` grades a bundle this command produced earlier; it takes no target and shares no
        // options with an edit run, so it is routed before the request parser sees the tokens.
        if ($tokens[0] === 'verify') {
            return (new EditVerifyCommand($this->projectRoot))->run(array_slice($tokens, 1));
        }

        try {
            $request = $this->parser->parse($this->projectRoot, $tokens);
            if (!$this->agentEditInstalled()) {
                return 1;
            }
            if (!$request->dryRun && in_array($request->runner, ['command', 'mechanical', 'method-rename', 'auto'], true)) {
                (new ExecutionContractStore($request->projectRoot))->assertReadyForMutation($request->taskId);
            }
            $outcome = ($this->orchestrator ?? new EditOrchestrator())->execute($request);
        } catch (Throwable $exception) {
            fwrite(STDERR, '[ERROR] ' . $exception->getMessage() . "\n");

            return 1;
        }

        echo "Edit execution bundle prepared: {$outcome->outputDirectory}\n";
        echo "- target: {$request->target}\n";
        echo "- status: {$outcome->runResult->status}\n";
        echo "- map digest: {$outcome->mapDigest}\n";
        echo "- recall bundle: {$outcome->recallBundleDigest}\n";
        echo "- prompt: {$outcome->promptPath}\n";
        echo "- execution: {$outcome->executionPath}\n";

        return $outcome->succeeded() ? 0 : 1;
    }

    private function agentEditInstalled(): bool
    {
        if (class_exists(EditEngine::class)) {
            return true;
        }
        fwrite(STDERR, "[ERROR] `agent-loop edit` needs the package voku/agent-edit, which is not installed: " . (new RepositoryActivation($this->projectRoot))->composerRequireDev('voku/agent-edit') . "\n");

        return false;
    }

    private function help(): int
    {
        $usage = <<<'TXT'
        Usage:
          agent-loop edit CLASS::METHOD [options] -- INSTRUCTION
          agent-loop edit refactor PLAN [options]
          agent-loop edit refactor verify --bundle=.agent-loop/edit/TASK [options]

        Deterministically refreshes the repository map when necessary, compiles
        target-aware recall, writes one execution bundle, and optionally hands
        the compiled prompt to a generic command runner.

        For PHP; `edit refactor` also renames a function in Blood, TypeScript and JavaScript.
        Needs the package voku/agent-edit: composer require --dev voku/agent-edit

        `edit refactor` is the separate governed boundary for consuming an already-produced
        versioned agent-map rename, move or removal plan. It does not reinterpret those targets as
        methods and does not accept arbitrary edit plans. Plan families keep fail-closed decoders
        and semantic verifiers while exact edits/moves share one transactional mutation owner.
        After mutation and Map refresh, `edit refactor verify` dispatches from persisted
        runner evidence and writes the verification-result.json required by governed closeout.

        Governed mutation gate:
          If --task identifies an active governed workflow, command/mechanical/method-rename/auto
          mutation requires the current L2 execution contract to be ready. `edit refactor` applies
          the same execution-contract gate independently. Dry-run, refactor verification and stdout
          prompt preparation remain read-only and may run without source mutation.

        Options:
          --task ID                 Stable task ID. Generated from target and instruction by default.
          --recall-root PATH        Learning/recall root. Auto-discovered below the project root.
          --map-index PATH          JSON or TOON map path. Default: ProjectLayout::mapIndex()
                                    (umbrella map root .agent-loop/map, or paths.map_root when configured).
          --map-root PATH           Runtime source root for map freshness checks. Default: project root.
          --map-paths PATHS         Comma-separated map build paths. Default: .
                                    Without map paths and excludes, a stale map of directories keeps its
                                    own, unless you pass --rebuild-map.
          --map-exclude REGEX       Additional agent-map exclude regex. Repeatable.
          --focus TEXT              Narrow target source context around this literal. Repeatable.
          --phpstan-config PATH     Explicit PHPStan configuration used while rebuilding the map.
          --phpstan-memory-limit N  Positive PHPStan memory limit, e.g. 512M or 2G.
          --output-dir PATH         Execution bundle directory. Default: .agent-loop/edit/<task-id>
          --rebuild-map             Rebuild even when the current map is fresh.
          --no-rebuild-map          Fail instead of building a missing or stale map.
          --dry-run                 Prepare the bundle without invoking the selected runner.
          --runner NAME             stdout (default), auto, command, mechanical, or method-rename.
          --runner-command PATH     Executable for --runner=command. No shell is used.
          --runner-arg VALUE        Command argument. Repeatable; use --runner-arg=--flag for flags.
          --replace-old TEXT        Exact target-method literal for --runner=mechanical.
          --replace-new TEXT        Replacement literal for --runner=mechanical.
          --rename-method NAME      New method name for --runner=method-rename.
          --runner-timeout SECONDS  Command timeout. Default: 900.
          --print-prompt            Print prompt.md when using the stdout runner.

        Audit warning:
          Runner commands and arguments are persisted verbatim in request.json
          and execution.json. Pass secrets through the runner environment, never
          through --runner-command or --runner-arg values.

        Examples:
          agent-loop edit 'App\Service\UserService::save' -- \
            'Reject inactive users before persistence and adapt affected callers.'

          agent-loop edit 'App\Service\UserService::save' \
            --runner=command --runner-command=codex \
            --runner-arg=exec --runner-arg=- \
            -- 'Reject inactive users before persistence.'

          agent-loop edit 'App\Service\UserService::save' --runner=mechanical \
            --replace-old='$legacyUser->regionId' --replace-new='$legacyUser->getCurrentRegionId()' \
            -- 'Replace the deprecated region property.'

          agent-loop edit 'App\Service\UserService::save' --runner=auto \
            --replace-old='$legacyUser->regionId' --replace-new='$legacyUser->getCurrentRegionId()' \
            -- 'Replace the deprecated region property without a model runner.'

          agent-loop edit refactor build/property-rename-plan.json --task=REFACTOR-42 --dry-run
          agent-loop edit refactor build/method-removal-plan.json --task=REFACTOR-43 --dry-run
          agent-loop edit refactor verify --bundle=.agent-loop/edit/REFACTOR-43

        TXT;
        echo $usage;

        return 0;
    }
}
