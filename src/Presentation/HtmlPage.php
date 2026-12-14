<?php

declare(strict_types=1);

namespace voku\AgentLoop\Presentation;

use RuntimeException;
use voku\AgentLoop\PackageResources;
use voku\AgentLoop\Presentation\Mermaid\MermaidRendererBundle;

/**
 * A self-contained, offline HTML document: one file, no network, no server.
 *
 * Callers pass already-escaped body markup (use escape()). The page carries a
 * Content-Security-Policy that blocks every network request and any script
 * not inlined by this class. When diagrams are drawn, the vendored renderer
 * and its third-party notices travel inside the page, so a page shared on its
 * own still names the licenses and where the EPL-2.0 source is available.
 */
final readonly class HtmlPage
{
    public const string STYLESHEET = 'presentation.css';
    public const string PAGE_SCRIPT = 'presentation.js';

    private function __construct(private string $css, private string $pageScript)
    {
    }

    public static function fromPackageResources(?string $root = null): self
    {
        $root ??= PackageResources::visualRoot();
        $css = @file_get_contents($root . '/' . self::STYLESHEET);
        $script = @file_get_contents($root . '/' . self::PAGE_SCRIPT);
        if (!is_string($css) || !is_string($script)) {
            throw new RuntimeException('Presentation assets are missing from the installed agent-loop package.');
        }

        return new self($css, $script);
    }

    public static function escape(string $text): string
    {
        return htmlspecialchars(TerminalText::sanitize($text), ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
    }

    /**
     * @param string $bodyHtml escaped markup for the page body
     * @param MermaidRendererBundle|null $renderer inline the diagram renderer (only when the page has drawable diagrams)
     */
    public function render(string $title, string $language, string $bodyHtml, ?MermaidRendererBundle $renderer = null): string
    {
        $css = self::inlineSafe($this->css, 'style');
        $scripts = [];
        if ($renderer !== null) {
            $scripts[] = self::inlineSafe($renderer->javascript, 'script');
            $scripts[] = self::inlineSafe($this->pageScript, 'script');
        }

        $scriptHashes = array_map(static fn (string $script): string => "'sha256-" . base64_encode(hash('sha256', $script, true)) . "'", $scripts);
        // Drawn SVG carries its own <style> and style attributes, which cannot be hashed in advance;
        // nothing on the page may fetch anything, so inline styles cannot exfiltrate data.
        $styleSource = $renderer === null ? "'sha256-" . base64_encode(hash('sha256', $css, true)) . "'" : "'unsafe-inline'";
        $csp = "default-src 'none'; base-uri 'none'; form-action 'none'; img-src data:; font-src 'none'; connect-src 'none'; "
            . 'style-src ' . $styleSource . '; script-src ' . ($scriptHashes === [] ? "'none'" : implode(' ', $scriptHashes));

        $language = preg_match('/\A[A-Za-z]{2,3}(-[A-Za-z0-9]{2,8})*\z/', $language) === 1 ? $language : 'en';
        $html = "<!DOCTYPE html>\n"
            . '<html lang="' . self::escape($language) . '">' . "\n<head>\n"
            . "  <meta charset=\"utf-8\">\n"
            . '  <meta http-equiv="Content-Security-Policy" content="' . self::escape($csp) . '">' . "\n"
            . "  <meta name=\"referrer\" content=\"no-referrer\">\n"
            . "  <meta name=\"viewport\" content=\"width=device-width, initial-scale=1\">\n"
            . "  <meta name=\"color-scheme\" content=\"light dark\">\n"
            . '  <title>' . self::escape($title) . "</title>\n"
            . '  <style>' . $css . "</style>\n"
            . "</head>\n<body>\n" . $bodyHtml . "\n";
        if ($renderer !== null) {
            $catalog = MessageCatalog::forLanguage($language);
            $html .= '<footer class="page-foot"><details><summary>'
                . self::escape($catalog->text('Third-party licenses of the embedded diagram renderer')) . '</summary><pre>'
                . self::escape($renderer->notices) . "</pre></details></footer>\n";
        }
        foreach ($scripts as $script) {
            $html .= '<script>' . $script . "</script>\n";
        }

        return $html . "</body>\n</html>\n";
    }

    /** Refuse content that would close its own element; the shipped assets never contain it. */
    private static function inlineSafe(string $content, string $element): string
    {
        if (stripos($content, '</' . $element) !== false) {
            throw new RuntimeException('Refusing to inline a ' . $element . ' asset that contains a closing ' . $element . ' tag.');
        }

        return $content;
    }
}
