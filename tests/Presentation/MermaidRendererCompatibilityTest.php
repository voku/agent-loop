<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests\Presentation;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use voku\AgentLoop\Presentation\Mermaid\MermaidDiagram;
use voku\AgentLoop\Presentation\Mermaid\MermaidRendererBundle;
use voku\AgentLoop\Presentation\Mermaid\MermaidSubsetValidator;
use voku\AgentLoop\Presentation\Mermaid\NodeMermaidAsciiRenderer;

/**
 * The vendored renderer actually draws every diagram kind the allowlist accepts.
 *
 * VisualBundleTest pins the bytes and notices; this test runs them. A dependency
 * update of the bundle (beautiful-mermaid, elkjs, entities, esbuild) can keep the
 * build green while breaking layout at runtime - beautiful-mermaid drives elkjs
 * through its synchronous FakeWorker internals - so each kind is rendered to SVG
 * (the HTML page) and, where the terminal draws it faithfully, to Unicode through
 * the same Node bridge `workflow explain --format text` uses. Skipped without
 * Node.js 22.13 or newer; CI provides it.
 */
final class MermaidRendererCompatibilityTest extends TestCase
{
    /** @return iterable<string, array{0: string, 1: list<string>}> source and labels the drawing must show */
    public static function diagrams(): iterable
    {
        yield 'flowchart' => ["flowchart LR\n  a[Start] -->|go| b{Check}\n  b -.-> c([Done])\n  b ==> d[(Store)]", ['Start', 'Check', 'Done', 'Store']];
        yield 'flowchart with a group' => ["flowchart LR\n  subgraph g [Storage]\n    b[(Store)]\n  end\n  a[Writer] -->|writes| b", ['Writer', 'writes', 'Store', 'Storage']];
        yield 'state diagram' => ["stateDiagram-v2\n  [*] --> Draft\n  state \"In review\" as Review\n  Draft --> Review: submit\n  Review --> [*]", ['Draft', 'In review', 'submit']];
        yield 'sequence diagram' => ["sequenceDiagram\n  participant U as User\n  participant S as Server\n  U->>S: request\n  S-->>U: answer\n  Note over U,S: done", ['User', 'Server', 'request', 'answer']];
        yield 'xy chart' => ["xychart-beta\n  title \"Findings\"\n  x-axis [s1, s2]\n  y-axis \"n\" 0 --> 10\n  bar [2, 5]", ['Findings', 's1', 's2']];
    }

    /** @param list<string> $labels */
    #[DataProvider('diagrams')]
    public function testTheBundleDrawsEachAcceptedKindAsSvg(string $source, array $labels): void
    {
        $diagram = $this->accepted($source);
        $node = self::node();

        $script = 'require(process.argv[1]);'
            . 'process.stdout.write(globalThis.AgentLoopMermaid.svg(require("node:fs").readFileSync(0, "utf8")));';
        $bundle = MermaidRendererBundle::verified();
        self::assertNotNull($bundle, 'the bundled renderer must match its checksum');
        [$exit, $svg, $stderr] = self::execute([$node, '-e', $script, $bundle->root . '/mermaid-renderer.js'], $diagram->source);

        self::assertSame(0, $exit, $stderr);
        self::assertStringStartsWith('<svg', ltrim($svg));
        self::assertStringNotContainsString('@import', $svg, 'the page must not ask for web fonts');
        foreach ($labels as $label) {
            self::assertStringContainsString($label, $svg);
        }
    }

    /** @param list<string> $labels */
    #[DataProvider('diagrams')]
    public function testTheTerminalBridgeDrawsEachKindItDrawsFaithfully(string $source, array $labels): void
    {
        $diagram = $this->accepted($source);
        if ($diagram->terminalCaveat !== null) {
            self::markTestSkipped('agent-loop shows its text outline for this diagram: ' . $diagram->terminalCaveat);
        }

        $result = (new NodeMermaidAsciiRenderer(self::node()))->render($diagram);

        self::assertNull($result['reason']);
        self::assertIsString($result['text']);
        foreach ($labels as $label) {
            self::assertStringContainsString($label, $result['text']);
        }
    }

    private function accepted(string $source): MermaidDiagram
    {
        $diagram = (new MermaidSubsetValidator())->validate($source);
        self::assertTrue($diagram->isValid(), (string) json_encode($diagram->errors));

        return $diagram;
    }

    private static function node(): string
    {
        [$exit, $version] = self::execute(['node', '--version'], '');
        if ($exit !== 0 || preg_match('/^v(\d+)\.(\d+)/', trim($version), $m) !== 1 || version_compare($m[1] . '.' . $m[2], '22.13', '<')) {
            self::markTestSkipped('Node.js 22.13 or newer is not available.');
        }

        return 'node';
    }

    /**
     * @param list<string> $command
     * @return array{int, string, string}
     */
    private static function execute(array $command, string $stdin): array
    {
        $pipes = [];
        $process = @proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($process)) {
            return [127, '', 'could not start ' . $command[0]];
        }
        fwrite($pipes[0], $stdin);
        fclose($pipes[0]);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return [proc_close($process), $stdout, $stderr];
    }
}
