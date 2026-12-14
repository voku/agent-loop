<?php

declare(strict_types=1);

namespace voku\AgentLoop\Init;

use Closure;
use InvalidArgumentException;

/**
 * One question at a time in a terminal, driven by the wizard's own step protocol.
 *
 * Loop picks every next question (`InitWizardCommand::next`); this loop only renders it,
 * reads one line and turns it into an answer action. Prompts go to the error stream so the
 * final JSON on standard output stays machine-readable. When input ends before the last
 * question the run fails instead of waiting, so a pipe or CI job never hangs.
 */
final readonly class InitWizardInteractive
{
    /**
     * @param Closure(): ?string $readLine the next typed line, or null when input has ended;
     *                                     called only when a question is waiting for it
     * @param Closure(string): void $output where prompts go
     */
    public function __construct(private InitWizardCommand $wizard, private Closure $readLine, private Closure $output)
    {
    }

    /**
     * Reads one line of a stream per call. Nothing is read ahead, so the next prompt is
     * always shown before the wizard waits for its answer.
     *
     * @param resource $stream
     * @return Closure(): ?string
     */
    public static function lines($stream): Closure
    {
        return static function () use ($stream): ?string {
            $line = fgets($stream);

            return $line === false ? null : $line;
        };
    }

    public function run(): int
    {
        $answers = [];
        while (true) {
            // Kept as given: keep and recommended follow a default, a typed value pins it (#1632), so the
            // answers document records the action rather than the value it resolved to.
            $step = $this->wizard->next($answers);
            if ($step['step'] === null) {
                echo InitWizardCommand::encode([...$step, 'answers_document' => ['version' => InitWizardCommand::VERSION, 'answers' => $answers === [] ? new \stdClass() : $answers]]) . "\n";

                return 0;
            }
            $question = $step['step'];
            ($this->output)($this->render($question, $step['progress']));
            $answer = $this->ask($question, $answers);
            if ($answer === null) {
                ($this->output)("[FAIL] setup wizard: input ended before the wizard finished; nothing was changed.\n");

                return 1;
            }
            $answers[$question['id']] = $answer;
        }
    }

    /**
     * Reads lines until one is a valid answer; null when input ends first.
     *
     * @param array<string, mixed> $question
     * @param array<string, mixed> $answers
     * @return array<mixed>|string|int|null
     */
    private function ask(array $question, array $answers): array|string|int|null
    {
        while (($line = ($this->readLine)()) !== null) {
            $answer = $this->parse(trim($line), $question);
            try {
                // The wizard is the only judge of an answer; this loop just asks again.
                $this->wizard->next([...$answers, $question['id'] => $answer]);

                return $answer;
            } catch (InvalidArgumentException $exception) {
                ($this->output)('  ' . $exception->getMessage() . "\n> ");
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $question
     * @return array<mixed>|string|int
     */
    private function parse(string $line, array $question): array|string|int
    {
        if ($line === '') {
            $line = match (self::enterAction($question)) {
                'keep' => 'k',
                'skip' => 's',
                default => 'r',
            };
        }

        return match ($line) {
            'k', 'keep' => ['action' => 'keep'],
            'r', 'recommended' => ['action' => 'recommended'],
            's', 'skip' => ['action' => 'skip'],
            default => match (true) {
                $question['kind'] === 'contract_paths' && str_starts_with($line, '[') => json_decode($line, true) ?? $line,
                // A number; anything else goes to the wizard as typed and is explained there.
                $question['kind'] === 'integer_range' => preg_match('/^[0-9]{1,2}$/', $line) === 1 ? (int) $line : $line,
                $question['kind'] === 'reviewer_sequence' && $line === InitWizardCommand::PRESET => $line,
                $question['kind'] === 'reviewer_set' && $line === 'none' => [],
                self::isList($question) => array_values(array_filter(array_map('trim', explode(',', $line)), static fn (string $part): bool => $part !== '')),
                default => $line,
            },
        };
    }

    /**
     * @param array<string, mixed> $question
     * @param array{position: int, total: int} $progress
     */
    private function render(array $question, array $progress): string
    {
        $text = sprintf("\n[%d/%d] %s\n  %s\n", $progress['position'], $progress['total'], $question['id'], $question['prompt']);
        $text .= sprintf("  current:     %s (%s)\n", self::value($question['current'], $question['kind'] === 'contract_paths'), $question['current_source']);
        if (array_key_exists('committed', $question)) {
            $text .= sprintf("  committed:   %s (%s)\n", self::value($question['committed']), (string) $question['committed_source']);
        }
        // A required question with an empty default offers no recommendation; printing "(none)" would suggest one (#1531).
        if (in_array('recommended', array_column($question['actions'], 'action'), true)) {
            $text .= sprintf("  recommended: %s (%s)\n", self::value($question['default'], $question['kind'] === 'contract_paths'), $question['default_source']);
        }
        if (isset($question['diagnostic'])) {
            $text .= '  invalid:     ' . $question['diagnostic'] . "\n";
        }
        if (isset($question['preset_review_stages'])) {
            foreach ($question['preset_review_stages'] as $profile => $stages) {
                $text .= sprintf("  preset %s review stages: %s\n", $profile, implode(', ', $stages));
            }
        }
        if (isset($question['option_details'])) {
            $text .= "  options:\n";
            foreach ($question['option_details'] as $id => $detail) {
                // The first sentence of the catalog focus: enough to tell the lenses apart. A sentence ends at a period
                // followed by whitespace, so a version number does not cut it short, nor does an abbreviation like `e.g.`.
                $text .= sprintf("    %s%s: %s\n", $id, $detail['requirable'] ? '' : ' (advisory, never required)', self::firstSentence($detail['focus']));
            }
        } elseif (isset($question['options'])) {
            $text .= '  options:     ' . implode(', ', $question['options']) . "\n";
        }
        if (($question['session_override'] ?? null) !== null) {
            $text .= '  this session currently overrides it with: ' . $question['session_override'] . "\n";
        }
        $text .= '  effect:      ' . $question['consequence'] . "\n";

        return $text . '  ' . self::hint($question) . "\n> ";
    }

    /** The text up to its first sentence end: a period followed by whitespace, not one closing an `x.y.` abbreviation. */
    public static function firstSentence(string $text): string
    {
        return preg_split('/(?<=\.)(?<!\b\p{L}\.\p{L}\.)\s+/u', trim($text), 2)[0] ?? '';
    }

    /**
     * What Enter answers: keep a current value; otherwise the recommendation, unless the question is optional and
     * the recommendation would propose a change, which then needs an explicit answer, so Enter skips it (#1656).
     *
     * @param array<string, mixed> $question
     */
    private static function enterAction(array $question): string
    {
        $actions = array_column($question['actions'], 'effect', 'action');
        if (isset($actions['keep'])) {
            return 'keep';
        }
        if (isset($actions['skip'], $actions['recommended']) && $actions['recommended'] !== 'No change.') {
            return 'skip';
        }

        return 'recommended';
    }

    /**
     * Only the actions this question allows, so a required question never offers skip.
     *
     * @param array<string, mixed> $question
     */
    private static function hint(array $question): string
    {
        $actions = array_column($question['actions'], 'action');
        $parts = [];
        $enter = self::enterAction($question);
        if ($enter === 'keep') {
            $parts[] = 'Enter or k = keep';
        } elseif ($enter === 'skip') {
            $parts[] = 'Enter or s = skip';
        } elseif (in_array('recommended', $actions, true)) {
            $parts[] = 'Enter = recommended';
        }
        if (in_array('recommended', $actions, true)) {
            $parts[] = 'r = recommended';
        }
        if (in_array('skip', $actions, true) && $enter !== 'skip') {
            $parts[] = 's = skip';
        }
        $list = match ($question['kind']) {
            'reviewer_sequence' => ' (comma-separated, in order, or preset)',
            'reviewer_set' => ' (comma-separated, or none)',
            'contract_paths' => ' (JSON list, e.g. ["docs/rules.md"] or [])',
            'integer_range' => sprintf(' (%d to %d)', $question['allowed']['min'], $question['allowed']['max']),
            default => self::isList($question) ? ' (comma-separated)' : '',
        };

        return ($parts === [] ? 'Type a value' : implode(', ', $parts) . ', or type a value') . $list . '.' . ($question['required'] ? ' Required.' : '');
    }

    /** @param array<string, mixed> $question */
    private static function isList(array $question): bool
    {
        return in_array($question['kind'], ['multi_choice', 'path_list', 'reviewer_sequence', 'reviewer_set'], true);
    }

    /** @param list<string>|string|int|null $value */
    private static function value(array|string|int|null $value, bool $jsonList = false): string
    {
        return match (true) {
            $jsonList && is_array($value) => json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
            $value === null, $value === [] => '(none)',
            is_array($value) => implode(', ', $value),
            default => (string) $value,
        };
    }
}
