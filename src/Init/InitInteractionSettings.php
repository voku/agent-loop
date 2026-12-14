<?php

declare(strict_types=1);

namespace voku\AgentLoop\Init;

use stdClass;
use voku\AgentLoop\HumanExplanationPolicy;
use voku\AgentLoop\ProjectLayout;

/**
 * Inspects and proposes `interaction` configuration leaves (`human_explanations` and
 * `decision_presentation`) for the setup wizard without replacing sibling keys such as
 * `interaction.control_plane`.
 *
 * @phpstan-import-type InitConfig from InitConfigLoader
 */
final readonly class InitInteractionSettings
{
    private const string DEFAULT_SOURCE = 'agent-loop default';
    private const string INVALID_SOURCE = 'invalid_config';

    public function __construct(private string $rootPath)
    {
    }

    /**
     * @param InitConfig $config
     * @return array{
     *     section_invalid: bool,
     *     questions: list<array<string, mixed>>,
     *     items: array<string, array{
     *         key: string,
     *         current: string|null,
     *         current_source: string,
     *         invalid: bool,
     *         stored: string|null
     *     }>
     * }
     */
    public function inspect(array $config): array
    {
        $storedSection = $this->readStoredInteractionSection();
        $sectionInvalid = InitConfigLoader::isUnreadable($config['warnings'])
            || in_array('[WARN] setup config: interaction must be an object', $config['warnings'], true);

        $questions = [];
        $items = [];
        foreach ($this->definitions() as $key => $definition) {
            $questionId = 'interaction.' . $key;
            $diagnostics = self::warningsForKey($config['warnings'], $questionId);
            $invalid = $sectionInvalid || $diagnostics !== [];
            $explicit = $storedSection instanceof stdClass && property_exists($storedSection, $key);

            $current = $invalid ? null : $config['interaction'][$key];
            $currentSource = self::resolveCurrentSource($invalid, $explicit);
            $fields = [
                'options' => $definition['options'],
                'default' => $definition['default'],
                'default_source' => self::DEFAULT_SOURCE,
                'current' => $current,
                'current_source' => $currentSource,
            ];
            if ($invalid) {
                $fields['diagnostic'] = $sectionInvalid
                    ? 'Repair the invalid init.json or interaction section first.'
                    : implode('; ', $diagnostics);
            }

            $questions[] = [
                'id' => $questionId,
                'applies_to' => 'project',
                'kind' => 'single_choice',
                'required' => false,
                'prompt' => $definition['prompt'],
                ...$fields,
            ];
            $items[$questionId] = [
                'key' => $key,
                'current' => $current,
                'current_source' => $currentSource,
                'invalid' => $invalid,
                'stored' => $explicit ? self::formatStoredValue($storedSection->{$key}) : null,
            ];
        }

        return [
            'section_invalid' => $sectionInvalid,
            'questions' => $questions,
            'items' => $items,
        ];
    }

    /**
     * @param array<string, mixed> $answers normalized answers keyed by question ID
     * @param array{
     *     section_invalid: bool,
     *     items: array<string, array{
     *         key: string,
     *         current: string|null,
     *         current_source: string,
     *         invalid: bool,
     *         stored: string|null
     *     }>
     * } $state
     * @param array<string, true> $explicit question IDs answered with a value rather than keep or recommended (#1632)
     * @return list<array<string, mixed>>
     */
    public function changes(array $answers, array $state, array $explicit = []): array
    {
        $changes = [];
        foreach ($state['items'] as $questionId => $item) {
            $answer = $answers[$questionId] ?? InitWizardCommand::SKIP;
            if ($answer === InitWizardCommand::SKIP) {
                continue;
            }
            // An explicit answer equal to the default is still proposed, so the choice is stored (#1632).
            $pins = isset($explicit[$questionId]) && $item['current_source'] === self::DEFAULT_SOURCE;
            if (!$item['invalid'] && !$pins && $answer === $item['current']) {
                continue;
            }

            $key = $item['key'];
            $changes[] = [
                'id' => $questionId,
                'target' => ProjectLayout::CONFIG_RELATIVE,
                'pointer' => '/interaction/' . $key,
                'before' => $item['invalid'] ? $item['stored'] : $item['current'],
                'before_source' => $item['current_source'],
                'after' => $answer,
                'apply' => $state['section_invalid']
                    ? [
                        'status' => 'prerequisite_required',
                        'prerequisite' => 'Repair the invalid init.json or interaction section, then rerun the wizard.',
                    ]
                    : [
                        'status' => 'manual_review',
                        'fragment' => ['interaction' => [$key => $answer]],
                        'instruction' => 'Merge only this interaction key; preserve every other setting.',
                    ],
                'requires_confirmation' => true,
            ];
        }

        return $changes;
    }

    /**
     * @return array<'human_explanations'|'decision_presentation', array{prompt: string, default: string, options: list<string>}>
     */
    private function definitions(): array
    {
        return [
            'human_explanations' => [
                'prompt' => 'When should agents generate a human decision explanation? (ask, always, or never)',
                'default' => HumanExplanationPolicy::ASK->value,
                'options' => [
                    HumanExplanationPolicy::ASK->value,
                    HumanExplanationPolicy::ALWAYS->value,
                    HumanExplanationPolicy::NEVER->value,
                ],
            ],
            'decision_presentation' => [
                'prompt' => 'How should agents present decisions by default? (cli or html)',
                'default' => InitConfigLoader::DEFAULT_DECISION_PRESENTATION,
                'options' => InitConfigLoader::DECISION_PRESENTATIONS,
            ],
        ];
    }

    private function readStoredInteractionSection(): ?stdClass
    {
        $path = (new ProjectLayout($this->rootPath))->configPath();
        if (!is_file($path)) {
            return null;
        }
        $bytes = file_get_contents($path);
        if (!is_string($bytes)) {
            return null;
        }
        $stored = json_decode($bytes);
        if (!$stored instanceof stdClass || !property_exists($stored, 'interaction')) {
            return null;
        }

        return $stored->interaction instanceof stdClass ? $stored->interaction : null;
    }

    /**
     * @param list<string> $warnings
     * @return list<string>
     */
    private static function warningsForKey(array $warnings, string $questionId): array
    {
        $prefix = '[WARN] setup config: ' . $questionId . ' ';

        return array_values(array_filter(
            $warnings,
            static fn (string $warning): bool => str_starts_with($warning, $prefix),
        ));
    }

    private static function resolveCurrentSource(bool $invalid, bool $explicit): string
    {
        if ($invalid) {
            return self::INVALID_SOURCE;
        }

        return $explicit ? ProjectLayout::CONFIG_RELATIVE : self::DEFAULT_SOURCE;
    }

    private static function formatStoredValue(mixed $value): ?string
    {
        if ($value === null || is_string($value)) {
            return $value;
        }
        $encoded = json_encode($value);

        return $encoded === false ? null : $encoded;
    }
}
