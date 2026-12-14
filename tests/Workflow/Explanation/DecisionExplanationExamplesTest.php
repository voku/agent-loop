<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests\Workflow\Explanation;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use voku\AgentLoop\Workflow\Explanation\DecisionExplanation;

/**
 * The reviewed examples shipped next to the workflow skill must stay accepted by the same
 * validators an agent's own explanation passes, so they cannot rot silently.
 */
final class DecisionExplanationExamplesTest extends TestCase
{
    private const string DIRECTORY = __DIR__ . '/../../../resources/skills/agent-loop-workflow/examples';

    /**
     * @return iterable<string, array{string}>
     */
    public static function examples(): iterable
    {
        $files = glob(self::DIRECTORY . '/*.json');
        self::assertNotFalse($files);
        self::assertGreaterThanOrEqual(3, count($files));
        foreach ($files as $file) {
            yield basename($file) => [$file];
        }
    }

    /** @SuppressWarnings("PHPMD.StaticAccess") DecisionExplanation::fromJson is its only public factory. */
    #[DataProvider('examples')]
    public function testExampleIsAValidExplanationWithValidDiagrams(string $file): void
    {
        $explanation = DecisionExplanation::fromJson((string) file_get_contents($file));

        self::assertNotSame([], $explanation->diagrams, 'an example must show at least one diagram');
        foreach ($explanation->diagrams as $diagram) {
            self::assertTrue($diagram->isValid(), implode('; ', $diagram->errorMessages()));
        }
    }

    #[DataProvider('examples')]
    public function testExampleStatesTheArrowConventionAndCitesEvidence(string $file): void
    {
        $data = json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($data);

        $diagrams = 0;
        foreach ($data['blocks'] as $block) {
            if ($block['kind'] === 'diagram') {
                ++$diagrams;
                self::assertStringContainsString('Solid arrows', (string) $block['caption'], 'caption must state the arrow convention');
                self::assertNotSame([], $block['evidence'] ?? [], 'a diagram must cite evidence');
                foreach (explode("\n", (string) $block['mermaid']) as $line) {
                    if (preg_match('/-->|-\.->/', $line) === 1) {
                        self::assertMatchesRegularExpression('/\|[^|]+\|/', $line, 'every arrow must carry a label: ' . $line);
                    }
                }
            }
            if ($block['kind'] === 'facts') {
                foreach ($block['items'] as $item) {
                    self::assertNotSame([], $item['evidence'] ?? [], 'every example fact must cite evidence');
                }
            }
        }
        self::assertGreaterThan(0, $diagrams);
    }
}
