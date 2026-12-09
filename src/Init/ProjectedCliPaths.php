<?php

declare(strict_types=1);

namespace voku\AgentLoop\Init;

/**
 * Rewrites the package-relative CLI references in a projected asset (`vendor/bin/agent-loop`,
 * `vendor/bin/agent-recall-compiler`, `vendor/voku/agent-recall-compiler/`) to the paths of this project (#1562).
 *
 * agent-loop's path is {@see RepositoryActivation::projectedCliPath()}. The Recall compiler lives in the Composer
 * vendor directory that installed agent-loop: `vendor` for a consumer and for the package checkout itself,
 * `tools/<name>/vendor` for an isolated tool install. A standalone install has no such directory, so its Recall
 * references stay as written instead of pointing at `./bin/...`.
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
        $search = ['vendor/bin/agent-loop'];
        $replace = [$this->agentLoop];
        if ($this->vendorRoot !== null) {
            $search[] = 'vendor/bin/agent-recall-compiler';
            $replace[] = $this->vendorRoot . '/bin/agent-recall-compiler';
            $search[] = 'vendor/voku/agent-recall-compiler/';
            $replace[] = $this->vendorRoot . '/voku/agent-recall-compiler/';
        }

        return str_replace($search, $replace, $content);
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
