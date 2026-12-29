<?php

declare(strict_types=1);

namespace voku\AgentLoop\Init;

use InvalidArgumentException;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use voku\AgentLoop\PathResolver;

/** The skill step of `setup install-assets`; it is no command of its own. */
final readonly class InitSyncSkillsCommand
{
    public function __construct(private string $rootPath)
    {
    }

    /**
     * Projects an owner-resolved skill selection in full.
     *
     * `install-assets` hands over the resolved desired set instead of source
     * roots, so what it installs is exactly what status, doctor and host-status
     * expect for the same config.
     *
     * @param list<string> $agents canonical agent names
     * @param array<string, ManagedAssetSource> $sources skill-id => source; managed entries outside it are pruned
     * @param list<string> $sourceRoots roots reported in the summary line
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
     * @param array<string, ManagedAssetSource> $sources
     * @param list<string> $sourceRoots
     */
    private function syncAgent(string $agent, array $sources, array $sourceRoots, bool $dryRun, bool $force, bool $adoptExisting): int
    {
        if ($sources === []) {
            echo '[WARN] sync skills: no skills found under ' . implode(', ', array_map($this->displayPath(...), $sourceRoots)) . "\n";
        }

        $errors = [];
        foreach ($sources as $directoryName => $source) {
            $skillFile = $source->path . '/SKILL.md';
            if (preg_match('/\A[A-Za-z0-9][A-Za-z0-9._-]*\z/', $directoryName) !== 1 || $directoryName === '.' || $directoryName === '..' || str_starts_with($directoryName, '.')) {
                $errors[] = '[FAIL] sync skills: invalid skill directory name ' . $directoryName;

                continue;
            }

            if (!is_readable($skillFile)) {
                $errors[] = '[FAIL] sync skills: unreadable skill ' . $directoryName;

                continue;
            }

            $content = file_get_contents($skillFile);
            if (!is_string($content) || trim($content) === '') {
                $errors[] = '[FAIL] sync skills: empty skill ' . $directoryName;
            }
        }

        if ($errors !== []) {
            foreach ($errors as $error) {
                echo $error . "\n";
            }

            return 1;
        }

        $targetRoot = (new ManagedAssetTargetCatalog($this->rootPath))->skillsTargetRoot($agent);
        $refusal = ManagedTargetOwnership::skillWriteRefusal($this->rootPath, $targetRoot);
        if ($refusal !== null) {
            echo '[BLOCKED] sync skills: ' . $refusal . "\n";

            return 1;
        }
        try {
            $manifest = InitSyncManifest::load($targetRoot, 'skills', $agent);
        } catch (InvalidArgumentException $exception) {
            fwrite(\STDERR, $exception->getMessage() . "\n");

            return 1;
        }

        $desiredEntries = array_keys($sources);
        sort($desiredEntries);

        $adopted = [];
        foreach ($desiredEntries as $entry) {
            $targetPath = $targetRoot . '/' . $entry;
            if ($this->pathExists($targetPath) && !$manifest->isManaged($entry) && !$force) {
                if ($adoptExisting) {
                    $adopted[$entry] = true;

                    continue;
                }

                echo '[FAIL] sync skills: unmanaged target already exists ' . $targetPath . ' (use --force to overwrite, or --adopt-existing to record it as managed without touching its content)' . "\n";

                return 1;
            }
        }

        try {
            $ignore = ManagedAssetGitignore::plan($targetRoot, $sources, $adopted, true);
        } catch (InvalidArgumentException $exception) {
            echo '[FAIL] sync skills: ' . $exception->getMessage() . "\n";

            return 1;
        }

        foreach ($manifest->staleEntries($desiredEntries) as $staleEntry) {
            $targetPath = $targetRoot . '/' . $staleEntry;
            if ($dryRun) {
                echo '[DRY-RUN] sync skills: remove stale ' . $targetPath . InitSyncManifest::lossNote($manifest->localContentAtRisk($targetRoot, $staleEntry)) . "\n";

                continue;
            }

            $this->removePath($targetPath);
            echo '[OK] sync skills: removed stale ' . $targetPath . "\n";
        }

        foreach ($sources as $entry => $source) {
            $sourceDir = $source->path;
            $targetDir = $targetRoot . '/' . $entry;

            if (isset($adopted[$entry])) {
                echo ($dryRun ? '[DRY-RUN] sync skills: would adopt' : '[OK] sync skills: adopted') . ' existing ' . $targetDir . ' into the manifest (content left untouched)' . "\n";

                continue;
            }

            $risk = $manifest->localContentAtRisk($targetRoot, $entry);
            $verb = match (true) {
                !$this->pathExists($targetDir) => 'install',
                $risk !== null => 'replace',
                InitSyncManifest::representationDigest($targetRoot, $entry) === $this->projectedDigest($sourceDir) => 'unchanged',
                default => 'update',
            };
            if ($dryRun || $verb === 'unchanged') {
                echo ($dryRun ? '[DRY-RUN]' : '[OK]') . ' sync skills: ' . $verb . ' ' . $entry . ' -> ' . $targetDir . InitSyncManifest::lossNote($risk) . "\n";

                continue;
            }

            $this->copyDirectory($sourceDir, $targetDir);
            echo '[OK] sync skills: installed ' . $entry . ' -> ' . $targetDir . "\n";
        }

        if (!$dryRun) {
            if (!is_dir($targetRoot) && !mkdir($targetRoot, 0o775, true) && !is_dir($targetRoot)) {
                fwrite(\STDERR, 'Unable to create target directory: ' . $targetRoot . "\n");

                return 1;
            }

            try {
                $manifest->writeProjections(
                    $sources,
                    [HostCapability::SkillProjection],
                    array_keys($adopted),
                );
            } catch (InvalidArgumentException $exception) {
                echo '[FAIL] sync skills: ' . $exception->getMessage() . "\n";

                return 1;
            }
        }

        try {
            $ignore->apply($dryRun);
        } catch (InvalidArgumentException $exception) {
            echo '[FAIL] sync skills: ' . $exception->getMessage() . "\n";

            return 1;
        }

        return $this->finish($agent, count($sources), $targetRoot, $sourceRoots);
    }

    /**
     * @param list<string> $sourceRoots
     */
    private function finish(string $agent, int $count, string $targetRoot, array $sourceRoots): int
    {
        echo '[OK] sync skills: synced ' . $count . ' skill file(s) for ' . $agent . ' into ' . $targetRoot . ' from ' . count($sourceRoots) . ' source root(s)' . "\n";
        $reloadHint = $this->reloadHint($agent);
        if ($reloadHint !== null) {
            echo $reloadHint . "\n";
        }

        return 0;
    }

    /** Representation digest of what this project would project for a skill source directory. */
    public function projectedDigest(string $sourceDir): string
    {
        return InitSyncManifest::digestContents($this->projectedFiles($sourceDir));
    }

    /**
     * The files this project projects for a skill source directory, path relative to it => projected content.
     *
     * @return array<string, string>
     */
    private function projectedFiles(string $sourceDir): array
    {
        $files = [];
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($sourceDir, RecursiveDirectoryIterator::SKIP_DOTS),
        );
        foreach ($iterator as $item) {
            if (!$item instanceof \SplFileInfo || !$item->isFile()) {
                continue;
            }
            $content = file_get_contents($item->getPathname());
            if (!is_string($content)) {
                throw new InvalidArgumentException('Unable to read skill file: ' . $item->getPathname());
            }
            $relativePath = str_replace('\\', '/', substr($item->getPathname(), strlen(rtrim($sourceDir, '/')) + 1));
            $files[$relativePath] = $this->projectContent($content);
        }

        return $files;
    }

    private function projectContent(string $content): string
    {
        return ProjectedCliPaths::for($this->rootPath)->apply($content);
    }

    private function reloadHint(string $agent): ?string
    {
        return match ($agent) {
            'copilot' => "[INFO] Run '/skills reload' in your active Copilot CLI session if needed.",
            'opencode' => '[INFO] Start a fresh OpenCode session if the project skill registry needs to be reloaded.',
            'gemini' => '[INFO] Start a fresh Gemini CLI session if the project skill registry needs to be reloaded.',
            'antigravity' => "[INFO] Run '/skills reload' in your active Antigravity CLI session if needed.",
            'cursor' => '[INFO] Start a fresh Cursor agent session if the project skill registry needs to be reloaded.',
            default => null,
        };
    }

    private function copyDirectory(string $sourceDir, string $targetDir): void
    {
        if ($this->pathExists($targetDir)) {
            $this->removePath($targetDir);
        }

        if (!mkdir($targetDir, 0o775, true) && !is_dir($targetDir)) {
            throw new InvalidArgumentException('Unable to create target directory: ' . $targetDir);
        }

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($sourceDir, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST,
        );
        $paths = ProjectedCliPaths::for($this->rootPath);

        foreach ($iterator as $item) {
            $relativePath = substr($item->getPathname(), strlen(rtrim($sourceDir, '/')) + 1);
            $destinationPath = $targetDir . '/' . $relativePath;

            if ($item->isDir()) {
                if (!is_dir($destinationPath) && !mkdir($destinationPath, 0o775, true) && !is_dir($destinationPath)) {
                    throw new InvalidArgumentException('Unable to create directory: ' . $destinationPath);
                }

                continue;
            }

            $destinationDir = dirname($destinationPath);
            if (!is_dir($destinationDir) && !mkdir($destinationDir, 0o775, true) && !is_dir($destinationDir)) {
                throw new InvalidArgumentException('Unable to create directory: ' . $destinationDir);
            }

            $content = file_get_contents($item->getPathname());
            if (is_string($content)) {
                $projected = $paths->apply($content);
                if ($projected !== $content) {
                    if (file_put_contents($destinationPath, $projected) === false) {
                        throw new InvalidArgumentException('Unable to write projected skill file: ' . $item->getPathname());
                    }

                    continue;
                }
            }

            if (!copy($item->getPathname(), $destinationPath)) {
                throw new InvalidArgumentException('Unable to copy skill file: ' . $item->getPathname());
            }
        }
    }

    private function removePath(string $path): void
    {
        if (is_file($path) || is_link($path)) {
            if (!unlink($path)) {
                throw new InvalidArgumentException('Unable to remove file: ' . $path);
            }

            return;
        }

        if (!is_dir($path)) {
            return;
        }

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($path, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );

        foreach ($iterator as $item) {
            if ($item->isDir()) {
                if (!rmdir($item->getPathname())) {
                    throw new InvalidArgumentException('Unable to remove directory: ' . $item->getPathname());
                }

                continue;
            }

            if (!unlink($item->getPathname())) {
                throw new InvalidArgumentException('Unable to remove file: ' . $item->getPathname());
            }
        }

        if (!rmdir($path)) {
            throw new InvalidArgumentException('Unable to remove directory: ' . $path);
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
