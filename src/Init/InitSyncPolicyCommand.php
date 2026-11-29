<?php

declare(strict_types=1);

namespace voku\AgentLoop\Init;

use InvalidArgumentException;
use voku\AgentLoop\Cli\OptionTokens;

/**
 * Projects the small agent-loop authority policy into supported coding hosts.
 *
 * This command owns repository policy only. Host/user-scoped trust or Auto Mode
 * configuration stays outside the repository and is reported as an explicit
 * boundary rather than silently modified.
 */
final readonly class InitSyncPolicyCommand
{
    public function __construct(private string $rootPath)
    {
    }

    /** @param list<string> $tokens */
    public function run(array $tokens): int
    {
        $argumentError = $this->validateTokens($tokens);
        if ($argumentError !== null) {
            fwrite(\STDERR, $argumentError . "\n");

            return 1;
        }

        $requestedAgent = OptionTokens::value($tokens, 'agent');
        if ($requestedAgent === null) {
            fwrite(\STDERR, "Missing required option: --agent\n");

            return 1;
        }

        try {
            $agent = InitAgent::parse(
                $requestedAgent,
                HostPolicyProjector::supportedAgents(),
                true,
            );
        } catch (InvalidArgumentException $exception) {
            fwrite(\STDERR, $exception->getMessage() . "\n");

            return 1;
        }

        foreach ($agent->messages() as $message) {
            echo $message . "\n";
        }

        $dryRun = OptionTokens::hasFlag($tokens, 'dry-run');
        $force = OptionTokens::hasFlag($tokens, 'force');
        $agents = $agent->isAll() ? HostPolicyProjector::supportedAgents() : [$agent->canonicalName()];
        $projector = new HostPolicyProjector($this->rootPath);
        $waived = $projector->publicationWaiverReason() !== null;
        // Say why a declared waiver is ignored before any rule is written.
        foreach ($projector->publicationWaiverWarnings() as $warning) {
            echo $warning . "; publication deny rules are projected as usual\n";
        }

        foreach ($agents as $canonicalAgent) {
            try {
                $result = $projector->sync($canonicalAgent, $dryRun, $force);
            } catch (InvalidArgumentException $exception) {
                fwrite(\STDERR, '[FAIL] sync policy [' . $canonicalAgent . ']: ' . $exception->getMessage() . "\n");

                return 1;
            }

            $prefix = $dryRun && $result['changed'] ? '[DRY-RUN]' : '[OK]';
            echo $prefix . ' sync policy [' . $canonicalAgent . ']: ' . $result['detail'] . '; path=' . $result['path'] . "\n";
            echo ($waived
                ? '[IMPORTANT] sync policy [' . $canonicalAgent . ']: the project waived the publication deny rules; agent-loop no longer projects them, and any already present stay in force until removed by hand. agent-loop Contract approval, review, exact-head CI and merge gates are unchanged.'
                : $this->boundaryHint($canonicalAgent)) . "\n";
        }

        return 0;
    }

    private function boundaryHint(string $agent): string
    {
        return match ($agent) {
            'claude' => '[IMPORTANT] sync policy [claude]: ' . HostPolicyProjector::claudeUserScopeAction(),
            'codex' => '[IMPORTANT] sync policy [codex]: project rules load only after Codex trusts this repository. Agent-loop uses forbidden rules for the direct git push / gh pr create / gh pr merge prefixes, so Auto-review is not an approval path for matched commands; wrapper forms, MCP, and other authority routes remain separate.',
            'opencode' => '[IMPORTANT] sync policy [opencode]: OpenCode --auto bypasses ask decisions, so authority-bearing remote mutations are projected as deny and must be performed outside that auto-approved path.',
            'cursor' => '[IMPORTANT] sync policy [cursor]: .cursor/hooks.json projects shell authority policy only. The beforeShellExecution guard is fail-closed; Cursor CLI/MCP authority coverage and live execution are not claimed until their runtime evidence exists.',
            default => throw new InvalidArgumentException('Unsupported host policy boundary: ' . $agent),
        };
    }

    /** @param list<string> $tokens */
    private function validateTokens(array $tokens): ?string
    {
        $valueOptions = ['agent'];
        $flagOptions = ['dry-run', 'force'];
        $count = count($tokens);

        for ($index = 0; $index < $count; ++$index) {
            $token = $tokens[$index];
            if (!str_starts_with($token, '--')) {
                return 'Unknown setup sync-policy argument: ' . $token;
            }

            $normalized = strtok(substr($token, 2), '=');
            if (!is_string($normalized) || !in_array($normalized, array_merge($valueOptions, $flagOptions), true)) {
                return 'Unknown setup sync-policy option: --' . (is_string($normalized) ? $normalized : '');
            }

            if (in_array($normalized, $valueOptions, true) && !str_contains($token, '=')) {
                $candidate = $tokens[$index + 1] ?? null;
                if (!is_string($candidate) || str_starts_with($candidate, '--')) {
                    return 'Missing value for setup sync-policy option: --' . $normalized;
                }

                ++$index;
            }
        }

        return null;
    }
}
