<?php

declare(strict_types=1);

namespace voku\AgentLoop\Execution;

final readonly class ExecutionProfileSelection
{
    /**
     * @param array{path: non-empty-string, sha256: non-empty-string} $contractSource
     * @param non-empty-list<string>|null $reviewers the authorized task reviewer override (#1511), null keeps the project policy
     */
    public function __construct(
        public string $taskId,
        public int $contractRevision,
        public array $contractSource,
        public ExecutionProfileName $profile,
        public string $selectedBy,
        public string $selectedAt,
        public string $path,
        public ?array $reviewers = null,
    ) {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        $data = [
            'schema_version' => '1.0',
            'kind' => 'execution_profile_selection',
            'task_id' => $this->taskId,
            'contract_revision' => $this->contractRevision,
            'contract_source' => $this->contractSource,
            'profile' => $this->profile->value,
            'selected_by' => $this->selectedBy,
            'selected_at' => $this->selectedAt,
        ];
        // Written only when set, so selections without an override keep their bytes.
        if ($this->reviewers !== null) {
            $data['reviewers'] = $this->reviewers;
        }

        return $data;
    }
}
