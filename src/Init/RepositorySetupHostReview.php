<?php

declare(strict_types=1);

namespace voku\AgentLoop\Init;

/**
 * One host's setup review as RepositorySetupService::reviewHosts() computed it in a single pass:
 * the projection, the legal operations and the reviewed install/uninstall plans (without hooks),
 * or the owner's refusal for that host.
 */
final readonly class RepositorySetupHostReview
{
    /** @param list<RepositorySetupOperation> $legalOperations */
    public function __construct(
        public string $agent,
        public ?RepositorySetupProjection $projection = null,
        public array $legalOperations = [],
        public ?ManagedAssetChangePlan $installPlan = null,
        public ?ManagedAssetChangePlan $uninstallPlan = null,
        public ?string $error = null,
    ) {
    }
}
