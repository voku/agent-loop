<?php

declare(strict_types=1);

namespace voku\AgentLoop\Presentation;

/**
 * Terminal-safe text: untrusted strings must never reach a terminal with
 * control or escape sequences, and layout decisions need display width.
 */
final class TerminalText
{
    /**
     * Remove C0/C1 control characters (ESC, BEL, CSI, OSC introducers...) and
     * bidirectional overrides; keep newlines and turn tabs into spaces.
     */
    public static function sanitize(string $text): string
    {
        $text = self::validUtf8($text);
        $text = str_replace(["\r\n", "\r", "\t"], ["\n", "\n", '    '], $text);

        return (string) preg_replace('/[\x{0000}-\x{0009}\x{000B}-\x{001F}\x{007F}-\x{009F}\x{200E}\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', '', $text);
    }

    /** One line of untrusted text: sanitized, newlines collapsed to spaces. */
    public static function line(string $text): string
    {
        return trim((string) preg_replace('/\s*\n\s*/', ' ', self::sanitize($text)));
    }

    /** Display width of the widest line, counting wide characters as two columns. */
    public static function width(string $text): int
    {
        $widest = 0;
        foreach (explode("\n", $text) as $line) {
            $widest = max($widest, mb_strwidth($line, 'UTF-8'));
        }

        return $widest;
    }

    /**
     * Word-wrap sanitized text to a display width; words longer than the
     * width are broken so no line exceeds it. Continuation lines use $hang
     * (default: the indent), so list items keep a hanging indent.
     *
     * @return list<string>
     */
    public static function wrap(string $text, int $width, string $indent = '', ?string $hang = null): array
    {
        $hang ??= $indent;
        $available = max(10, $width - max(mb_strwidth($indent, 'UTF-8'), mb_strwidth($hang, 'UTF-8')));
        $lines = [];
        $first = true;
        $emit = static function (string $line) use (&$lines, &$first, $indent, $hang): void {
            $lines[] = ($first ? $indent : $hang) . $line;
            $first = false;
        };
        foreach (explode("\n", self::sanitize($text)) as $paragraph) {
            $current = '';
            foreach (preg_split('/ +/', trim($paragraph)) ?: [] as $word) {
                while (mb_strwidth($word, 'UTF-8') > $available) {
                    if ($current !== '') {
                        $emit($current);
                        $current = '';
                    }
                    $head = mb_strimwidth($word, 0, $available, '', 'UTF-8');
                    $emit($head);
                    $word = mb_substr($word, mb_strlen($head, 'UTF-8'), null, 'UTF-8');
                }
                if ($word === '') {
                    continue;
                }
                $candidate = $current === '' ? $word : $current . ' ' . $word;
                if (mb_strwidth($candidate, 'UTF-8') > $available) {
                    $emit($current);
                    $current = $word;
                } else {
                    $current = $candidate;
                }
            }
            $emit($current);
            $first = true;
        }

        return $lines;
    }

    private static function validUtf8(string $text): string
    {
        if (mb_check_encoding($text, 'UTF-8')) {
            return $text;
        }

        return mb_convert_encoding($text, 'UTF-8', 'UTF-8');
    }
}
