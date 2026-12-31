<?php

declare(strict_types=1);

namespace voku\AgentLoop\Analyzer;

/** `eslint --format json`, which html-validate prints too, and `stylelint --formatter json`. */
final readonly class EslintJsonOutput implements AnalyzerOutput
{
    public function read(string $stdout, string $stderr, int $exitCode): ?AnalyzerReport
    {
        // Stylelint 16 prints its result to stderr, and a script of npm prints its name first.
        foreach ([$stdout, $stderr] as $printed) {
            $start = preg_match('/^\[/m', $printed, $match, PREG_OFFSET_CAPTURE) === 1 ? $match[0][1] : null;
            $files = $start === null ? null : json_decode(trim(substr($printed, $start)), true, 512, JSON_INVALID_UTF8_SUBSTITUTE);
            if (is_array($files) && array_is_list($files)) {
                return $this->report($files);
            }
        }

        return null;
    }

    /** @param list<mixed> $files */
    private function report(array $files): ?AnalyzerReport
    {
        $problems = [];
        $incomplete = null;
        foreach ($files as $file) {
            $path = is_array($file) ? $file['filePath'] ?? $file['source'] ?? null : null;
            $messages = is_array($file) ? $file['messages'] ?? $file['warnings'] ?? null : null;
            if (!is_string($path) || !is_array($messages)) {
                return null;
            }
            // Stylelint goes on without a rule it was not configured right for, and without what it cannot parse.
            foreach (['invalidOptionWarnings', 'parseErrors'] as $trouble) {
                $first = is_array($file[$trouble] ?? null) ? reset($file[$trouble]) : false;
                $incomplete ??= is_array($first) && is_string($first['text'] ?? null) ? $first['text'] : null;
            }
            foreach ($messages as $message) {
                $text = is_array($message) ? $message['message'] ?? $message['text'] ?? null : null;
                if (!is_array($message) || !is_string($text)) {
                    return null;
                }
                $line = $message['line'] ?? null;
                $rule = $message['ruleId'] ?? $message['rule'] ?? null;
                // Stylelint repeats the rule at the end of its text.
                $text = is_string($rule) && str_ends_with($text, ' (' . $rule . ')') ? substr($text, 0, -strlen(' (' . $rule . ')')) : $text;
                $problems[] = new Problem(
                    $path,
                    is_int($line) && $line > 0 ? $line : null,
                    $text,
                    in_array($message['severity'] ?? null, [1, Problem::WARNING], true) ? Problem::WARNING : Problem::ERROR,
                    is_string($rule) ? $rule : null,
                );
            }
        }

        return new AnalyzerReport($problems, [], $incomplete);
    }
}
