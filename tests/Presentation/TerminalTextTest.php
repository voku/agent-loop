<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests\Presentation;

use PHPUnit\Framework\TestCase;
use voku\AgentLoop\Presentation\TerminalText;

final class TerminalTextTest extends TestCase
{
    public function testStripsEscapeSequencesControlsAndBidiOverrides(): void
    {
        $hostile = "ok\e[31mred\e]0;title\x07\x9b2J\u{202E}gnp.exe\u{2066}x\r\nnext\tcol";

        $clean = TerminalText::sanitize($hostile);

        self::assertSame(0, preg_match('/[\x{0000}-\x{0009}\x{000B}-\x{001F}\x{007F}-\x{009F}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', $clean));
        self::assertStringContainsString("\nnext    col", $clean);
        self::assertStringStartsWith('ok[31mred', $clean, 'the escape byte goes; the harmless rest stays visible');
    }

    public function testInvalidUtf8DoesNotSurviveSanitizing(): void
    {
        self::assertTrue(mb_check_encoding(TerminalText::sanitize("a\xC3\x28b\xFF"), 'UTF-8'));
    }

    public function testLineCollapsesNewlines(): void
    {
        self::assertSame('one two', TerminalText::line("one\n  two\n"));
    }

    public function testWrapNeverExceedsTheWidthAndCountsWideCharacters(): void
    {
        $text = 'Entscheidungserklärung 漢字漢字漢字漢字漢字漢字 ' . str_repeat('x', 70) . ' end';

        foreach ([40, 80] as $width) {
            foreach (TerminalText::wrap($text, $width, '  ', '    ') as $line) {
                self::assertLessThanOrEqual($width, mb_strwidth($line, 'UTF-8'), $line);
            }
        }
    }

    public function testWrapKeepsAHangingIndent(): void
    {
        $lines = TerminalText::wrap('- one two three four five six seven eight nine ten', 20, '  ', '    ');

        self::assertStringStartsWith('  - one', $lines[0]);
        foreach (array_slice($lines, 1) as $line) {
            self::assertStringStartsWith('    ', $line);
        }
    }
}
