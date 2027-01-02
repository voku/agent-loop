<?php

declare(strict_types=1);

namespace voku\AgentLoop\Init;

use Composer\InstalledVersions;
use InvalidArgumentException;
use JsonException;
use RuntimeException;
use voku\AgentLoop\Cli\OptionTokens;

/**
 * CLI adapter over the typed repository setup projection.
 *
 * Host/user-owned boundaries such as Claude Auto Mode and Codex project trust
 * are reported separately and never masquerade as repository mutations.
 */
final readonly class InitHostStatusCommand
{
    public function __construct(
        private string $rootPath,
        private ?HostRuntimeProbe $runtimeProbe = null,
    ) {
    }

    /** @param list<string> $tokens */
    public function run(array $tokens): int
    {
        $argumentError = $this->validateTokens($tokens);
        if ($argumentError !== null) {
            fwrite(\STDERR, $argumentError . "\n");

            return 1;
        }

        $format = OptionTokens::value($tokens, 'format') ?? 'text';
        $requestedAgent = OptionTokens::value($tokens, 'agent');
        try {
            $status = (new RepositorySetupService($this->rootPath, $this->runtimeProbe))->overview($requestedAgent);
        } catch (InvalidArgumentException|RuntimeException $exception) {
            fwrite(\STDERR, '[FAIL] setup host-status: ' . $exception->getMessage() . "\n");

            return 1;
        }

        if ($format === 'json') {
            try {
                echo json_encode([...$status->toArray(), 'agent_loop' => $this->running()], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
            } catch (JsonException $exception) {
                fwrite(\STDERR, 'Unable to encode host status: ' . $exception->getMessage() . "\n");

                return 1;
            }

            return 0;
        }

        $this->renderText($status);

        return 0;
    }

    /**
     * Which agent-loop answers, and how its name becomes a command when the files of the project call it in vain.
     *
     * @return array{version: string|null, link: non-empty-string|null}
     */
    private function running(): array
    {
        return [
            'version' => InstalledVersions::getPrettyVersion('voku/agent-loop'),
            'link' => (new RepositoryActivation($this->rootPath))->linkInstruction(RepositoryActivation::launcherOutsidePath()),
        ];
    }

    private function renderText(RepositorySetupProjection $status): void
    {
        echo "agent-loop setup host-status\n\n";
        echo 'Host: ' . ($status->host ?? 'unresolved') . ' (' . $status->selection->value . ")\n";
        if ($status->runtime !== null) {
            echo 'Runtime: ' . $status->runtime->status->value;
            if ($status->runtime->path !== null) {
                echo ' (' . $status->runtime->path . ')';
            }
            echo "\n";
        }
        if ($status->integration !== null) {
            echo 'Integration: instructions=' . $status->integration->instructions->value
                . ', skills=' . $status->integration->skills->value
                . ', subagents=' . $status->integration->subagents->value
                . ', policy=' . $status->integration->policy->value
                . ', git_integration=' . $status->integration->gitIntegration->value . "\n";
        }
        if ($status->outdated !== []) {
            echo 'Outdated: ' . implode(', ', $status->outdated) . "\n";
        }
        if ($status->runtimeBoundary !== null) {
            echo 'Runtime boundary: ' . $status->runtimeBoundary . "\n";
        }
        if ($status->contributors !== []) {
            echo 'Contributors: ' . implode(', ', array_map(
                static fn (RepositorySetupContributor $c): string => $c->owner . ' [' . $c->scope . '] (skills=' . $c->skillCount . ', subagents=' . $c->subagentCount . ', instructions=' . $c->instructionCount . ')',
                $status->contributors,
            )) . "\n";
        }
        if ($status->nextActionEffects !== null) {
            echo 'Next action effects: ' . $status->nextActionEffects . "\n";
        }
        echo 'next_action_kind=' . $status->nextActionKind->value . "\n";
        echo 'next_action=' . ($status->nextAction ?? 'none') . "\n";
    }

    /** @param list<string> $tokens */
    private function validateTokens(array $tokens): ?string
    {
        $valueOptions = ['agent', 'format'];
        $count = count($tokens);

        for ($index = 0; $index < $count; ++$index) {
            $token = $tokens[$index];
            if (!str_starts_with($token, '--')) {
                return 'Unknown setup host-status argument: ' . $token;
            }

            $normalized = strtok(substr($token, 2), '=');
            if (!is_string($normalized) || !in_array($normalized, $valueOptions, true)) {
                return 'Unknown setup host-status option: --' . (is_string($normalized) ? $normalized : '');
            }

            $value = str_contains($token, '=')
                ? substr($token, strpos($token, '=') + 1)
                : ($tokens[$index + 1] ?? null);
            if (!is_string($value) || $value === '' || str_starts_with($value, '--')) {
                return 'Missing value for setup host-status option: --' . $normalized;
            }
            if (!str_contains($token, '=')) {
                ++$index;
            }

            if ($normalized === 'format' && !in_array($value, ['text', 'json'], true)) {
                return 'Unknown setup host-status format: ' . $value;
            }
        }

        return null;
    }
}
