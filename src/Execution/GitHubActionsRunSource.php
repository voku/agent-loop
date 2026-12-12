<?php

declare(strict_types=1);

namespace voku\AgentLoop\Execution;

use JsonException;
use RuntimeException;

/**
 * Reads a GitHub Actions workflow run through the GitHub CLI (`gh api`), which brings the host's own authentication
 * and proxy settings (#1602). It reports what GitHub states; binding the run to a candidate is the gateway's work.
 *
 * For a completed run it also reads the jobs of exactly that run attempt, with their steps (#1724), so remote acceptance
 * can check the jobs and steps the Contract-approved coverage names.
 *
 * @phpstan-import-type RemoteValidationJob from RemoteValidationRun
 */
final readonly class GitHubActionsRunSource implements RemoteValidationRunSource
{
    /** @param list<string> $command the GitHub CLI invocation; tests replace it */
    public function __construct(private array $command = ['gh'])
    {
    }

    /** @return array{repository: string, run_id: int, attempt: int|null} */
    public static function parseUrl(string $runUrl): array
    {
        if (preg_match('#^https://github\.com/([A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+)/actions/runs/([1-9][0-9]*)(?:/attempts/([1-9][0-9]*))?/?$#', trim($runUrl), $matches) !== 1) {
            throw new RuntimeException('REMOTE_VALIDATION_URL: expected https://github.com/<owner>/<repo>/actions/runs/<run-id>[/attempts/<n>], got ' . $runUrl);
        }

        return [
            'repository' => $matches[1],
            'run_id' => (int) $matches[2],
            'attempt' => isset($matches[3]) ? (int) $matches[3] : null,
        ];
    }

    public function find(string $runUrl): RemoteValidationRun
    {
        $parsed = self::parseUrl($runUrl);
        $endpoint = sprintf('repos/%s/actions/runs/%d', $parsed['repository'], $parsed['run_id'])
            . ($parsed['attempt'] === null ? '' : '/attempts/' . $parsed['attempt']);
        $output = $this->api($endpoint);
        try {
            $workflowRun = json_decode($output, true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new RuntimeException('REMOTE_VALIDATION_UNREADABLE: GitHub returned no JSON workflow run for ' . $runUrl . '.', previous: $exception);
        }
        if (!is_array($workflowRun)) {
            throw new RuntimeException('REMOTE_VALIDATION_UNREADABLE: GitHub returned no workflow run for ' . $runUrl . '.');
        }
        $repository = is_array($workflowRun['repository'] ?? null) ? ($workflowRun['repository']['full_name'] ?? null) : null;
        $runId = $workflowRun['id'] ?? null;
        $attempt = $workflowRun['run_attempt'] ?? null;
        $headSha = $workflowRun['head_sha'] ?? null;
        if (!is_string($repository) || !is_int($runId) || !is_int($attempt) || !is_string($headSha)) {
            throw new RuntimeException('REMOTE_VALIDATION_UNREADABLE: the workflow run of ' . $runUrl . ' lacks its repository, id, attempt or head commit.');
        }
        if (strcasecmp($repository, $parsed['repository']) !== 0 || $runId !== $parsed['run_id'] || ($parsed['attempt'] !== null && $attempt !== $parsed['attempt'])) {
            throw new RuntimeException('REMOTE_VALIDATION_UNREADABLE: GitHub answered for another run than ' . $runUrl . '.');
        }

        $status = is_string($workflowRun['status'] ?? null) ? $workflowRun['status'] : '';

        return new RemoteValidationRun(
            RemoteValidationRun::PROVIDER_GITHUB_ACTIONS,
            $repository,
            $runId,
            $attempt,
            $headSha,
            $status,
            is_string($workflowRun['conclusion'] ?? null) ? $workflowRun['conclusion'] : '',
            is_string($workflowRun['path'] ?? null) ? $workflowRun['path'] : (is_string($workflowRun['name'] ?? null) ? $workflowRun['name'] : 'unknown'),
            is_string($workflowRun['event'] ?? null) ? $workflowRun['event'] : '',
            is_string($workflowRun['html_url'] ?? null) ? $workflowRun['html_url'] : $runUrl,
            // A run that has not completed is never evidence, so its jobs are not read.
            $status === 'completed' ? $this->jobs($repository, $runId, $attempt) : null,
        );
    }

    /**
     * The jobs of exactly run attempt `$attempt`, with the name and conclusion of each step. A run with more jobs than
     * one page holds is refused rather than read partly.
     *
     * @return list<RemoteValidationJob>
     */
    private function jobs(string $repository, int $runId, int $attempt): array
    {
        $endpoint = sprintf('repos/%s/actions/runs/%d/attempts/%d/jobs?per_page=100', $repository, $runId, $attempt);
        try {
            $page = json_decode($this->api($endpoint), true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new RuntimeException('REMOTE_VALIDATION_UNREADABLE: GitHub returned no JSON job list for ' . $endpoint . '.', previous: $exception);
        }
        $listed = is_array($page) ? ($page['jobs'] ?? null) : null;
        if (!is_array($listed) || !array_is_list($listed) || !is_int($page['total_count'] ?? null)) {
            throw new RuntimeException('REMOTE_VALIDATION_UNREADABLE: GitHub returned no job list for ' . $endpoint . '.');
        }
        if ($page['total_count'] > count($listed)) {
            throw new RuntimeException(sprintf('REMOTE_VALIDATION_UNREADABLE: run %d attempt %d has %d jobs; only runs with at most 100 jobs are read.', $runId, $attempt, $page['total_count']));
        }
        $jobs = [];
        foreach ($listed as $job) {
            $name = is_array($job) ? ($job['name'] ?? null) : null;
            $headSha = is_array($job) ? ($job['head_sha'] ?? null) : null;
            if (!is_array($job) || !is_string($name) || !is_string($headSha) || !is_array($job['steps'] ?? [])) {
                throw new RuntimeException('REMOTE_VALIDATION_UNREADABLE: a job of ' . $endpoint . ' lacks its name, head commit or steps.');
            }
            $steps = [];
            foreach (is_array($job['steps'] ?? null) ? $job['steps'] : [] as $step) {
                if (!is_array($step) || !is_string($step['name'] ?? null)) {
                    throw new RuntimeException('REMOTE_VALIDATION_UNREADABLE: a step of job ' . $name . ' lacks its name.');
                }
                $steps[] = ['name' => $step['name'], 'conclusion' => is_string($step['conclusion'] ?? null) ? $step['conclusion'] : ''];
            }
            $jobs[] = [
                'name' => $name,
                'head_sha' => strtolower($headSha),
                'status' => is_string($job['status'] ?? null) ? $job['status'] : '',
                'conclusion' => is_string($job['conclusion'] ?? null) ? $job['conclusion'] : '',
                'steps' => $steps,
            ];
        }

        return $jobs;
    }

    private function api(string $endpoint): string
    {
        $pipes = [];
        $process = proc_open(
            [...$this->command, 'api', '-H', 'Accept: application/vnd.github+json', $endpoint],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        if (!is_resource($process)) {
            throw new RuntimeException('REMOTE_VALIDATION_UNREADABLE: the GitHub CLI (gh) could not be started.');
        }
        fclose($pipes[0]);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit = proc_close($process);
        if ($exit !== 0) {
            throw new RuntimeException(sprintf(
                'REMOTE_VALIDATION_UNREADABLE: gh api %s failed (exit %d): %s',
                $endpoint,
                $exit,
                trim(mb_strcut(mb_scrub($stderr, 'UTF-8'), 0, 500, 'UTF-8')),
            ));
        }

        return $stdout;
    }
}
