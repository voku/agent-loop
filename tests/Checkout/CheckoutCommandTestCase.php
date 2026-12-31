<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests\Checkout;

use PHPUnit\Framework\TestCase;
use voku\AgentLoop\Dispatcher;

/** Calls one front-door command in a new project. */
abstract class CheckoutCommandTestCase extends TestCase
{
    protected const string COMMAND = '';

    protected string $base;
    protected string $root;

    protected function setUp(): void
    {
        $this->base = sys_get_temp_dir() . '/agent-loop-checkout-' . bin2hex(random_bytes(6));
        $this->root = $this->base . '/project';
        mkdir($this->root, 0o775, true);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->base));
    }

    protected function put(string $file, string $content): void
    {
        $path = $this->root . '/' . $file;
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0o775, true);
        }
        file_put_contents($path, $content);
    }

    protected function git(string $arguments): string
    {
        exec('git -C ' . escapeshellarg($this->root) . ' ' . $arguments . ' 2>&1', $output, $exit);
        self::assertSame(0, $exit, implode("\n", $output));

        return implode("\n", $output);
    }

    /**
     * @param list<string> $args
     *
     * @return array<string, mixed>
     */
    protected function json(array $args, int $exit = 0): array
    {
        [$code, $output] = $this->answer([...$args, '--format=json']);
        self::assertSame($exit, $code, $output);
        $answer = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($answer);
        self::assertSame(['1.0', static::COMMAND . ' ' . $args[0]], [$answer['schema_version'], $answer['command']]);

        return $answer;
    }

    /**
     * @param list<string> $args
     *
     * @return array{int, string}
     */
    protected function answer(array $args): array
    {
        ob_start();
        try {
            $exit = (new Dispatcher($this->root))->run(['agent-loop', static::COMMAND, ...$args]);
        } finally {
            $output = (string) ob_get_clean();
        }

        return [$exit, $output];
    }
}
