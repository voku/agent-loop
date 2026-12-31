<?php

declare(strict_types=1);

namespace voku\AgentLoop\Analyzer;

/** `phpstan analyse --error-format=json`. */
final readonly class PhpStanJsonOutput implements AnalyzerOutput
{
    public function read(string $stdout, string $stderr, int $exitCode): ?AnalyzerReport
    {
        $start = strpos($stdout, '{"totals":');
        $report = $start === false ? null : json_decode(trim(substr($stdout, $start)), true, 512, JSON_INVALID_UTF8_SUBSTITUTE);
        if (!is_array($report) || !is_array($report['files'] ?? null)) {
            return null;
        }
        $problems = [];
        $unread = null;
        foreach ($report['files'] as $name => $file) {
            // A problem in a trait is named "Trait.php (in context of class Foo)".
            $parts = explode(' (in context of ', (string) $name, 2);
            foreach (is_array($file) && is_array($file['messages'] ?? null) ? $file['messages'] : [] as $message) {
                if (is_array($message) && is_string($message['message'] ?? null)) {
                    // Of a file it cannot parse, and of what uses it, PHPStan says nothing else.
                    $unread ??= ($message['identifier'] ?? null) === 'phpstan.parse' ? $parts[0] . ' cannot be parsed.' : null;
                    $problems[] = new Problem(
                        $parts[0],
                        is_int($message['line'] ?? null) && $message['line'] > 0 ? $message['line'] : null,
                        $message['message'] . (isset($parts[1]) ? ' (in context of ' . $parts[1] : ''),
                        rule: is_string($message['identifier'] ?? null) ? $message['identifier'] : null,
                        tip: is_string($message['tip'] ?? null) ? $message['tip'] : null,
                    );
                }
            }
        }
        $general = array_values(array_filter(is_array($report['errors'] ?? null) ? $report['errors'] : [], is_string(...)));
        // Unmatched ignores stand here too, but a worker that died leaves files nobody looked at.
        $crashed = array_values(array_filter($general, static fn (string $message): bool => preg_match('~\A(?:Child process error|Internal error|Reached internal errors|Result is incomplete)|memory limit|Allowed memory size~i', $message) === 1));

        return new AnalyzerReport($problems, $general, $crashed[0] ?? $unread);
    }
}
