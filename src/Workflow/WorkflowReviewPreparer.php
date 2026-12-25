<?php

declare(strict_types=1);

namespace voku\AgentLoop\Workflow;

use RuntimeException;
use voku\AgentLoop\Execution\ExecutionStateStore;
use voku\AgentLoop\Init\InitConfigLoader;
use voku\AgentLoop\ProjectLayout;
use voku\AgentRecallCompiler\Review\ReviewAuditPreparer;
use voku\AgentRecallCompiler\Review\ReviewPromptOptions;

/**
 * Reconciles the deterministic blind-spot report for the current implementation.
 * Review acknowledgement remains a separate authority-bearing decision.
 */
final readonly class WorkflowReviewPreparer
{
    public function __construct(private string $rootPath)
    {
    }

    /**
     * @return array{exists: bool,status: string|null,invalid: bool,contract_revision: int|null,implementation_snapshot: string|null,sha256: string|null}
     */
    public function prepare(TaskContract $contract): array
    {
        if (!$contract->hasNonReservedApproval()) {
            throw new RuntimeException('Finish-owned review preparation requires a non-reserved approved Contract.');
        }

        $snapshot = ImplementationSnapshot::capture($this->rootPath, $contract);
        $reader = new WorkflowReviewReportReader($this->rootPath);
        $current = $reader->read($contract->taskId);
        if ($current['exists'] && $current['invalid']) {
            throw new RuntimeException(
                'Refusing to replace invalid persisted blind-spot report during finish reconciliation: '
                . $reader->absolutePath($contract->taskId),
            );
        }
        if (
            $current['exists']
            && $current['contract_revision'] === $contract->revision
            && $current['implementation_snapshot'] === $snapshot->digest
        ) {
            return $current;
        }

        return $this->write($contract, $snapshot->digest);
    }

    /**
     * Write the stored report again when it was written without a review checkpoint and the pipeline review has passed
     * on this same candidate since, so the report names that review. The digest changes, so only a current report that
     * nobody acknowledged qualifies.
     *
     * @return bool whether the report was written again
     */
    public function prepareAfterPassedReview(TaskContract $contract): bool
    {
        $stored = (new WorkflowReviewReportReader($this->rootPath))->detail($contract->taskId);
        $state = (new ExecutionStateStore($this->rootPath))->find($contract->taskId);
        if (
            $stored->lifecycleStatus !== 'unacknowledged'
            || $stored->implementationSnapshot === null
            || in_array('review_checkpoint_supplied', array_column($stored->findings, 'id'), true)
            || (new PipelineReviewCheckpoint($this->rootPath))->forTask($contract->taskId) === null
            || $state === null
            || (new WorkflowCloseReadinessInspector($this->rootPath))->candidateDriftFailure($contract->taskId, $state->candidateRevision) !== null
        ) {
            return false;
        }
        $this->write($contract, $stored->implementationSnapshot);

        return true;
    }

    /**
     * @return array{exists: bool,status: string|null,invalid: bool,contract_revision: int|null,implementation_snapshot: string|null,sha256: string|null}
     */
    private function write(TaskContract $contract, string $implementationSnapshot): array
    {
        $layout = new ProjectLayout($this->rootPath);
        $outputDirectory = $layout->recallTaskDirectory($contract->taskId);
        $prompting = (new InitConfigLoader($this->rootPath))->effectivePrompting();
        (new ReviewAuditPreparer($this->rootPath))->prepare(
            taskId: $contract->taskId,
            outputDirectory: $outputDirectory,
            contractRevision: $contract->revision,
            implementationSnapshot: $implementationSnapshot,
            promptOptions: new ReviewPromptOptions($prompting['language'], $prompting['blindspots']['tone']),
            // Unverified implementing-agent claims for the review prompt; Recall keeps them out of the report.
            coverageClaims: FocusedTestCoverageClaims::forContract($contract),
            // The pipeline's passed review, so the audit names it instead of warning missing_review_checkpoint (#1706).
            reviewCheckpoint: (new PipelineReviewCheckpoint($this->rootPath))->forTask($contract->taskId),
        );

        $prepared = (new WorkflowReviewReportReader($this->rootPath))->read($contract->taskId);
        if (!$prepared['exists'] || $prepared['invalid'] || $prepared['sha256'] === null) {
            throw new RuntimeException('Blind-spot review preparation completed without a readable exact report identity.');
        }

        return $prepared;
    }
}
