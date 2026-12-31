<?php

declare(strict_types=1);

namespace voku\AgentLoop\Analyzer;

/**
 * Checkstyle XML: Checkstyle, ktlint, detekt, golangci-lint, PHP_CodeSniffer and others print it. It is read without
 * an XML extension, which not every PHP has: the format is two elements with attributes.
 */
final readonly class CheckstyleOutput implements AnalyzerOutput
{
    private const string ATTRIBUTE = '\s+([\w:.-]+)\s*=\s*("[^"]*"|\'[^\']*\')';

    public function read(string $stdout, string $stderr, int $exitCode): ?AnalyzerReport
    {
        // Checkstyle prints a sentence before and after its XML. Without the end the run broke off.
        if (preg_match('~<checkstyle\b[^>]*/>|<checkstyle\b.*</checkstyle>~s', $stdout, $match) !== 1) {
            return null;
        }
        $problems = [];
        $file = null;
        preg_match_all('~<(file|error)\b((?:' . self::ATTRIBUTE . ')*)\s*/?>~', $match[0], $elements, PREG_SET_ORDER);
        foreach ($elements as $element) {
            $value = self::attributes($element[2]);
            if ($element[1] === 'file') {
                $file = $value['name'] ?? null;
                continue;
            }
            if ($file === null) {
                return null;
            }
            $line = (int) ($value['line'] ?? 0);
            $problems[] = new Problem(
                $file,
                $line > 0 ? $line : null,
                $value['message'] ?? '',
                in_array(strtolower($value['severity'] ?? ''), ['warning', 'info', 'ignore'], true) ? Problem::WARNING : Problem::ERROR,
                ($value['source'] ?? '') === '' ? null : $value['source'],
            );
        }

        return new AnalyzerReport($problems, [], str_contains($match[0], '<exception') ? 'Its output holds an exception.' : null);
    }

    /** @return array<string, string> */
    private static function attributes(string $text): array
    {
        preg_match_all('~' . self::ATTRIBUTE . '~', $text, $matches, PREG_SET_ORDER);
        $values = [];
        foreach ($matches as $match) {
            $values[$match[1]] = html_entity_decode(substr($match[2], 1, -1), ENT_QUOTES | ENT_XML1, 'UTF-8');
        }

        return $values;
    }
}
