<?php

declare(strict_types=1);

namespace voku\AgentLoop\Workflow\Transparency;

use voku\AgentLoop\Workflow\HumanReviewDiffCollector;

/**
 * Observed changes split by the approved Contract scope.
 *
 * `observed` is what separates "nothing changed outside scope" from "nothing
 * could be observed". Collapsing the two would let an unobservable repository
 * read as a clean one.
 *
 * Agent Loop's own records under the state root are not application changes:
 * they are left out of both lists unless the Contract scope names a path inside
 * the state root, as in `workflow review`. The observation keeps every path.
 */
final readonly class ScopeCoverage
{
    /**
     * @param list<string> $changedInScope
     * @param list<string> $changedOutsideScope
     */
    public function __construct(
        public bool $observed,
        public array $changedInScope,
        public array $changedOutsideScope,
    ) {
    }

    /**
     * @param list<string> $contractScope the Contract's scope entries as written
     * @param string       $stateRoot     the state root relative to the project root
     */
    public static function fromObservation(
        RepositoryObservation $observation,
        ApprovedScope $scope,
        array $contractScope,
        string $stateRoot,
    ): self {
        if (!$observation->isObserved()) {
            return new self(false, [], []);
        }

        $partition = $scope->partition(
            HumanReviewDiffCollector::visibleChangedPaths($observation->changedFiles, $contractScope, $stateRoot),
        );

        return new self(true, $partition['inside'], $partition['outside']);
    }

    /**
     * @return array{
     *     observed: bool,
     *     changed_in_scope: list<string>,
     *     changed_outside_scope: list<string>
     * }
     */
    public function toArray(): array
    {
        return [
            'observed' => $this->observed,
            'changed_in_scope' => $this->changedInScope,
            'changed_outside_scope' => $this->changedOutsideScope,
        ];
    }
}
