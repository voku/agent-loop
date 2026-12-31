<?php

declare(strict_types=1);

namespace voku\AgentLoop\Analyzer;

use voku\AgentLoop\Checkout\CheckoutLines;
use voku\AgentLoop\Checkout\LineAnchor;
use voku\AgentLoop\Checkout\LocalRecords;
use voku\AgentLoop\ProjectLayout;

/** The last result of each analyzer in each checkout, with the lines its problems stand on now. */
final readonly class AnalyzerResults
{
    private ProjectLayout $layout;
    private LocalRecords $records;

    public function __construct(string $rootPath)
    {
        $this->layout = new ProjectLayout($rootPath);
        $this->records = new LocalRecords($this->layout->analyzersRoot());
    }

    /** @param array<string, mixed> $result what AnalyzerRun gave */
    public function save(Analyzer $analyzer, string $workspace, array $result): void
    {
        foreach ($this->records->names() as $key) {
            $old = $this->records->read($this->layout->analyzerResultPath($key));
            // The worktree of a Run is removed when its change was taken over. A result of an older version holds the text
            // of lines, which may be a password.
            if (($old['schema_version'] ?? null) !== AnalyzerRun::SCHEMA_VERSION || !is_string($old['workspace'] ?? null) || !is_dir($old['workspace'])) {
                $this->records->remove($this->layout->analyzerResultPath($key));
            }
        }
        $this->records->write($this->path($analyzer, $workspace), $result);
    }

    /** @return array<string, mixed>|null null when this analyzer, called this way, has not run in $workspace */
    public function of(Analyzer $analyzer, string $workspace, CheckoutLines $lines, CheckoutState $state): ?array
    {
        $result = $this->records->read($this->path($analyzer, $workspace));
        if (($result['schema_version'] ?? null) !== AnalyzerRun::SCHEMA_VERSION) {
            return null;
        }
        $problems = [];
        foreach (is_array($result['problems'] ?? null) ? $result['problems'] : [] as $problem) {
            if (is_array($problem)) {
                $problems[] = self::now($problem, $workspace, $lines);
            }
        }

        return [
            'at' => $result['at'] ?? null,
            'stale' => $state->changedSince($workspace, (int) ($result['started'] ?? 0), is_string($result['files'] ?? null) ? $result['files'] : null),
            'exit_code' => $result['exit_code'] ?? null,
            'status' => $result['status'] ?? AnalyzerRun::FAILED,
            'message' => $result['message'] ?? null,
            'total' => $result['total'] ?? 0,
            'general' => $result['general'] ?? [],
            'problems' => $problems,
        ];
    }

    /**
     * @param array<array-key, mixed> $problem
     *
     * @return array<string, mixed>
     */
    private static function now(array $problem, string $workspace, CheckoutLines $lines): array
    {
        $file = is_string($problem['file'] ?? null) ? $problem['file'] : '';
        $anchor = is_array($problem['anchor'] ?? null) ? LineAnchor::fromArray($problem['anchor']) : null;
        // Without a remembered line nobody can say where the problem stands now.
        $now = $anchor === null ? ['line' => null, 'place' => 'unknown'] : $anchor->locate($lines->hashed($workspace, $file));

        return [
            'file' => $file,
            'line' => $problem['line'] ?? null,
            'current_line' => $now['line'],
            'place' => $now['place'],
            'severity' => $problem['severity'] ?? Problem::ERROR,
            'text' => $problem['text'] ?? '',
            'rule' => $problem['rule'] ?? null,
            'tip' => $problem['tip'] ?? null,
        ];
    }

    /** The command is a part of the key: a result of another call is no result of this one. */
    private function path(Analyzer $analyzer, string $workspace): string
    {
        return $this->layout->analyzerResultPath(substr(hash('sha256', implode("\0", [$workspace, $analyzer->name, $analyzer->directory, $analyzer->format->value, ...$analyzer->command])), 0, 16));
    }
}
