<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use DOMDocument;
use DOMElement;
use DOMText;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use voku\AgentLoop\Workflow\HumanReviewDiff;
use voku\AgentLoop\Workflow\HumanReviewHtmlRenderer;

/**
 * What the reader still sees on the HTML review page after a click or a search.
 *
 * The page's own script runs in Node.js against the elements of the page the renderer wrote; DOM stands in
 * for the few browser functions it calls. Skipped without Node.js; CI provides it.
 */
final class HumanReviewPageFilterTest extends TestCase
{
    private const string DOM = <<<'JS'
        const elements = [];
        const wrap = (node) => {
            if (typeof node === 'string') {
                return { textContent: node };
            }
            const classes = new Set((node.attributes.class || '').split(' '));
            const listeners = {};
            const element = {
                node,
                dataset: Object.fromEntries(Object.entries(node.attributes).filter(([name]) => name.startsWith('data-'))
                    .map(([name, value]) => [name.slice(5).replace(/-(.)/g, (_, letter) => letter.toUpperCase()), value])),
                classList: { toggle: (name, on) => { on ? classes.add(name) : classes.delete(name); }, contains: (name) => classes.has(name) },
                setAttribute: (name, value) => { node.attributes[name] = value; },
                addEventListener: (type, listener) => { listeners[type] = listener; },
                fire: (type) => listeners[type](),
                matches: (selector) => selector.startsWith('[') ? selector.slice(1, -1) in node.attributes : node.tag === selector,
                querySelectorAll: (selector) => elements.filter((other) => other.matches(selector) && element.holds(other)),
                holds: (other) => { for (let up = other.parentElement; up; up = up.parentElement) { if (up === element) { return true; } } return false; },
            };
            elements.push(element);
            const childNodes = node.children.map(wrap);
            element.children = childNodes.filter((child) => child.node);
            for (const child of element.children) {
                child.parentElement = element;
            }
            let written = null;
            Object.defineProperty(element, 'textContent', {
                get: () => written ?? childNodes.map((child) => child.textContent).join(''),
                set: (text) => { written = text; },
            });
            return element;
        };
        const page = JSON.parse(require('node:fs').readFileSync(0, 'utf8'));
        const body = wrap(page.body);
        globalThis.document = { querySelectorAll: body.querySelectorAll, querySelector: (selector) => body.querySelectorAll(selector)[0] ?? null };
        (0, eval)(page.script);

        document.querySelectorAll('[data-severity-filter]').find((button) => button.dataset.severityFilter === page.severity).fire('click');
        const search = document.querySelector('[data-review-search]');
        search.value = page.query;
        search.fire('input');

        const shown = (element) => { for (let up = element; up; up = up.parentElement) { if (up.classList.contains('hidden')) { return false; } } return true; };
        process.stdout.write(JSON.stringify({
            headings: document.querySelectorAll('[data-searchable]').filter(shown).flatMap((panel) => panel.querySelectorAll('h3')).filter(shown).map((heading) => heading.textContent),
            findings: document.querySelectorAll('[data-finding]').filter(shown).map((finding) => finding.textContent.match(/[A-Z]\d/)[0]),
            counter: document.querySelector('[data-result-count]').textContent,
        }));
        JS;

    /** @return iterable<string, array{string, string, list<string>, list<string>, string}> severity, search, headings and findings still shown, counter */
    public static function filters(): iterable
    {
        $everything = ['correctness-review', 'Observations', 'Stage findings', 'scope-review', 'Stage findings', 'A1'];

        yield 'nothing filtered' => ['all', '', $everything, ['C1', 'C2', 'S1', 'A1'], '4 findings visible'];
        yield 'a stage name keeps the findings of that stage' => ['all', 'Correctness', ['correctness-review', 'Observations', 'Stage findings'], ['C1', 'C2'], '2 findings visible'];
        yield 'so does its summary' => ['all', 'limit is wrong', ['correctness-review', 'Observations', 'Stage findings'], ['C1', 'C2'], '2 findings visible'];
        yield 'and an observation' => ['all', 'no test covers', ['correctness-review', 'Observations', 'Stage findings'], ['C1', 'C2'], '2 findings visible'];
        yield 'a severity still applies to them' => ['fail', 'correctness', ['correctness-review', 'Observations', 'Stage findings'], ['C1'], '1 finding visible'];
        yield 'the text of one finding shows only that finding' => ['all', 'constant', ['correctness-review', 'Observations', 'Stage findings'], ['C2'], '1 finding visible'];
        yield 'also when the stage mentions it' => ['all', 'c1', ['correctness-review', 'Observations', 'Stage findings'], ['C1'], '1 finding visible'];
        yield 'a list without a visible finding loses its heading' => ['fail', '', ['correctness-review', 'Observations', 'Stage findings', 'scope-review'], ['C1'], '1 finding visible'];
        yield 'a search only the audit matches' => ['all', 'audit message', ['A1'], ['A1'], '1 finding visible'];
    }

    /**
     * @param list<string> $headings
     * @param list<string> $findings
     */
    #[DataProvider('filters')]
    public function testFiltersShowTheFindingsTheReaderAskedFor(string $severity, string $query, array $headings, array $findings, string $counter): void
    {
        self::assertSame(
            ['headings' => $headings, 'findings' => $findings, 'counter' => $counter],
            $this->filter($severity, $query),
        );
    }

    /** @return array<array-key, mixed> */
    private function filter(string $severity, string $query): array
    {
        $stage = ['attempt' => 1, 'outcome' => 'pass', 'on_accepted_candidate' => true];
        $html = HumanReviewHtmlRenderer::fromPackageResources()->render(
            ['task_id' => 'TASK-1'],
            [self::finding('A1', 'WARN', 'The audit message.')],
            HumanReviewDiff::unavailable(null, 'No diff.'),
            [
                [
                    ...$stage, 'stage_id' => 'correctness-review', 'summary' => 'The limit is wrong, see C1.',
                    'observations' => [['attempt' => 1, 'text' => 'No test covers it.']],
                    'findings' => [
                        ['attempt' => 1, 'outcome' => 'pass', 'finding' => self::finding('C1', 'FAIL', 'Use 20.')],
                        ['attempt' => 1, 'outcome' => 'pass', 'finding' => self::finding('C2', 'INFO', 'Name the constant.')],
                    ],
                ],
                [
                    ...$stage, 'stage_id' => 'scope-review', 'summary' => 'Fine.', 'observations' => [],
                    'findings' => [['attempt' => 1, 'outcome' => 'pass', 'finding' => self::finding('S1', 'WARN', 'One file more.')]],
                ],
            ],
        );

        $document = new DOMDocument();
        self::assertTrue(@$document->loadHTML($html));
        $body = $document->getElementsByTagName('main')->item(0);
        self::assertInstanceOf(DOMElement::class, $body);
        if (preg_match('/<script>(.*)<\/script>/s', $html, $script) !== 1) {
            self::fail('The review page has no inline script.');
        }

        $pipes = [];
        $process = @proc_open(['node', '-e', self::DOM], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($process)) {
            self::markTestSkipped('Node.js is not available.');
        }
        fwrite($pipes[0], json_encode(['body' => self::tree($body), 'script' => $script[1], 'severity' => $severity, 'query' => $query], JSON_THROW_ON_ERROR));
        fclose($pipes[0]);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::assertSame(0, proc_close($process), $stderr);

        return (array) json_decode($stdout, true, 16, JSON_THROW_ON_ERROR);
    }

    /** @return array{id: string, severity: string, message: string, evidence: list<string>} */
    private static function finding(string $id, string $severity, string $message): array
    {
        return ['id' => $id, 'severity' => $severity, 'message' => $message, 'evidence' => []];
    }

    /** @return array{tag: string, attributes: array<string, string>|\stdClass, children: list<mixed>} */
    private static function tree(DOMElement $element): array
    {
        $attributes = [];
        foreach ($element->attributes as $attribute) {
            $attributes[$attribute->nodeName] = (string) $attribute->nodeValue;
        }
        $children = [];
        foreach ($element->childNodes as $child) {
            if ($child instanceof DOMElement) {
                $children[] = self::tree($child);
            } elseif ($child instanceof DOMText) {
                $children[] = $child->data;
            }
        }

        return ['tag' => $element->tagName, 'attributes' => $attributes === [] ? new \stdClass() : $attributes, 'children' => $children];
    }
}
