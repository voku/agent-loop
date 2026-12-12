<?php

declare(strict_types=1);

namespace voku\AgentLoop\Workflow;

use RuntimeException;
use voku\AgentLoop\Execution\ExecutionStateStore;
use voku\AgentLoop\Presentation\TerminalText;
use voku\AgentLoop\Process\CommandProcessRunner;
use voku\AgentLoop\Process\GitLocationEnvironment;
use voku\AgentLoop\ProjectLayout;
use voku\AgentLoop\Workflow\Transparency\ApprovedScope;
use voku\AgentMap\Index\IndexReader;

/** Reverse lookup. A scope match is not evidence that a specific method was changed. */
final readonly class DecisionTrace
{
    public function __construct(private string $root)
    {
    }

    public function lookup(string $kind, string $value): string
    {
        $scopePath = $value;
        $tree = null;
        if ($kind === '--symbol') {
            $map = (new IndexReader())->read((new ProjectLayout($this->root))->mapIndex())->withRoot($this->root);
            $method = $map->resolveMethod($value);
            $scopePath = $method->file->path;
            foreach ($map->staleEntries() as $stale) {
                if ($stale['path'] === $scopePath) {
                    throw new RuntimeException('Mapped file has changed. Refresh agent-map first.');
                }
            }
        } elseif ($kind === '--commit') {
            if (preg_match('/\A[0-9a-f]{7,64}\z/', $value) !== 1) {
                throw new RuntimeException('Expected a commit hash.');
            }
            $result = (new CommandProcessRunner())->run(
                ['git', 'show', '-s', '--format=%T', '--no-patch', $value . '^{commit}', '--'],
                $this->root,
                15,
                environment: GitLocationEnvironment::withoutRepositoryLocation(),
            );
            $tree = trim($result->stdout);
            if ($result->exitCode !== 0 || preg_match('/\A(?:[a-f0-9]{40}|[a-f0-9]{64})\z/', $tree) !== 1) {
                throw new RuntimeException('Cannot resolve commit tree.');
            }
        } elseif ($kind !== '--file' || $value === '') {
            throw new RuntimeException('Specify --commit, --file or --symbol.');
        }
        $heading = $tree === null
            ? 'Contract scope matches for ' . TerminalText::line($scopePath) . ' (not proof of modification)'
            : 'Candidate tree matches for ' . $tree . ' (not proof of authorship)';
        $store = new TaskContractStore($this->root);
        $matches = [];
        foreach ($store->taskIds() as $task) {
            $contracts = [...$store->supersededRevisions($task), $store->load($task)];
            $state = $tree === null ? null : (new ExecutionStateStore($this->root))->find($task);
            foreach ($contracts as $contract) {
                if ($tree === null) {
                    if (!ApprovedScope::fromContract($contract)->contains($scopePath)) {
                        continue;
                    }
                } elseif ($state?->contractRevision !== $contract->revision || $state->candidateRevision !== 'git-tree-v1:' . $contract->baseCommit . ':' . $tree) {
                    continue;
                }
                $matches[] = sprintf('%s r%d [%s] %s', $task, $contract->revision, $contract->status, TerminalText::line($contract->goal));
            }
        }

        return $heading . "\n" . ($matches === [] ? 'No recorded match.' : implode("\n", $matches)) . "\n";
    }
}
