<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Tests\Unit\Domain\Support;

use Nowo\DocumentExtractKitBundle\Domain\Support\PanMasker;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Card numbers are masked (last four kept) in any text; IBANs, invoice numbers, references and amounts are not.
 */
#[CoversClass(PanMasker::class)]
final class PanMaskerTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function masked(): iterable
    {
        yield 'compact' => ['4111111111111111', '************1111'];
        yield 'spaced in a sentence' => ['Paid with card 4242 4242 4242 4242 on 01/02', 'Paid with card **** **** **** 4242 on 01/02'];
        yield 'hyphens' => ['4111-1111-1111-1111', '****-****-****-1111'];
        yield 'amex 15 digits' => ['AMEX 3782 822463 10005', 'AMEX **** ****** *0005'];
        yield 'after a colon' => ['Card:4111111111111111', 'Card:************1111'];
        yield 'two cards' => ['4111111111111111 and 5555555555554444', '************1111 and ************4444'];
        yield 'nineteen digits' => ['6011000000000000001', '***************0001'];
        yield 'thirteen digits' => ['4222222222222', '*********2222'];
        yield 'next to a spaced IBAN' => ['IBAN ES91 2100 0418 4502 0005 1332 card 4111111111111111', 'IBAN ES91 2100 0418 4502 0005 1332 card ************1111'];
    }

    #[Test]
    #[DataProvider('masked')]
    public function cardNumbersKeepTheirLastFour(string $text, string $expected): void
    {
        self::assertSame($expected, PanMasker::text($text));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function kept(): iterable
    {
        yield 'Spanish IBAN compact' => ['ES9121000418450200051332'];
        yield 'Spanish IBAN spaced' => ['ES91 2100 0418 4502 0005 1332'];
        yield 'German IBAN' => ['DE89370400440532013000'];
        // 60161331926813 passes the Luhn check: only the IBAN check keeps it.
        yield 'IBAN with a Luhn-valid inner run, spaced' => ['GB94 NWBK 6016 1331 9268 13'];
        yield 'IBAN with a Luhn-valid inner run, lower case' => ['iban gb94 nwbk 6016 1331 9268 13'];
        yield 'invoice number with a prefix' => ['INV-4111111111111111'];
        yield 'invoice number with a slash' => ['F2026/4111111111111111'];
        yield 'invoice number glued to letters' => ['A4111111111111111B'];
        yield 'reference with underscore' => ['REF_4111111111111111'];
        yield 'short invoice number' => ['FV-2026-000123'];
        yield 'Luhn-invalid run' => ['4111111111111112'];
        yield 'twelve digits' => ['411111111111'];
        yield 'twenty digits' => ['41111111111111111111'];
        yield 'decimal amount' => ['4111111111111111.00'];
        yield 'decimal with comma' => ['4111111111111111,50'];
        yield 'CUPS' => ['ES0021000000000001RK'];
        yield 'already masked' => ['**** **** **** 4242'];
        yield 'run followed by a hyphenated word' => ['4111111111111111-ABC'];
        yield 'few digits' => ['Total 12.50 EUR'];
    }

    #[Test]
    #[DataProvider('kept')]
    public function otherNumbersAreNotMasked(string $text): void
    {
        self::assertSame($text, PanMasker::text($text));
    }

    #[Test]
    public function payloadsAreMaskedRecursively(): void
    {
        $payload = [
            'number'    => 'INV-2026-1',
            'card'      => '4111111111111111',
            'lines'     => [['description' => 'Card 5555 5555 5555 4444', 'quantity' => '1.00']],
            'confirmed' => true,
            'count'     => 4111111111111111,
            'empty'     => null,
        ];

        self::assertSame([
            'number'    => 'INV-2026-1',
            'card'      => '************1111',
            'lines'     => [['description' => 'Card **** **** **** 4444', 'quantity' => '1.00']],
            'confirmed' => true,
            'count'     => 4111111111111111,
            'empty'     => null,
        ], PanMasker::payload($payload));
    }

    #[Test]
    public function luhn(): void
    {
        self::assertTrue(PanMasker::luhn('4111 1111 1111 1111'));
        self::assertTrue(PanMasker::luhn('60161331926813'));
        self::assertFalse(PanMasker::luhn('4111111111111112'));
    }
}
