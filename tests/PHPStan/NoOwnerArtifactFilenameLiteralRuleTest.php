<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests\PHPStan;

use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use voku\AgentLoop\PHPStan\Rules\NoOwnerArtifactFilenameLiteralRule;

/**
 * Which hand-built Recall artifact paths the rule finds (#1141), and which it deliberately leaves alone.
 *
 * @extends RuleTestCase<NoOwnerArtifactFilenameLiteralRule>
 */
final class NoOwnerArtifactFilenameLiteralRuleTest extends RuleTestCase
{
    private const string MESSAGE = 'Production code must not build Recall-owned artifact path %s by hand. Ask the agent-recall-compiler path accessor or reader instead.';

    protected function getRule(): Rule
    {
        return new NoOwnerArtifactFilenameLiteralRule();
    }

    public function testHandBuiltPathsAreReportedOnceAndEverythingElseIsLeftAlone(): void
    {
        $expected = [
            [15, 'system.md'],      // $dir . '/system.md'
            [16, 'meta.json'],      // '/' . 'meta.json': the literal reports, the concatenation does not repeat it
            [17, 'system.md'],      // "{$dir}/system.md"
            [18, 'meta.json'],      // sprintf('%s/meta.json', $dir)
            [19, 'system.md'],      // a multi-segment literal below recall/
            [20, 'validation-plan.md'],
            [21, 'facts.json'],
            [22, 'recall.bundle.json'],
            [23, 'selection-report.json'],
            [24, 'feedback-assessment.draft.json'],
            [25, 'system.md'],      // '/' . $name . 'tem.md', resolved by PHPStan's constant-string inference
            [26, 'verification-key.json'],
        ];

        $this->analyse(
            [__DIR__ . '/rule-fixtures/owner-artifact-filename.php'],
            array_map(static fn (array $row): array => [sprintf(self::MESSAGE, $row[1]), $row[0]], $expected),
        );
    }

    public function testSiblingPackagesAndDevelopmentNamespacesAreNotProductionCode(): void
    {
        $this->analyse([__DIR__ . '/rule-fixtures/owner-artifact-filename-outside.php'], []);
    }
}
