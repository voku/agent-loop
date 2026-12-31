<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests\Presentation;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use voku\AgentLoop\Presentation\Mermaid\MermaidDiagram;
use voku\AgentLoop\Presentation\Mermaid\MermaidSubsetValidator;

final class MermaidSubsetValidatorTest extends TestCase
{
    /** @return iterable<string, array{string, string}> */
    public static function supported(): iterable
    {
        yield 'flowchart with shapes, labels and a group' => [MermaidDiagram::FLOWCHART, "flowchart LR\n  a[Start] -->|go| b{Check}\n  b -.-> c([Done])\n  subgraph g [Group]\n    d[(Store)] ==> e((Out))\n  end"];
        yield 'graph alias' => [MermaidDiagram::FLOWCHART, "graph TD\n  a --> b"];
        yield 'state diagram' => [MermaidDiagram::STATE, "stateDiagram-v2\n  [*] --> Draft\n  state \"In review\" as Review\n  Draft --> Review: submit\n  Review --> [*]"];
        yield 'sequence with blocks' => [MermaidDiagram::SEQUENCE, "sequenceDiagram\n  actor U as User\n  participant S as Server\n  U->>S: request\n  alt ok\n    S-->>U: 200\n  else error\n    S-->>U: 500\n  end\n  Note over U,S: done"];
        yield 'xychart' => [MermaidDiagram::XYCHART, "xychart-beta\n  title \"Findings\"\n  x-axis [a, b]\n  y-axis \"n\" 0 --> 10\n  bar [1, 2]\n  line [2, 3]"];
    }

    #[DataProvider('supported')]
    public function testAcceptsTheRenderedSubset(string $type, string $source): void
    {
        $diagram = (new MermaidSubsetValidator())->validate($source);

        self::assertSame([], $diagram->errorMessages());
        self::assertSame($type, $diagram->type);
        self::assertNotSame([], $diagram->outline);
    }

    /** @return iterable<string, array{string, string}> */
    public static function rejected(): iterable
    {
        yield 'click handler' => ["flowchart LR\n  a --> b\n  click a \"javascript:alert(1)\"", 'line 3: "click"'];
        yield 'styling' => ["flowchart LR\n  a --> b\n  style a fill:#f00", 'line 3: "style"'];
        yield 'class definitions' => ["flowchart LR\n  a --> b\n  classDef x fill:#f00", 'line 3: "classDef"'];
        yield 'init directive' => ["%%{init: {'securityLevel': 'loose'}}%%\nflowchart LR\n  a --> b", 'init directives'];
        yield 'html label' => ["flowchart LR\n  a[\"<img src=x onerror=alert(1)>\"] --> b", 'HTML'];
        yield 'semicolon statements' => ["flowchart LR\n  a --> b; b --> c", ';'];
        yield 'autonumber draws nothing' => ["sequenceDiagram\n  autonumber\n  A->>B: x", 'autonumber'];
        yield 'lost message arrow' => ["sequenceDiagram\n  A-xB: lost", 'line 2'];
        yield 'horizontal chart' => ["xychart-beta horizontal\n  x-axis [a]\n  y-axis 0 --> 5\n  bar [1]", 'horizontal'];
        yield 'chart without explicit range' => ["xychart-beta\n  x-axis [a, b]\n  bar [1, 2]", 'explicit'];
        yield 'bars above a raised minimum' => ["xychart-beta\n  x-axis [a, b]\n  y-axis 1 --> 5\n  bar [2, 3]", 'y-axis starting at 0'];
        yield 'unsupported type' => ["gantt\n  title Plan", 'unsupported diagram header "gantt"'];
        yield 'unclosed subgraph' => ["flowchart LR\n  subgraph g [G]\n    a --> b", 'not closed'];
        yield 'escape sequence' => ["flowchart LR\n  a[\e[31mred] --> b", 'control'];
        yield 'bidi override' => ["flowchart LR\n  a[\u{202E}txt] --> b", 'control'];
        yield 'entity-encoded bidi override' => ["flowchart LR\n  a[&#x202E;txt] --> b", ';'];
        yield 'entity-encoded escape' => ["flowchart LR\n  a[&#27;[31mred] --> b", ';'];
        yield 'quoted label of an arrow' => ["flowchart LR\n  a -->|\"x < 5\"| b", 'contains a quote or "|"; write it without'];
        yield 'long label' => ["flowchart LR\n  a[" . str_repeat('x', 81) . '] --> b', 'longer than 80'];
    }

    #[DataProvider('rejected')]
    public function testRejectsWhatCannotBeDrawnFaithfullyOrSafely(string $source, string $reason): void
    {
        $diagram = (new MermaidSubsetValidator())->validate($source);

        self::assertFalse($diagram->isValid());
        self::assertStringContainsString($reason, implode("\n", $diagram->errorMessages()));
        self::assertSame([], $diagram->outline, 'a rejected diagram has no outline that could be mistaken for its meaning');
    }

    public function testBoundsSizeAndComplexity(): void
    {
        $validator = new MermaidSubsetValidator();

        self::assertStringContainsString('larger than', implode(' ', $validator->validate("flowchart LR\n" . str_repeat("  a --> b\n", 600))->errorMessages()));
        self::assertStringContainsString('statements', implode(' ', $validator->validate("flowchart LR\n" . str_repeat("  a --> b\n", 160))->errorMessages()));

        $nodes = "flowchart LR\n";
        for ($i = 0; $i < 61; $i++) {
            $nodes .= '  n' . $i . "\n";
        }
        self::assertStringContainsString('the limit is 60', implode(' ', $validator->validate($nodes)->errorMessages()));
    }

    public function testValidatorKeepsNoStateBetweenDiagrams(): void
    {
        $validator = new MermaidSubsetValidator();
        $validator->validate("flowchart LR\n  a --> b\n  click a x");
        $grouped = $validator->validate("flowchart LR\n  subgraph g [G]\n    a --> b\n  end");
        $plain = $validator->validate("flowchart LR\n  a --> b");

        self::assertTrue($grouped->isValid());
        self::assertNotNull($grouped->terminalCaveat);
        self::assertTrue($plain->isValid());
        self::assertNull($plain->terminalCaveat);
    }
}
