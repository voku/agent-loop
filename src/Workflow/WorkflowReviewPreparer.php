<?php

declare(strict_types=1);

namespace voku\AgentLoop\Workflow;

use RuntimeException;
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

        $layout = new ProjectLayout($this->rootPath);
        $outputDirectory = $layout->recallTaskDirectory($contract->taskId);
        $prompting = (new InitConfigLoader($this->rootPath))->load($layout->configPath())['prompting'];
        (new ReviewAuditPreparer($this->rootPath))->prepare(
            taskId: $contract->taskId,
            outputDirectory: $outputDirectory,
            contractRevision: $contract->revision,
            implementationSnapshot: $snapshot->digest,
            promptOptions: new ReviewPromptOptions($prompting['language'], $prompting['blindspots']['tone']),
            // Unverified implementing-agent claims for the review prompt; Recall keeps them out of the report.
            coverageClaims: FocusedTestCoverageClaims::forContract($contract),
            // The pipeline's passed review, so the audit names it instead of warning missing_review_checkpoint (#1706).
            reviewCheckpoint: (new PipelineReviewCheckpoint($this->rootPath))->forTask($contract->taskId),
        );

        $prepared = $reader->read($contract->taskId);
        if (!$prepared['exists'] || $prepared['invalid'] || $prepared['sha256'] === null) {
            throw new RuntimeException('Blind-spot review preparation completed without a readable exact report identity.');
        }

        return $prepared;
    }
}
