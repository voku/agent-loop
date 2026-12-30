<?php

declare(strict_types=1);

namespace voku\AgentLoop\Init;

use InvalidArgumentException;
use RuntimeException;
use stdClass;
use voku\AgentLoop\ProjectLayout;

/**
 * What the answers of a setup wizard run would make of `.agent-loop/init.json`.
 *
 * Only the changes the wizard proposes for these answers are written, each at the setting it names. This never
 * writes a file; {@see InitLanguageConfigWriter::applyAnswers()} publishes exactly the reviewed result.
 */
final readonly class InitAnswersPlan
{
    public function __construct(private string $rootPath)
    {
    }

    /**
     * @return array{
     *   evidence_sha256: string,
     *   changes: list<array<string, mixed>>,
     *   not_applied: list<array<string, mixed>>,
     *   original: string|null,
     *   updated: string|null
     * }
     */
    public function inspect(string $answersFile): array
    {
        $wizard = new InitWizardCommand($this->rootPath);
        [, $answers] = $wizard->readAnswers($answersFile);
        $result = $wizard->inspect($answers);
        foreach ($result['next_actions'] as $action) {
            // The review answers conflict or are incomplete; without this the run would leave them out silently.
            if ($action['id'] === 'review') {
                throw new RuntimeException('review: ' . $action['prerequisite']);
            }
        }

        $changes = [];
        $notApplied = [];
        foreach ($result['changes'] as $change) {
            if ($change['target'] !== ProjectLayout::CONFIG_RELATIVE) {
                $notApplied[] = $change;
                continue;
            }
            if ($change['apply']['status'] === 'prerequisite_required') {
                throw new RuntimeException($change['id'] . ': ' . $change['apply']['prerequisite']);
            }
            $changes[] = $change;
        }

        $writer = new InitLanguageConfigWriter($this->rootPath);
        $original = $writer->read();
        $updated = $changes === [] ? $original : $this->updated($writer, $original, $changes);

        return [
            // Binds the reviewed result to the exact file it was computed from.
            'evidence_sha256' => hash('sha256', json_encode([$original, $updated], JSON_THROW_ON_ERROR)),
            'changes' => self::disclosed($writer->decode($original), $changes),
            'not_applied' => $notApplied,
            'original' => $original,
            'updated' => $updated,
        ];
    }

    /**
     * The changes as a person reviews them. The wizard leaves out what it cannot use: the values of an invalid review
     * section and skills that are not available. Writing removes them, so the preview has to name them.
     *
     * @param list<array<string, mixed>> $changes
     * @return list<array<string, mixed>>
     */
    private static function disclosed(stdClass $root, array $changes): array
    {
        $shown = [];
        $removed = [];
        $review = ($root->review ?? null) instanceof stdClass ? (array) $root->review : [];
        foreach ($changes as $change) {
            if ($change['id'] === 'agent_skills.optional') {
                $change['before'] = $root->agent_skills ?? null;
            } elseif (($change['apply']['remove'] ?? []) === ['/review']) {
                $removed = $review;
                $change['before'] = $review[substr($change['pointer'], strlen('/review/'))] ?? null;
            }
            $shown[] = array_diff_key($change, ['apply' => true, 'requires_confirmation' => true]);
        }
        foreach ($removed as $key => $value) {
            if (!in_array('/review/' . $key, array_column($shown, 'pointer'), true)) {
                $shown[] = ['id' => 'review.' . $key, 'target' => ProjectLayout::CONFIG_RELATIVE, 'pointer' => '/review/' . $key, 'before' => $value, 'after' => null];
            }
        }

        return $shown;
    }

    /** @param non-empty-list<array<string, mixed>> $changes */
    private function updated(InitLanguageConfigWriter $writer, ?string $original, array $changes): string
    {
        $root = $writer->decode($original);
        $review = false;
        foreach ($changes as $change) {
            if (!$review && ($change['apply']['remove'] ?? []) === ['/review']) {
                // The wizard replaces an invalid section as a whole and drops one without a setting left.
                unset($root->review);
            }
            $review = $review || isset($change['apply']['operation']);
            foreach (self::settings($change) as [$path, $value]) {
                self::put($root, $path, $value);
            }
        }
        $updated = $writer->encode($root, $original);

        $loader = new InitConfigLoader($this->rootPath);
        $path = (new ProjectLayout($this->rootPath))->configPath();
        $warnings = array_diff($loader->load($path, $updated)['warnings'], $loader->load($path, $original ?? '{}')['warnings']);
        if ($warnings !== []) {
            throw new RuntimeException('The answers would make the setup config invalid: ' . implode(' ', $warnings));
        }
        if (InitReviewPolicySettings::planningConflicts($updated) && !InitReviewPolicySettings::planningConflicts($original ?? '{}')) {
            throw new RuntimeException('planning.prose_review_profile manual conflicts with review.required_reviewers; answer both so that they fit.');
        }
        if ($review) {
            InitReviewPolicySettings::workingTreePolicyFromContent($updated);
        }

        return $updated;
    }

    /**
     * The settings one change names, each with its new value; null removes the setting.
     *
     * @param array<string, mixed> $change
     * @return list<array{non-empty-list<string>, mixed}>
     */
    private static function settings(array $change): array
    {
        $path = explode('.', $change['id'] === 'agent_skills.optional' ? 'agent_skills' : $change['id']);
        if ($change['id'] === 'project.advanced') {
            $settings = [];
            foreach ($change['after'] as $key => $value) {
                if (($change['before'][$key] ?? null) === $value) {
                    continue;
                }
                $settings[] = [explode('.', $key), $key === 'agents' && $value === [] ? new stdClass() : $value];
            }

            return $settings;
        }
        if ($change['id'] !== 'contract.validation' && $change['id'] !== 'runtime.container') {
            return [[$path, $change['after']]];
        }

        $settings = [];
        foreach ($change['apply']['fragment'][$path[0]][$path[1]] as $key => $value) {
            $settings[] = [[...$path, $key], $key === 'external_ci' && $value === [] ? new stdClass() : $value];
        }

        return $settings;
    }

    /** @param non-empty-list<string> $path */
    private static function put(stdClass $root, array $path, mixed $value): void
    {
        $last = array_pop($path);
        $node = $root;
        foreach ($path as $key) {
            if ($value === null && !property_exists($node, $key)) {
                return;
            }
            $node->{$key} ??= new stdClass();
            $node = $node->{$key};
            if (!$node instanceof stdClass) {
                throw new InvalidArgumentException($key . ' is not a JSON object; repair .agent-loop/init.json first.');
            }
        }
        if ($value === null) {
            unset($node->{$last});
        } else {
            $node->{$last} = $value;
        }
    }
}
