<?php

declare(strict_types=1);

namespace voku\AgentLoop\Init;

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
            fwrite(\STDERR, '[FAIL] init host-status: ' . $exception->getMessage() . "\n");

            return 1;
        }

        if ($format === 'json') {
            try {
                echo json_encode($status->toArray(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
            } catch (JsonException $exception) {
                fwrite(\STDERR, 'Unable to encode host status: ' . $exception->getMessage() . "\n");

                return 1;
            }

            return 0;
        }

        $this->renderText($status);

        return 0;
    }

    private function renderText(RepositorySetupProjection $status): void
    {
        echo "agent-loop init host-status\n\n";
        echo 'Host: ' . ($status->host ?? 'unresolved') . ' (' . $status->selection->value . ")\n";
        if ($status->runtime !== null) {
            echo 'Runtime: ' . $status->runtime->status->value;
            if ($status->runtime->path !== null) {
                echo ' (' . self::escapeTerminalControls($status->runtime->path) . ')';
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
        echo 'Publication policy: ' . implode(', ', array_map(
            static fn (string $operation, string $mode): string => $operation . '=' . $mode,
            array_keys($status->publicationPolicy),
            array_values($status->publicationPolicy),
        )) . "\n";
        if ($status->publicationReason !== null) {
            echo 'Publication reason: ' . self::escapeTerminalControls($status->publicationReason) . "\n";
        }
        if ($status->policyDetail !== null) {
            echo 'Policy detail: ' . self::escapeTerminalControls($status->policyDetail) . "\n";
        }
        foreach ($status->residualRestrictions as $restriction) {
            $operation = self::escapeTerminalControls($restriction['operation']);
            $path = self::escapeTerminalControls($restriction['path']);
            $rule = self::escapeTerminalControls($restriction['rule']);
            echo 'Residual publication restriction: ' . $operation . ' (' . $rule . ') at ' . $path . "\n";
            if ($restriction['proposed_action'] === 'review_manually') {
                echo 'Manual review required: the retained broader rule overlaps ' . $operation
                    . ' and cannot be removed safely without risking unrelated permissions; rule=' . $rule . ' at ' . $path . "; no host rule was changed.\n";
                continue;
            }

            echo 'Proposed removal after separate owner confirmation: ' . self::escapeTerminalControls($restriction['proposed_action']) . ' at ' . $path
                . ' for exact rule ' . $rule . "; no host rule was changed.\n";
        }
        foreach ($status->policyWarnings as $warning) {
            echo self::escapeTerminalControls($warning) . "\n";
        }
        if ($status->runtimeBoundary !== null) {
            echo 'Runtime boundary: ' . self::escapeTerminalControls($status->runtimeBoundary) . "\n";
        }
        if ($status->contributors !== []) {
            echo 'Contributors: ' . implode(', ', array_map(
                static fn (RepositorySetupContributor $c): string => self::escapeTerminalControls($c->owner) . ' [' . self::escapeTerminalControls($c->scope) . '] (skills=' . $c->skillCount . ', subagents=' . $c->subagentCount . ', instructions=' . $c->instructionCount . ')',
                $status->contributors,
            )) . "\n";
        }
        echo 'next_action_kind=' . $status->nextActionKind->value . "\n";
        echo 'next_action=' . ($status->nextAction === null ? 'none' : self::escapeTerminalControls($status->nextAction)) . "\n";
    }

    /**
     * Escape untrusted text before rendering it in a host-facing terminal view.
     *
     * @internal Shared by init terminal renderers.
     */
    public static function escapeTerminalControls(string $value): string
    {
        return preg_replace_callback(
            '/[\p{Cc}\p{Cf}]/u',
            static function (array $matches): string {
                $encoded = json_encode($matches[0], JSON_THROW_ON_ERROR);

                return substr($encoded, 1, -1);
            },
            $value,
        ) ?? json_encode($value, JSON_THROW_ON_ERROR);
    }

    /** @param list<string> $tokens */
    private function validateTokens(array $tokens): ?string
    {
        $valueOptions = ['agent', 'format'];
        $count = count($tokens);

        for ($index = 0; $index < $count; ++$index) {
            $token = $tokens[$index];
            if (!str_starts_with($token, '--')) {
                return 'Unknown init host-status argument: ' . $token;
            }

            $normalized = strtok(substr($token, 2), '=');
            if (!is_string($normalized) || !in_array($normalized, $valueOptions, true)) {
                return 'Unknown init host-status option: --' . (is_string($normalized) ? $normalized : '');
            }

            $value = str_contains($token, '=')
                ? substr($token, strpos($token, '=') + 1)
                : ($tokens[$index + 1] ?? null);
            if (!is_string($value) || $value === '' || str_starts_with($value, '--')) {
                return 'Missing value for init host-status option: --' . $normalized;
            }
            if (!str_contains($token, '=')) {
                ++$index;
            }

            if ($normalized === 'format' && !in_array($value, ['text', 'json'], true)) {
                return 'Unknown init host-status format: ' . $value;
            }
        }

        return null;
    }
}
