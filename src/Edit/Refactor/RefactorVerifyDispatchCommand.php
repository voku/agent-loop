<?php

declare(strict_types=1);

namespace voku\AgentLoop\Edit\Refactor;

use InvalidArgumentException;
use RuntimeException;
use Throwable;
use voku\AgentEdit\Cli\VerifyCommand;
use voku\AgentEdit\EditEngine;
use voku\AgentLoop\Init\AgentAssetSourcePaths;
use voku\AgentLoop\Init\FirstPartyPackageCatalog;
use voku\AgentLoop\Init\InitConfigLoader;
use voku\AgentLoop\Init\InitSyncManifest;
use voku\AgentLoop\Init\ManagedAssetDriftProjector;
use voku\AgentLoop\Init\ManagedAssetSource;
use voku\AgentLoop\Init\ManagedAssetTargetCatalog;
use voku\AgentLoop\ProjectLayout;

/**
 * Governance facade for `agent-loop edit refactor verify`: supplies Loop's map-index default and the managed host
 * projections Loop can prove are unchanged first-party package copies, and delegates the receipt dispatch,
 * verification and `verification-result.json` to `voku/agent-edit`.
 */
final readonly class RefactorVerifyDispatchCommand
{
    public function __construct(private string $projectRoot)
    {
    }

    /** @param list<string> $tokens */
    public function run(array $tokens): int
    {
        if (in_array($tokens[0] ?? '', ['help', '--help', '-h'], true)) {
            echo $this->help();

            return 0;
        }

        $hasMapIndex = false;
        foreach ($tokens as $token) {
            $hasMapIndex = $hasMapIndex || $token === '--map-index' || str_starts_with($token, '--map-index=');
        }
        if (!$hasMapIndex) {
            $tokens[] = '--map-index=' . (new ProjectLayout($this->projectRoot))->mapIndex();
        }

        return (new VerifyCommand($this->projectRoot, new EditEngine(), $this->unchangedPackageProjections()))->run($tokens);
    }

    /**
     * Repository-relative managed host projections (for example installed skills) whose old-symbol mentions are not
     * residue: the drift inspector reports them `current` (provenance, desired set and content digest hold), a
     * first-party package other than this repository owns their source, that source lies outside the projection,
     * and the projection resolves inside the project without a symlink. Anything else, including project- or
     * local-owned projections, every target whose manifest cannot be read and a setup whose configured sources
     * conflict, is scanned as usual.
     *
     * @return list<string>
     */
    private function unchangedPackageProjections(): array
    {
        // The config loader reports problems as warnings. Building the desired asset set throws when configured
        // sources conflict (for example two skill roots defining the same skill); then nothing is excluded.
        $layout = new ProjectLayout($this->projectRoot);
        $configPath = $layout->configPath();
        $config = (new InitConfigLoader($this->projectRoot))->load(is_file($configPath) ? $layout->display($configPath) : null);
        try {
            $targets = (new ManagedAssetTargetCatalog($this->projectRoot))->targets(AgentAssetSourcePaths::fromConfig($this->projectRoot, $config));
        } catch (InvalidArgumentException|RuntimeException $exception) {
            fwrite(STDERR, '[WARN] edit refactor verify: installed host copies are scanned as residue, because the managed asset setup cannot be resolved: ' . $exception->getMessage() . "\n");
            $targets = [];
        }

        $lexicalRoot = self::slashes($this->projectRoot);
        $realRoot = self::realPath($this->projectRoot);
        if ($realRoot === null) {
            return [];
        }
        $projections = [];
        foreach ($targets as $target) {
            try {
                $current = (new ManagedAssetDriftProjector())->projectTarget($target)->current;
                if ($current === []) {
                    continue;
                }
                $manifest = InitSyncManifest::load($target->targetRoot, $target->kind->value, $target->host);
            } catch (Throwable) {
                continue;
            }
            foreach ($current as $entry) {
                $metadata = $manifest->entry($entry);
                $owner = $metadata['semantic_owner'] ?? null;
                if ($metadata === null || $owner === null
                    || !FirstPartyPackageCatalog::isFirstPartyOwner($owner)
                    || FirstPartyPackageCatalog::isOwnerRepository($this->projectRoot, $owner)
                ) {
                    continue;
                }

                $path = self::slashes($target->targetRoot) . '/' . $entry;
                $relative = str_starts_with($path, $lexicalRoot . '/') ? substr($path, strlen($lexicalRoot) + 1) : null;
                $real = self::realPath($path);
                $source = ManagedAssetSource::resolvePersistedPath($owner, $metadata['source_reference'], $metadata['source_path']);
                $realSource = $source === null ? null : self::realPath($source);
                if ($relative === null || $real === null || $real !== $realRoot . '/' . $relative
                    || $realSource === null || $realSource === $real || str_starts_with($realSource, $real . '/')
                ) {
                    continue;
                }
                $projections[] = $relative;
            }
        }

        return $projections;
    }

    private static function slashes(string $path): string
    {
        return rtrim(str_replace('\\', '/', $path), '/');
    }

    private static function realPath(string $path): ?string
    {
        $real = realpath($path);

        return $real === false ? null : self::slashes($real);
    }

    private function help(): string
    {
        return <<<'TXT'
Usage:
  agent-loop edit refactor verify --bundle=PATH [--map-index PATH] [--map-root PATH] [--accept-residue=REASON]

--bundle is the path `agent-loop edit refactor` printed as "Refactor execution bundle prepared: PATH".
Run `agent-loop map refresh` first so the Map reflects the applied change.

Read-only verification of one applied refactor bundle, executed by voku/agent-edit from the persisted
receipt (`execution.json`). It requires independently observed changed-file evidence, binds the plan
and the refreshed Map, and writes verification-result.json into the bundle.

For rename and method-removal plans it also re-scans Markdown and Twig/Smarty/Blade files for the old symbol. Remaining
non-historical mentions make the result `incomplete` (and block close) until they are fixed or accepted with
--accept-residue=REASON, which records the reason in the result. Mentions inside installed host copies (such as
skills) that the setup manifest proves unchanged from a first-party package are not residue; they are counted as
`excluded` and the copies are listed in the result. Project-owned or locally edited copies are scanned as usual.

TXT;
    }
}
