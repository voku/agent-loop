<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests\Presentation;

use PHPUnit\Framework\TestCase;
use RuntimeException;
use voku\AgentLoop\Presentation\HtmlPage;
use voku\AgentLoop\Presentation\Mermaid\MermaidRendererBundle;

final class HtmlPageTest extends TestCase
{
    public function testEscapesUntrustedTextAndStripsControls(): void
    {
        self::assertSame('&lt;script&gt;alert(&quot;x&quot;)&lt;/script&gt;[0m', HtmlPage::escape("<script>alert(\"x\")</script>\e[0m"));
    }

    public function testPageWithoutDiagramsRunsNoScriptAndFetchesNothing(): void
    {
        $html = HtmlPage::fromPackageResources()->render('T <x>', 'de-DE', '<p>body</p>');
        $csp = self::csp($html);

        self::assertStringContainsString("default-src 'none'", $csp);
        self::assertStringContainsString("script-src 'none'", $csp);
        self::assertStringContainsString("connect-src 'none'", $csp);
        self::assertStringNotContainsString('unsafe-inline', $csp);
        self::assertStringNotContainsString('<script', $html);
        self::assertStringContainsString('<html lang="de-DE">', $html);
        self::assertStringContainsString('<title>T &lt;x&gt;</title>', $html);
        self::assertDoesNotMatchRegularExpression('#(src|href)=["\']https?://#', $html);
    }

    public function testPageWithDiagramsAllowsOnlyTheHashedScriptsAndCarriesTheNotices(): void
    {
        $bundle = MermaidRendererBundle::load();
        $html = HtmlPage::fromPackageResources()->render('T', 'en', '<p>body</p>', $bundle);
        $csp = self::csp($html);

        $scripts = array_map(
            static fn (string $part): string => substr($part, 0, (int) strpos($part, '</script>')),
            array_slice(explode('<script>', $html), 1),
        );
        self::assertCount(2, $scripts);
        foreach ($scripts as $script) {
            self::assertStringContainsString("'sha256-" . base64_encode(hash('sha256', $script, true)) . "'", $csp);
        }
        self::assertStringNotContainsString("'unsafe-eval'", $csp);
        self::assertStringContainsString('Eclipse Public License', $html);
        self::assertStringContainsString('572e73323791d05f09b0815ff639af2b67f202ab', $html, 'a standalone page still says where the EPL-2.0 source is');
    }

    public function testRefusesAnAssetThatWouldCloseItsOwnElement(): void
    {
        $root = sys_get_temp_dir() . '/agent-loop-html-' . bin2hex(random_bytes(4));
        mkdir($root);
        file_put_contents($root . '/' . HtmlPage::STYLESHEET, 'body{} </style><script>alert(1)</script>');
        file_put_contents($root . '/' . HtmlPage::PAGE_SCRIPT, '');
        try {
            $this->expectException(RuntimeException::class);
            HtmlPage::fromPackageResources($root)->render('T', 'en', '');
        } finally {
            unlink($root . '/' . HtmlPage::STYLESHEET);
            unlink($root . '/' . HtmlPage::PAGE_SCRIPT);
            rmdir($root);
        }
    }

    private static function csp(string $html): string
    {
        if (preg_match('#http-equiv="Content-Security-Policy" content="([^"]+)"#', $html, $match) !== 1) {
            self::fail('The page has no Content-Security-Policy.');
        }

        return html_entity_decode($match[1], ENT_QUOTES | ENT_HTML5);
    }
}
