<?php

declare(strict_types=1);

namespace voku\AgentLoop\Init;

use voku\AgentLoop\ProjectLayout;

final class WizardActions
{
    /**
     * The actions a question allows, with the value each resolves to and its effect.
     *
     * @param array<string, mixed> $question
     * @return list<array<string, mixed>>
     */
    public static function describe(array $question, bool $recommendedProposes, string $consequence, ?string $reviewKey): array
    {
        return array_map(static fn (string $action): array => match ($action) {
            // An invalid stored value reads as the built-in default; keeping that default repairs the file.
            'keep' => ['action' => 'keep', 'value' => $question['current'], 'effect' => match (true) {
                $question['current_source'] === 'invalid_config' => $consequence,
                // An empty advanced patch has nothing to pin: giving `{}` proposes nothing either.
                $question['id'] === 'project.advanced' => 'No change.',
                self::defaultSourced($question) => 'No change; nothing is written, so the value keeps following the default. Give the value itself to pin it.',
                default => 'No change.',
            }],
            'recommended' => ['action' => 'recommended', 'value' => $question['default'], 'effect' => $recommendedProposes ? self::removalNotice($question, $reviewKey) . $consequence : 'No change.'],
            'change' => ['action' => 'change', 'effect' => $consequence],
            default => ['action' => 'skip', 'effect' => 'Not answered; nothing is proposed for this question.'],
        }, self::allowedActions($question));
    }

    /**
     * Whether a question's current value only comes from a default rather than from a stored setting (#1632): keeping
     * it writes nothing, and an explicit answer equal to it is still proposed so the choice survives a later default.
     *
     * @param array<string, mixed> $question
     */
    public static function defaultSourced(array $question): bool
    {
        return $question['current'] !== null
            // personal.language follows the project language when unset; inherit is not a value to pin.
            && !in_array($question['current_source'], [ProjectLayout::CONFIG_RELATIVE, 'invalid_config', 'user_default', 'project_language'], true);
    }

    /**
     * Says so when taking a review question's recommendation deletes a configured value: an empty required list
     * removes the requirement, and `preset` replaces a configured reviewer chain with each profile's own (#1531).
     *
     * @param array<string, mixed> $question
     */
    private static function removalNotice(array $question, ?string $reviewKey): string
    {
        if ($reviewKey === null || $question['current'] === null || $question['current_source'] !== ProjectLayout::CONFIG_RELATIVE) {
            return '';
        }

        $configured = is_array($question['current']) ? implode(', ', $question['current']) : '';

        return match ($question['default']) {
            [] => 'Removes the configured ' . $reviewKey . ' (' . $configured . '). ',
            InitWizardCommand::PRESET => 'Replaces the configured reviewers (' . $configured . ') with each profile\'s preset reviewers. ',
            default => '',
        };
    }

    /**
     * The answer actions a question accepts, in the order keep, recommended, change, skip. This is the one rule for
     * which actions exist: `inspect()` projects it as `allowed_actions`, `next()` adds each action's value and effect,
     * and `normalizeAnswer()` refuses any other action. It says nothing about whether a value is valid or whether the
     * section the answers produce passes; `change` is always listed, and its value is checked when given.
     *
     * @param array<string, mixed> $question
     * @return list<'keep'|'recommended'|'change'|'skip'>
     */
    public static function allowedActions(array $question): array
    {
        $actions = [];
        if ($question['current'] !== null) {
            $actions[] = 'keep';
        }
        // An empty default would answer a required question nobody answered.
        if ($question['default'] !== [] || !$question['required']) {
            $actions[] = 'recommended';
        }
        $actions[] = 'change';
        if (!$question['required']) {
            $actions[] = 'skip';
        }

        return $actions;
    }
}
