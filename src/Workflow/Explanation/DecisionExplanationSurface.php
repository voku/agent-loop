<?php

declare(strict_types=1);

namespace voku\AgentLoop\Workflow\Explanation;

use RuntimeException;
use voku\AgentLoop\Workflow\WorkflowTaskId;

/**
 * A task's saved decision explanation as an embedding host shows it next to
 * the pending decision card. The binding is resolved against the decision
 * pending when forTask() is called, and html() is the page that
 * "workflow explain --format html" writes: a stale or unlinked explanation is
 * already marked there and its preference withheld, so a host serves the page
 * as it is. Presentation only: nothing here approves, records or gates.
 */
final readonly class DecisionExplanationSurface
{
    private function __construct(
        public string $taskId,
        public DecisionExplanation $explanation,
        public DecisionBinding $binding,
    ) {
    }

    /**
     * The task's saved explanation bound to the decision pending now, or null when none is saved.
     *
     * @throws RuntimeException when the saved explanation cannot be read or is invalid, the pending
     *         decision cannot be projected, or the task id or state path is unsafe; the host decides
     *         how much that matters
     *
     * @phpstan-impure reads the saved document and the pending decision, which change between calls
     */
    public static function forTask(string $rootPath, string $taskId, ?string $digest = null): ?self
    {
        $taskId = (new WorkflowTaskId($taskId))->value;
        $store = new DecisionExplanationStore($rootPath);
        $explanation = $digest === null ? $store->find($taskId) : $store->version($taskId, $digest);
        if ($explanation === null) {
            return null;
        }

        return new self($taskId, $explanation, DecisionBinding::resolve($explanation->decision, DecisionBinding::pendingDecision($rootPath, $taskId)));
    }

    /**
     * The complete, self-contained offline HTML page.
     *
     * @param string|null $generatedAt the time shown on the page; defaults to now (UTC)
     */
    public function html(?string $generatedAt = null): string
    {
        return DecisionExplanationHtmlRenderer::fromPackageResources()
            ->render($this->taskId, $this->explanation, $this->binding->withReference($this->explanation->digest()), $generatedAt ?? gmdate('Y-m-d\TH:i:s\Z'));
    }
}
