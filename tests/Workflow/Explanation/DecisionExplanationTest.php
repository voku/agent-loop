<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests\Workflow\Explanation;

use PHPUnit\Framework\TestCase;
use voku\AgentLoop\Workflow\Explanation\DecisionBinding;
use voku\AgentLoop\Workflow\Explanation\DecisionExplanation;
use voku\AgentLoop\Workflow\Explanation\DecisionExplanationInvalid;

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

    /** @return array<string, mixed> */
    private static function alternatives(): array
    {
        return ['kind' => 'alternatives', 'items' => [
            ['id' => 'a', 'label' => 'A', 'summary' => 'First.'],
            ['id' => 'b', 'label' => 'B', 'summary' => 'Second.'],
        ]];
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
