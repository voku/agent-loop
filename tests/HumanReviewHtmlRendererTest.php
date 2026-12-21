<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\TestCase;
use voku\AgentLoop\PackageResources;
use voku\AgentLoop\Presentation\Mermaid\MermaidSubsetValidator;
use voku\AgentLoop\Presentation\MessageCatalog;
use voku\AgentLoop\Workflow\HumanReviewDiff;
use voku\AgentLoop\Workflow\HumanReviewHtmlRenderer;
use voku\AgentLoop\Workflow\RunHistory;
use voku\AgentLoop\Workflow\RunHistorySvg;

final class HumanReviewHtmlRendererTest extends TestCase
{
    public function testRenderIsDeterministicSelfContainedAndEscapesReviewData(): void
    {
        $renderer = new HumanReviewHtmlRenderer(
            'body { color: CanvasText; }',
            "document.documentElement.dataset.ready = '1';",
        );
        [$report, $findings, $diff] = self::fixture();

        $first = $renderer->render($report, $findings, $diff);
        $second = $renderer->render($report, $findings, $diff);

        self::assertSame($first, $second);
        self::assertStringContainsString('<html lang="en">', $first);
        self::assertStringContainsString('Content-Security-Policy', $first);
        self::assertStringContainsString("style-src &#039;sha256-", $first);
        self::assertStringContainsString("script-src &#039;sha256-", $first);
        self::assertStringContainsString('&lt;script&gt;alert(&quot;goal&quot;)&lt;/script&gt;', $first);
        self::assertStringContainsString('&lt;img src=x onerror=alert(1)&gt;', $first);
        self::assertStringContainsString('&lt;script&gt;alert(&#039;diff&#039;)&lt;/script&gt;', $first);
        self::assertStringNotContainsString('<img src=x onerror=alert(1)>', $first);
        self::assertStringNotContainsString("+<script>alert('diff')</script>", $first);
        self::assertStringContainsString('0 fail · 1 warn', $first);
        self::assertStringContainsString('data-severity-filter="info"', $first);
        self::assertStringNotContainsString(' style="', $first);
        self::assertStringContainsString('disposable projection, not approval authority', $first);
        self::assertStringNotContainsString('https://', $first);
    }

    public function testAGermanCatalogRendersThePageInGermanAndKeepsOwnerDataAndTokens(): void
    {
        $renderer = new HumanReviewHtmlRenderer('body { color: CanvasText; }', "document.documentElement.dataset.ready = '1';", MessageCatalog::forLanguage('de-DE'));
        [$report, $findings, $diff] = self::fixture();

        $html = $renderer->render($report, $findings, $diff);

        self::assertStringContainsString('<html lang="de">', $html);
        foreach ([
            '<title>Menschliches Review: REVIEW-1</title>',
            'Review unacknowledged',
            'Review-Arbeitsfläche. Dieses HTML ist eine verwerfbare Projektion, keine Freigabe-Autorität.',
            '<h2>Absicht und Contract</h2>',
            '<h3>Abnahmekriterien</h3>',
            'Fehler: 0 · Warnungen: 1',
            '<strong>Der Patch enthält keine hinzugefügten oder entfernten Textzeilen.</strong>',
            'placeholder="Befunde und geänderte Dateien durchsuchen"',
            '1/1 bestanden',
            'Quellcode',
            'Der Review-Status ist unacknowledged; die Seite nicht als Freigabebeleg werten.',
            '<h3>Akzeptiertes Risiko</h3><p>keines festgehalten</p>',
            '<h3>Bestätigung</h3><p>niemand</p>',
        ] as $german) {
            self::assertStringContainsString($german, $html);
        }
        // Owner data, status tokens and filter values are not translated; their text stays escaped.
        self::assertStringContainsString('&lt;script&gt;alert(&quot;goal&quot;)&lt;/script&gt;', $html);
        self::assertStringContainsString('data-severity-filter="warn"', $html);
        self::assertStringContainsString('<span class="status passed">passed</span>', $html);
        self::assertStringNotContainsString('Human review workbench', $html);

        // The diff summary keeps its counts; an unavailable diff shows the collector's reason in German.
        $hunk = new HumanReviewDiff(true, str_repeat('c', 40), ['a.php'], [], "@@ -1 +1 @@\n-old\n+new\n");
        self::assertStringContainsString('<strong>Zeilen im Scope: +1 -1 [+-]</strong>', $renderer->render($report, $findings, $hunk));
        $unavailable = $renderer->render($report, $findings, HumanReviewDiff::unavailable(null, 'Project root is unavailable.'));
        self::assertStringContainsString('<p class="callout">Das Projektverzeichnis ist nicht verfügbar.</p>', $unavailable);
    }

    public function testTheFindingsCounterReadsGermanAsRenderedAndAfterReviewJsFilters(): void
    {
        $javascript = (string) file_get_contents(PackageResources::reviewRoot() . '/review.js');
        self::assertSame(1, substr_count($javascript, HumanReviewHtmlRenderer::JAVASCRIPT_COUNTER), 'review.js rewrites its counter elsewhere; update the renderer.');
        [$report, $findings, $diff] = self::fixture();

        $english = HumanReviewHtmlRenderer::fromPackageResources()->render($report, $findings, $diff);
        self::assertStringContainsString('<span class="meta" data-result-count>1 findings visible</span>', $english);
        self::assertStringContainsString(HumanReviewHtmlRenderer::JAVASCRIPT_COUNTER, $english);

        $german = HumanReviewHtmlRenderer::fromPackageResources(MessageCatalog::forLanguage('de-DE'))->render($report, $findings, $diff);
        self::assertStringContainsString('<span class="meta" data-result-count>1 Befund sichtbar</span>', $german);
        self::assertStringNotContainsString(HumanReviewHtmlRenderer::JAVASCRIPT_COUNTER, $german);
        self::assertStringContainsString('(visible === 1 ? "%d Befund sichtbar" : "%d Befunde sichtbar").replace(\'%d\', String(visible))', $german);
        // The page's script-src hash covers the translated script, so the browser still runs it.
        if (preg_match('/<script>(.*)<\/script>/s', $german, $script) !== 1) {
            self::fail('The review page has no inline script.');
        }
        self::assertStringContainsString("script-src &#039;sha256-" . base64_encode(hash('sha256', $script[1], true)) . '&#039;', $german);

        $two = [...$findings, ['id' => 'second', 'severity' => 'INFO', 'message' => 'Second.', 'evidence' => []]];
        self::assertStringContainsString('<span class="meta" data-result-count>2 Befunde sichtbar</span>', HumanReviewHtmlRenderer::fromPackageResources(MessageCatalog::forLanguage('de'))->render($report, $two, $diff));
    }

    public function testReviewerResultsAreLabelledRunHistoryAndThePageIsValidWithoutThem(): void
    {
        $renderer = new HumanReviewHtmlRenderer('body { color: CanvasText; }', "document.documentElement.dataset.ready = '1';");
        [$report, $findings, $diff] = self::fixture();

        $without = $renderer->render($report, $findings, $diff);
        self::assertStringContainsString(
            '<h2>Reviewer results</h2><span class="meta">Run history, outside the acknowledged digest</span></div><div class="section-body">'
            . '<p class="empty">No review stage result is recorded in the execution history of this Run.</p></div></section>',
            $without,
        );

        $stages = [
            [
                'stage_id' => 'correctness-review',
                'attempt' => 2,
                'outcome' => 'pass',
                'on_accepted_candidate' => true,
                'summary' => 'Meets the goal. <script>alert("summary")</script>',
                'observations' => [
                    ['attempt' => 1, 'text' => 'Seen on the first candidate.'],
                    ['attempt' => 2, 'text' => 'No test covers <img src=x onerror=alert(2)>.'],
                ],
            ],
            ['stage_id' => 'blindspot-review', 'attempt' => 1, 'outcome' => 'changes_required', 'on_accepted_candidate' => false, 'summary' => 'Wrong limit.', 'observations' => []],
            [
                'stage_id' => 'scope-review', 'attempt' => 2, 'outcome' => 'pass', 'on_accepted_candidate' => true, 'summary' => 'Fixed.', 'observations' => [],
                'findings' => [
                    ['attempt' => 1, 'outcome' => 'changes_required', 'finding' => ['id' => 'B1', 'severity' => 'FAIL', 'message' => 'LIMIT must be <b>20</b>.', 'evidence' => ['src/Foo.php:3', "src/\u{202E}Bar.php"]]],
                    ['attempt' => 2, 'outcome' => 'pass', 'finding' => ['id' => 'B2', 'severity' => 'INFO', 'message' => 'Name the constant.', 'evidence' => []]],
                ],
            ],
            ['stage_id' => 'architecture-review', 'attempt' => null, 'outcome' => null, 'on_accepted_candidate' => false, 'summary' => null, 'observations' => []],
        ];
        $with = $renderer->render($report, $findings, $diff, $stages);

        self::assertSame($with, $renderer->render($report, $findings, $diff, $stages));
        // The label comes before the first reviewer's text, and the section before the audit it must not be read as.
        $label = strpos($with, 'Stage output that agent-loop did not verify: what each review stage of this Run recorded last. The Review SHA-256 and its acknowledgement cover the blind-spot audit in the next section, not these results.');
        self::assertIsInt($label);
        self::assertGreaterThan($label, strpos($with, '<h3>correctness-review</h3>'));
        self::assertGreaterThan(strpos($with, '<h3>architecture-review</h3>'), strpos($with, '<h2>Review hotspots</h2>'));
        // The filter bar stands before everything it filters.
        self::assertSame(1, substr_count($with, 'data-review-search'));
        self::assertLessThan(strpos($with, '<h2>Reviewer results</h2>'), strpos($with, 'data-review-search'));
        self::assertStringContainsString(
            '<div class="panel" data-searchable><h3>correctness-review</h3><div class="badges"><span class="badge pass">pass</span></div>'
            . '<p class="meta">attempt 2 · on the accepted candidate</p>'
            . '<p>Meets the goal. &lt;script&gt;alert(&quot;summary&quot;)&lt;/script&gt;</p>'
            . '<h3>Observations</h3><ul><li>Seen on the first candidate. <span class="meta">(attempt 1)</span></li>'
            . '<li>No test covers &lt;img src=x onerror=alert(2)&gt;.</li></ul></div>',
            $with,
        );
        self::assertStringContainsString('<span class="badge changes_required">changes_required</span></div><p class="meta">attempt 1 · on an earlier candidate</p><p>Wrong limit.</p></div>', $with);
        self::assertStringContainsString('<h3>architecture-review</h3><p class="empty">No result recorded.</p></div>', $with);
        self::assertStringContainsString(
            '<div data-finding-list><h3>Stage findings</h3><ul><li data-finding data-severity="fail"><span class="badge fail">FAIL</span> <code>B1</code> LIMIT must be &lt;b&gt;20&lt;/b&gt;.'
            . ' <span class="meta">src/Foo.php:3, src/Bar.php</span> <span class="meta">(attempt 1, changes_required)</span></li>'
            . '<li data-finding data-severity="info"><span class="badge info">INFO</span> <code>B2</code> Name the constant.</li></ul></div></div>',
            $with,
        );
        // The counter covers the audit finding and both stage findings; the hotspot totals stay those of the audit.
        self::assertStringContainsString('<span class="meta" data-result-count>1 findings visible</span>', $without);
        self::assertStringContainsString('<span class="meta" data-result-count>3 findings visible</span>', $with);
        self::assertSame(3, substr_count($with, ' data-finding '));
        self::assertStringContainsString('<h2>Review hotspots</h2><span class="meta">0 fail · 1 warn</span>', $without);
        self::assertStringContainsString('<h2>Review hotspots</h2><span class="meta">0 fail · 1 warn</span>', $with);
        self::assertStringNotContainsString('<script>alert("summary")</script>', $with);
        self::assertStringNotContainsString('<img src=x onerror=alert(2)>', $with);

        $german = (new HumanReviewHtmlRenderer('body { color: CanvasText; }', "document.documentElement.dataset.ready = '1';", MessageCatalog::forLanguage('de')))
            ->render($report, $findings, $diff, $stages);
        foreach ([
            '<h2>Reviewer-Ergebnisse</h2><span class="meta">Run-Verlauf, außerhalb des bestätigten Digests</span>',
            'Stage-Ausgabe, die agent-loop nicht geprüft hat',
            '<p class="meta">Versuch 2 · auf dem akzeptierten Kandidaten</p>',
            '<h3>Beobachtungen</h3>',
            '<span class="meta">(Versuch 1)</span>',
            '<h3>Stage-Befunde</h3>',
            '<span class="meta" data-result-count>3 Befunde sichtbar</span>',
            '<span class="meta">(Versuch 1, changes_required)</span>',
            '<p class="empty">Kein Ergebnis festgehalten.</p>',
        ] as $text) {
            self::assertStringContainsString($text, $german);
        }
        // Stage ids and outcome tokens are not translated.
        self::assertStringContainsString('<span class="badge changes_required">changes_required</span>', $german);
    }

    public function testStageTextLosesControlCharactersAndANoteSaysWhyNoReviewerResultIsShown(): void
    {
        $renderer = new HumanReviewHtmlRenderer('body { color: CanvasText; }', "document.documentElement.dataset.ready = '1';");
        [$report, $findings, $diff] = self::fixture();

        // A bidirectional override would reverse the text after it inside its paragraph.
        $stage = ['stage_id' => "correctness\u{202E}-review", 'attempt' => 1, 'outcome' => 'pass', 'on_accepted_candidate' => true, 'summary' => "Fine.\e[2J\u{202E}idib", 'observations' => [['attempt' => 1, 'text' => "seen\x07 \u{2066}here"]]];
        $page = $renderer->render($report, $findings, $diff, [$stage]);
        self::assertStringContainsString('<h3>correctness-review</h3>', $page);
        self::assertStringContainsString('<p>Fine.[2Jidib</p>', $page);
        self::assertStringContainsString('<li>seen here</li>', $page);
        self::assertSame(0, preg_match('/[\x{001B}\x{0007}\x{202E}\x{2066}]/u', $page));

        $page = $renderer->render($report, $findings, $diff, [], null, 'The Run history could not be read: <b>Syntax error</b>');
        self::assertStringContainsString('<p class="empty">The Run history could not be read: &lt;b&gt;Syntax error&lt;/b&gt;</p></div></section>', $page);
        self::assertStringNotContainsString('No review stage result is recorded', $page);
    }

    public function testTheShippedStylesheetWrapsALongTokenInsideItsPanel(): void
    {
        $css = (string) file_get_contents(dirname(__DIR__) . '/resources/review/review.css');

        // A path, URL or hash in stage text has no space to break at; without this rule its panel cuts it off.
        self::assertMatchesRegularExpression('/\.panel p,\s*\.panel li \{\s*overflow-wrap: anywhere;\s*\}/', $css);
        self::assertStringContainsString('overflow-wrap: anywhere', HumanReviewHtmlRenderer::fromPackageResources()->render(...self::fixture()));
    }

    public function testTheRunHistoryDiagramSitsInTheChangeOverviewAndThePageIsUnchangedWithoutIt(): void
    {
        $renderer = new HumanReviewHtmlRenderer('body { color: CanvasText; }', "document.documentElement.dataset.ready = '1';");
        [$report, $findings, $diff] = self::fixture();
        $validator = new MermaidSubsetValidator();
        $diagram = $validator->validate("sequenceDiagram\n    participant s1 as build\n    participant s2 as verify\n    s1 ->> s2: completed\n    Note over s2: Run is here, attempt 1\n");
        self::assertTrue($diagram->isValid());
        $history = new RunHistory($diagram, ['build', 'verify'], [['from' => 0, 'to' => 1, 'label' => 'completed']], 1, 'Run is here, attempt 1');

        $without = $renderer->render($report, $findings, $diff);
        self::assertStringNotContainsString('<h3>Run history</h3>', $without);
        self::assertStringContainsString('</span></div><div class="section-body"><div class="file-row" data-searchable>', $without);
        // A diagram the renderer would not draw faithfully is left out: the page says nothing rather than guess.
        $rejected = new RunHistory($validator->validate("flowchart TD\n    a --> b\n    style a fill:#f00\n"), ['a', 'b'], [['from' => 0, 'to' => 1, 'label' => 'x']], 1, 'note');
        self::assertSame($without, $renderer->render($report, $findings, $diff, [], $rejected));

        $with = $renderer->render($report, $findings, $diff, [], $history);
        self::assertSame($with, $renderer->render($report, $findings, $diff, [], $history));
        // Under the overview heading, labelled as derived and outside the digest, drawn as static SVG, followed by a
        // text version and the Mermaid source of the same content.
        $svg = (new RunHistorySvg())->draw($history, 'Run history');
        self::assertStringContainsString(
            '<h2>Change overview</h2><span class="meta">1 changed file(s)</span></div><div class="section-body"><h3>Run history</h3>'
            . '<p class="callout">Derived by agent-loop from the frozen execution plan and the execution history of this Run, outside the acknowledged digest. ',
            $with,
        );
        self::assertStringContainsString(
            '</p><figure><div class="diagram">' . $svg . '</div></figure>'
            . '<details class="diagram-outline"><summary>Text version</summary><ul><li>Participants: build (s1), verify (s2)</li>'
            . '<li>1. build -&gt; verify: completed</li><li>Note over verify: Run is here, attempt 1</li></ul></details>'
            . '<details><summary>Mermaid source</summary><pre id="run-history-source">' . htmlspecialchars($diagram->source, ENT_QUOTES) . '</pre></details>'
            . '<h3>Changed files</h3><div class="file-row" data-searchable>',
            $with,
        );

        // No renderer bundle, page script or third-party notice: the page keeps the strict policy of the page without
        // a diagram, one hashed stylesheet and one hashed script, and stays the size of its review.
        $hash = static fn (string $source): string => '&#039;sha256-' . base64_encode(hash('sha256', $source, true)) . '&#039;';
        self::assertStringContainsString(
            "default-src &#039;none&#039;; base-uri &#039;none&#039;; form-action &#039;none&#039;; img-src data:; "
            . "style-src {$hash('body { color: CanvasText; }')}; script-src {$hash("document.documentElement.dataset.ready = '1';")}\">",
            $with,
        );
        self::assertSame(1, substr_count($with, '<script>'));
        self::assertStringEndsWith("<script>document.documentElement.dataset.ready = '1';</script>\n</body>\n</html>\n", $with);
        self::assertStringNotContainsString('AgentLoopMermaid', $with);
        self::assertStringNotContainsString('Third-party licenses', $with);
        self::assertStringNotContainsString('unsafe-inline', $with);
        self::assertStringNotContainsString(' style=', $svg);
        self::assertStringNotContainsString('<style', $svg);
        self::assertLessThan(strlen($without) + 8192, strlen($with));

        $german = (new HumanReviewHtmlRenderer('body { color: CanvasText; }', "document.documentElement.dataset.ready = '1';", MessageCatalog::forLanguage('de')))
            ->render($report, $findings, $diff, [], $history);
        foreach ([
            '<h3>Run-Verlauf</h3><p class="callout">Von agent-loop aus dem eingefrorenen Ausführungsplan und dem Ausführungsverlauf dieses Runs abgeleitet, außerhalb des bestätigten Digests. ',
            '<title id="run-history-title">Run-Verlauf</title>',
            '<summary>Textfassung</summary>',
            '<h3>Geänderte Dateien</h3>',
        ] as $text) {
            self::assertStringContainsString($text, $german);
        }
    }

    /**
     * @return array{0: array<string, mixed>, 1: list<array{id:string,severity:string,message:string,evidence:list<string>}>, 2: HumanReviewDiff}
     */
    private static function fixture(): array
    {
        $report = [
            'task_id' => 'REVIEW-1',
            'run_id' => 'run-1',
            'contract' => [
                'status' => 'approved',
                'revision' => 3,
                'goal' => 'Do not execute <script>alert("goal")</script>.',
                'acceptance_criteria' => ['Rendered source stays text.'],
                'behavior_anchors' => ['Human owns judgement.'],
                'scope' => ['src'],
                'non_goals' => ['No browser approval.'],
            ],
            'scope' => [
                'changed_files' => ['src/<unsafe>.php'],
                'outside_approved_scope' => [],
            ],
            'validation' => [[
                'command' => 'php -r \'echo "<validation>";\'',
                'status' => 'passed',
                'source' => 'session',
                'executed_at' => '2026-08-20T20:00:00+00:00',
            ]],
            'review' => [
                'exists' => true,
                'status' => 'unacknowledged',
                'report_status' => 'warn',
                'invalid' => false,
                'implementation_snapshot' => 'sha256:' . str_repeat('a', 64),
                'sha256' => 'sha256:' . str_repeat('b', 64),
                'acknowledged_by' => null,
            ],
            'learning' => ['status' => 'missing', 'decision' => null],
            'accepted_risk' => ['recorded' => false],
        ];
        $findings = [[
            'id' => 'unsafe-html',
            'severity' => 'WARN',
            'message' => '<img src=x onerror=alert(1)>',
            'evidence' => ['src/<unsafe>.php:1'],
        ]];
        $diff = new HumanReviewDiff(
            available: true,
            baseCommit: str_repeat('c', 40),
            changedFiles: ['src/<unsafe>.php'],
            untrackedFiles: [],
            patch: "+<script>alert('diff')</script>\n",
        );


        return [$report, $findings, $diff];
    }
}
