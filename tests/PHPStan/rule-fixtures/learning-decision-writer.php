<?php

declare(strict_types=1);

namespace voku\AgentLoop\Workflow\Fixture;

use voku\AgentLearning\RunLearningDecisionStatus;
use voku\AgentLearning\RunLearningDecisionStore;

final class SideEntryLearningWriter
{
    public function write(RunLearningDecisionStore $store, ?RunLearningDecisionStore $maybe): void
    {
        $store->record('run:T-1:1', RunLearningDecisionStatus::NO_DURABLE_LEARNING, 'lars', null, [], null);
        (new RunLearningDecisionStore('/tmp/learning'))->record('run:T-1:1', RunLearningDecisionStatus::NO_DURABLE_LEARNING, 'lars', null, [], null);
        $maybe?->find('run:T-1:1');
        $store->find('run:T-1:1');
    }
}
