<?php

declare(strict_types=1);

namespace voku\AgentLoop\Workflow;

use InvalidArgumentException;
use voku\AgentLoop\Init\InitConfigLoader;

/**
 * The typed surfaces a Contract may declare at plan time (#1492), and the advisory developer
 * hints a complete finish derives from them. A hint names an activity and points at the
 * Contract's own scope and validation commands; it is never a reviewer, stage, blocker,
 * Learning input or claim that verification was sufficient, and nothing executes it.
 */
final class ContractSurface
{
    /** Canonical order; each surface maps to the activity its advisory hint suggests. */
    public const array ACTIVITIES = [
        'ui' => 'simulated-user and accessibility checks',
        'public_api' => 'consumer and compatibility tests',
        'cli' => 'usage and error-path checks',
        'auth' => 'authorization tests',
        'data_query' => 'performance, injection and isolation checks',
        'config' => 'secure defaults and recovery',
        'library' => 'consumer and compatibility tests',
        'docs' => 'executable examples',
        'refactor' => 'differential behaviour checks',
    ];

    /**
     * @param list<string> $surfaces
     *
     * @return list<string> the surfaces in canonical order
     */
    public static function canonical(array $surfaces): array
    {
        $seen = [];
        foreach ($surfaces as $surface) {
            if (!array_key_exists($surface, self::ACTIVITIES)) {
                throw new InvalidArgumentException(sprintf(
                    'Unknown Contract surface %s; use one of: %s.',
                    InitConfigLoader::untrustedValue($surface),
                    implode(', ', array_keys(self::ACTIVITIES)),
                ));
            }
            if (isset($seen[$surface])) {
                throw new InvalidArgumentException('Contract surface ' . $surface . ' is listed more than once.');
            }
            $seen[$surface] = true;
        }

        return array_values(array_filter(
            array_keys(self::ACTIVITIES),
            static fn (string $surface): bool => isset($seen[$surface]),
        ));
    }

    /**
     * @return list<array{surface: string, activity: string, entry_points: list<string>, authority: 'advisory'}>
     */
    public static function developerHints(TaskContract $contract): array
    {
        $entryPoints = array_values(array_unique([...$contract->scope, ...$contract->validation]));

        return array_map(
            static fn (string $surface): array => [
                'surface' => $surface,
                'activity' => self::ACTIVITIES[$surface],
                'entry_points' => $entryPoints,
                'authority' => 'advisory',
            ],
            $contract->surfaces,
        );
    }
}
