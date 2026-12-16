<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Tests\Unit\Domain\Support;

use Nowo\DocumentExtractKitBundle\Domain\Support\Coerce;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use const INF;
use const NAN;

/**
 * Coercion of untrusted engine output into safe scalar values.
 */
#[CoversClass(Coerce::class)]
final class CoerceTest extends TestCase
{
    #[DataProvider('decimals')]
    public function testDecimal(mixed $input, ?string $expected): void
    {
        $result = Coerce::decimal($input);
        self::assertSame($expected, $result?->format(4));
    }

    /** @return iterable<string, array{mixed, ?string}> */
    public static function decimals(): iterable
    {
        yield 'int' => [12, '12.0000'];
        yield 'negative int' => [-12, '-12.0000'];
        yield 'int too big' => [1_000_000_000_000_000, null];
        yield 'float' => [12.5, '12.5000'];
        yield 'float rounds to 4' => [1.23456, '1.2346'];
        yield 'float infinite' => [INF, null];
        yield 'float nan' => [NAN, null];
        yield 'float too big' => [2e15, null];
        yield 'null' => [null, null];
        yield 'array' => [[1], null];
        yield 'bool' => [true, null];
        yield 'plain' => ['12', '12.0000'];
        yield 'dot decimal' => ['12.50', '12.5000'];
        yield 'comma decimal' => ['12,50', '12.5000'];
        yield 'eu grouped' => ['1.234,56', '1234.5600'];
        yield 'us grouped' => ['1,234.56', '1234.5600'];
        yield 'swiss apostrophe' => ["1'234.50", '1234.5000'];
        yield 'currency symbol' => ['€ 1.234,56', '1234.5600'];
        yield 'currency code' => ['1234.56 EUR', '1234.5600'];
        yield 'nbsp' => ["1\u{00A0}234,56", '1234.5600'];
        yield 'dollar' => ['$12.00', '12.0000'];
        yield 'pound' => ['£12.00', '12.0000'];
        yield 'parentheses negative' => ['(12.50)', '-12.5000'];
        yield 'trailing minus' => ['12.50-', '-12.5000'];
        yield 'leading minus' => ['-12.50', '-12.5000'];
        yield 'leading plus' => ['+12.50', '12.5000'];
        yield 'double negative' => ['(-12.50)', '12.5000'];
        yield 'trailing and leading minus' => ['-12.50-', '12.5000'];
        yield 'thousands dots only' => ['1.234.567', '1234567.0000'];
        yield 'thousands commas only' => ['1,234,567', '1234567.0000'];
        yield 'three digit fraction ambiguous' => ['1.234', null];
        yield 'repeated decimal separator' => ['1,5.2,3', null];
        yield 'bad groups' => ['12.34.5', null];
        yield 'bad groups with decimal' => ['1.23,45', null];
        yield 'two decimal separators' => ['1,234,56.7', null];
        yield 'leading group too long' => ['1234.567,89', null];
        yield 'five decimals' => ['1.23456', null];
        yield 'letters' => ['abc', null];
        yield 'empty' => ['', null];
        yield 'tiny text' => ['0,5', '0.5000'];
    }

    #[DataProvider('dates')]
    public function testDate(mixed $input, ?string $expected): void
    {
        self::assertSame($expected, Coerce::date($input));
    }

    /** @return iterable<string, array{mixed, ?string}> */
    public static function dates(): iterable
    {
        yield 'iso' => ['2025-03-31', '2025-03-31'];
        yield 'iso datetime' => ['2025-03-31T10:20:30Z', '2025-03-31'];
        yield 'iso datetime offset' => ['2025-03-31 10:20:30+01:00', '2025-03-31'];
        yield 'compact' => ['20250331', '2025-03-31'];
        yield 'spanish slash' => ['31/03/2025', '2025-03-31'];
        yield 'dot short year' => ['1.2.25', '2025-02-01'];
        yield 'dash' => ['5-6-2024', '2024-06-05'];
        yield 'invalid day' => ['2025-02-30', null];
        yield 'year too old' => ['1899-01-01', null];
        yield 'year too far' => ['2200-01-01', null];
        yield 'garbage' => ['tomorrow', null];
        yield 'not a string' => [20250331, null];
    }

    public function testText(): void
    {
        self::assertSame('a b c', Coerce::text("  a\n\tb\u{200B} c  "));
        self::assertNull(Coerce::text('   '));
        self::assertNull(Coerce::text(12));
        self::assertSame('abc', Coerce::text('abcdef', 3));
        self::assertSame(Coerce::MAX_TEXT, mb_strlen((string) Coerce::text(str_repeat('é', 900))));
    }

    public function testCurrency(): void
    {
        self::assertSame('EUR', Coerce::currency(' eur '));
        self::assertSame('EUR', Coerce::currency('€'));
        self::assertSame('USD', Coerce::currency('$'));
        self::assertSame('GBP', Coerce::currency('£'));
        self::assertNull(Coerce::currency('EURO'));
        self::assertNull(Coerce::currency(3));
    }

    public function testIdentifier(): void
    {
        self::assertSame('ES9121000418450200051332', Coerce::identifier('es91 2100-0418.4502/0005 1332'));
        self::assertNull(Coerce::identifier('  '));
        self::assertNull(Coerce::identifier('ABCDEFGH', 5));
        self::assertNull(Coerce::identifier('AB#C'));
        self::assertNull(Coerce::identifier(null));
    }

    public function testSmallHelpers(): void
    {
        self::assertSame('x', Coerce::field(['a' => 'x'], 'a'));
        self::assertNull(Coerce::field([], 'a'));
        self::assertTrue(Coerce::containsWord('Total Factura', 'factura'));
        self::assertFalse(Coerce::containsWord('abc', 'z'));
        self::assertSame('a', Coerce::head('abc'));
        self::assertSame('', Coerce::head(''));
    }
}
