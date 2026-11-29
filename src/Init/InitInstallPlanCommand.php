<?php

declare(strict_types=1);

namespace voku\AgentLoop\Init;

use InvalidArgumentException;
use voku\AgentLoop\Cli\OptionTokens;

final readonly class InitInstallPlanCommand
{
    /** @param list<string> $tokens */
    public function run(array $tokens): int
    {
        $argumentError = $this->validateTokens($tokens);
        if ($argumentError !== null) {
            fwrite(\STDERR, $argumentError . "\n");

            return 1;
        }

        $profile = OptionTokens::value($tokens, 'profile');
        if (!in_array($profile, ['wsl2', 'linux', 'windows', 'powershell'], true)) {
            fwrite(\STDERR, 'Unknown profile: ' . ($profile ?? '') . "\n");

            return 1;
        }

        $requestedAgent = OptionTokens::value($tokens, 'agent');
        if ($requestedAgent === null) {
            fwrite(\STDERR, "Missing required option: --agent\n");

            return 1;
        }

        try {
            $agent = InitAgent::parse($requestedAgent, InitAgent::canonicalNames());
        } catch (InvalidArgumentException $exception) {
            fwrite(\STDERR, $exception->getMessage() . "\n");

            return 1;
        }

        foreach ($agent->messages() as $message) {
            echo $message . "\n";
        }

        echo $this->renderPlan($profile, $agent->canonicalName());

        return 0;
    }

    private function renderPlan(string $profile, string $agent): string
    {
        $command = 'php vendor/bin/agent-loop setup install-assets --agent=' . $agent;

        return <<<TXT
        agent-loop setup install-plan

        Profile: {$profile}
        Agent: {$agent}

        This command prints a setup plan only. It writes nothing.

        Recommended system tools:
        {$this->renderRecommendedSystemToolsBlock($profile)}

        First-party agent assets:

        ```text
        {$command} --dry-run
        {$command}
        php vendor/bin/agent-loop setup host-status --agent={$agent} --format=json
        ```

        `install-assets` copies package-owned instructions, skills, and bundled roles
        into the host's native project locations. `host-status` then reports the next
        repository-owned integration action, including host policy when supported.
        Executable Codex/Claude host hooks remain an explicit `--with-hooks` opt-in.
        When the repository tracks `.agent-loop/githooks.json`, `install-assets` also
        registers its Git hooks (`core.hooksPath`, `commit.template`); add
        `--skip-git-config` to keep that a separate step, which `host-status` then
        names as the exact `setup sync-githooks` command.
        It does not clone a repository, execute a remote installer, use a plugin marketplace,
        or require Node.js.

        {$this->renderActivation($agent, $profile)}
        TXT;
    }

    private function renderRecommendedSystemToolsBlock(string $profile): string
    {
        $shell = in_array($profile, ['windows', 'powershell'], true) ? 'powershell' : 'bash';

        return <<<TXT
        ```{$shell}
        rg --version
        jq --version
        ```

        If `rg` or `jq` is missing, install it through your reviewed operating-system
        package source. `agent-loop` does not fetch or execute an installer.
        TXT;
    }

    private function renderActivation(string $agent, string $profile): string
    {
        $environment = in_array($profile, ['windows', 'powershell'], true)
            ? 'Windows'
            : ($profile === 'linux' ? 'Linux' : 'WSL2');

        return match ($agent) {
            'codex' => <<<TXT
            Restart Codex inside {$environment}. Project rules are loaded only for a
            trusted project; inspect `.codex/rules/agent-loop.rules` before granting trust.
            TXT,
            'claude' => <<<TXT
            Restart Claude Code inside {$environment}. Repository permissions can be
            projected, while Auto Mode itself remains user/managed scoped; `host-status`
            reports that boundary instead of pretending project settings can own it.
            TXT,
            'opencode' => <<<TXT
            Restart OpenCode inside {$environment} so it reloads AGENTS.md, project skills,
            project agents, and policy. Agent-loop uses explicit deny rules for authority-
            bearing remote mutations because OpenCode `--auto` bypasses `ask` decisions.
            TXT,
            'copilot' => <<<TXT
            Restart or reload skills and repository agents in Copilot inside {$environment}.
            TXT,
            'gemini' => <<<TXT
            Restart Gemini CLI inside {$environment} so it reloads repository skills and agents.
            TXT,
            'antigravity' => <<<TXT
            Restart Antigravity inside {$environment} so it reloads repository skills and agents.
            TXT,
            'cursor' => <<<TXT
            Restart Cursor inside {$environment} so it reloads AGENTS.md, project skills, and
            project agents. Then run setup sync-policy --agent=cursor to merge the fail-closed
            beforeShellExecution shell authority guard. Cursor CLI policy and MCP authority
            coverage remain separate and unclaimed. Runtime auto-detection and live enforcement
            remain unverified; select Cursor explicitly with --agent=cursor.
            TXT,
            default => throw new InvalidArgumentException('Unsupported install-plan agent: ' . $agent),
        };
    }

    /** @param list<string> $tokens */
    private function validateTokens(array $tokens): ?string
    {
        $valueOptions = ['profile', 'agent'];
        $count = count($tokens);
        for ($i = 0; $i < $count; ++$i) {
            $token = $tokens[$i];
            if (!str_starts_with($token, '--')) {
                return 'Unknown setup install-plan argument: ' . $token;
            }

            $normalized = strtok(substr($token, 2), '=');
            if (!is_string($normalized) || !in_array($normalized, $valueOptions, true)) {
                return 'Unknown setup install-plan option: --' . (is_string($normalized) ? $normalized : '');
            }

            if (!str_contains($token, '=')) {
                $candidate = $tokens[$i + 1] ?? null;
                if (!is_string($candidate) || str_starts_with($candidate, '--')) {
                    return 'Missing value for setup install-plan option: --' . $normalized;
                }

                ++$i;
            }
        }

        return null;
    }
}
