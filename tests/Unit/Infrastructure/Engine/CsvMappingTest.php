<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Tests\Unit\Infrastructure\Engine;

use InvalidArgumentException;
use Nowo\DocumentExtractKitBundle\Infrastructure\Engine\CsvMapping;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Validation and cell parsing of one bank CSV mapping.
 */
#[CoversClass(CsvMapping::class)]
final class CsvMappingTest extends TestCase
{
    /**
     * @param array<string, int> $columns
     */
    private static function mapping(array $columns = ['date' => 0, 'amount' => 1], string $decimal = ',', string $thousands = '.', string $dateFormat = 'd/m/Y'): CsvMapping
    {
        return new CsvMapping('bank', 'Fecha;Importe', $columns, ';', $decimal, $thousands, $dateFormat, 'EUR', 'ES9121000418450200051332');
    }

    public function testExposesItsSettings(): void
    {
        $mapping = self::mapping(['date' => 0, 'amount' => 1, 'balance' => 2]);

        self::assertSame('bank', $mapping->name);
        self::assertSame('EUR', $mapping->currency);
        self::assertTrue($mapping->has('balance'));
        self::assertFalse($mapping->has('reference'));
    }

    /**
     * @param array<string, int> $columns
     */
    #[DataProvider('invalidMappings')]
    public function testRejectsUnusableMappings(string $header, array $columns, string $delimiter, string $decimal, string $thousands): void
    {
        $this->expectException(InvalidArgumentException::class);

        new CsvMapping('bad', $header, $columns, $delimiter, $decimal, $thousands);
    }

    /**
     * @return iterable<string, array{string, array<string, int>, string, string, string}>
     */
    public static function invalidMappings(): iterable
    {
        $ok = ['date' => 0, 'amount' => 1];
        yield 'blank header' => ['  ', $ok, ',', '.', ''];
        yield 'long delimiter' => ['h', $ok, ';;', '.', ''];
        yield 'long decimal' => ['h', $ok, ',', '..', ''];
        yield 'long thousands' => ['h', $ok, ',', '.', '  '];
        yield 'decimal equals thousand' => ['h', $ok, ',', '.', '.'];
        yield 'unknown column' => ['h', $ok + ['colour' => 2], ',', '.', ''];
        yield 'no date' => ['h', ['amount' => 1], ',', '.', ''];
        yield 'no amount' => ['h', ['date' => 0], ',', '.', ''];
        yield 'only debit' => ['h', ['date' => 0, 'debit' => 1], ',', '.', ''];
    }

    public function testDebitAndCreditColumnsReplaceTheAmountColumn(): void
    {
        $mapping = new CsvMapping('dc', 'h', ['date' => 0, 'debit' => 1, 'credit' => 2]);

        self::assertTrue($mapping->has('debit'));
        self::assertFalse($mapping->has('amount'));
    }

    public function testMatchesHeaderIgnoringBomAndWhitespace(): void
    {
        $mapping = self::mapping();

        self::assertTrue($mapping->matches("\xEF\xBB\xBFFecha;Importe  "));
        self::assertFalse($mapping->matches('Fecha;Total'));
    }

    #[DataProvider('amounts')]
    public function testAmountNormalisation(?string $cell, ?string $expected): void
    {
        self::assertSame($expected, self::mapping()->amount($cell));
    }

    /**
     * @return iterable<string, array{?string, ?string}>
     */
    public static function amounts(): iterable
    {
        yield 'null' => [null, null];
        yield 'plain' => ['25,50', '25.50'];
        yield 'thousands' => ['1.274,50', '1274.50'];
        yield 'negative' => [' -25,50 ', '-25.50'];
        yield 'plus dropped' => ['+3,00', '3.00'];
        yield 'integer' => ['7', '7'];
        yield 'garbage' => ['abc', null];
        yield 'too many decimals' => ['1,23456', null];
        yield 'empty' => ['', null];
    }

    public function testAmountWithoutThousandsSeparator(): void
    {
        $mapping = new CsvMapping('plain', 'h', ['date' => 0, 'amount' => 1]);

        self::assertSame('1234.50', $mapping->amount('1234.50'));
        self::assertNull($mapping->amount('1,234.50'));
    }

    #[DataProvider('dates')]
    public function testDateParsingIsStrict(?string $cell, ?string $expected): void
    {
        self::assertSame($expected, self::mapping()->date($cell));
    }

    /**
     * @return iterable<string, array{?string, ?string}>
     */
    public static function dates(): iterable
    {
        yield 'null' => [null, null];
        yield 'blank' => ['  ', null];
        yield 'valid' => ['05/01/2026', '2026-01-05'];
        yield 'padded' => [' 05/01/2026 ', '2026-01-05'];
        yield 'overflow' => ['32/13/2026', null];
        yield 'rolled over' => ['31/02/2026', null];
        yield 'wrong format' => ['2026-01-05', null];
    }
}
