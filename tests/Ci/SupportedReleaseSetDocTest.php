<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests\Ci;

use JsonException;
use PHPUnit\Framework\TestCase;

/**
 * `docs/architecture/supported-release-set.md` restates the `dev-main` owner constraints of
 * `composer.json`. Nothing compared the two, so the block still showed the 0.21.0-era constraints
 * long after `composer.json` had moved on (#1368). This test makes that drift fail in `composer ci`.
 *
 * Only the "Current declared boundary" block is checked; the exercised-release tables below it are
 * historical evidence and stay as recorded. The parser fails closed: a missing or unreadable block
 * is a violation, never a silent pass.
 */
final class SupportedReleaseSetDocTest extends TestCase
{
    private const DOC = 'docs/architecture/supported-release-set.md';

    public function testTheDevMainBlockMatchesComposerJson(): void
    {
        $composer = $this->composer();

        $violations = $this->violations(
            $this->read(self::DOC),
            $this->ownerConstraints($composer),
            $this->branchAlias($composer),
        );

        self::assertSame([], $violations, implode("\n", $violations));
    }

    public function testAChangedConstraintIsReported(): void
    {
        $violations = $this->violations(
            $this->doc('0.21.x-dev', ['voku/agent-map' => '^0.20.0']),
            ['voku/agent-map' => '^0.25.4'],
            '0.21.x-dev',
        );

        self::assertSame(['voku/agent-map: doc declares "^0.20.0", composer.json requires "^0.25.4".'], $violations);
    }

    public function testAMissingOrExtraOwnerIsReported(): void
    {
        $violations = $this->violations(
            $this->doc('0.21.x-dev', ['voku/agent-map' => '^0.25.4', 'voku/agent-old' => '^1.0']),
            ['voku/agent-map' => '^0.25.4', 'voku/agent-session' => '^0.7.4'],
            '0.21.x-dev',
        );

        self::assertSame([
            'voku/agent-old: doc declares "^1.0", composer.json does not require it.',
            'voku/agent-session: composer.json requires "^0.7.4", the doc does not declare it.',
        ], $violations);
    }

    public function testAStaleBranchAliasIsReported(): void
    {
        $violations = $this->violations(
            $this->doc('0.20.x-dev', ['voku/agent-map' => '^0.25.4']),
            ['voku/agent-map' => '^0.25.4'],
            '0.21.x-dev',
        );

        self::assertSame(['dev-main alias: doc says "0.20.x-dev", composer.json branch-alias is "0.21.x-dev".'], $violations);
    }

    public function testAMissingOrUnreadableBlockFailsClosed(): void
    {
        self::assertSame(
            ['The doc has no "`agent-loop` `dev-main` (`<alias>`) declares:" heading followed by a ```json block.'],
            $this->violations("# Supported release set\n\nNo block here.\n", ['voku/agent-map' => '^0.25.4'], '0.21.x-dev'),
        );
        self::assertSame(
            ['The dev-main block is not a JSON object of string constraints.'],
            $this->violations(
                "`agent-loop` `dev-main` (`0.21.x-dev`) declares:\n\n```json\n{\"voku/agent-map\": 1,}\n```\n",
                ['voku/agent-map' => '^0.25.4'],
                '0.21.x-dev',
            ),
        );
    }

    /**
     * @param array<string, string> $required
     * @return list<string>
     */
    private function violations(string $doc, array $required, string $alias): array
    {
        if (preg_match('/^`agent-loop` `dev-main` \(`([^`]+)`\) declares:\s*\n+```json\n(.*?)\n```/ms', $doc, $match) !== 1) {
            return ['The doc has no "`agent-loop` `dev-main` (`<alias>`) declares:" heading followed by a ```json block.'];
        }
        try {
            $declared = json_decode($match[2], true, 8, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            $declared = null;
        }
        if (!is_array($declared) || array_is_list($declared) && $declared !== [] || array_filter($declared, 'is_string') !== $declared) {
            return ['The dev-main block is not a JSON object of string constraints.'];
        }

        $violations = [];
        if ($match[1] !== $alias) {
            $violations[] = sprintf('dev-main alias: doc says "%s", composer.json branch-alias is "%s".', $match[1], $alias);
        }
        $packages = array_unique([...array_keys($declared), ...array_keys($required)]);
        sort($packages);
        foreach ($packages as $package) {
            $documented = $declared[$package] ?? null;
            $actual = $required[$package] ?? null;
            if ($actual === null) {
                $violations[] = sprintf('%s: doc declares "%s", composer.json does not require it.', $package, $documented);
            } elseif ($documented === null) {
                $violations[] = sprintf('%s: composer.json requires "%s", the doc does not declare it.', $package, $actual);
            } elseif ($documented !== $actual) {
                $violations[] = sprintf('%s: doc declares "%s", composer.json requires "%s".', $package, $documented, $actual);
            }
        }

        return $violations;
    }

    /** @return array<string, mixed> */
    private function composer(): array
    {
        $composer = json_decode($this->read('composer.json'), true, 32, JSON_THROW_ON_ERROR);
        self::assertIsArray($composer);

        return $composer;
    }

    /**
     * The first-party owner constraints the doc restates: every `voku/agent-*` runtime requirement.
     *
     * @param array<string, mixed> $composer
     * @return array<string, string>
     */
    private function ownerConstraints(array $composer): array
    {
        self::assertIsArray($composer['require'] ?? null);
        $owners = [];
        foreach ($composer['require'] as $package => $constraint) {
            if (is_string($package) && str_starts_with($package, 'voku/agent-') && is_string($constraint)) {
                $owners[$package] = $constraint;
            }
        }
        self::assertNotSame([], $owners, 'composer.json requires no voku/agent-* owner; the scan found nothing to compare.');

        return $owners;
    }

    /** @param array<string, mixed> $composer */
    private function branchAlias(array $composer): string
    {
        $alias = $composer['extra']['branch-alias']['dev-main'] ?? null;
        self::assertIsString($alias, 'composer.json has no extra.branch-alias.dev-main.');

        return $alias;
    }

    /** @param array<string, string> $constraints */
    private function doc(string $alias, array $constraints): string
    {
        return "# Supported release set\n\n## Current declared boundary\n\n`agent-loop` `dev-main` (`" . $alias . "`) declares:\n\n```json\n"
            . json_encode($constraints, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)
            . "\n```\n";
    }

    private function read(string $relativePath): string
    {
        $content = file_get_contents(dirname(__DIR__, 2) . '/' . $relativePath);
        self::assertIsString($content, 'Unable to read ' . $relativePath);

        return $content;
    }
}
