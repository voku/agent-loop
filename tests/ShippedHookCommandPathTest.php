<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Die ausgelieferten Hook-Vorlagen duerfen ihre Skripte nicht ueber einen relativen Pfad
 * aufrufen. `sync-hooks` schreibt diese Kommandos unveraendert in die Client-Konfiguration,
 * und der Client fuehrt sie nicht zwingend im Repository-Wurzelverzeichnis aus -- dann
 * scheitert der Hook mit "Could not open input file" und die Sitzung verliert ihn
 * stillschweigend.
 *
 * @internal
 */
final class ShippedHookCommandPathTest extends TestCase
{
    /**
     * @return array<string, array{0: string, 1: string, 2: string}>
     */
    public static function shippedBundles(): array
    {
        return [
            'claude' => [__DIR__ . '/../resources/hooks/claude/hooks.json', '.claude', '${CLAUDE_PROJECT_DIR:-$(git rev-parse --show-toplevel)}'],
            'codex'  => [__DIR__ . '/../resources/hooks/codex/hooks.json', '.codex', '$(git rev-parse --show-toplevel)'],
        ];
    }

    #[DataProvider('shippedBundles')]
    public function testShippedHookCommandsResolveIndependentlyOfTheWorkingDirectory(
        string $hooksJsonPath,
        string $clientDirectory,
        string $rootExpression,
    ): void {
        foreach (self::commandsOf($hooksJsonPath) as $event => $command) {
            self::assertStringNotContainsString(
                'php ' . $clientDirectory . '/hooks/',
                $command,
                $event . ' hook command must not call its script through a relative path.',
            );
            self::assertStringContainsString(
                $rootExpression . '/' . $clientDirectory . '/hooks/',
                $command,
                $event . ' hook command must resolve the repository root before calling its script.',
            );
        }
    }

    #[DataProvider('shippedBundles')]
    public function testShippedHookCommandsStayValidForTheirClient(
        string $hooksJsonPath,
        string $clientDirectory,
        string $rootExpression,
    ): void {
        // Die Vorlage muss eine der Kommandoformen treffen, die der Validator fuer ihren Client kennt.
        $errors = \voku\AgentLoop\Init\HooksDefinition::validationErrors(
            \dirname($hooksJsonPath),
            $clientDirectory,
        );

        self::assertSame([], $errors);
    }

    /**
     * Claude Code fuehrt Hooks im aktuellen Shell-Verzeichnis der Sitzung aus. Hat der Agent per `cd`
     * in ein anderes Git-Repository gewechselt (etwa ein zusaetzliches Arbeitsverzeichnis), zeigt
     * `git rev-parse --show-toplevel` auf jenes Repository und der Hook scheitert mit "Could not open
     * input file". `CLAUDE_PROJECT_DIR` nennt dagegen immer das Projekt der Sitzung.
     */
    public function testClaudeHookCommandsResolveTheSessionProjectFromAForeignRepository(): void
    {
        $sandbox = sys_get_temp_dir() . '/agent-loop-hook-path-' . bin2hex(random_bytes(6));
        $project = $sandbox . '/project';
        $foreign = $sandbox . '/foreign';
        $fakeBin = $sandbox . '/bin';
        foreach ([$project, $foreign, $fakeBin] as $directory) {
            self::assertTrue(mkdir($directory, 0o777, true));
        }
        // Ein `php`-Ersatz gibt nur das aufgeloeste Skript aus, damit der Test die Pfadaufloesung prueft.
        file_put_contents($fakeBin . '/php', "#!/bin/sh\nprintf '%s' \"$1\"\n");
        chmod($fakeBin . '/php', 0o755);

        try {
            foreach ([$project, $foreign] as $repository) {
                exec('git init --quiet ' . escapeshellarg($repository), $output, $exitCode);
                self::assertSame(0, $exitCode);
            }

            $environment = getenv();
            $environment['PATH'] = $fakeBin . ':' . ($environment['PATH'] ?? '/usr/bin:/bin');
            $environment['CLAUDE_PROJECT_DIR'] = $project;

            foreach (self::commandsOf(__DIR__ . '/../resources/hooks/claude/hooks.json') as $event => $command) {
                $process = proc_open(['sh', '-c', $command], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $foreign, $environment);
                self::assertIsResource($process);
                $stdout = stream_get_contents($pipes[1]);
                fclose($pipes[1]);
                fclose($pipes[2]);
                proc_close($process);

                self::assertIsString($stdout);
                self::assertStringStartsWith(
                    $project . '/.claude/hooks/',
                    $stdout,
                    $event . ' hook command must resolve the session project, not the repository of the current directory.',
                );
            }
        } finally {
            exec('rm -rf ' . escapeshellarg($sandbox));
        }
    }

    /**
     * @return array<string, string>
     */
    private static function commandsOf(string $hooksJsonPath): array
    {
        $raw = file_get_contents($hooksJsonPath);
        self::assertIsString($raw, $hooksJsonPath . ' must be readable');

        $decoded = json_decode($raw, true, 512, \JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);
        self::assertArrayHasKey('hooks', $decoded);
        self::assertIsArray($decoded['hooks']);

        $commands = [];
        foreach ($decoded['hooks'] as $event => $groups) {
            self::assertIsArray($groups);
            foreach ($groups as $groupIndex => $group) {
                self::assertIsArray($group);
                self::assertIsArray($group['hooks'] ?? null);
                foreach ($group['hooks'] as $hookIndex => $hook) {
                    self::assertIsArray($hook);
                    self::assertIsString($hook['command'] ?? null);
                    $commands[$event . '[' . $groupIndex . '][' . $hookIndex . ']'] = $hook['command'];
                }
            }
        }

        self::assertNotSame([], $commands, $hooksJsonPath . ' must declare at least one hook command');

        return $commands;
    }
}
