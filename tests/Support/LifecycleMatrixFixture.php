<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests\Support;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use voku\AgentLoop\Dispatcher;
use voku\AgentLoop\Run\GovernedRunStore;
use voku\AgentLoop\Workflow\HostFrontDoorApplication;

/**
 * Builds each reachable Run state x Contract revision state cell of one task (#1482) through the same CLI and
 * front-door calls the lifecycle tests already use, in a non-Git root with the manual profile
 * (ManualProfileLifecycleFixture). It owns no lifecycle rule: every cell is produced by the owners themselves.
 */
final class LifecycleMatrixFixture
{
    public const string TASK = 'MAT-1482';

    public readonly string $root;

    public function __construct()
    {
        $this->root = sys_get_temp_dir() . '/agent-loop-lifecycle-matrix-' . bin2hex(random_bytes(6));
        if (!mkdir($this->root . '/src', 0o775, true) && !is_dir($this->root . '/src')) {
            throw new RuntimeException('Cannot create ' . $this->root);
        }
        $this->writeImplementation('Hello ');
        $this->mustDispatch(['agent-loop', 'map', 'build', '--paths=src'], 'map build');
    }

    public function remove(): void
    {
        if (!is_dir($this->root)) {
            return;
        }
        $items = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->root, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($items as $item) {
            $item->isDir() && !$item->isLink() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($this->root);
    }

    /** Plans the next Contract revision: revision 1 first, a superseding candidate after that. */
    public function plan(bool $supersede = false): void
    {
        $this->mustDispatch([
            'agent-loop', 'workflow', 'plan', self::TASK, '--by', 'lars',
            ...($supersede ? ['--supersede'] : []),
            '--file', 'src/Greeter.php', '--goal', 'Greet the matrix.', '--validation', 'php -l src/Greeter.php',
        ], 'plan');
    }

    public function approve(int $revision): void
    {
        $this->mustDispatch(['agent-loop', 'workflow', 'approve', self::TASK, '--revision', (string) $revision, '--by', 'lars'], 'approve ' . $revision);
    }

    public function requestChanges(int $revision): void
    {
        $this->mustDispatch(['agent-loop', 'workflow', 'request-changes', self::TASK, '--revision', (string) $revision, '--by', 'lars', '--reason', 'Narrow the goal.'], 'request-changes ' . $revision);
    }

    public function reject(int $revision): void
    {
        $this->mustDispatch(['agent-loop', 'workflow', 'reject', self::TASK, '--revision', (string) $revision, '--by', 'lars', '--reason', 'Not this work.'], 'reject ' . $revision);
    }

    public function retireRevision(int $revision): void
    {
        $this->mustDispatch(['agent-loop', 'workflow', 'retire', self::TASK, '--revision', (string) $revision, '--status', 'abandoned', '--reason', 'Given up.', '--by', 'lars'], 'retire revision ' . $revision);
    }

    /** Retires the current open Run, bound to its id. */
    public function retireRun(): void
    {
        $runId = $this->runId() ?? throw new RuntimeException('No Run to retire.');
        $this->mustDispatch(['agent-loop', 'workflow', 'retire', self::TASK, '--run', $runId, '--status', 'abandoned', '--reason', 'Given up.', '--by', 'lars'], 'retire Run');
    }

    /** Prepares the Run of the approved revision. */
    public function enter(): void
    {
        [$exit, $payload] = $this->frontDoor('enter');
        if ($exit !== 0 || ($payload['mutation_ready'] ?? false) !== true) {
            throw new RuntimeException('enter did not prepare a Run: ' . json_encode($payload, JSON_THROW_ON_ERROR));
        }
    }

    /** Implements, validates, acknowledges the review and records no durable Learning: the Run is ready to close. */
    public function readyToClose(): void
    {
        $this->enter();
        $this->writeImplementation('Hello ', '!');
        $this->frontDoor('finish');
        $this->frontDoor('finish', ['--reviewed-report-sha256', $this->reviewSha256(), '--by', 'lars']);
        $this->mustDispatch(['agent-loop', 'workflow', 'learn', self::TASK, '--by', 'lars', '--status', 'no_durable_learning'], 'learn');
    }

    /** Closes the Run of the approved revision through finish. */
    public function closed(): void
    {
        $this->readyToClose();
        [$exit, $payload] = $this->frontDoor('finish');
        if ($exit !== 0) {
            throw new RuntimeException('finish did not close: ' . json_encode($payload, JSON_THROW_ON_ERROR));
        }
    }

    /**
     * @param list<string> $rest
     * @return array{0: int, 1: array<string, mixed>}
     */
    public function frontDoor(string $command, array $rest = []): array
    {
        if ($command === 'enter') {
            ManualProfileLifecycleFixture::beforeEnter($this->root, self::TASK);
        }

        return $this->captureJson(fn (): int => (new HostFrontDoorApplication($this->root))->run($command, [self::TASK, ...$rest, '--format=json']));
    }

    /** @return array{0: int, 1: array<string, mixed>} the read-only `workflow status` projection */
    public function status(): array
    {
        return $this->captureJson(fn (): int => (new Dispatcher($this->root))->run(['agent-loop', 'workflow', 'status', self::TASK, '--format=json']));
    }

    /** @param list<string> $argv */
    public function dispatch(array $argv): int
    {
        return self::dispatchIn($this->root, $argv);
    }

    /**
     * Runs one agent-loop command in a governed root with its output discarded; shared by the lifecycle tests.
     *
     * @param list<string> $argv
     */
    public static function dispatchIn(string $root, array $argv): int
    {
        $cwd = getcwd();
        chdir($root);
        ob_start();
        try {
            return (new Dispatcher($root))->run($argv);
        } finally {
            ob_end_clean();
            if (is_string($cwd)) {
                chdir($cwd);
            }
        }
    }

    public function runId(): ?string
    {
        return (new GovernedRunStore($this->root))->find(self::TASK)?->runId;
    }

    /** @return array<string, string> every durable file below .agent-loop with its content hash (the TaskValidityTest pattern) */
    public function snapshot(): array
    {
        return self::snapshotOf($this->root);
    }

    /** @return array<string, string> the same snapshot for any governed root, e.g. a VerifyStageRunFixture */
    public static function snapshotOf(string $root): array
    {
        $files = [];
        if (!is_dir($root . '/.agent-loop')) {
            return $files;
        }
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/.agent-loop', FilesystemIterator::SKIP_DOTS)) as $file) {
            $files[substr($file->getPathname(), strlen($root) + 1)] = (string) hash_file('sha256', $file->getPathname());
        }
        ksort($files);

        return $files;
    }

    public function writeImplementation(string $greeting, string $suffix = ''): void
    {
        self::writeGreeter($this->root, $greeting, $suffix);
    }

    /** Writes the consumer Greeter the lifecycle tests implement; shared by the lifecycle tests. */
    public static function writeGreeter(string $root, string $greeting, string $suffix = ''): void
    {
        file_put_contents(
            $root . '/src/Greeter.php',
            "<?php\n\ndeclare(strict_types=1);\n\nnamespace Consumer;\n\nfinal class Greeter\n{\n    public function greet(string \$name): string\n    {\n        return '" . $greeting . "' . \$name . '" . $suffix . "';\n    }\n}\n",
        );
    }

    private function reviewSha256(): string
    {
        [, $status] = $this->status();
        $sha = $status['manifest']['references']['review']['source']['sha256'] ?? null;

        return is_string($sha) ? $sha : throw new RuntimeException('No review report to acknowledge.');
    }

    /** @param list<string> $argv */
    private function mustDispatch(array $argv, string $step): void
    {
        if ($this->dispatch($argv) !== 0) {
            throw new RuntimeException('Fixture step failed: ' . $step);
        }
    }

    /**
     * @param callable(): int $run
     * @return array{0: int, 1: array<string, mixed>}
     */
    private function captureJson(callable $run): array
    {
        $cwd = getcwd();
        chdir($this->root);
        ob_start();
        try {
            $exit = $run();
        } finally {
            $output = (string) ob_get_clean();
            if (is_string($cwd)) {
                chdir($cwd);
            }
        }
        $payload = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($payload)) {
            throw new RuntimeException('Expected a JSON object.');
        }

        return [$exit, $payload];
    }
}
