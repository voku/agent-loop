<?php

declare(strict_types=1);

namespace voku\AgentLoop\Init;

/**
 * Rewrites the package-relative CLI references in a projected asset, such as `vendor/bin/agent-loop`, to the paths of
 * this project (#1562).
 *
 * agent-loop's path is {@see RepositoryActivation::projectedCliPath()}. The other programs live in the Composer
 * vendor directory that installed agent-loop: `vendor` for a consumer and for the package checkout itself,
 * `tools/<name>/vendor` for an isolated tool install. A standalone install has no such directory and answers their
 * commands itself; a file reference into the Recall package stays as written there.
 */
final readonly class ProjectedCliPaths
{
    private function __construct(
        public string $agentLoop,
        private ?string $vendorRoot,
    ) {
    }

    public static function for(string $rootPath): self
    {
        return self::of(new RepositoryActivation($rootPath));
    }

    public static function of(RepositoryActivation $activation): self
    {
        $agentLoop = $activation->projectedCliPath();

        return new self($agentLoop, self::vendorRootOf($agentLoop));
    }

    public function apply(string $content): string
    {
        // strtr takes the longest match, so agent-learning-note is not read as agent-learning.
        return strtr($content, ['vendor/bin/agent-loop' => $this->agentLoop] + ($this->vendorRoot === null
            ? [
                'vendor/bin/agent-recall-compiler' => $this->agentLoop . ' recall',
                'vendor/bin/agent-learning' => $this->agentLoop . ' learn',
                'vendor/bin/agent-learning-note' => $this->agentLoop . ' learn note',
            ]
            : [
                'vendor/bin/agent-recall-compiler' => $this->vendorRoot . '/bin/agent-recall-compiler',
                'vendor/voku/agent-recall-compiler/' => $this->vendorRoot . '/voku/agent-recall-compiler/',
                'vendor/bin/agent-learning' => $this->vendorRoot . '/bin/agent-learning',
            ]));
    }

    private static function vendorRootOf(string $agentLoop): ?string
    {
        if ($agentLoop === 'bin/agent-loop') {
            return 'vendor';
        }
        if ($agentLoop === 'vendor/bin/agent-loop' || str_ends_with($agentLoop, '/vendor/bin/agent-loop')) {
            return dirname($agentLoop, 2);
        }

        return null;
    }
}
