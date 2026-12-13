<?php

declare(strict_types=1);

namespace voku\AgentLoop;

use InvalidArgumentException;

/**
 * The single owner of package-shipped resource locations.
 *
 * Setup, hook, prompt and review code all need to find assets this package
 * ships. While each caller spelled the physical directory itself, moving one
 * asset meant editing production code, dogfood runners, CI and tests in lockstep
 * and getting a half-move whenever one of them was missed. Callers ask here
 * instead, so the layout is a fact of this class rather than of every consumer.
 *
 * The relative constants are public because they are also the default source
 * roots a consuming repository uses for its own assets, and because tests assert
 * the shipped layout against them.
 */
final class PackageResources
{
    public const string SKILLS = 'resources/skills';

    public const string SUBAGENTS = 'resources/subagents';

    public const string TOOLS = 'resources/tools';

    public const string GIT_HOOKS = 'resources/githooks';

    public const string MAKE_INCLUDE = 'resources/make/agent-loop.mk';

    private const string PROJECT_INSTRUCTIONS = 'resources/instructions/project-instructions.md';

    private const string OPERATING_PROMPTS = 'resources/prompts/operating-prompts.json';

    private const string CURSOR_AUTHORITY_HOOK = 'resources/hooks/cursor/authority_policy.php';

    private const string REVIEW = 'resources/review';
    private const string VISUAL = 'resources/visual';

    private const string I18N = 'resources/i18n';

    /** Host hook bundles this package ships, keyed by canonical agent name. */
    private const array HOOK_AGENTS = ['codex', 'claude'];

    /**
     * Skills that guide work on this package itself, not work in a repository
     * that consumes it. They name this repository's own gates and paths
     * (`composer ci`, `src/AgentGuidance/`, `docs/dogfood/`), so a consumer
     * projection must not receive them; the owner repository still does.
     *
     * @var list<string>
     */
    public const array MAINTAINER_SKILLS = [
        'agent-guidance-maintenance',
        'agent-learning',
        'agent-loop-dogfood',
    ];

    public static function isMaintainerSkill(string $skillId): bool
    {
        return in_array($skillId, self::MAINTAINER_SKILLS, true);
    }

    public static function makeInclude(): string
    {
        return self::path(self::MAKE_INCLUDE);
    }

    public static function toolsRoot(): string
    {
        return self::path(self::TOOLS);
    }

    public static function subagentsRoot(): string
    {
        return self::path(self::SUBAGENTS);
    }

    public static function gitHooksRoot(): string
    {
        return self::path(self::GIT_HOOKS);
    }

    public static function projectInstructions(): string
    {
        return self::path(self::PROJECT_INSTRUCTIONS);
    }

    public static function operatingPrompts(): string
    {
        return self::path(self::OPERATING_PROMPTS);
    }

    public static function cursorAuthorityHook(): string
    {
        return self::path(self::CURSOR_AUTHORITY_HOOK);
    }

    public static function reviewRoot(): string
    {
        return self::path(self::REVIEW);
    }

    /** Shipped presentation assets: stylesheet, page script and the vendored Mermaid renderer. */
    public static function visualRoot(): string
    {
        return self::path(self::VISUAL);
    }

    /** Message catalogs for human-facing text, one <language>.php each. */
    public static function i18nRoot(): string
    {
        return self::path(self::I18N);
    }

    /**
     * Relative location of a shipped host hook bundle.
     *
     * @throws InvalidArgumentException when the package ships no bundle for the agent
     */
    public static function hooks(string $agent): string
    {
        if (!in_array($agent, self::HOOK_AGENTS, true)) {
            throw new InvalidArgumentException('No package hook bundle is shipped for agent: ' . $agent);
        }

        return 'resources/hooks/' . $agent;
    }

    /**
     * @throws InvalidArgumentException when the package ships no bundle for the agent
     */
    public static function hooksRoot(string $agent): string
    {
        return self::path(self::hooks($agent));
    }

    private static function path(string $relative): string
    {
        return dirname(__DIR__) . '/' . $relative;
    }
}
