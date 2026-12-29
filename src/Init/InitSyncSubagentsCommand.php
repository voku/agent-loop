<?php

declare(strict_types=1);

namespace voku\AgentLoop\Init;

use InvalidArgumentException;
use voku\AgentLoop\PathResolver;

/** The subagent step of `setup install-assets`; it is no command of its own. */
final readonly class InitSyncSubagentsCommand
{
    public function __construct(private string $rootPath)
    {
    }

    /**
     * Projects an owner-resolved subagent selection in full, as `install-assets` does.
     *
     * @param list<string> $agents canonical agent names
     * @param array<string, ManagedSubagentSource> $sources subagent-name => source; managed entries outside it are pruned
     * @param list<string> $sourceRoots roots reported when nothing is found
     */
    public function syncResolved(array $agents, array $sources, array $sourceRoots, bool $dryRun, bool $force, bool $adoptExisting): int
    {
        foreach ($agents as $agent) {
            $exit = $this->syncAgent($agent, $sources, $sourceRoots, $dryRun, $force, $adoptExisting);
            if ($exit !== 0) {
                return $exit;
            }
        }

        return 0;
    }

    /**
     * @param array<string, ManagedSubagentSource> $sources
     * @param list<string> $sourceRoots
     */
    private function syncAgent(string $agent, array $sources, array $sourceRoots, bool $dryRun, bool $force, bool $adoptExisting): int
    {
        if ($sources === []) {
            echo '[WARN] sync subagents: no subagents found under ' . implode(', ', array_map(
                fn (string $root): string => InitConfigLoader::oneLine($this->displayPath($root)),
                $sourceRoots,
            )) . "\n";
        }

        $definitions = [];
        foreach ($sources as $name => $source) {
            $errors = SubagentDefinition::validationErrors($source->path);
            if ($errors !== []) {
                foreach ($errors as $error) {
                    echo '[FAIL] sync subagents: ' . basename($source->path) . ': ' . $error . "\n";
                }

                return 1;
            }

            $definitions[$name] = SubagentDefinition::fromCanonicalFile($source->path);
        }

        $targets = new ManagedAssetTargetCatalog($this->rootPath);
        $targetRoot = $targets->subagentsTargetRoot($agent);
        try {
            $manifest = InitSyncManifest::load($targetRoot, 'subagents', $agent);
        } catch (InvalidArgumentException $exception) {
            fwrite(\STDERR, $exception->getMessage() . "\n");

            return 1;
        }

        $targetSuffix = $targets->subagentSuffix($agent);
        $desiredEntries = [];
        $projectionSources = [];
        foreach ($sources as $name => $source) {
            $entry = $name . $targetSuffix;
            $desiredEntries[] = $entry;
            $projectionSources[$entry] = $source->assetSource;
        }
        sort($desiredEntries);

        $ownership = ManagedTargetOwnership::of($this->rootPath, $targetRoot);
        if (!$ownership->projectLocal) {
            $rendered = [];
            foreach ($definitions as $name => $definition) {
                $rendered[$name . $targetSuffix] = $this->render($agent, $definition);
            }

            return $this->syncUnestablished($agent, $ownership, $manifest, $rendered, $projectionSources, $dryRun, $force, $adoptExisting);
        }

        $adopted = [];
        foreach ($desiredEntries as $entry) {
            $targetPath = $targetRoot . '/' . $entry;
            if (($this->pathExists($targetPath)) && !$manifest->isManaged($entry) && !$force) {
                if ($adoptExisting) {
                    $adopted[$entry] = true;

                    continue;
                }

                echo '[FAIL] sync subagents: unmanaged target already exists ' . $targetPath . ' (use --force to overwrite, or --adopt-existing to record it as managed without touching its content)' . "\n";

                return 1;
            }
        }

        try {
            $ignore = ManagedAssetGitignore::plan($targetRoot, $projectionSources, $adopted, false);
        } catch (InvalidArgumentException $exception) {
            echo '[FAIL] sync subagents: ' . $exception->getMessage() . "\n";

            return 1;
        }

        foreach ($manifest->staleEntries($desiredEntries) as $staleEntry) {
            $targetPath = $targetRoot . '/' . $staleEntry;
            if ($dryRun) {
                echo '[DRY-RUN] sync subagents: remove stale ' . $targetPath . InitSyncManifest::lossNote($manifest->localContentAtRisk($targetRoot, $staleEntry)) . "\n";

                continue;
            }

            $this->removePath($targetPath);
            echo '[OK] sync subagents: removed stale ' . $targetPath . "\n";
        }

        foreach ($definitions as $name => $definition) {
            $entry = $name . $targetSuffix;
            $targetFile = $targetRoot . '/' . $entry;

            if (isset($adopted[$entry])) {
                echo ($dryRun ? '[DRY-RUN] sync subagents: would adopt' : '[OK] sync subagents: adopted') . ' existing ' . $targetFile . ' into the manifest (content left untouched)' . "\n";

                continue;
            }

            $content = $this->render($agent, $definition);
            $risk = $manifest->localContentAtRisk($targetRoot, $entry);
            $verb = match (true) {
                !$this->pathExists($targetFile) => 'install',
                $risk !== null => 'replace',
                InitSyncManifest::representationDigest($targetRoot, $entry) === InitSyncManifest::digestContent($content) => 'unchanged',
                default => 'update',
            };
            if ($dryRun || $verb === 'unchanged') {
                echo ($dryRun ? '[DRY-RUN]' : '[OK]') . ' sync subagents: ' . $verb . ' ' . basename($targetFile) . ' -> ' . $targetFile . InitSyncManifest::lossNote($risk) . "\n";

                continue;
            }

            $this->writeFile($targetFile, $content);
            echo '[OK] sync subagents: installed ' . basename($targetFile) . ' -> ' . $targetFile . "\n";
        }

        if (!$dryRun) {
            if (!is_dir($targetRoot) && !mkdir($targetRoot, 0o775, true) && !is_dir($targetRoot)) {
                fwrite(\STDERR, 'Unable to create target directory: ' . $targetRoot . "\n");

                return 1;
            }

            try {
                $manifest->writeProjections(
                    $projectionSources,
                    [HostCapability::SubagentProjection],
                    array_keys($adopted),
                );
            } catch (InvalidArgumentException $exception) {
                echo '[FAIL] sync subagents: ' . $exception->getMessage() . "\n";

                return 1;
            }
        }

        try {
            $ignore->apply($dryRun);
        } catch (InvalidArgumentException $exception) {
            echo '[FAIL] sync subagents: ' . $exception->getMessage() . "\n";

            return 1;
        }

        echo '[OK] sync subagents: synced ' . count($definitions) . ' subagent file(s) for ' . $agent . ' into ' . $targetRoot . "\n";
        echo $this->reloadHint($agent) . "\n";

        return 0;
    }

    /**
     * Sync into a root whose ownership is not established ({@see ManagedTargetOwnership}): install vacant targets,
     * leave identical ones alone, and never replace or remove anything. Dry-run and real run share every decision.
     *
     * @param array<string, string> $rendered target entry => content this project would write
     * @param array<string, ManagedAssetSource> $projectionSources
     */
    private function syncUnestablished(
        string $agent,
        ManagedTargetOwnership $ownership,
        InitSyncManifest $manifest,
        array $rendered,
        array $projectionSources,
        bool $dryRun,
        bool $force,
        bool $adoptExisting,
    ): int {
        $targetRoot = $ownership->targetRoot;
        $plan = $ownership->plan(
            $manifest,
            array_keys($rendered),
            static fn (string $entry): string => InitSyncManifest::digestContent($rendered[$entry]),
            $force,
            $adoptExisting,
        );
        if ($plan['failure'] !== null) {
            echo '[FAIL] sync subagents: ' . $plan['failure'] . '; nothing was changed' . "\n";

            return 1;
        }

        foreach ($manifest->staleEntries(array_keys($rendered)) as $staleEntry) {
            echo '[KEEP] sync subagents: stale ' . $targetRoot . '/' . $staleEntry . ' is not removed because ' . $ownership->reason() . "\n";
        }

        $recorded = [];
        $adopted = [];
        foreach ($plan['decisions'] as $entry => $decision) {
            $targetFile = $targetRoot . '/' . $entry;
            if ($decision === ManagedTargetOwnership::BLOCKED) {
                echo '[BLOCKED] sync subagents: ' . $targetFile . ' ' . $plan['reasons'][$entry] . "\n";

                continue;
            }
            if ($decision === ManagedTargetOwnership::KEEP) {
                echo '[KEEP] sync subagents: ' . $targetFile . ' already matches this project\'s projection' . "\n";

                continue;
            }
            if ($decision === ManagedTargetOwnership::ADOPT) {
                echo ($dryRun ? '[DRY-RUN] sync subagents: would adopt' : '[OK] sync subagents: adopted') . ' existing ' . $targetFile . ' into the manifest (content left untouched; adopting grants no later replace or remove here)' . "\n";
                $recorded[$entry] = $projectionSources[$entry];
                $adopted[] = $entry;

                continue;
            }
            if ($dryRun) {
                echo '[DRY-RUN] sync subagents: install ' . basename($targetFile) . ' -> ' . $targetFile . "\n";

                continue;
            }
            if (!$this->writeVacantFile($targetFile, $rendered[$entry])) {
                echo '[BLOCKED] sync subagents: ' . $targetFile . ' appeared during this run; not replaced because ' . $ownership->reason() . "\n";

                continue;
            }
            echo '[OK] sync subagents: installed ' . basename($targetFile) . ' -> ' . $targetFile . "\n";
            $recorded[$entry] = $projectionSources[$entry];
        }

        if (!$dryRun && $recorded !== []) {
            try {
                $manifest->writeSharedProjections(
                    $recorded,
                    [HostCapability::SubagentProjection],
                    $adopted,
                    $plan['retain'],
                );
            } catch (InvalidArgumentException $exception) {
                echo '[FAIL] sync subagents: ' . $exception->getMessage() . "\n";

                return 1;
            }
        }

        echo '[OK] sync subagents: synced ' . count($rendered) . ' subagent file(s) for ' . $agent . ' into ' . $targetRoot . "\n";
        echo $this->reloadHint($agent) . "\n";

        return 0;
    }

    /** Writes `$filePath` only if nothing is there yet (`fopen` mode `x`), so a concurrent target is never overwritten. */
    private function writeVacantFile(string $filePath, string $content): bool
    {
        $directory = dirname($filePath);
        if (!is_dir($directory) && !mkdir($directory, 0o775, true) && !is_dir($directory)) {
            throw new InvalidArgumentException('Unable to create target directory: ' . $directory);
        }
        $handle = @fopen($filePath, 'x');
        if ($handle === false) {
            return false;
        }
        $written = fwrite($handle, $content);
        fclose($handle);
        if ($written !== strlen($content)) {
            throw new InvalidArgumentException('Unable to write subagent file: ' . $filePath);
        }

        return true;
    }

    /** Representation digest of what this project would project for a subagent source on `$agent`. */
    public function projectedDigest(string $agent, ManagedSubagentSource $source): string
    {
        return InitSyncManifest::digestContent($this->render($agent, $source->definition()));
    }

    private function render(string $agent, SubagentDefinition $definition): string
    {
        return str_replace(
            'vendor/bin/agent-loop',
            (new RepositoryActivation($this->rootPath))->projectedCliPath(),
            $definition->renderForClient($agent),
        ) . "\n";
    }

    private function reloadHint(string $agent): string
    {
        return match ($agent) {
            'codex' => '[INFO] Start a fresh Codex session if the project agent registry needs to be reloaded.',
            'claude' => '[INFO] Start a fresh Claude Code session so the project agent registry is re-read.',
            'opencode' => '[INFO] Start a fresh OpenCode session so the project agent registry is re-read.',
            'gemini' => '[INFO] Start a fresh Gemini CLI session so the project agent registry is re-read.',
            'antigravity' => "[INFO] Run '/agents reload' in your active Antigravity CLI session if needed.",
            'copilot' => '[INFO] Reload the active Copilot agent registry if needed.',
            'cursor' => '[INFO] Start a fresh Cursor agent session so the project agent registry is re-read.',
            default => throw new InvalidArgumentException('Unsupported subagent sync target: ' . $agent),
        };
    }

    private function writeFile(string $filePath, string $content): void
    {
        $directory = dirname($filePath);
        if (!is_dir($directory) && !mkdir($directory, 0o775, true) && !is_dir($directory)) {
            throw new InvalidArgumentException('Unable to create target directory: ' . $directory);
        }

        if (file_put_contents($filePath, $content) === false) {
            throw new InvalidArgumentException('Unable to write subagent file: ' . $filePath);
        }
    }

    private function removePath(string $path): void
    {
        if (!is_file($path) && !is_link($path)) {
            return;
        }

        if (!unlink($path)) {
            throw new InvalidArgumentException('Unable to remove file: ' . $path);
        }
    }

    private function pathExists(string $path): bool
    {
        return is_file($path) || is_dir($path) || is_link($path);
    }

    private function displayPath(string $path): string
    {
        return PathResolver::relativeTo($this->rootPath, $path);
    }
}
