<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\TestCase;

/** @internal */
final class AdaptiveNavigationGuidanceTest extends TestCase
{
    public function testAlwaysOnDisciplineDoesNotOwnAdaptiveNavigation(): void
    {
        $skill = file_get_contents(dirname(__DIR__) . '/resources/skills/agent-loop-discipline/SKILL.md');

        self::assertIsString($skill);
        self::assertStringNotContainsString('## Navigate Before Editing', $skill);
        self::assertStringNotContainsString('agent-loop map query', $skill);
        self::assertStringNotContainsString('map scope', $skill);
        self::assertStringNotContainsString('map context', $skill);
    }

    public function testInvestigateOwnsTheChoiceBetweenTextSearchAndMap(): void
    {
        $skill = file_get_contents(dirname(__DIR__) . '/resources/skills/agent-loop-investigate/SKILL.md');

        self::assertIsString($skill);
        self::assertStringContainsString('For a known file, name or literal, text search and a bounded read are enough.', $skill);
        self::assertStringContainsString('relationships that text search cannot establish', $skill);
        self::assertStringContainsString('It is a choice, not a requirement.', $skill);
        self::assertStringContainsString('check it against the real source', $skill);
        self::assertStringContainsString("map scope '<symbol>'", $skill);
        self::assertStringContainsString("map context '<symbol>'", $skill);
    }

    /**
     * A list of known wordings: it cannot show that a new sentence agrees with the owning skill.
     */
    public function testAgentTextsCarryNoneOfTheKnownMapFirstWordings(): void
    {
        $root = dirname(__DIR__);
        $files = [$root . '/docs/reference/agent-assets.md', $root . '/src/AgentGuidance/AgentDisciplineHook.php'];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root . '/resources', \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file instanceof \SplFileInfo && $file->getExtension() === 'md') {
                $files[] = $file->getPathname();
            }
        }

        $contraryRules = [
            '/do not use text search/i',
            '/### Bad\b.{0,200}?\bgrep\b[^\n]*["\']class /is',
            '/switch to `map scope`/i',
            '/use `rg` only/i',
            '/only when map cannot/i',
            '/rather than rediscovering/i',
            '/before broad PHP reads/i',
            '/use agent-map evidence/i',
            '/from the current map before planning/i',
            '/(callers|tests)[^.\n]{0,40} with `[^`]*map (related|callers)/i',
        ];
        $found = [];
        foreach ($files as $path) {
            $text = file_get_contents($path);
            self::assertIsString($text);
            foreach ($contraryRules as $rule) {
                if (preg_match($rule, $text) === 1) {
                    $found[] = substr($path, strlen($root) + 1) . ' ' . $rule;
                }
            }
        }

        self::assertSame([], $found);
    }

    public function testTextsThatRouteNavigationNameTheOwningSkill(): void
    {
        foreach ([
            'resources/skills/agent-loop-task-start/SKILL.md',
            'resources/skills/agent-loop-surgical-edit/SKILL.md',
            'resources/skills/agent-loop-code-review/SKILL.md',
            'resources/skills/agent-loop-simplify-review/SKILL.md',
            'resources/skills/agent-loop-simplify-audit/SKILL.md',
            'resources/subagents/agent-loop-investigator.md',
            'resources/subagents/agent-loop-surgical-builder.md',
            'src/AgentGuidance/AgentDisciplineHook.php',
            'docs/reference/agent-assets.md',
        ] as $path) {
            $text = file_get_contents(dirname(__DIR__) . '/' . $path);

            self::assertIsString($text);
            self::assertStringContainsString('agent-loop-investigate', $text, $path);
        }

        foreach (['agent-loop-investigator', 'agent-loop-surgical-builder'] as $subagent) {
            $text = file_get_contents(dirname(__DIR__) . '/resources/subagents/' . $subagent . '.md');

            self::assertIsString($text);
            self::assertStringContainsString('read `agent-loop-investigate/SKILL.md` in its skills directory', $text, $subagent);
        }
    }

    public function testTaskStartStillRequiresCallersAndTestsBeforePlanning(): void
    {
        $skill = file_get_contents(dirname(__DIR__) . '/resources/skills/agent-loop-task-start/SKILL.md');

        self::assertIsString($skill);
        self::assertStringContainsString('name the callers and tests that the change affects', $skill);
        self::assertStringContainsString('--target', $skill);
    }

    public function testPackageDocumentationKeepsCliAndMapComplementary(): void
    {
        $info = file_get_contents(dirname(__DIR__) . '/docs/reference/agent-assets.md');

        self::assertIsString($info);
        self::assertStringContainsString('PHP/Map navigation -> `agent-loop-investigate`', $info);
        self::assertStringContainsString('Choose navigation by the information needed', $info);
        self::assertStringContainsString('without building Map merely for policy compliance', $info);
        self::assertStringContainsString('Use the Map when it adds what text search cannot establish', $info);
        self::assertStringContainsString('fall back to CLI navigation', $info);
        self::assertStringContainsString('Do not mechanically repeat equivalent discovery', $info);
        self::assertStringContainsString('prefer a governed Map plan for a supported rename, removal or move', $info);
    }

    public function testLearningPointsToTheFocusedNavigationOwner(): void
    {
        $learning = file_get_contents(dirname(__DIR__) . '/resources/skills/agent-learning/SKILL.md');

        self::assertIsString($learning);
        self::assertStringContainsString('`agent-loop-investigate` for adaptive PHP navigation', $learning);
        self::assertStringNotContainsString('`agent-loop-discipline` for adaptive PHP navigation', $learning);
    }
}
