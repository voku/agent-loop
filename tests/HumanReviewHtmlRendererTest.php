<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\TestCase;
use voku\AgentLoop\PackageResources;
use voku\AgentLoop\Presentation\MessageCatalog;
use voku\AgentLoop\Workflow\HumanReviewDiff;
use voku\AgentLoop\Workflow\HumanReviewHtmlRenderer;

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
