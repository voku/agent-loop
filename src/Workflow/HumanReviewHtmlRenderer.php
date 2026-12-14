<?php

declare(strict_types=1);

namespace voku\AgentLoop\Workflow;

use RuntimeException;
use voku\AgentLoop\PackageResources;
use voku\AgentLoop\Presentation\MessageCatalog;

final readonly class HumanReviewHtmlRenderer
{
    /** The expression review.js rewrites the visible-findings counter with; a translated page swaps in its own words. */
    public const string JAVASCRIPT_COUNTER = '`${visible} finding${visible === 1 ? \'\' : \'s\'} visible`';

    private MessageCatalog $catalog;

    /** @param MessageCatalog|null $catalog the page's language; null for English */
    public function __construct(
        private string $css,
        private string $javascript,
        ?MessageCatalog $catalog = null,
    ) {
        $this->catalog = $catalog ?? MessageCatalog::forLanguage(MessageCatalog::SOURCE_LANGUAGE);
    }

    public static function fromPackageResources(?MessageCatalog $catalog = null): self
    {
        $root = PackageResources::reviewRoot();
        $css = file_get_contents($root . '/review.css');
        $javascript = file_get_contents($root . '/review.js');
        if (!is_string($css) || !is_string($javascript)) {
            throw new RuntimeException('Human review assets are missing from the installed agent-loop package.');
        }

        return new self($css, $javascript, $catalog);
    }

    /**
     * @param array<string, mixed> $report
     * @param list<array{id:string,severity:string,message:string,evidence:list<string>}> $findings
     */
    public function render(array $report, array $findings, HumanReviewDiff $diff): string
    {
        $css = str_ireplace('</style', '<\\/style', $this->css);
        $javascript = str_ireplace('</script', '<\\/script', $this->translatedJavascript());
        $styleHash = base64_encode(hash('sha256', $css, true));
        $scriptHash = base64_encode(hash('sha256', $javascript, true));
        $csp = "default-src 'none'; base-uri 'none'; form-action 'none'; img-src data:; "
            . "style-src 'sha256-{$styleHash}'; script-src 'sha256-{$scriptHash}'";

        $taskIdValue = $report['task_id'] ?? null;
        $taskId = is_string($taskIdValue) ? $taskIdValue : 'unknown';
        $runIdValue = $report['run_id'] ?? null;
        $runId = is_string($runIdValue) ? $runIdValue : 'missing';

        $contractValue = $report['contract'] ?? null;
        $contract = is_array($contractValue) ? $contractValue : [];
        $reviewValue = $report['review'] ?? null;
        $review = is_array($reviewValue) ? $reviewValue : [];
        $scopeValue = $report['scope'] ?? null;
        $scope = is_array($scopeValue) ? $scopeValue : [];
        $learningValue = $report['learning'] ?? null;
        $learning = is_array($learningValue) ? $learningValue : [];
        $acceptedRiskValue = $report['accepted_risk'] ?? null;
        $acceptedRisk = is_array($acceptedRiskValue) ? $acceptedRiskValue : [];

        /** @var list<array{command:string,status:string,source:string,executed_at:?string,reused:bool}> $validation */
        $validation = [];
        $validationValue = $report['validation'] ?? null;
        if (is_array($validationValue)) {
            foreach ($validationValue as $item) {
                if (!is_array($item)) {
                    continue;
                }
                $commandValue = $item['command'] ?? null;
                $statusValue = $item['status'] ?? null;
                $sourceValue = $item['source'] ?? null;
                $executedValue = $item['executed_at'] ?? null;
                $validation[] = [
                    'command' => is_string($commandValue) ? $commandValue : 'unknown command',
                    'status' => is_string($statusValue) ? $statusValue : 'missing',
                    'source' => is_string($sourceValue) ? $sourceValue : 'unknown',
                    'executed_at' => is_string($executedValue) ? $executedValue : null,
                    'reused' => ($item['reused'] ?? false) === true,
                ];
            }
        }

        $reviewStatusValue = $review['status'] ?? null;
        $reviewStatus = ($review['invalid'] ?? false) === true
            ? 'invalid'
            : (($review['exists'] ?? false) === true && is_string($reviewStatusValue) ? $reviewStatusValue : 'missing');
        $reportStatusValue = $review['report_status'] ?? null;
        $reportStatus = is_string($reportStatusValue) ? $reportStatusValue : 'missing';
        $contractStatusValue = $contract['status'] ?? null;
        $contractStatus = is_string($contractStatusValue) ? $contractStatusValue : 'missing';
        $revisionValue = $contract['revision'] ?? null;
        $revision = is_int($revisionValue) ? sprintf('%d', $revisionValue) : 'missing';
        $implementationSnapshotValue = $review['implementation_snapshot'] ?? null;
        $implementationSnapshot = is_string($implementationSnapshotValue) ? $implementationSnapshotValue : 'missing';
        $reviewShaValue = $review['sha256'] ?? null;
        $reviewSha = is_string($reviewShaValue) ? $reviewShaValue : 'missing';
        $acknowledgedByValue = $review['acknowledged_by'] ?? null;
        $acknowledgedBy = is_string($acknowledgedByValue) ? $acknowledgedByValue : $this->t('nobody');
        $goalValue = $contract['goal'] ?? null;
        $goal = is_string($goalValue) ? $goalValue : $this->t('No durable goal is available.');

        $changedFilesValue = $scope['changed_files'] ?? $diff->changedFiles;
        /** @var list<string> $changedFiles */
        $changedFiles = is_array($changedFilesValue)
            ? array_values(array_filter($changedFilesValue, 'is_string'))
            : $diff->changedFiles;
        $outsideScopeValue = $scope['outside_approved_scope'] ?? null;
        /** @var list<string> $outsideScope */
        $outsideScope = is_array($outsideScopeValue)
            ? array_values(array_filter($outsideScopeValue, 'is_string'))
            : [];

        $acceptanceValue = $contract['acceptance_criteria'] ?? null;
        /** @var list<string> $acceptanceCriteria */
        $acceptanceCriteria = is_array($acceptanceValue)
            ? array_values(array_filter($acceptanceValue, 'is_string'))
            : [];
        $anchorsValue = $contract['behavior_anchors'] ?? null;
        /** @var list<string> $behaviorAnchors */
        $behaviorAnchors = is_array($anchorsValue)
            ? array_values(array_filter($anchorsValue, 'is_string'))
            : [];
        $contractScopeValue = $contract['scope'] ?? null;
        /** @var list<string> $contractScope */
        $contractScope = is_array($contractScopeValue)
            ? array_values(array_filter($contractScopeValue, 'is_string'))
            : [];
        $nonGoalsValue = $contract['non_goals'] ?? null;
        /** @var list<string> $nonGoals */
        $nonGoals = is_array($nonGoalsValue)
            ? array_values(array_filter($nonGoalsValue, 'is_string'))
            : [];

        $findingHtml = $this->findings($findings);
        $validationHtml = $this->validations($validation);
        $fileHtml = $this->changedFiles($changedFiles, $outsideScope, $diff->untrackedFiles);
        $contractHtml = $this->contract($acceptanceCriteria, $behaviorAnchors, $contractScope, $nonGoals);
        $uncertaintyHtml = $this->uncertainty($reviewStatus, $diff);
        $diffHtml = $diff->available
            ? $this->patchHtml($diff)
            : '<div class="section-body"><p class="callout">' . self::escape($this->unavailableReason($diff) ?? $this->t('Git diff unavailable.')) . '</p></div>';

        $findingCount = count($findings);
        $changedCount = count($changedFiles);
        $failCount = count(array_filter($findings, static fn (array $finding): bool => $finding['severity'] === 'FAIL'));
        $warnCount = count(array_filter($findings, static fn (array $finding): bool => $finding['severity'] === 'WARN'));
        $validationPassed = count(array_filter($validation, static fn (array $item): bool => $item['status'] === 'passed'));
        $validationTotal = count($validation);

        $learningStatusValue = $learning['status'] ?? null;
        $learningStatus = is_string($learningStatusValue) ? $learningStatusValue : 'unavailable';
        $learningDecisionValue = $learning['decision'] ?? null;
        $learningDecision = is_string($learningDecisionValue) ? $learningDecisionValue : 'missing';
        $riskPathValue = $acceptedRisk['path'] ?? null;
        $riskPath = is_string($riskPathValue) ? $riskPathValue : 'unknown';
        $riskText = ($acceptedRisk['recorded'] ?? false) === true ? sprintf($this->t('recorded at %s'), $riskPath) : $this->t('none recorded', 'accepted risk');

        $html = '<!doctype html>' . "\n"
            . '<html lang="' . self::escape($this->catalog->language) . '">' . "\n"
            . '<head>' . "\n"
            . '  <meta charset="utf-8">' . "\n"
            . '  <meta name="viewport" content="width=device-width, initial-scale=1">' . "\n"
            . '  <meta http-equiv="Content-Security-Policy" content="' . self::escape($csp) . '">' . "\n"
            . '  <title>' . self::escape(sprintf($this->t('Human review: %s'), $taskId)) . '</title>' . "\n"
            . '  <style>' . $css . '</style>' . "\n"
            . '</head>' . "\n"
            . '<body>' . "\n"
            . '<main>' . "\n"
            . '<header>'
            . '<div class="badges">'
            . self::badge(sprintf($this->t('review %s'), $reviewStatus), $reviewStatus)
            . self::badge(sprintf($this->t('report %s'), $reportStatus), $reportStatus)
            . self::badge(sprintf($this->t('contract %s'), $contractStatus), $contractStatus)
            . '</div>'
            . '<h1>' . self::escape($taskId) . '</h1>'
            . '<p class="subtitle">' . self::escape($this->t('Human review workbench. This HTML is a disposable projection, not approval authority.')) . '</p>'
            . '<div class="metrics">'
            . self::metric($this->t('Contract revision'), $revision)
            . self::metric($this->t('Run'), $runId)
            . self::metric($this->t('Implementation snapshot'), $implementationSnapshot)
            . self::metric($this->t('Review SHA-256'), $reviewSha)
            . '</div>'
            . '</header>'
            . '<div class="callout"><strong>' . self::escape($this->t('Authority boundary:')) . '</strong> '
            . self::escape($this->t('approval remains bound to the exact Contract revision, implementation snapshot and persisted review SHA. Git diff, browser filters and viewed sections are orientation only.')) . '</div>'
            . self::section($this->t('Intent and Contract')) . '</div><div class="section-body">'
            . '<p><strong>' . self::escape($this->t('Goal:')) . '</strong> ' . self::escape($goal) . '</p>'
            . $contractHtml
            . '</div></section>'
            . self::section($this->t('Review hotspots')) . '<span class="meta">'
            . self::escape(sprintf($this->t('%d fail · %d warn'), $failCount, $warnCount)) . '</span></div><div class="section-body">'
            . '<div class="toolbar">'
            . '<button type="button" data-severity-filter="all" aria-pressed="true">' . self::escape($this->t('All')) . '</button>'
            . '<button type="button" data-severity-filter="fail" aria-pressed="false">' . self::escape($this->t('Fail')) . '</button>'
            . '<button type="button" data-severity-filter="warn" aria-pressed="false">' . self::escape($this->t('Warn')) . '</button>'
            . '<button type="button" data-severity-filter="info" aria-pressed="false">' . self::escape($this->t('Info')) . '</button>'
            . '<input type="search" data-review-search aria-label="' . self::escape($this->t('Search review evidence'))
            . '" placeholder="' . self::escape($this->t('Search findings and changed files')) . '">'
            . '<span class="meta" data-result-count>' . self::escape($this->findingCounter($findingCount)) . '</span>'
            . '</div>'
            . $findingHtml
            . '</div></section>'
            . self::section($this->t('Validation evidence')) . '<span class="meta">'
            . self::escape(sprintf($this->t('%d/%d passed'), $validationPassed, $validationTotal)) . '</span></div><div class="section-body">'
            . $validationHtml
            . '</div></section>'
            . self::section($this->t('Change overview')) . '<span class="meta">'
            . self::escape(sprintf($this->t('%d changed file(s)'), $changedCount)) . '</span></div><div class="section-body">'
            . $fileHtml
            . '</div></section>'
            . self::section($this->t('Blind spots and uncertainty')) . '</div><div class="section-body">'
            . $uncertaintyHtml
            . '</div></section>'
            . self::section($this->t('Full scoped diff')) . '<span class="meta">'
            . self::escape(sprintf($this->t('base %s'), $diff->baseCommit ?? $this->t('unavailable'))) . '</span></div>'
            . $diffHtml
            . '</section>'
            . self::section($this->t('Close-out context')) . '</div><div class="section-body grid">'
            . '<div class="panel"><h3>' . self::escape($this->t('Acknowledgement')) . '</h3><p>' . self::escape($acknowledgedBy) . '</p></div>'
            . '<div class="panel"><h3>' . self::escape($this->t('Learning')) . '</h3><p>' . self::escape($learningStatus . ' / ' . $learningDecision) . '</p></div>'
            . '<div class="panel"><h3>' . self::escape($this->t('Accepted risk')) . '</h3><p>' . self::escape($riskText) . '</p></div>'
            . '</div></section>'
            . '<div class="toolbar">'
            . '<button type="button" data-details-action="open">' . self::escape($this->t('Expand all details')) . '</button>'
            . '<button type="button" data-details-action="close">' . self::escape($this->t('Collapse all details')) . '</button>'
            . '</div>'
            . '<footer>' . self::escape($this->t('Generated deterministically from current agent-loop audit evidence plus a non-authoritative scoped Git orientation.')) . '</footer>'
            . '</main>' . "\n"
            . '<script>' . $javascript . '</script>' . "\n"
            . '</body>' . "\n"
            . '</html>' . "\n";

        return $html;
    }

    /** @param list<array{id:string,severity:string,message:string,evidence:list<string>}> $findings */
    private function findings(array $findings): string
    {
        if ($findings === []) {
            return '<p class="empty">' . self::escape($this->t('No typed blind-spot findings are available for this report.')) . '</p>';
        }

        $html = '';
        foreach ($findings as $finding) {
            $severity = self::statusClass($finding['severity']);
            $evidence = $finding['evidence'] === []
                ? '<p class="empty">' . self::escape($this->t('No evidence strings recorded.')) . '</p>'
                : '<ul>' . implode('', array_map(
                    static fn (string $item): string => '<li><code>' . self::escape($item) . '</code></li>',
                    $finding['evidence'],
                )) . '</ul>';
            $html .= '<article class="finding" data-finding data-searchable data-severity="' . self::escape($severity) . '">'
                . '<div class="badges">' . self::badge($finding['severity'], $severity) . '</div>'
                . '<h3>' . self::escape($finding['id']) . '</h3>'
                . '<p>' . self::escape($finding['message']) . '</p>'
                . '<details><summary>' . self::escape($this->t('Evidence')) . '</summary><div class="details-body evidence">' . $evidence . '</div></details>'
                . '</article>';
        }

        return $html;
    }

    /** @param list<array{command:string,status:string,source:string,executed_at:?string,reused:bool}> $validation */
    private function validations(array $validation): string
    {
        if ($validation === []) {
            return '<p class="empty">' . self::escape($this->t('No Contract validation commands are recorded.')) . '</p>';
        }

        $html = '';
        foreach ($validation as $item) {
            $suffix = match (true) {
                $item['executed_at'] === null => $item['source'],
                $item['reused'] => $item['source'] . ' · ' . sprintf($this->t('reused, not executed · recorded %s'), $item['executed_at']),
                default => $item['source'] . ' · ' . $item['executed_at'],
            };
            $html .= '<div class="validation-row" data-searchable>'
                . '<span class="status ' . self::escape(self::statusClass($item['status'])) . '">' . self::escape($item['status']) . '</span>'
                . '<div><code>' . self::escape($item['command']) . '</code><div class="meta">' . self::escape($suffix) . '</div></div>'
                . '</div>';
        }

        return $html;
    }

    /**
     * @param list<string> $changedFiles
     * @param list<string> $outsideScope
     * @param list<string> $untracked
     */
    private function changedFiles(array $changedFiles, array $outsideScope, array $untracked): string
    {
        if ($changedFiles === []) {
            return '<p class="empty">' . self::escape($this->t('No changed files were observed for the scoped Git orientation.')) . '</p>';
        }

        $outside = array_fill_keys($outsideScope, true);
        $new = array_fill_keys($untracked, true);
        $html = '';
        foreach ($changedFiles as $file) {
            $labels = [$this->category($file)];
            if (isset($new[$file])) {
                $labels[] = $this->t('untracked/new');
            }
            if (isset($outside[$file])) {
                $labels[] = $this->t('outside Contract scope');
            }
            $html .= '<div class="file-row" data-searchable>'
                . '<span class="meta">' . self::escape(implode(' · ', $labels)) . '</span>'
                . '<code>' . self::escape($file) . '</code>'
                . '</div>';
        }

        return $html;
    }

    /**
     * @param list<string> $acceptanceCriteria
     * @param list<string> $behaviorAnchors
     * @param list<string> $scope
     * @param list<string> $nonGoals
     */
    private function contract(array $acceptanceCriteria, array $behaviorAnchors, array $scope, array $nonGoals): string
    {
        $groups = [
            [$this->t('Acceptance criteria'), $acceptanceCriteria],
            [$this->t('Behavior anchors'), $behaviorAnchors],
            [$this->t('Approved scope'), $scope],
            [$this->t('Non-goals'), $nonGoals],
        ];

        $html = '<div class="grid">';
        foreach ($groups as [$label, $items]) {
            $html .= '<div class="panel"><h3>' . self::escape($label) . '</h3>';
            if ($items === []) {
                $html .= '<p class="empty">' . self::escape($this->t('None recorded.')) . '</p>';
            } else {
                $html .= '<ul>' . implode('', array_map(
                    static fn (string $item): string => '<li>' . self::escape($item) . '</li>',
                    $items,
                )) . '</ul>';
            }
            $html .= '</div>';
        }

        return $html . '</div>';
    }

    private function uncertainty(string $reviewStatus, HumanReviewDiff $diff): string
    {
        $items = [];
        if (in_array($reviewStatus, ['missing', 'invalid', 'stale', 'unacknowledged'], true)) {
            $items[] = sprintf($this->t('Review lifecycle status is %s; do not treat the page as approval evidence.'), $reviewStatus);
        }
        if (!$diff->available) {
            $items[] = $this->unavailableReason($diff) ?? $this->t('Git diff is unavailable.');
        }
        if ($diff->untrackedFiles !== []) {
            $items[] = $this->t('Untracked files are rendered from current file content because they have no base-commit blob.');
        }
        $items[] = $this->t('Absence of a finding means "not reported by current review evidence", not proof that a behavior is safe.');

        return '<ul>' . implode('', array_map(
            static fn (string $item): string => '<li>' . self::escape($item) . '</li>',
            $items,
        )) . '</ul>';
    }

    private static function badge(string $label, string $status): string
    {
        return '<span class="badge ' . self::escape(self::statusClass($status)) . '">' . self::escape($label) . '</span>';
    }

    private static function metric(string $label, string $value): string
    {
        return '<div class="metric"><strong>' . self::escape($label) . '</strong><code>' . self::escape($value) . '</code></div>';
    }

    private function category(string $file): string
    {
        $lower = strtolower($file);
        if (str_starts_with($lower, 'tests/') || str_starts_with($lower, 'test/')) {
            return $this->t('tests');
        }
        if (str_starts_with($lower, 'docs/') || preg_match('/(^|\/)(readme|changelog|upgrading)(\.|$)/i', $file) === 1) {
            return $this->t('docs');
        }
        if (preg_match('/(^|\/)(composer\.(json|lock)|[^\/]+\.(json|ya?ml|xml|neon|ini|toml))$/i', $file) === 1) {
            return $this->t('config');
        }

        return $this->t('source');
    }

    /** English keeps its historical counter until review.js first filters; a translated page counts singular and plural. */
    private function findingCounter(int $count): string
    {
        if ($this->catalog->language === MessageCatalog::SOURCE_LANGUAGE) {
            return $count . ' findings visible';
        }

        return $count === 1 ? sprintf($this->t('%d finding visible'), $count) : sprintf($this->t('%d findings visible'), $count);
    }

    /** review.js stays language-neutral: a translated page replaces its counter expression with the catalog's words. */
    private function translatedJavascript(): string
    {
        if ($this->catalog->language === MessageCatalog::SOURCE_LANGUAGE) {
            return $this->javascript;
        }
        $flags = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR;

        return str_replace(
            self::JAVASCRIPT_COUNTER,
            '(visible === 1 ? ' . json_encode($this->t('%d finding visible'), $flags) . ' : ' . json_encode($this->t('%d findings visible'), $flags)
                . ").replace('%d', String(visible))",
            $this->javascript,
        );
    }

    private function t(string $english, ?string $context = null): string
    {
        return $this->catalog->text($english, $context);
    }

    /** Opens a section and its head after the heading; the caller closes the head. */
    private static function section(string $heading): string
    {
        return '<section><div class="section-head"><h2>' . self::escape($heading) . '</h2>';
    }

    private static function statusClass(string $status): string
    {
        $normalized = strtolower(trim($status));

        return preg_match('/^[a-z][a-z0-9_-]*$/', $normalized) === 1 ? $normalized : 'unknown';
    }

    /** The collector's English reason, translated where the catalog has it. */
    private function unavailableReason(HumanReviewDiff $diff): ?string
    {
        return $diff->unavailableReason === null ? null : $this->catalog->text($diff->unavailableReason);
    }

    /** HumanReviewDiff::summary() stays English for the CLI; the page translates its text and keeps the counts. */
    private function diffSummary(HumanReviewDiff $diff): string
    {
        $summary = $diff->summary();

        return match (true) {
            $diff->patch === '' => $this->t('No scoped Git diff.'),
            str_starts_with($summary, 'Scoped lines: ') => $this->t('Scoped lines: ') . substr($summary, strlen('Scoped lines: ')),
            default => $this->t('Patch contains no added or removed text lines.'),
        };
    }

    private function patchHtml(HumanReviewDiff $diff): string
    {
        $html = '<div class="section-body"><strong>' . self::escape($this->diffSummary($diff)) . '</strong></div>';
        if ($diff->patch === '') {
            return $html;
        }

        $html .= '<pre class="diff" data-searchable>';
        foreach ($diff->lines() as [$line, $kind]) {
            $escaped = self::escape($line);
            $html .= match ($kind) {
                'add' => '<ins>' . $escaped . '</ins>',
                'remove' => '<del>' . $escaped . '</del>',
                default => $escaped,
            };
        }

        return $html . '</pre>';
    }

    private static function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
