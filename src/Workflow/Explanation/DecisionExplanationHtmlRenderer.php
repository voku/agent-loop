<?php

declare(strict_types=1);

namespace voku\AgentLoop\Workflow\Explanation;

use voku\AgentLoop\Cli\PrintedCommands;
use voku\AgentLoop\Presentation\HtmlPage;
use voku\AgentLoop\Presentation\MessageCatalog;
use voku\AgentLoop\Workflow\WorkflowHumanDecisionTextRenderer;
use voku\AgentLoop\Presentation\Mermaid\MermaidDiagram;
use voku\AgentLoop\Presentation\Mermaid\MermaidRendererBundle;

/**
 * Self-contained HTML view of one decision explanation.
 *
 * Order is fixed: binding status first, then the authoritative decision as the
 * projector reports it, then the agent's explanation. A stale explanation is
 * collapsed behind its warning; a preference is shown only when the
 * explanation matches the pending decision. Every diagram has a text version
 * that is visible without JavaScript.
 */
final readonly class DecisionExplanationHtmlRenderer
{
    public function __construct(private HtmlPage $page, private ?string $resourceRoot = null)
    {
    }

    public static function fromPackageResources(): self
    {
        return new self(HtmlPage::fromPackageResources());
    }

    public function render(string $taskId, DecisionExplanation $explanation, DecisionBinding $binding, ?string $generatedAt, bool $snapshot = false): string
    {
        $w = ExplanationWording::for($explanation);
        $renderer = $this->renderer($explanation);

        // The page heading is fixed wording: agent text appears only inside the labelled explanation section.
        $body = '<header class="page-head"><p class="eyebrow">agent-loop</p>'
            . '<h1>' . self::e($w->text('eyebrow') . ' · ' . $taskId) . "</h1></header>\n"
            . $this->banner($w, $binding, $taskId)
            . $this->authority($w, $binding);

        $explanationHtml = $this->explanation($w, $explanation, $binding, $renderer !== null);
        if ($binding->status === DecisionBinding::STALE) {
            $explanationHtml = '<details class="stale-explanation"><summary>' . self::e($w->text('explanation.stale')) . '</summary>' . $explanationHtml . '</details>';
        }
        $body .= '<section class="section section--explanation" aria-labelledby="explanation-label"><p class="section-label" id="explanation-label">'
            . self::e($w->text($snapshot ? 'snapshot.label' : 'explanation.label')) . '</p>' . $explanationHtml . "</section>\n";
        if (!$binding->isCurrent()) {
            $body .= $this->banner($w, $binding, $taskId);
        }

        $subject = $binding->pendingSubjectDigest();
        $body .= '<footer class="page-foot"><p>' . self::e($w->text('foot')) . '</p><p>'
            . ($generatedAt === null ? '' : self::e($w->text('generated')) . ': <code>' . self::e($generatedAt) . '</code> · ')
            . self::e($w->text('explanation.digest')) . ': <code>' . self::e($explanation->digest()) . '</code>'
            . ($subject === null ? '' : ' · ' . self::e($w->text('subject.digest')) . ': <code>' . self::e($subject) . '</code>')
            . "</p></footer>\n";

        $pageTitle = ($binding->isCurrent() ? '' : $w->text($binding->status . '.tab') . ' · ') . $w->text('eyebrow') . ' · ' . $taskId;

        return $this->page->render($pageTitle, $explanation->language, $body, $renderer);
    }

    /** The renderer is inlined only when a diagram can be drawn and its bytes match the manifest. */
    private function renderer(DecisionExplanation $explanation): ?MermaidRendererBundle
    {
        $drawable = array_filter($explanation->diagrams, static fn (MermaidDiagram $diagram): bool => $diagram->isValid());
        if ($drawable === []) {
            return null;
        }
        // Without a verified renderer every diagram keeps its text version and says why it is not drawn.
        return MermaidRendererBundle::verified($this->resourceRoot);
    }

    private function banner(ExplanationWording $w, DecisionBinding $binding, string $taskId): string
    {
        return '<div class="banner banner--' . self::e($binding->status) . '" role="' . ($binding->isCurrent() ? 'status' : 'alert') . '">'
            . '<strong>' . self::e($w->text($binding->status . '.title')) . '</strong>'
            . '<p>' . self::e($w->text('cause.' . $binding->cause) . ' ' . $w->text($binding->status . '.body')) . '</p>'
            . '<p>' . self::e($w->text('recheck')) . ' <code>' . self::e(PrintedCommands::inFile('agent-loop enter ' . $taskId)) . "</code></p></div>\n";
    }

    private function authority(ExplanationWording $w, DecisionBinding $binding): string
    {
        $html = '<section class="section section--authority" aria-labelledby="authority-label"><p class="section-label" id="authority-label">' . self::e($w->text('authority.label')) . '</p>';
        $pending = $binding->pendingView();
        if ($pending === null) {
            return $html . '<p>' . self::e($w->text('authority.none')) . "</p></section>\n";
        }
        $card = $binding->cardView();
        if ($card === null) {
            return $html . '<p>' . self::e($w->text('authority.action')) . ': <code>' . self::e($pending->text('action')) . "</code></p></section>\n";
        }
        $html .= '<h2>' . self::e($card->text('title')) . '</h2>';
        $goal = $card->optional('goal');
        if ($goal !== null) {
            $html .= '<p><strong>' . self::e($goal) . '</strong></p>';
        }
        $scope = $card->strings('may_change');
        if ($scope !== []) {
            $html .= '<details><summary>Scope (' . count($scope) . ')</summary><ul>';
            foreach ($scope as $entry) {
                $html .= '<li><code>' . self::e($entry) . '</code></li>';
            }
            $html .= '</ul></details>';
        }
        $authorizes = $card->optional('authorizes');
        if ($authorizes !== null) {
            $html .= '<p>' . self::e($authorizes) . '</p>';
        }
        $subject = $binding->pending['card']['subject'] ?? null;
        if (is_array($subject)) {
            $catalog = MessageCatalog::forLanguage($card->text('language'));
            $coverage = [...WorkflowHumanDecisionTextRenderer::remoteAcceptanceLines($subject, $catalog), ...WorkflowHumanDecisionTextRenderer::externalCiLines($subject, $catalog)];
            if ($coverage !== []) {
                $html .= '<pre>' . self::e(implode("\n", $coverage)) . '</pre>';
            }
        }
        $choices = $card->items('choices');
        if ($choices !== []) {
            $html .= '<h3>' . self::e($w->text('authority.choices')) . '</h3><div class="choices">';
            foreach ($choices as $choice) {
                $command = $choice->optional('command');
                $html .= '<div class="choice"><h3>' . self::e($choice->text('label')) . '</h3><p>' . self::e($choice->text('effect')) . '</p>'
                    . ($command === null ? '' : '<pre><code>' . self::e(PrintedCommands::inFile($command)) . '</code></pre>') . '</div>';
            }
            $html .= '</div>';
        }

        return $html . "</section>\n";
    }

    private function explanation(ExplanationWording $w, DecisionExplanation $explanation, DecisionBinding $binding, bool $drawable): string
    {
        $html = '<h2 class="explanation-title">' . self::e($explanation->title) . '</h2>'
            . ($explanation->summary === null ? '' : '<p>' . self::paragraphs($explanation->summary) . '</p>');
        foreach ($explanation->views() as $index => $block) {
            $html .= '<div class="block">' . match ($block->kind()) {
                'text' => $block->optional('title') === null
                    ? '<p>' . self::paragraphs($block->text('body')) . '</p>'
                    : '<details open><summary>' . self::e($block->text('title')) . '</summary><p>' . self::paragraphs($block->text('body')) . '</p></details>',
                'facts' => $this->facts($w, $block),
                'assumptions', 'unknowns' => $this->statements($w, $block),
                'diagram' => $this->diagram($w, $block, $explanation->diagrams[$index] ?? null, $index, $drawable),
                'alternatives' => $this->alternatives($w, $block),
                'table' => $this->table($block),
                'preference' => $binding->isCurrent()
                    ? '<div class="preference"><p class="section-label">' . self::e($w->text('preference.label')) . '</p><p><strong>'
                        . self::e($explanation->alternativeLabel($block->text('alternative'))) . '</strong></p><p>'
                        . self::paragraphs($block->text('reason')) . '</p>' . $this->evidence($w, $block) . '</div>'
                    : '<p class="withheld">' . self::e($w->text('preference.withheld')) . '</p>',
                default => '',
            } . "</div>\n";
        }

        return $html;
    }

    private function facts(ExplanationWording $w, ExplanationBlock $block): string
    {
        $html = self::heading($block->optional('title') ?? $w->heading('facts')) . '<ul class="facts-list">';
        foreach ($block->items() as $item) {
            $basis = $item->text('basis');
            $html .= '<li><span class="basis basis--' . self::e($basis) . '">' . self::e($basis) . '</span>'
                . self::e($item->text('statement')) . $this->evidence($w, $item) . '</li>';
        }

        return $html . '</ul>';
    }

    private function statements(ExplanationWording $w, ExplanationBlock $block): string
    {
        $kind = $block->kind();
        $basis = $kind === 'unknowns' ? 'unknown' : 'assumption';
        $html = self::heading($block->optional('title') ?? $w->heading($kind)) . '<ul class="facts-list">';
        foreach ($block->items() as $item) {
            $tag = $item->flag('blocking') ? $w->text('blocking') : $w->heading($kind);
            $html .= '<li><span class="basis basis--' . $basis . '">' . self::e($tag) . '</span>' . self::e($item->text('statement'))
                . $this->evidence($w, $item) . '</li>';
        }

        return $html . '</ul>';
    }

    private function diagram(ExplanationWording $w, ExplanationBlock $block, ?MermaidDiagram $diagram, int $index, bool $drawable): string
    {
        if ($diagram === null) {
            return '';
        }
        $html = self::heading($block->optional('title'));
        $caption = $block->optional('caption');
        $captionHtml = $caption === null ? '' : '<figcaption>' . self::e($caption) . '</figcaption>';
        if (!$diagram->isValid()) {
            $html .= '<div class="diagram-rejected"><p>' . self::e($w->text('diagram.rejected')) . '</p><ul class="outline">';
            foreach ($diagram->errorMessages() as $message) {
                $html .= '<li>' . self::e($message) . '</li>';
            }

            return $html . '</ul></div><details open><summary>' . self::e($w->text('diagram.source')) . '</summary><pre>' . self::e($diagram->source) . '</pre></details>'
                . $captionHtml . $this->evidence($w, $block);
        }

        $sourceId = 'diagram-source-' . $index;
        $html .= '<figure' . ($drawable ? ' data-diagram="' . $sourceId . '"' : '') . '>'
            . '<div class="diagram" data-failed="' . self::e($w->text('diagram.failed')) . '"><p class="diagram-status">'
            . self::e($w->text($drawable ? 'diagram.nojs' : 'diagram.unavailable')) . '</p></div>'
            . $captionHtml . '</figure>'
            . '<details class="diagram-outline" open><summary>' . self::e($w->text('diagram.text')) . '</summary><ul class="outline">';
        foreach ($diagram->outline as $line) {
            $html .= '<li>' . self::e($line) . '</li>';
        }

        return $html . '</ul></details><details><summary>' . self::e($w->text('diagram.source')) . '</summary><pre id="' . $sourceId . '">' . self::e($diagram->source) . '</pre></details>'
            . $this->evidence($w, $block);
    }

    private function alternatives(ExplanationWording $w, ExplanationBlock $block): string
    {
        $html = self::heading($block->optional('title') ?? $w->heading('alternatives')) . '<div class="alternatives">';
        foreach ($block->items() as $item) {
            $html .= '<div class="alternative"><span class="alt-id">' . self::e($item->text('id')) . '</span><h3>' . self::e($item->text('label')) . '</h3><p>'
                . self::paragraphs($item->text('summary')) . '</p>';
            $consequences = $item->strings('consequences');
            if ($consequences !== []) {
                $html .= '<p class="evidence">' . self::e($w->text('consequences')) . '</p><ul>';
                foreach ($consequences as $consequence) {
                    $html .= '<li>' . self::e($consequence) . '</li>';
                }
                $html .= '</ul>';
            }
            $html .= $this->evidence($w, $item) . '</div>';
        }

        return $html . '</div>';
    }

    private function table(ExplanationBlock $block): string
    {
        $html = self::heading($block->optional('title')) . '<div class="table-wrap"><table><thead><tr>';
        foreach ($block->strings('columns') as $column) {
            $html .= '<th scope="col">' . self::e($column) . '</th>';
        }
        $html .= '</tr></thead><tbody>';
        foreach ($block->rows() as $row) {
            $html .= '<tr>' . implode('', array_map(static fn (string $cell): string => '<td>' . self::e($cell) . '</td>', $row)) . '</tr>';
        }

        return $html . '</tbody></table></div>';
    }

    private function evidence(ExplanationWording $w, ExplanationBlock $block): string
    {
        $evidence = $block->strings('evidence');
        if ($evidence === []) {
            return '';
        }

        return '<div class="evidence">' . self::e($w->text('evidence')) . ': '
            . implode(' ', array_map(static fn (string $item): string => '<code>' . self::e($item) . '</code>', $evidence)) . '</div>';
    }

    private static function heading(?string $title): string
    {
        return $title === null ? '' : '<h2>' . self::e($title) . '</h2>';
    }

    private static function paragraphs(string $text): string
    {
        return implode('<br>', array_map(self::e(...), explode("\n", $text)));
    }

    private static function e(string $text): string
    {
        return HtmlPage::escape($text);
    }
}
