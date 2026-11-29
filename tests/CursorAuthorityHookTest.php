<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use JsonException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use voku\AgentLoop\PackageResources;

/** @internal */
final class CursorAuthorityHookTest extends TestCase
{
    #[DataProvider('deniedCommandProvider')]
    public function testAuthorityBearingRemoteMutationsAreDenied(string $command, string $label): void
    {
        $result = $this->runHook(['command' => $command, 'cwd' => '/repo', 'sandbox' => false]);

        self::assertSame(0, $result['exit'], $result['stderr']);
        self::assertSame('deny', $result['json']['permission'] ?? null);
        self::assertStringContainsString($label, (string) ($result['json']['user_message'] ?? ''));
    }

    /** @return iterable<string, array{string, string}> */
    public static function deniedCommandProvider(): iterable
    {
        yield 'git push' => ['git push origin main', 'git push'];
        yield 'git with sudo and global option' => ['sudo /usr/bin/git -C /repo push origin main', 'git push'];
        yield 'chained gh pr create' => ['cd /repo && gh pr create --title test', 'gh pr create'];
        yield 'absolute gh pr create' => ['/usr/local/bin/gh pr create --title test', 'gh pr create'];
        yield 'piped gh pr merge' => ['printf x | gh pr merge 123 --squash', 'gh pr merge'];
        yield 'nested shell gh pr merge' => ["sh -c 'gh pr merge 123 --squash'", 'gh pr merge'];
    }

    public function testOrdinaryShellCommandIsAllowed(): void
    {
        $result = $this->runHook(['command' => 'composer test', 'cwd' => '/repo', 'sandbox' => false]);

        self::assertSame(0, $result['exit'], $result['stderr']);
        self::assertSame(['permission' => 'allow'], $result['json']);
    }

    public function testProjectPolicyOnlyDeniesSelectedPublicationOperations(): void
    {
        $root = sys_get_temp_dir() . '/agent-loop-cursor-policy-' . bin2hex(random_bytes(6));
        mkdir($root . '/.agent-loop', 0o775, true);
        symlink(dirname(__DIR__) . '/vendor', $root . '/vendor');
        try {
            $commands = [
                'git_push' => 'git push origin topic',
                'pr_create' => 'gh pr create --title task',
                'pr_merge' => 'gh pr merge 123',
            ];
            foreach (range(0, 7) as $mask) {
                $modes = [
                    'git_push' => ($mask & 1) === 0 ? 'deny' : 'host_managed',
                    'pr_create' => ($mask & 2) === 0 ? 'deny' : 'host_managed',
                    'pr_merge' => ($mask & 4) === 0 ? 'deny' : 'host_managed',
                ];
                $document = ['host_policy' => ['publication' => $modes]];
                if (in_array('host_managed', $modes, true)) {
                    $document['host_policy']['reason'] = 'The host manages publication after review.';
                }
                file_put_contents($root . '/.agent-loop/init.json', json_encode($document, JSON_THROW_ON_ERROR));

                foreach ($commands as $operation => $command) {
                    $result = $this->runHook(['command' => $command, 'cwd' => $root, 'sandbox' => false], $root);
                    self::assertSame(0, $result['exit'], $result['stderr']);
                    self::assertSame($modes[$operation] === 'deny' ? 'deny' : 'ask', $result['json']['permission'] ?? null, $operation . ' mask=' . $mask);
                }
            }

            $ordinaryWithHostManagedPolicy = $this->runHook(['command' => 'composer test', 'cwd' => $root, 'sandbox' => false], $root);
            self::assertSame('allow', $ordinaryWithHostManagedPolicy['json']['permission'] ?? null);

            $nested = $root . '/src/nested';
            mkdir($nested, 0o775, true);
            $nestedWithAutoload = $this->runHook(['command' => 'git push origin topic', 'cwd' => $nested], $nested);
            self::assertSame('ask', $nestedWithAutoload['json']['permission'] ?? null, 'The hook resolves project policy above a nested command directory.');

            unlink($root . '/vendor');
            $withoutAutoload = $this->runHook(['command' => 'git push origin topic', 'cwd' => $root, 'sandbox' => false], $root);
            self::assertSame('ask', $withoutAutoload['json']['permission'] ?? null, 'The standalone installed hook still reads the project policy.');
            $nestedWithoutAutoload = $this->runHook(['command' => 'git push origin topic', 'cwd' => $nested], $nested);
            self::assertSame('ask', $nestedWithoutAutoload['json']['permission'] ?? null, 'The standalone hook resolves project policy above a nested command directory.');

            file_put_contents($root . '/.agent-loop/init.json', '{"host_policy":{"publication":{"git_push":"allow"}}}');
            $invalidPayload = json_encode(['command' => 'git push origin topic', 'cwd' => $root]);
            if (!is_string($invalidPayload)) {
                throw new RuntimeException('Unable to encode invalid hook test payload.');
            }
            $invalid = $this->runRaw($invalidPayload, $root);
            self::assertSame(1, $invalid['exit']);
            self::assertStringContainsString('host_policy.publication.git_push', $invalid['stderr']);
            self::assertSame('', $invalid['stdout']);
        } finally {
            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, RecursiveDirectoryIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $entry) {
                $entry->isDir() && !$entry->isLink() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
            }
            rmdir($root);
        }
    }

    public function testProjectAutoloaderCannotInterfereWithOrExecuteBeforeValidPolicy(): void
    {
        $root = sys_get_temp_dir() . '/agent-loop-cursor-unrelated-autoload-' . bin2hex(random_bytes(6));
        mkdir($root . '/.agent-loop', 0o775, true);
        mkdir($root . '/vendor', 0o775, true);
        $autoloadSideEffect = $root . '/vendor/autoload-ran';
        file_put_contents($root . '/vendor/autoload.php', <<<'PHP'
<?php

file_put_contents(__DIR__ . '/autoload-ran', 'executed');
spl_autoload_register(static function (string $class): void {
    throw new RuntimeException('This unrelated project autoloader has no mapping for ' . $class);
});
PHP);

        try {
            file_put_contents($root . '/.agent-loop/init.json', json_encode([
                'host_policy' => [
                    'publication' => ['git_push' => 'host_managed', 'pr_create' => 'host_managed', 'pr_merge' => 'host_managed'],
                    'reason' => 'The project host manages publication.',
                ],
            ], JSON_THROW_ON_ERROR));
            $managed = $this->runHook(['command' => 'git push origin topic', 'cwd' => $root], $root);
            self::assertSame(0, $managed['exit'], $managed['stderr']);
            self::assertSame('ask', $managed['json']['permission'] ?? null);
            self::assertFileDoesNotExist($autoloadSideEffect, 'The hook must not execute project autoload files.');

            file_put_contents($root . '/.agent-loop/init.json', "{\"unrelated\":true}\n");
            $missing = $this->runHook(['command' => 'git push origin topic', 'cwd' => $root], $root);
            self::assertSame(0, $missing['exit'], $missing['stderr']);
            self::assertSame('deny', $missing['json']['permission'] ?? null, 'A missing host policy keeps the default deny behavior.');
            self::assertFileDoesNotExist($autoloadSideEffect);

            file_put_contents($root . '/.agent-loop/init.json', '{"host_policy":{"publication":{"git_push":"allow"}}}');
            $invalid = $this->runRaw(json_encode(['command' => 'git push origin topic', 'cwd' => $root], JSON_THROW_ON_ERROR), $root);
            self::assertSame(1, $invalid['exit']);
            self::assertStringContainsString('host_policy.publication.git_push', $invalid['stderr']);
            self::assertSame('', $invalid['stdout']);
        } finally {
            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, RecursiveDirectoryIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $entry) {
                $entry->isDir() && !$entry->isLink() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
            }
            rmdir($root);
        }
    }

    public function testDeniedPublicationMatchTakesPrecedenceOverEarlierHostManagedMatch(): void
    {
        $root = sys_get_temp_dir() . '/agent-loop-cursor-mixed-publication-policy-' . bin2hex(random_bytes(6));
        mkdir($root . '/.agent-loop', 0o775, true);

        try {
            file_put_contents($root . '/.agent-loop/init.json', json_encode([
                'host_policy' => [
                    'publication' => [
                        'git_push' => 'host_managed',
                        'pr_create' => 'deny',
                        'pr_merge' => 'host_managed',
                    ],
                    'reason' => 'The project host manages selected publication operations.',
                ],
            ], JSON_THROW_ON_ERROR));

            $result = $this->runHook([
                'command' => 'git push origin topic && gh pr create --title task',
                'cwd' => $root,
                'sandbox' => false,
            ], $root);

            self::assertSame(0, $result['exit'], $result['stderr']);
            self::assertSame('deny', $result['json']['permission'] ?? null);
            self::assertStringContainsString('gh pr create', (string) ($result['json']['user_message'] ?? ''));
        } finally {
            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, RecursiveDirectoryIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $entry) {
                $entry->isDir() && !$entry->isLink() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
            }
            rmdir($root);
        }
    }

    public function testUnknownPolicyKeysAreQuotedInHookDiagnostics(): void
    {
        $root = sys_get_temp_dir() . '/agent-loop-cursor-unknown-policy-key-' . bin2hex(random_bytes(6));
        mkdir($root . '/.agent-loop', 0o775, true);

        try {
            $unknownSetting = "setting\x1B[31m\u{202E}";
            $unknownOperation = "operation\x1B[31m\u{202E}";
            $cases = [
                [
                    'policy' => ['publication' => ['git_push' => 'deny'], $unknownSetting => true],
                    'diagnostic' => 'host_policy contains an unknown setting: ',
                    'key' => $unknownSetting,
                ],
                [
                    'policy' => ['publication' => [$unknownOperation => 'deny']],
                    'diagnostic' => 'host_policy.publication contains an unknown operation: ',
                    'key' => $unknownOperation,
                ],
            ];

            foreach ($cases as $case) {
                file_put_contents($root . '/.agent-loop/init.json', json_encode([
                    'host_policy' => $case['policy'],
                ], JSON_THROW_ON_ERROR));
                $payload = json_encode(['command' => 'composer test', 'cwd' => $root], JSON_THROW_ON_ERROR);
                $result = $this->runRaw($payload, $root);

                self::assertSame(1, $result['exit']);
                self::assertSame('', $result['stdout']);
                self::assertStringNotContainsString("\x1B", $result['stderr']);
                self::assertStringNotContainsString("\u{202E}", $result['stderr']);
                self::assertStringContainsString(
                    $case['diagnostic'] . json_encode($case['key'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
                    $result['stderr'],
                );
            }
        } finally {
            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, RecursiveDirectoryIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $entry) {
                $entry->isDir() && !$entry->isLink() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
            }
            rmdir($root);
        }
    }

    public function testMalformedPayloadFailsSoFailClosedCanBlockTheAction(): void
    {
        $result = $this->runRaw('{broken');

        self::assertSame(1, $result['exit']);
        self::assertStringContainsString('not valid JSON', $result['stderr']);
        self::assertSame('', $result['stdout']);
    }

    /**
     * @param array<string, scalar> $payload
     *
     * @return array{exit:int,stdout:string,stderr:string,json:array<string,mixed>}
     */
    private function runHook(array $payload, ?string $cwd = null): array
    {
        try {
            $json = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        } catch (JsonException $exception) {
            self::fail($exception->getMessage());
        }

        $result = $this->runRaw($json, $cwd);
        try {
            $decoded = json_decode($result['stdout'], true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            self::fail('Hook stdout is not valid JSON: ' . $exception->getMessage());
        }
        self::assertIsArray($decoded);

        /** @var array<string, mixed> $decoded */
        return [...$result, 'json' => $decoded];
    }

    /** @return array{exit:int,stdout:string,stderr:string} */
    private function runRaw(string $stdin, ?string $cwd = null): array
    {
        $process = proc_open(
            [PHP_BINARY, PackageResources::cursorAuthorityHook()],
            [
                0 => ['pipe', 'r'],
                1 => ['pipe', 'w'],
                2 => ['pipe', 'w'],
            ],
            $pipes,
            $cwd,
        );
        if (!is_resource($process)) {
            throw new RuntimeException('Unable to start Cursor authority hook fixture.');
        }

        fwrite($pipes[0], $stdin);
        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        if (!is_string($stdout) || !is_string($stderr)) {
            proc_close($process);
            throw new RuntimeException('Unable to read Cursor authority hook fixture output.');
        }

        return [
            'exit' => proc_close($process),
            'stdout' => $stdout,
            'stderr' => $stderr,
        ];
    }
}
