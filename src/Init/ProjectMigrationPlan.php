<?php

declare(strict_types=1);

namespace voku\AgentLoop\Init;

/**
 * What has to change on disk before this version reads the project, and what stands in the way of doing it.
 *
 * @phpstan-type Step array{owner: string, kind: string, path: string, to: string|null, reason: string}
 * @phpstan-type Conflict array{owner: string, reason: string}
 */
final readonly class ProjectMigrationPlan
{
    /**
     * @param list<Step> $steps
     * @param list<Conflict> $conflicts each needs a human; while there is one, nothing is changed
     */
    public function __construct(public array $steps, public array $conflicts)
    {
    }

    public function isNeeded(): bool
    {
        return $this->steps !== [] || $this->conflicts !== [];
    }

    /** One line for a command that stops because of this plan. */
    public function summary(): string
    {
        $first = $this->conflicts[0]['reason'] ?? ($this->steps === [] ? 'nothing to do' : $this->steps[0]['path'] . ': ' . $this->steps[0]['reason']);
        $more = count($this->steps) + count($this->conflicts) - 1;

        return ($this->conflicts === [] ? 'This project has saved files of an earlier version. ' : 'The saved files of this project need your attention first. ')
            . $first . ($more > 0 ? ' (and ' . $more . ' more)' : '');
    }
}
