<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests\Workflow\Explanation;

use PHPUnit\Framework\TestCase;
use voku\AgentLoop\Workflow\Explanation\DecisionBinding;
use voku\AgentLoop\Workflow\Explanation\DecisionExplanation;
use voku\AgentLoop\Workflow\Explanation\DecisionExplanationInvalid;
use voku\AgentLoop\Workflow\Explanation\DecisionExplanationTextRenderer;

final class DecisionExplanationTest extends TestCase
{
    public function testShippedExamplesAreValid(): void
    {
        $examples = glob(dirname(__DIR__, 3) . '/examples/decision-explanations/*.json') ?: [];
        self::assertGreaterThanOrEqual(4, count($examples));
        foreach ($examples as $example) {
            $explanation = DecisionExplanation::fromJson((string) file_get_contents($example));
            self::assertNotSame('', $explanation->title, $example);
        }
    }

    public function testKeepsFactsAssumptionsAndUnknownsApartAndRequiresEvidenceForFacts(): void
    {
        $errors = self::errors(self::document([
            ['kind' => 'facts', 'items' => [['statement' => 'It breaks.', 'basis' => 'guess', 'evidence' => []]]],
        ]));

        self::assertContains('blocks[0].items[0].basis: must be one of reproduced, code, history, reported', $errors);
        self::assertContains('blocks[0].items[0].evidence: must be a list of 1 to 20 strings', $errors);
    }

    public function testPreferenceMustPointAtADeclaredAlternativeWithEvidence(): void
    {
        self::assertContains('blocks[1].evidence: must be a list of 1 to 20 strings', self::errors(self::document([
            self::alternatives(),
            ['kind' => 'preference', 'alternative' => 'a', 'reason' => 'Because.', 'evidence' => []],
        ])));
        self::assertContains('preference.alternative: must name the id of a declared alternative (a, b)', self::errors(self::document([
            self::alternatives(),
            ['kind' => 'preference', 'alternative' => 'c', 'reason' => 'Because.', 'evidence' => ['#1']],
        ])));
    }

    public function testRefusesUnknownFieldsControlCharactersAndOversizedDocuments(): void
    {
        $errors = self::errors(self::document([['kind' => 'text', 'body' => 'ok', 'onclick' => 'x']], ['title' => "Title\e[2J"]));

        self::assertContains('blocks[0]."onclick": unknown field', $errors);
        self::assertContains('title: contains control characters or line breaks', $errors);

        $this->expectException(DecisionExplanationInvalid::class);
        DecisionExplanation::fromJson(str_repeat(' ', DecisionExplanation::MAX_BYTES + 1));
    }

    public function testCellAndListErrorsNameTheEntryWithoutASyntheticKey(): void
    {
        $errors = self::errors(self::document([
            ['kind' => 'facts', 'items' => [['statement' => 'It breaks.', 'basis' => 'code', 'evidence' => ['']]]],
            ['kind' => 'table', 'columns' => ['A'], 'rows' => [['']]],
        ]));

        self::assertContains('blocks[0].items[0].evidence[0]: must be a non-empty string', $errors);
        self::assertContains('blocks[1].rows[0][0]: must be a non-empty string', $errors);
    }

    public function testAnEmptyObjectIsAnObjectButAnEmptyListIsNot(): void
    {
        self::assertContains('title: is required', self::jsonErrors('{}'));
        self::assertNotContains('document must be a JSON object', self::jsonErrors('{}'));
        self::assertSame(['document must be a JSON object'], self::jsonErrors('[]'));
    }

    public function testPreferenceErrorDoesNotClaimNoAlternativesWhenTheirBlockWasDropped(): void
    {
        $errors = self::errors(self::document([
            ['kind' => 'alternatives', 'items' => [
                ['id' => 'a', 'label' => 'A', 'summary' => 'First.'],
                ['id' => 'a', 'label' => 'B', 'summary' => 'Second.'],
            ]],
            ['kind' => 'preference', 'alternative' => 'a', 'reason' => 'Because.', 'evidence' => ['#1']],
        ]));

        self::assertNotContains('preference.alternative: must name the id of a declared alternative (none declared)', $errors);
    }

    public function testInvalidDiagramDoesNotInvalidateTheDocument(): void
    {
        $explanation = DecisionExplanation::fromArray(self::document([['kind' => 'diagram', 'title' => 'D', 'mermaid' => "flowchart LR\n  click a x"]]));

        self::assertFalse($explanation->diagrams[0]->isValid());
    }

    public function testWithheldPreferenceIsLeftOutOfTheProjection(): void
    {
        $explanation = DecisionExplanation::fromArray(self::document([
            self::alternatives(),
            ['kind' => 'preference', 'alternative' => 'a', 'reason' => 'Because.', 'evidence' => ['#1']],
        ]));

        self::assertNotNull($explanation->preference());
        self::assertSame(['alternatives'], array_column($explanation->toArray(false)['blocks'], 'kind'));
    }

    public function testBindingIsCurrentOnlyForTheExactPendingSubject(): void
    {
        $pending = ['type' => 'contract_approval', 'task_id' => 'T-1', 'action' => 'approve', 'subject' => ['revision' => 1, 'scope' => ['src']], 'card' => ['title' => 'Card']];
        $declared = ['task_id' => 'T-1', 'type' => 'contract_approval', 'subject_digest' => DecisionBinding::subjectDigest($pending)];

        self::assertSame(DecisionBinding::CURRENT, DecisionBinding::resolve($declared, $pending)->status);

        $relocalized = ['card' => ['title' => 'Karte']] + $pending;
        self::assertSame(DecisionBinding::CURRENT, DecisionBinding::resolve($declared, $relocalized)->status, 'a language change is not a different decision');

        $revised = ['subject' => ['revision' => 2, 'scope' => ['src']]] + $pending;
        $stale = DecisionBinding::resolve($declared, $revised);
        self::assertSame([DecisionBinding::STALE, 'subject_changed', false], [$stale->status, $stale->cause, $stale->toArray()['usable_for_decision']]);

        self::assertSame('no_longer_pending', DecisionBinding::resolve($declared, null)->cause);
        self::assertSame('different_type', DecisionBinding::resolve($declared, ['type' => 'learning_disposition'] + $pending)->cause);
        self::assertSame(DecisionBinding::UNBOUND, DecisionBinding::resolve(null, $pending)->status);
    }

    public function testSubjectDigestIgnoresKeyOrder(): void
    {
        self::assertSame(
            DecisionBinding::subjectDigest(['type' => 't', 'task_id' => 'T', 'action' => 'a', 'subject' => ['b' => 1, 'a' => [1, 2]]]),
            DecisionBinding::subjectDigest(['subject' => ['a' => [1, 2], 'b' => 1], 'action' => 'a', 'task_id' => 'T', 'type' => 't']),
        );
    }

    public function testNarrowTextKeepsEveryLineWithinTheWidthAndTheDigestAndSourceRecoverable(): void
    {
        $token = str_repeat('x', 70);
        $label = '決定は人間が行い、エージェントは説明だけを書く。根拠を確認してください';
        $deep = str_repeat(' ', 36) . 'b["one two three four five six seven"] --> c';
        $source = "flowchart LR\n  click a {$token}\n    a[\"{$label}\"] --> b\n{$deep}";
        $explanation = DecisionExplanation::fromArray(self::document([['kind' => 'diagram', 'title' => 'D', 'mermaid' => $source]]));
        self::assertFalse($explanation->diagrams[0]->isValid());

        $lines = self::textLines($explanation, 40);

        foreach ($lines as $line) {
            self::assertLessThanOrEqual(40, mb_strwidth($line, 'UTF-8'), $line);
        }
        $digestLabel = array_search('Explanation:', $lines, true);
        self::assertIsInt($digestLabel, 'an over-wide digest moves below its label');
        self::assertSame($explanation->digest(), implode('', array_slice($lines, $digestLabel + 1)));

        $sourceStart = array_search('Mermaid source:', $lines, true);
        self::assertIsInt($sourceStart);
        $sourceLines = array_slice($lines, $sourceStart + 1, array_search('Explanation:', $lines, true) - $sourceStart - 1);
        self::assertSame('  flowchart LR', $sourceLines[0], 'a line that fits is kept as written');
        self::assertStringStartsWith('    click a', $sourceLines[1], 'a wrapped line keeps its indent');
        self::assertStringContainsString($token, str_replace(' ', '', implode('', $sourceLines)));
        self::assertStringContainsString($label, str_replace(' ', '', implode('', $sourceLines)));
        self::assertStringContainsString('b["onetwothreefourfivesixseven"]-->c', str_replace(' ', '', implode('', $sourceLines)), 'a deeply indented line stays within the width');
        $labelLines = array_values(array_filter($sourceLines, static fn (string $line): bool => str_contains($line, 'a["')));
        self::assertCount(1, $labelLines);
        self::assertStringStartsWith('      a["', $labelLines[0], 'a wrapped line keeps its indent');
    }

    public function testSectionLabelWiderThanTheWidthWrapsByWordsUnderOneRule(): void
    {
        $explanation = DecisionExplanation::fromArray(self::document([self::alternatives()]));

        $narrow = self::textLines($explanation, 40);
        self::assertContains('-- Agent explanation · not', $narrow);
        self::assertContains('   authoritative · check the evidence', $narrow);
        self::assertSame([], array_values(array_filter($narrow, static fn (string $line): bool => str_starts_with(ltrim($line), '·') || str_ends_with($line, ' --'))));

        $default = self::textLines($explanation, 80);
        self::assertContains('-- Agent explanation · not authoritative · check the evidence ' . str_repeat('-', 18), $default);
        self::assertContains('-- Authoritative · from agent-loop when this view was generated ' . str_repeat('-', 16), $default);
    }

    /** @return array<string, mixed> */
    private static function alternatives(): array
    {
        return ['kind' => 'alternatives', 'items' => [
            ['id' => 'a', 'label' => 'A', 'summary' => 'First.'],
            ['id' => 'b', 'label' => 'B', 'summary' => 'Second.'],
        ]];
    }

    /** @return list<string> */
    private static function textLines(DecisionExplanation $explanation, int $width): array
    {
        $text = (new DecisionExplanationTextRenderer(null))->render('T-1', $explanation, DecisionBinding::resolve(null, null), $width);

        return explode("\n", rtrim($text, "\n"));
    }

    /**
     * @param list<array<string, mixed>> $blocks
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private static function document(array $blocks, array $overrides = []): array
    {
        return $overrides + ['schema' => DecisionExplanation::SCHEMA, 'title' => 'Title', 'decision' => null, 'blocks' => $blocks];
    }

    /** @return list<string> */
    private static function jsonErrors(string $json): array
    {
        try {
            DecisionExplanation::fromJson($json);
        } catch (DecisionExplanationInvalid $invalid) {
            return $invalid->errors;
        }
        self::fail('The document was accepted.');
    }

    /**
     * @param array<string, mixed> $document
     * @return list<string>
     */
    private static function errors(array $document): array
    {
        try {
            DecisionExplanation::fromArray($document);
        } catch (DecisionExplanationInvalid $invalid) {
            return $invalid->errors;
        }
        self::fail('The document was accepted.');
    }
}
