<?php

declare(strict_types=1);

namespace voku\AgentLoop\Workflow;

use RuntimeException;
use InvalidArgumentException;
use voku\AgentLoop\Execution\ExecutionEvidenceKind;
use voku\AgentLoop\Execution\ExecutionEvidenceStore;
use voku\AgentLoop\Execution\ExecutionPlanStore;
use voku\AgentLoop\Execution\ExecutionStateStore;
use voku\AgentLoop\Execution\GitHubActionsRunSource;
use voku\AgentLoop\Execution\RemoteValidationAttestationStore;
use voku\AgentLoop\Execution\StageOutcome;
use voku\AgentLoop\Run\GovernedRunStore;

/**
 * Recorded remote verification of the accepted candidate. Separate from session evidence:
 * finish can execute a command locally even after verify accepted a CI pass.
 *
 * @phpstan-import-type Record from RemoteValidationAttestationStore
 */
final readonly class RemoteVerificationReport
{
    public function __construct(private string $rootPath)
    {
    }

    /** @return list<array<string, string>>|null Null means the verification evidence could not be read or bound. */
    public function rows(TaskContract $contract): ?array
    {
        try {
            $task = $contract->taskId;
            $state = (new ExecutionStateStore($this->rootPath))->find($task);
            if ($state === null || $state->currentStageId !== null || $state->attention !== null) {
                return [];
            }
            $run = (new GovernedRunStore($this->rootPath))->findForContract($contract);
            $plan = (new ExecutionPlanStore($this->rootPath))->load($task);
            if ($run === null || !$plan->isBoundToRun($run) || $state->runId !== $run->runId
                || $state->contractRevision !== $plan->contractRevision || $state->executionPlanDigest !== $plan->digest()) {
                return [];
            }
            foreach (array_reverse($state->history) as $accepted) {
                $result = $accepted->result;
                if ($result->stageId !== 'verify') {
                    continue;
                }
                if ($result->outcome !== StageOutcome::PASS || $result->candidateRevision !== $state->candidateRevision
                    || $result->runId !== $run->runId || $result->taskId !== $task || $result->contractRevision !== $plan->contractRevision
                    || $result->executionPlanDigest !== $state->executionPlanDigest) {
                    return null;
                }
                $rows = [];
                $evidence = new ExecutionEvidenceStore($this->rootPath);
                $store = new RemoteValidationAttestationStore($this->rootPath);
                foreach ($result->validationReferences as $reference) {
                    $claim = $evidence->currentClaim($reference, $plan, 'verify', $result->attempt, $result->candidateRevision);
                    if ($claim->kind !== ExecutionEvidenceKind::REMOTE_VALIDATION) {
                        continue;
                    }
                    $bound = $store->bound($plan, $result, $claim);
                    $rows[] = self::row($bound['record'], $bound['command'], $bound['digest']);
                }

                return $rows;
            }
        } catch (RuntimeException | InvalidArgumentException) {
            return null;
        }

        return [];
    }

    /**
     * @param Record $record
     * @return array<string, string>
     */
    private static function row(array $record, string $command, string $digest): array
    {
        $run = $record['remote_run'];
        $url = GitHubActionsRunSource::parseUrl($run['url']);
        if ($url['repository'] !== $run['repository'] || $url['run_id'] !== $run['run_id']
            || ($url['attempt'] !== null && $url['attempt'] !== $run['run_attempt'])
            || ($record['attested_by'] !== null && $run['conclusion'] !== 'success') || $run['status'] !== 'completed') {
            throw new RuntimeException('Inconsistent remote run identity.');
        }
        $row = [
            'command' => $command,
            'url' => sprintf('https://github.com/%s/actions/runs/%d/attempts/%d', $url['repository'], $url['run_id'], $run['run_attempt']),
            'run_attempt' => (string) $run['run_attempt'],
            'head_sha' => $run['head_sha'],
            'workflow' => $run['workflow_path'],
            'run_conclusion' => $run['conclusion'],
            'candidate' => $record['candidate_revision'],
            'verify_attempt' => (string) $record['attempt'],
            'contract_revision' => (string) $record['contract_revision'],
            'coverage' => $record['attested_by'] === null ? 'declared' : 'human_attested',
        ];
        if ($record['attested_by'] !== null) {
            $row['attested_by'] = $record['attested_by'];
            $row['statement'] = RemoteValidationAttestationStore::STATEMENT;
        } else {
            $source = $record['coverage_source'] ?? [];
            $row['coverage_source'] = $source['path'] . ' @ ' . $source['commit'];
            if (isset($source['blob'])) {
                $row['coverage_blob'] = $source['blob'];
            }
            $row['statement'] = RemoteValidationAttestationStore::DECLARED_STATEMENT;
            $jobs = [];
            foreach ($record['observed_jobs'] ?? [] as $job) {
                if ($job['command'] === $command) {
                    $jobs[] = $job['job'] . ' / ' . implode(', ', array_column($job['steps'], 'name'));
                }
            }
            if ($jobs === []) {
                throw new RuntimeException('No observed job for the command.');
            }
            $row['observed_jobs_and_steps'] = implode(' | ', $jobs);
        }

        return $row + ['evidence_digest' => 'sha256:' . $digest];
    }
}
