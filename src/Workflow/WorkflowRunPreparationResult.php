<?php

declare(strict_types=1);

namespace voku\AgentLoop\Workflow;

use voku\AgentLoop\Run\GovernedRun;
use voku\AgentSession\Session;

final readonly class WorkflowRunPreparationResult
{
    /** No governed Run existed; one was prepared. */
    public const string PREPARED = 'prepared';
    /** The governed Run already bound the approved revision. */
    public const string REUSED = 'reused';
    /** The open Run continued under a revision that only carries its approval (#1263). */
    public const string CONTINUED = 'continued';
    /** A new governed Run superseded the previous one. */
    public const string REPLACED = 'replaced';

    /** @param self::PREPARED|self::REUSED|self::CONTINUED|self::REPLACED $transition */
    public function __construct(
        public GovernedRun $run,
        public Session $session,
        public string $learningRoot,
        public string $preparedManifestPath,
        public string $compiledManifestPath,
        public ?string $searchWarning,
        public ?string $kanbanWarning,
        public string $transition,
        /** Existing PHP scope outside the recorded map scope, which preparation does not index (#1867). */
        public ?string $unindexedScopeWarning = null,
        /** Why Recall was compiled without learning, for a quick task only. */
        public ?string $learningWarning = null,
    ) {
    }
}
