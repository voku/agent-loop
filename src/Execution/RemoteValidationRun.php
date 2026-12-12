<?php

declare(strict_types=1);

namespace voku\AgentLoop\Execution;

use InvalidArgumentException;
use RuntimeException;

/**
 * One finished remote CI run, as its provider reports it (#1602).
 *
 * Loop binds such a run to a governed candidate only through facts it can check itself: the run passed, it ran in the
 * project's repository, and its commit holds exactly the candidate tree. Which commands the run executed is not one of
 * them: a named human attests that the run covers the approved validation, or, for a plan that froze remote acceptance
 * (#1724), the Contract-approved coverage maps each command to jobs and steps whose results the provider reports in
 * `$jobs`.
 *
 * @phpstan-type RemoteValidationJob array{name: string, head_sha: string, status: string, conclusion: string, steps: list<array{name: string, conclusion: string}>}
 */
final readonly class RemoteValidationRun
{
    public const string PROVIDER_GITHUB_ACTIONS = 'github_actions';

    public string $provider;
    public string $repository;
    public string $headSha;
    public string $status;
    public string $conclusion;
    public string $workflowPath;
    public string $event;
    public string $url;

    /** @param list<RemoteValidationJob>|null $jobs the jobs of exactly this run attempt; null when they were not read */
    public function __construct(
        string $provider,
        string $repository,
        public int $runId,
        public int $runAttempt,
        string $headSha,
        string $status,
        string $conclusion,
        string $workflowPath,
        string $event,
        string $url,
        public ?array $jobs = null,
    ) {
        $this->provider = trim($provider);
        $this->repository = trim($repository);
        $this->headSha = strtolower(trim($headSha));
        $this->status = trim($status);
        $this->conclusion = trim($conclusion);
        $this->workflowPath = trim($workflowPath);
        $this->event = trim($event);
        $this->url = trim($url);
        if ($this->provider !== self::PROVIDER_GITHUB_ACTIONS) {
            throw new InvalidArgumentException('Remote validation supports only the github_actions provider.');
        }
        if (preg_match('#^[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+$#', $this->repository) !== 1) {
            throw new InvalidArgumentException('A remote validation run names its repository as owner/name.');
        }
        if ($this->runId < 1 || $this->runAttempt < 1) {
            throw new InvalidArgumentException('A remote validation run has a positive run id and attempt.');
        }
        if (preg_match('/^[0-9a-f]{40,64}$/', $this->headSha) !== 1) {
            throw new InvalidArgumentException('A remote validation run names its exact head commit.');
        }
        if ($this->workflowPath === '' || $this->url === '') {
            throw new InvalidArgumentException('A remote validation run names its workflow and URL.');
        }
        foreach ($this->jobs ?? [] as $job) {
            if ($job['name'] === '' || preg_match('/^[0-9a-f]{40,64}$/', $job['head_sha']) !== 1) {
                throw new InvalidArgumentException('A remote validation job names itself and its exact head commit.');
            }
        }
    }

    /**
     * The jobs of this run attempt named `$name`, in the provider's order.
     *
     * @return list<RemoteValidationJob>
     */
    public function jobsNamed(string $name): array
    {
        return array_values(array_filter($this->jobs ?? [], static fn (array $job): bool => $job['name'] === $name));
    }

    /** Refuses a run that has not finished or did not pass: only a pass is ever imported. */
    public function assertPassed(): void
    {
        if ($this->status !== 'completed' || $this->conclusion !== 'success') {
            throw new RuntimeException(sprintf(
                'REMOTE_VALIDATION_NOT_PASSED: %s is %s with conclusion %s; only a completed, successful run can stand in for local validation.',
                $this->url,
                $this->status === '' ? 'unknown' : $this->status,
                $this->conclusion === '' ? 'none' : $this->conclusion,
            ));
        }
    }

    /** @return array{provider: string, repository: string, run_id: int, run_attempt: int, head_sha: string, status: string, conclusion: string, workflow_path: string, event: string, url: string} */
    public function toArray(): array
    {
        return [
            'provider' => $this->provider,
            'repository' => $this->repository,
            'run_id' => $this->runId,
            'run_attempt' => $this->runAttempt,
            'head_sha' => $this->headSha,
            'status' => $this->status,
            'conclusion' => $this->conclusion,
            'workflow_path' => $this->workflowPath,
            'event' => $this->event,
            'url' => $this->url,
        ];
    }
}
