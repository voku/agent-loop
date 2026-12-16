<?php

declare(strict_types=1);

namespace voku\AgentLoop\Execution;

use DateTimeImmutable;
use DateTimeInterface;
use JsonException;
use RuntimeException;
use voku\AgentLoop\Init\InitReviewPolicySettings;
use voku\AgentLoop\PathResolver;
use voku\AgentLoop\ProjectLayout;
use voku\AgentLoop\Run\CanonicalJson;
use voku\AgentLoop\Run\GovernedRunStore;
use voku\AgentLoop\Workflow\TaskContract;
use voku\AgentLoop\Workflow\TaskContractStore;
use voku\AgentLoop\Workflow\WorkflowActorAttribution;

final readonly class ExecutionProfileSelectionStore
{
    public function __construct(private string $rootPath)
    {
    }

    /**
     * @param list<string>|null $reviewers authorized task reviewer override; surgical and standard only, and never
     *                                     without a reviewer the committed `review.required_reviewers` names
     */
    public function select(string $taskId, ExecutionProfileName $profile, string $actor, ?array $reviewers = null): ExecutionProfileSelection
    {
        $actor = WorkflowActorAttribution::normalize($actor, 'select an execution profile');

        $contract = (new TaskContractStore($this->rootPath))->load($taskId);
        if ($contract->status !== TaskContract::APPROVED) {
            throw new RuntimeException('Execution profile selection requires an approved Contract.');
        }
        if ((new GovernedRunStore($this->rootPath))->findForContract($contract) !== null) {
            throw new RuntimeException(
                'Execution profile cannot change after the governed Run exists. Supersede the Contract first.',
            );
        }

        $reviewers = $reviewers === null ? null : self::reviewers($reviewers, $profile);
        // Refuse before writing: a selection the plan could never honour would only fail later, at enter.
        EffectiveReviewPolicy::forSelection($this->rootPath, $contract, $profile, $reviewers);

        $selection = new ExecutionProfileSelection(
            $taskId,
            $contract->revision,
            $this->contractSource($contract),
            $profile,
            $actor,
            (new DateTimeImmutable())->format(DateTimeInterface::ATOM),
            $this->path($taskId),
            $reviewers,
        );
        $this->write($selection);

        return $selection;
    }

    public function resolve(TaskContract $contract): ExecutionProfileName
    {
        $selection = $this->find($contract->taskId);
        if ($selection === null || !$this->appliesTo($selection, $contract)) {
            // A Contract whose whole scope is committed documentation runs without review stages (#1868, decision 9).
            return (new InitReviewPolicySettings($this->rootPath))->documentationOnly($contract->baseCommit, $contract->scope)
                ? ExecutionProfileName::MANUAL
                : ExecutionProfileName::STANDARD;
        }

        return $selection->profile;
    }

    /** @return non-empty-list<string>|null the task reviewer override bound to this Contract revision and source */
    public function resolveReviewers(TaskContract $contract): ?array
    {
        $selection = $this->find($contract->taskId);

        return $selection === null || !$this->appliesTo($selection, $contract) ? null : $selection->reviewers;
    }

    public function find(string $taskId): ?ExecutionProfileSelection
    {
        $path = $this->path($taskId);
        if (!is_file($path)) {
            return null;
        }
        $contents = file_get_contents($path);
        if (!is_string($contents)) {
            throw new RuntimeException('Unable to read execution profile selection: ' . $path);
        }

        try {
            $data = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new RuntimeException('Invalid execution profile selection JSON in ' . $path . ': ' . $exception->getMessage(), 0, $exception);
        }
        if (!is_array($data) || ($data['schema_version'] ?? null) !== '1.0' || ($data['kind'] ?? null) !== 'execution_profile_selection') {
            throw new RuntimeException('Unsupported execution profile selection schema in ' . $path . '.');
        }
        $storedTaskId = $this->requiredString($data, 'task_id', $path);
        if ($storedTaskId !== $taskId) {
            throw new RuntimeException('Execution profile selection task id does not match requested task.');
        }
        $revision = $data['contract_revision'] ?? null;
        if (!is_int($revision) || $revision < 1) {
            throw new RuntimeException('Execution profile selection requires positive contract_revision.');
        }
        $source = $data['contract_source'] ?? null;
        if (!is_array($source)) {
            throw new RuntimeException('Execution profile selection requires contract_source.');
        }
        $sourcePath = $this->requiredString($source, 'path', $path . '#contract_source');
        $sourceSha = ExecutionArtifactValue::sha256(
            $source['sha256'] ?? null,
            $path . '#contract_source.sha256',
        );
        $profile = ExecutionProfileName::tryFrom($this->requiredString($data, 'profile', $path));
        if (!$profile instanceof ExecutionProfileName) {
            throw new RuntimeException('Unsupported execution profile in ' . $path . '.');
        }

        $selectedBy = $this->requiredString($data, 'selected_by', $path);
        // Older artifacts may contain an actor label written before the reserved
        // standing: namespace was enforced. It must not activate a profile.
        if (str_starts_with(trim($selectedBy), 'standing:')) {
            return null;
        }

        $reviewers = $data['reviewers'] ?? null;
        if ($reviewers !== null) {
            if (!is_array($reviewers) || !array_is_list($reviewers)) {
                throw new RuntimeException('Execution profile selection reviewers must be a list in ' . $path . '.');
            }
            $reviewers = self::reviewers($reviewers, $profile);
        }

        return new ExecutionProfileSelection(
            $taskId,
            $revision,
            ['path' => $sourcePath, 'sha256' => $sourceSha],
            $profile,
            $selectedBy,
            $this->requiredString($data, 'selected_at', $path),
            $path,
            $reviewers,
        );
    }

    /**
     * @param list<mixed> $reviewers
     * @return non-empty-list<string>
     */
    private static function reviewers(array $reviewers, ExecutionProfileName $profile): array
    {
        if (!in_array($profile->value, InitReviewPolicySettings::REVIEWERS_APPLY_TO_PROFILES, true)) {
            throw new RuntimeException(sprintf(
                'A reviewer selection applies only to the %s profiles, not %s. Hardened keeps its fixed chain; required reviewers are appended to it.',
                implode(' and ', InitReviewPolicySettings::REVIEWERS_APPLY_TO_PROFILES),
                $profile->value,
            ));
        }
        $ids = [];
        foreach ($reviewers as $reviewer) {
            if (!is_string($reviewer) || !ReviewerCatalog::isAvailable($reviewer)) {
                throw new RuntimeException(sprintf(
                    'Unknown or unavailable reviewer %s. Available reviewers: %s.',
                    is_string($reviewer) ? $reviewer : get_debug_type($reviewer),
                    implode(', ', ReviewerCatalog::availableIds()),
                ));
            }
            if (in_array($reviewer, $ids, true)) {
                throw new RuntimeException('Reviewer ' . $reviewer . ' is listed twice; each reviewer runs once.');
            }
            $ids[] = $reviewer;
        }
        if ($ids === []) {
            throw new RuntimeException('A reviewer selection needs at least one reviewer; omit it to keep the project policy.');
        }

        return $ids;
    }

    public function path(string $taskId): string
    {
        return (new ProjectLayout($this->rootPath))->executionProfileSelectionPath($taskId);
    }

    private function appliesTo(ExecutionProfileSelection $selection, TaskContract $contract): bool
    {
        return $selection->contractRevision === $contract->revision
            && $selection->contractSource === $this->contractSource($contract);
    }

    /** @return array{path: non-empty-string, sha256: non-empty-string} */
    private function contractSource(TaskContract $contract): array
    {
        $sha = hash_file('sha256', $contract->path);
        if ($sha === false) {
            throw new RuntimeException('Unable to hash Contract for execution profile selection: ' . $contract->path);
        }
        $path = PathResolver::relativeTo($this->rootPath, $contract->path);
        if ($path === '') {
            throw new RuntimeException('Unable to resolve Contract path for execution profile selection.');
        }

        return ['path' => $path, 'sha256' => 'sha256:' . $sha];
    }

    private function write(ExecutionProfileSelection $selection): void
    {
        $directory = dirname($selection->path);
        if (!is_dir($directory) && !mkdir($directory, 0o775, true) && !is_dir($directory)) {
            throw new RuntimeException('Unable to create execution profile selection directory: ' . $directory);
        }
        $tmp = $selection->path . '.tmp.' . bin2hex(random_bytes(6));
        if (file_put_contents($tmp, CanonicalJson::pretty($selection->toArray())) === false || !rename($tmp, $selection->path)) {
            if (is_file($tmp)) {
                @unlink($tmp);
            }
            throw new RuntimeException('Unable to write execution profile selection: ' . $selection->path);
        }
    }

    /**
     * @param array<string, mixed> $data
     * @return non-empty-string
     */
    private function requiredString(array $data, string $key, string $path): string
    {
        return ExecutionArtifactValue::string($data[$key] ?? null, $path . '#' . $key);
    }
}
