<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests\Checkout;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use voku\AgentLoop\Checkout\LineAnchor;

final class LineAnchorTest extends TestCase
{
    private const array FILE = ['<?php', 'if (a) {', '    return null;', '}', '', 'if (b) {', '    two();', '    return null;', '}', '', 'end();'];

    /** @param list<string>|null $now */
    #[DataProvider('files')]
    public function testANoteStaysOnItsLineOrSaysThatTheLineIsGone(int $on, ?array $now, ?int $line, string $place): void
    {
        $anchor = LineAnchor::at(self::FILE, $on);

        self::assertNotNull($anchor);
        self::assertSame(['line' => $line, 'place' => $place], $anchor->locate($now));
    }

    /** @return iterable<string, array{int, list<string>|null, int|null, string}> */
    public static function files(): iterable
    {
        $change = static function (int $offset, int $length, string ...$new): array {
            $file = self::FILE;
            array_splice($file, $offset, $length, $new);

            return $file;
        };
        yield 'unchanged' => [8, self::FILE, 8, LineAnchor::SAME];
        yield 'a line was added above' => [8, $change(1, 0, '// new'), 9, LineAnchor::MOVED];
        yield 'one line near it was changed' => [8, $change(6, 1, '    three();'), 8, LineAnchor::SAME];
        yield 'it was fixed, and the other one is not it' => [8, $change(7, 1, '    return 1;'), null, LineAnchor::CHANGED];
        yield 'the other one stands in its old place now' => [8, $change(0, 0, 'a', 'b', 'c', 'd', 'e', 'f'), 14, LineAnchor::MOVED];
        yield 'it was removed, and the other one moved into its place' => [8, ['<?php', '', '', '', '', '', 'if (a) {', '    return null;', '}', ''], null, LineAnchor::CHANGED];
        yield 'its block was removed, and the other one is alone now' => [8, $change(5, 4), null, LineAnchor::CHANGED];
        yield 'the only line with this text, all around it is new' => [7, $change(3, 8, 'v', 'w', 'x', '    two();', 'y', 'z'), null, LineAnchor::CHANGED];
        yield 'the only line with this text, and its block is still there' => [7, $change(8, 3, 'x', 'y'), 7, LineAnchor::SAME];
        yield 'the only line with this text, moved with its neighbours' => [7, $change(0, 1, 'a', 'b'), 8, LineAnchor::MOVED];
        yield 'the only line with this text, but elsewhere' => [7, ['a', 'b', '    two();', 'c'], null, LineAnchor::CHANGED];
        yield 'the only line got a copy' => [7, [...self::FILE, 'x', '    two();'], 7, LineAnchor::SAME];
        yield 'the line is gone' => [7, ['if (a) {'], null, LineAnchor::CHANGED];
        yield 'the file is gone' => [7, null, null, LineAnchor::MISSING];
    }

    /**
     * @param list<string> $was
     * @param list<string> $now
     */
    #[DataProvider('otherCode')]
    public function testTheSameTextInOtherCodeIsNotTheLine(array $was, int $on, array $now, ?int $line, string $place): void
    {
        self::assertSame(['line' => $line, 'place' => $place], LineAnchor::at($was, $on)?->locate($now));
    }

    /** @return iterable<string, array{list<string>, int, list<string>, int|null, string}> */
    public static function otherCode(): iterable
    {
        $find = static fn (string $name): array => ['function find' . $name . '()', '{', '    $row = load' . $name . '();', '    if (!$row) {', '        return null;', '    }', '', '    return $row;', '}', ''];
        yield 'its block was removed, and a new one has the same line' => [
            ['a();', '', 'function user()', '{', '    x();', '    if ($x) {', '        return null;', '    }', '', '    z();', '}'],
            7,
            ['a();', '', 'function user()', '{', '    x();', '    z();', '}', '', 'function order()', '{', '        return null;', '    }', '', '}'],
            null, LineAnchor::CHANGED,
        ];
        yield 'another function stands in its place' => [
            ['function a()', '{', '    return null;', '}', '', 'b();'], 3,
            ['function z()', '{', '    return null;', '}', '', 'c();'], null, LineAnchor::CHANGED,
        ];
        $body = ['{', '    $cart->fill();', '    $cart->check();', '    $cart->pay();', '    $cart->clear();', '    $cart->close();', '}', ''];
        $three = ['testA()', ...$body, 'testB()', ...$body, 'testC()', ...$body];
        yield 'one of three equal blocks was removed' => [$three, 14, ['testA()', ...$body, 'testC()', ...$body], null, LineAnchor::CHANGED];
        yield 'three equal blocks moved together' => [$three, 14, ['new', ...$three], 15, LineAnchor::MOVED];
        yield 'nothing changed among equal blocks' => [$three, 14, $three, 14, LineAnchor::SAME];
        yield 'a similar function was added above' => [$find('User'), 5, [...$find('Order'), ...$find('User')], 15, LineAnchor::MOVED];
        yield 'a file with one line' => [['x'], 1, ['x'], 1, LineAnchor::SAME];
    }

    public function testItIsKeptAsData(): void
    {
        $anchor = LineAnchor::at(self::FILE, 1);
        self::assertNotNull($anchor);
        self::assertEquals($anchor, LineAnchor::fromArray($anchor->toArray()));
        self::assertNull(LineAnchor::fromArray(['line' => 1, 'quote' => 'x']));
    }

    public function testTheShownLineIsComparedWithoutWhiteSpaceAndMayBeCut(): void
    {
        $anchor = LineAnchor::at(["\t\$a = 'ü';"], 1);

        self::assertNotNull($anchor);
        self::assertTrue($anchor->wasShownAs("    \$a = 'ü';"));
        self::assertTrue($anchor->wasShownAs("    \$a = …"));
        self::assertFalse($anchor->wasShownAs("    \$b = 'ü';"));
        self::assertFalse($anchor->wasShownAs(''));
        self::assertNull(LineAnchor::at(['a'], 2));
    }
}
