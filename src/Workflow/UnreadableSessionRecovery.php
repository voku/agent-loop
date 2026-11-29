<?php

declare(strict_types=1);

namespace voku\AgentLoop\Workflow;

use Throwable;
use voku\AgentLoop\Run\RunPolicyEvaluation;
use voku\AgentSession\UnreadableSessionEntry;
use voku\AgentSession\UnreadableSessionMetadata;

/**
 * Recovery routing for a command that failed because agent-session could not read Session metadata.
 *
 * agent-session keeps task-scoped Session lookups fail-closed while any Session under the root is
 * unreadable, because an unreadable Session might belong to the task. Re-running the command cannot
 * clear that, and the task's own manifest may look healthy when the unreadable Session belongs to
 * another task, so the failing command reports this host_work step instead: repair or remove the named
 * Session metadata, then rerun the command. Loop never repairs or deletes Session files itself.
 */
final readonly class UnreadableSessionRecovery
{
    public const string CODE = 'session.unreadable';

    private function __construct(
        private UnreadableSessionMetadata $failure,
        private string $rerunCommand,
    ) {
    }

    /**
     * The recovery for `$exception` when it, or an exception it wraps, is agent-session's UnreadableSessionMetadata.
     *
     * @param list<string> $command the failed invocation, for example `['agent-loop', 'enter', 'TASK-1', '--format=json']`
     */
    public static function fromThrowable(Throwable $exception, array $command): ?self
    {
        for ($current = $exception; $current !== null; $current = $current->getPrevious()) {
            if ($current instanceof UnreadableSessionMetadata) {
                return new self($current, implode(' ', array_map(self::shellWord(...), $command)));
            }
        }

        return null;
    }

    private static function shellWord(string $word): string
    {
        return preg_match('~^[A-Za-z0-9_.,:=/@+-]+$~', $word) === 1 ? $word : escapeshellarg($word);
    }

    public function nextActionKind(): string
    {
        return RunPolicyEvaluation::KIND_HOST_WORK;
    }

    public function nextAction(): string
    {
        return sprintf(
            'repair or remove the unreadable Session metadata (%s): %s; agent-session refuses Session lookups while it is unreadable. Remove a Session only when its work is no longer needed. Then rerun: %s',
            self::CODE,
            implode(', ', $this->failure->metadataPaths()),
            $this->rerunCommand,
        );
    }

    /** @return array{code: string, owner: string, message: string} */
    public function error(): array
    {
        return [
            'code' => self::CODE,
            'owner' => 'agent-session',
            'message' => $this->failure->getMessage(),
        ];
    }

    /** @return list<array{id: string, path: string, metadata_path: string, reason: string}> */
    public function unreadableSessions(): array
    {
        return array_map(
            static fn (UnreadableSessionEntry $entry): array => [
                'id' => $entry->id,
                'path' => $entry->path,
                'metadata_path' => $entry->metadataPath,
                'reason' => $entry->reason,
            ],
            $this->failure->entries,
        );
    }

    /** @return list<string> the lines a text-mode command prints after its failure line */
    public function textLines(): array
    {
        $lines = ['Unreadable Session metadata (' . self::CODE . '), repair or remove it:'];
        foreach ($this->failure->entries as $entry) {
            $lines[] = '  ' . $entry->metadataPath . ': ' . $entry->reason;
        }
        $lines[] = 'Next:';
        $lines[] = '  rerun ' . $this->rerunCommand . ' once the Session metadata is readable';

        return $lines;
    }
}
