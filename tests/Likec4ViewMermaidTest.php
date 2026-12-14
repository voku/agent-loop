<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\TestCase;
use RuntimeException;
use voku\AgentLoop\Likec4\ViewMermaid;
use voku\AgentLoop\Presentation\Mermaid\MermaidSubsetValidator;

/**
 * `likec4 gen mermaid` output is refused by MermaidSubsetValidator, so a
 * LikeC4 view reaches a decision explanation through its structured export.
 * The fixture is a real `likec4 export json --skip-layout` of a three-package
 * model (likec4 1.61.1). Every accepted drawing must pass the real validator;
 * a view that cannot be drawn faithfully must be refused, never approximated.
 */
final class Likec4ViewMermaidTest extends TestCase
{
    public function testElementViewIsDrawnAsAFlowchartTheValidatorAccepts(): void
    {
        $source = (new ViewMermaid())->render($this->export(), 'overview');

        self::assertStringStartsWith("flowchart TB\n", $source);
        self::assertStringContainsString('n_loop[agent-loop]', $source);
        self::assertStringContainsString('n_agent -->|Runs governed tasks| n_loop', $source);
        self::assertStringContainsString('n_recall -->|Repository facts| n_map', $source);
        self::assertValid($source);
    }

    public function testDynamicViewKeepsStepOrderAndReturnArrows(): void
    {
        $source = (new ViewMermaid())->render($this->export(), 'context');

        self::assertSame(
            [
                'sequenceDiagram',
                '  participant n_agent as Coding agent',
                '  participant n_loop as agent-loop',
                '  participant n_recall as agent-recall-compiler',
                '  n_agent->>n_loop: Enter task',
                '  n_loop->>n_recall: Request context',
                '  n_recall-->>n_loop: Return context',
                '  n_loop-->>n_agent: Guidance',
            ],
            explode("\n", rtrim($source)),
        );
        self::assertValid($source);
    }

    public function testFlowControlBlocksBecomeTheirSequenceCounterparts(): void
    {
        $source = (new ViewMermaid())->render($this->export(), 'blocks');

        self::assertStringContainsString("  par\n    n_loop->>n_recall: Ask recall\n  and\n    n_loop->>n_map: Ask map\n  end\n", $source);
        self::assertStringContainsString("  alt cached\n    n_recall-->>n_loop: Cached\n  else fresh\n    n_recall->>n_map: Scan\n  end\n", $source);
        self::assertStringContainsString("  loop\n    n_loop->>n_recall: Retry\n  end\n", $source);
        self::assertStringContainsString("  opt maybe\n    n_loop-->>n_agent: Optional\n  end\n", $source);
        self::assertValid($source);
    }

    public function testBlockTheSubsetCannotDrawIsRefusedByName(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('A "try" block cannot be drawn');

        (new ViewMermaid())->render($this->export(), 'guarded');
    }

    public function testUnknownViewListsTheAvailableOnes(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Available views: index, overview, context, blocks, guarded.');

        (new ViewMermaid())->render($this->export(), 'missing');
    }

    public function testNestedElementIsRefusedInsteadOfFlattened(): void
    {
        $export = $this->export();
        $export['views']['overview']['nodes'][1]['parent'] = 'agent';

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('is nested inside another element');

        (new ViewMermaid())->render($export, 'overview');
    }

    public function testMarkupInLabelsIsReducedToPlainText(): void
    {
        $export = $this->export();
        $export['views']['overview']['nodes'][0]['title'] = "A `bold` @{ shape: x } \"quoted\" <b>name</b>";
        $export['views']['overview']['edges'][0]['label'] = "Runs; `classDef` tasks\nnow";

        $source = (new ViewMermaid())->render($export, 'overview');

        self::assertStringContainsString('n_agent[A bold shape x quoted b name /b]', $source);
        self::assertStringContainsString('-->|Runs classDef tasks now|', $source);
        self::assertValid($source);
    }

    public function testElementsThatShareAnIdentifierAreRefusedNotMerged(): void
    {
        $export = $this->export();
        $export['views']['overview']['nodes'][1]['id'] = 'a.b';
        $export['views']['overview']['nodes'][2]['id'] = 'a_b';
        $export['views']['overview']['edges'] = [];

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('same Mermaid identifier');

        (new ViewMermaid())->render($export, 'overview');
    }

    public function testViewThatFailsTheValidatorIsNeverReturned(): void
    {
        $export = $this->export();
        $export['views']['overview']['nodes'] = array_merge(
            ...array_fill(0, MermaidSubsetValidator::MAX_NODES + 1, [['id' => 'x', 'title' => 'X', 'parent' => null]]),
        );
        foreach ($export['views']['overview']['nodes'] as $index => &$node) {
            $node['id'] = 'e' . $index;
        }
        unset($node);
        $export['views']['overview']['edges'] = [];

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('does not fit the Mermaid subset');

        (new ViewMermaid())->render($export, 'overview');
    }

    private static function assertValid(string $source): void
    {
        $diagram = (new MermaidSubsetValidator())->validate($source);

        self::assertTrue($diagram->isValid(), implode('; ', $diagram->errorMessages()));
    }

    /**
     * @return array<string, mixed>
     */
    private function export(): array
    {
        $json = file_get_contents(__DIR__ . '/fixtures/likec4/export.json');
        self::assertIsString($json);
        $export = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($export);

        /** @var array<string, mixed> $export */
        return $export;
    }
}
