<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\TestCase;
use voku\AgentLoop\Init\SubagentDefinition;

final class SubagentMutationIntentTest extends TestCase
{
    /** @var list<string> */
    private array $tempDirs = [];

    #[After]
    public function cleanupTempDirs(): void
    {
        foreach ($this->tempDirs as $directory) {
            if (!is_dir($directory)) {
                continue;
            }
            foreach (scandir($directory) ?: [] as $entry) {
                if ($entry === '.' || $entry === '..') {
                    continue;
                }
                $path = $directory . '/' . $entry;
                is_dir($path) ? rmdir($path) : unlink($path);
            }
            rmdir($directory);
        }
        $this->tempDirs = [];
    }

    public function testFirstPartyReadOnlyIntentProjectsToOwnedNativeEnforcement(): void
    {
        $root = dirname(__DIR__) . '/resources/subagents';
        foreach ([
            'agent-loop-investigator',
            'agent-loop-solution-triager',
            'agent-loop-blindspot-reviewer',
            'agent-loop-code-reviewer',
        ] as $name) {
            $path = $root . '/' . $name . '.md';
            self::assertSame([], SubagentDefinition::validationErrors($path));

            $definition = SubagentDefinition::fromCanonicalFile($path);
            self::assertStringContainsString('sandbox_mode = "read-only"', $definition->renderForClient('codex'));

            $cursor = $definition->renderForClient('cursor');
            self::assertStringContainsString('readonly: true', $cursor);
            self::assertStringNotContainsString('sandbox_mode', $cursor);

            foreach (['copilot', 'claude', 'opencode', 'gemini', 'antigravity'] as $client) {
                $rendered = $definition->renderForClient($client);
                self::assertStringNotContainsString('sandbox_mode', $rendered);
                self::assertStringNotContainsString('readonly: true', $rendered);
            }
        }
    }

    public function testReadOnlyIntentSelectsTheToolsOfAClaudeRoleAndOfNoOtherHost(): void
    {
        $root = dirname(__DIR__) . '/resources/subagents';
        foreach ([
            'agent-loop-investigator',
            'agent-loop-solution-triager',
            'agent-loop-blindspot-reviewer',
            'agent-loop-code-reviewer',
        ] as $name) {
            $definition = SubagentDefinition::fromCanonicalFile($root . '/' . $name . '.md');

            // One line inside the frontmatter, after name and description.
            self::assertMatchesRegularExpression(
                '/\A---\nname: "[^\n]*"\ndescription: "[^\n]*"\ntools: Read, Grep, Glob, Bash, Skill\n---\n\n/',
                $definition->renderForClient('claude'),
            );
            self::assertSame(1, substr_count($definition->renderForClient('claude'), "\ntools: "));

            foreach (['codex', 'cursor', 'copilot', 'opencode', 'gemini', 'antigravity'] as $client) {
                self::assertStringNotContainsString("\ntools: ", $definition->renderForClient($client), $name . ' on ' . $client);
            }
        }

        $builder = SubagentDefinition::fromCanonicalFile($root . '/agent-loop-surgical-builder.md');
        foreach (['claude', 'codex', 'cursor', 'copilot', 'opencode', 'gemini', 'antigravity'] as $client) {
            self::assertStringNotContainsString("\ntools: ", $builder->renderForClient($client), 'builder on ' . $client);
        }
    }

    public function testARoleWithoutMutationIntentKeepsEveryToolOnClaude(): void
    {
        $path = $this->fixture("---\nname: fixture\ndescription: Fixture role.\n---\n\nInspect the repository.\n");

        self::assertStringNotContainsString("\ntools: ", SubagentDefinition::fromCanonicalFile($path)->renderForClient('claude'));
    }

    public function testWritableFirstPartyRoleDoesNotReceiveReadOnlySandbox(): void
    {
        $path = dirname(__DIR__) . '/resources/subagents/agent-loop-surgical-builder.md';
        self::assertSame([], SubagentDefinition::validationErrors($path));

        $definition = SubagentDefinition::fromCanonicalFile($path);
        $rendered = $definition->renderForClient('codex');

        self::assertStringNotContainsString('sandbox_mode', $rendered);
        self::assertStringContainsString('developer_instructions = ', $rendered);
        self::assertStringNotContainsString('readonly: true', $definition->renderForClient('cursor'));
    }

    public function testInvalidExplicitMutationIntentFailsClosed(): void
    {
        $path = $this->fixture("---\nname: fixture\ndescription: Fixture role.\nmutation: maybe\n---\n\nInspect only.\n");

        self::assertSame(
            ["Invalid 'mutation' in frontmatter; expected read-only or write"],
            SubagentDefinition::validationErrors($path),
        );

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("Invalid 'mutation' in frontmatter; expected read-only or write");
        SubagentDefinition::fromCanonicalFile($path);
    }

    public function testAbsentMutationIntentKeepsRepositoryOwnedRoleCompatibleWithoutEnforcementClaim(): void
    {
        $path = $this->fixture("---\nname: fixture\ndescription: Fixture role.\n---\n\nInspect the repository.\n");

        self::assertSame([], SubagentDefinition::validationErrors($path));
        $definition = SubagentDefinition::fromCanonicalFile($path);
        self::assertStringNotContainsString('sandbox_mode', $definition->renderForClient('codex'));
        self::assertStringNotContainsString('readonly: true', $definition->renderForClient('cursor'));
    }

    private function fixture(string $content): string
    {
        $directory = sys_get_temp_dir() . '/agent-loop-subagent-mutation-' . bin2hex(random_bytes(6));
        self::assertTrue(mkdir($directory, 0o775, true));
        $this->tempDirs[] = $directory;
        $path = $directory . '/fixture.md';
        self::assertIsInt(file_put_contents($path, $content));

        return $path;
    }
}
