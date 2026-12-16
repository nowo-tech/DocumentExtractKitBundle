<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Tests\Unit\Domain\Support;

use InvalidArgumentException;
use Nowo\DocumentExtractKitBundle\Domain\Support\Decimal;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Fixed-point decimal arithmetic: parsing, rounding and formatting.
 */
#[CoversClass(Decimal::class)]
final class DecimalTest extends TestCase
{
    public function testZeroAndUnits(): void
    {
        self::assertSame(0, Decimal::zero()->units);
        self::assertSame(12345, Decimal::ofUnits(12345)->units);
    }

    public function testOfParsesCanonicalText(): void
    {
        self::assertSame(15000, Decimal::of('1.5')->units);
        self::assertSame(-15025, Decimal::of('-1.5025')->units);
        self::assertSame(70000, Decimal::of('7')->units);
    }

    #[DataProvider('badText')]
    public function testOfRejectsNonCanonical(string $text): void
    {
        $this->expectException(InvalidArgumentException::class);
        Decimal::of($text);
    }

    /** @return iterable<string, array{string}> */
    public static function badText(): iterable
    {
        yield 'empty' => [''];
        yield 'comma' => ['1,5'];
        yield 'five decimals' => ['1.12345'];
        yield 'sixteen digits' => ['1234567890123456'];
        yield 'plus sign' => ['+1'];
        yield 'trailing newline' => ["1\n"];
    }

    public function testIsCanonical(): void
    {
        self::assertTrue(Decimal::isCanonical('-12.3456'));
        self::assertTrue(Decimal::isCanonical('0'));
        self::assertFalse(Decimal::isCanonical('1.'));
        self::assertFalse(Decimal::isCanonical('.5'));
        self::assertFalse(Decimal::isCanonical('1e3'));
    }

    public function testPlusMinusNegate(): void
    {
        $a = Decimal::of('10.25');
        $b = Decimal::of('0.75');
        self::assertSame('11.00', $a->plus($b)->format());
        self::assertSame('9.50', $a->minus($b)->format());
        self::assertSame('-10.25', $a->negate()->format());
        self::assertTrue($a->negate()->isNegative());
        self::assertFalse($a->isNegative());
        self::assertFalse(Decimal::zero()->isNegative());
    }

    public function testTimesRoundsHalfAwayFromZero(): void
    {
        self::assertSame('6.0000', Decimal::of('2')->times(Decimal::of('3'))->format(4));
        self::assertSame(10001, Decimal::of('1.0001')->times(Decimal::of('1'))->units);
        // 0.0001 * 0.5 = 0.00005 -> rounds up to 0.0001
        self::assertSame(1, Decimal::of('0.0001')->times(Decimal::of('0.5'))->units);
        self::assertSame(-1, Decimal::of('-0.0001')->times(Decimal::of('0.5'))->units);
        self::assertSame(0, Decimal::of('0.0001')->times(Decimal::of('0.4'))->units);
    }

    public function testPercentRoundsToCents(): void
    {
        self::assertSame('21.00', Decimal::of('100')->percent(Decimal::of('21'))->format());
        self::assertSame('0.21', Decimal::of('1.005')->percent(Decimal::of('21'))->format());
        self::assertSame('-21.00', Decimal::of('-100')->percent(Decimal::of('21'))->format());
        self::assertSame('0.00', Decimal::zero()->percent(Decimal::of('21'))->format());
    }

    public function testNearAndEquals(): void
    {
        $a = Decimal::of('10.00');
        self::assertTrue($a->near(Decimal::of('10.01'), Decimal::of('0.01')));
        self::assertTrue($a->near(Decimal::of('9.99'), Decimal::of('-0.01')));
        self::assertFalse($a->near(Decimal::of('10.02'), Decimal::of('0.01')));
        self::assertTrue($a->equals(Decimal::of('10')));
        self::assertFalse($a->equals(Decimal::of('10.0001')));
    }

    #[DataProvider('formats')]
    public function testFormat(string $input, int $decimals, string $expected): void
    {
        self::assertSame($expected, Decimal::of($input)->format($decimals));
    }

    /** @return iterable<string, array{string, int, string}> */
    public static function formats(): iterable
    {
        yield 'round up' => ['1.005', 2, '1.01'];
        yield 'round down' => ['1.004', 2, '1.00'];
        yield 'no decimals' => ['2.5', 0, '3'];
        yield 'four decimals' => ['1.2345', 4, '1.2345'];
        yield 'negative' => ['-1.234', 2, '-1.23'];
        yield 'negative rounds to zero has no sign' => ['-0.001', 2, '0.00'];
        yield 'carry' => ['9.999', 2, '10.00'];
        yield 'padding fraction' => ['3.0001', 4, '3.0001'];
    }

    public function testFormatClampsDecimals(): void
    {
        self::assertSame('1', Decimal::of('1.4')->format(-3));
        self::assertSame('1.4000', Decimal::of('1.4')->format(9));
    }

    public function testToStringKeepsAtLeastTwoDecimals(): void
    {
        self::assertSame('21.00', Decimal::of('21')->toString());
        self::assertSame('1.50', Decimal::of('1.5')->toString());
        self::assertSame('1.505', Decimal::of('1.505')->toString());
        self::assertSame('0.0001', Decimal::of('0.0001')->toString());
        self::assertSame('-2.25', Decimal::of('-2.25')->toString());
    }
}
