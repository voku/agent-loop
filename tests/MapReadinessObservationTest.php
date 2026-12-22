<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use voku\AgentLoop\Dispatcher;
use voku\AgentLoop\Run\MapReadinessObservation;
use voku\AgentLoop\Workflow\HostFrontDoorCommand;
use voku\AgentLoop\Tests\Support\ManualProfileLifecycleFixture;

/**
 * agent-map#257: one closing `finish` compared every indexed file with the map 11 times, one `enter` 6 times.
 */
final class MapReadinessObservationTest extends TestCase
{
    private const string TASK = 'KAN-257';

    private const int LARGE_FILE_BYTES = 4 * 1024 * 1024;

    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/agent-loop-map-observation-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/src', 0o775, true);
        $this->writeImplementation('Hello ');
        self::assertSame(0, $this->dispatch([
            'agent-loop', 'workflow', 'plan', self::TASK,
            '--by', 'lars',
            '--file', 'src/Greeter.php',
            '--goal', 'Greet with an exclamation mark.',
            '--validation', 'php -l src/Greeter.php',
        ]));
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->root);
    }

    public function testEnterAndAClosingFinishCompareTheIndexedFilesOnlyWhereTheyMayHaveChanged(): void
    {
        if (!is_readable('/proc/self/io')) {
            self::markTestSkipped('The host does not report the bytes a process read.');
        }
        // Indexed, but outside the Contract: only a comparison with the map reads it.
        file_put_contents($this->root . '/src/Large.php', "<?php\n\nfinal class Large\n{\n}\n// " . str_repeat('x', self::LARGE_FILE_BYTES) . "\n");
        $this->buildMapAndApprove();

        $entered = $this->comparisons(fn (): array => $this->frontDoor('enter'));
        self::assertLessThanOrEqual(4, $entered, 'enter');

        $this->writeImplementation('Hello ', '!');
        $this->frontDoor('finish');
        $this->frontDoor('finish', ['--reviewed-report-sha256', $this->reviewSha256(), '--by', 'lars']);
        self::assertSame(0, $this->dispatch(['agent-loop', 'map', 'build', '--paths=src', '--backend=structural']), 'map build');

        $payload = [];
        $finished = $this->comparisons(function () use (&$payload): void {
            $payload = $this->closingFinish();
        });
        self::assertTrue($payload['complete']);
        self::assertGreaterThanOrEqual(1, $finished, 'the measurement sees a comparison');
        self::assertLessThanOrEqual(3, $finished, 'finish');
    }

    public function testFinishReportsTheMapItRebuilt(): void
    {
        $this->buildMapAndApprove();
        $this->frontDoor('enter');
        $this->writeImplementation('Hello ', '!');

        [, $output] = $this->frontDoor('finish', ['--details', '--format=json']);
        $before = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('stale', $before['manifest']['references']['map']['state'], 'the edit made the map stale');
        $this->frontDoor('finish', ['--reviewed-report-sha256', $this->reviewSha256(), '--by', 'lars']);

        $payload = $this->closingFinish();

        self::assertTrue($payload['complete']);
        self::assertSame('ready', $payload['manifest']['references']['map']['state']);
        self::assertArrayNotHasKey('stale_entries', $payload['manifest']['references']['map']);
    }

    public function testAReadingIsSharedOnlyInsideOneCallAndUntilItIsForgotten(): void
    {
        $this->buildMapAndApprove();
        $state = fn (): string => MapReadinessObservation::current($this->root)->mapState;

        $states = [];
        MapReadinessObservation::during($this->root, function () use (&$states, $state): int {
            $states[] = $state();
            $this->writeImplementation('Hello ', '!');
            $states[] = $state();
            $states[] = MapReadinessObservation::observe($this->root)->mapState;
            $states[] = $state();
            $this->writeImplementation('Hello ');
            MapReadinessObservation::forget($this->root);
            $states[] = $state();

            return 0;
        });
        self::assertSame(['ready', 'ready', 'stale', 'stale', 'ready'], $states);

        $this->writeImplementation('Hello ', '!');
        self::assertSame('stale', $state(), 'a later call compares again');
    }

    private function buildMapAndApprove(): void
    {
        self::assertSame(0, $this->dispatch(['agent-loop', 'map', 'build', '--paths=src', '--backend=structural']), 'map build');
        self::assertSame(0, $this->dispatch(['agent-loop', 'workflow', 'approve', self::TASK, '--revision', '1', '--by', 'lars']), 'approve');
    }

    /** How often the operation read the large indexed file, from the bytes this process read. */
    private function comparisons(callable $operation): int
    {
        $before = $this->bytesRead();
        $operation();

        return intdiv($this->bytesRead() - $before, self::LARGE_FILE_BYTES);
    }

    private function bytesRead(): int
    {
        if (preg_match('/^rchar: (\d+)$/m', (string) file_get_contents('/proc/self/io'), $match) !== 1) {
            self::fail('/proc/self/io has no rchar line.');
        }

        return (int) $match[1];
    }

    /** @return array<string, mixed> */
    private function closingFinish(): array
    {
        [, $output] = $this->frontDoor('finish', ['--learning', 'no_durable_learning', '--learning-reason', 'none', '--by', 'lars', '--format=json']);
        $payload = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($payload);

        return $payload;
    }

    private function writeImplementation(string $greeting, string $suffix = ''): void
    {
        file_put_contents(
            $this->root . '/src/Greeter.php',
            "<?php\n\ndeclare(strict_types=1);\n\nnamespace Consumer;\n\nfinal class Greeter\n{\n    public function greet(string \$name): string\n    {\n        return '" . $greeting . "' . \$name . '" . $suffix . "';\n    }\n}\n",
        );
    }

    private function reviewSha256(): string
    {
        ob_start();
        (new Dispatcher($this->root))->run(['agent-loop', 'workflow', 'status', self::TASK, '--details', '--format=json']);
        $status = json_decode((string) ob_get_clean(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($status);
        $sha = $status['manifest']['references']['review']['source']['sha256'] ?? null;
        self::assertIsString($sha);

        return $sha;
    }

    /**
     * @param list<string> $rest
     * @return array{0: int, 1: string}
     */
    private function frontDoor(string $command, array $rest = []): array
    {
        if ($command === 'enter') {
            ManualProfileLifecycleFixture::beforeEnter($this->root, self::TASK);
        }
        ob_start();
        $exit = (new HostFrontDoorCommand($this->root))->run($command, [self::TASK, ...$rest]);

        return [$exit, (string) ob_get_clean()];
    }

    /** @param list<string> $argv */
    private function dispatch(array $argv): int
    {
        ob_start();
        $exit = (new Dispatcher($this->root))->run($argv);
        ob_end_clean();

        return $exit;
    }

    private function removeDirectory(string $directory): void
    {
        if (!is_dir($directory)) {
            return;
        }
        foreach (new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($directory, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        ) as $file) {
            $file->isDir() && !$file->isLink() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($directory);
    }
}
