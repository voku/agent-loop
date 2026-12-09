<?php

declare(strict_types=1);

namespace voku\AgentLoop\Init;

use voku\AgentLoop\Execution\CommitAuthority;
use voku\AgentLoop\ProjectLayout;

/**
 * The project's preference for the git actions an agent may take on its own: commit, push, pull request and merge
 * (#1656).
 *
 * It is workflow guidance, never permission and never a security boundary. `permitted` is only the project's
 * preference: an active pipeline's commit_authority denial, Contract approval, CI and merge gates, and host, sandbox
 * and user rules all take precedence. An action the project does not configure keeps the behavior it had before this
 * policy existed: commit states no preference, and push, pull request and merge follow the publication deny rules
 * agent-loop projects for the host (`host_policy.publication`). A malformed declaration reads as denied, never as
 * permitted.
 *
 * @phpstan-import-type InitConfig from InitConfigLoader
 */
final readonly class GitActionPolicy
{
    public const string COMMIT = 'commit';
    public const string PUSH = 'push';
    public const string PULL_REQUEST = 'pull_request';
    public const string MERGE = 'merge';

    /** The actions in their fixed order. */
    public const array ACTIONS = [self::COMMIT, self::PUSH, self::PULL_REQUEST, self::MERGE];

    /** The actions host_policy.publication = projected already denies through native host rules. */
    public const array PUBLICATION_ACTIONS = [self::PUSH, self::PULL_REQUEST, self::MERGE];

    public const string DENIED = 'denied';
    public const string ASK = 'ask';
    public const string PERMITTED = 'permitted';

    /** The values a project may configure. */
    public const array VALUES = [self::DENIED, self::ASK, self::PERMITTED];

    /** No project preference: host and repository rules decide. Never configurable, never permission. */
    public const string UNSET = 'unset';

    public const string SOURCE_DEFAULT = 'agent-loop default';
    public const string SOURCE_PROJECTED = 'host_policy.publication=projected';
    public const string SOURCE_HOST_MANAGED = 'host_policy.publication=host_managed';
    public const string SOURCE_INVALID = 'invalid_config';

    /** What every rendering of the policy states: it grants nothing, and the binding restrictions it names win. */
    private const string NO_AUTHORITY = 'Project policy grants no execution authority; pipeline commit_authority, approval, CI/merge gates and workflow, host and user restrictions stay binding.';

    /** Source labels for the one-line guidance, so a bounded context can always keep it. */
    private const array SHORT_SOURCES = [
        self::SOURCE_DEFAULT => 'default',
        self::SOURCE_PROJECTED => 'host_policy',
        self::SOURCE_HOST_MANAGED => 'host_policy',
        self::SOURCE_INVALID => 'invalid config',
        ProjectLayout::CONFIG_RELATIVE => 'init.json',
    ];

    /** The warning prefix of every git_actions diagnostic InitConfigLoader reports. */
    public const string WARNING_PREFIX = '[WARN] setup config: git_actions';
    public const string SECTION_WARNING = self::WARNING_PREFIX . ' must be an object';

    /**
     * @param array<string, array{value: string, source: string}> $actions action => effective value and its source
     */
    private function __construct(public array $actions, public bool $sectionInvalid)
    {
    }

    /**
     * @param InitConfig $config
     */
    public static function fromConfig(array $config): self
    {
        $warnings = $config['warnings'];
        $sectionInvalid = in_array('[WARN] setup config: invalid JSON', $warnings, true)
            || in_array(self::SECTION_WARNING, $warnings, true);
        $publication = $config['host_policy']['publication'];

        $actions = [];
        foreach (self::ACTIONS as $action) {
            $actions[$action] = match (true) {
                $sectionInvalid || self::warningsFor($warnings, $action) !== [] => ['value' => self::DENIED, 'source' => self::SOURCE_INVALID],
                isset($config['git_actions'][$action]) => ['value' => $config['git_actions'][$action], 'source' => ProjectLayout::CONFIG_RELATIVE],
                !in_array($action, self::PUBLICATION_ACTIONS, true) => ['value' => self::UNSET, 'source' => self::SOURCE_DEFAULT],
                $publication === InitConfigLoader::PUBLICATION_HOST_MANAGED => ['value' => self::UNSET, 'source' => self::SOURCE_HOST_MANAGED],
                default => ['value' => self::DENIED, 'source' => self::SOURCE_PROJECTED],
            };
        }

        return new self($actions, $sectionInvalid);
    }

    /**
     * The diagnostics InitConfigLoader reported for one action.
     *
     * @param list<string> $warnings
     * @return list<string>
     */
    public static function warningsFor(array $warnings, string $action): array
    {
        $prefix = self::WARNING_PREFIX . '.' . $action . ' ';

        return array_values(array_filter($warnings, static fn (string $warning): bool => str_starts_with($warning, $prefix)));
    }

    /**
     * The one guidance line every agent context carries: each effective value with its source, then what wins over
     * it. Given the active pipeline's commit authority, a pipeline denial replaces the project's commit preference;
     * without it, the line states only that gates win, and legend() names where to read commit_authority. Kept to
     * one line so a bounded context can always protect it.
     *
     * @param bool $publicationProjected whether agent-loop projects the publication deny rules to the host
     */
    public function line(bool $publicationProjected, ?CommitAuthority $pipeline = null): string
    {
        // Actions sharing a value and source are named together, in action order, to keep the line short.
        $groups = [];
        foreach ($this->actions as $action => $effective) {
            $key = $action === self::COMMIT && $pipeline?->status === CommitAuthority::DENIED
                ? 'denied by the active pipeline (' . $pipeline->reasonCode . '; project: ' . self::rendered($effective['value']) . ')'
                : self::rendered($effective['value']) . ' (' . self::SHORT_SOURCES[$effective['source']] . ')';
            $groups[$key][] = $action;
        }
        $parts = [];
        foreach ($groups as $verdict => $actions) {
            $parts[] = implode(', ', $actions) . ' ' . $verdict;
        }
        $overridden = array_values(array_filter(
            self::PUBLICATION_ACTIONS,
            fn (string $action): bool => $this->actions[$action]['value'] !== self::DENIED && $this->actions[$action]['source'] === ProjectLayout::CONFIG_RELATIVE,
        ));
        $hostRules = $publicationProjected && $overridden !== []
            ? ' Host deny rules still cover ' . implode(', ', $overridden) . '.'
            : '';

        return 'Git actions: ' . implode('; ', $parts) . '. ' . self::NO_AUTHORITY . $hostRules;
    }

    /**
     * A configured value as agents read it: `permitted` is rendered as what it is, the absence of a project
     * objection, so the guidance never claims a permission nothing has determined (#1656).
     */
    private static function rendered(string $value): string
    {
        return $value === self::PERMITTED ? 'not prohibited by project policy' : $value;
    }

    /** What each value asks of an agent; context may omit it under a tight budget, the values line never. */
    public static function legend(): string
    {
        return 'Git action values: denied = do not run it; ask = ask the developer each time; not prohibited by project policy (configured as permitted) = the project does not object, which is not permission: an active pipeline\'s commit_authority denial, Contract approval, CI and merge gates, and host, sandbox and user rules take precedence; unset = no project preference, host and repository rules decide. Sources: default (agent-loop), host_policy (host_policy.publication: denied when projected, unset when host_managed), init.json (.agent-loop/init.json git_actions), invalid config (read as denied). Read the pipeline commit_authority with `pipeline status <task-id>`.';
    }
}
