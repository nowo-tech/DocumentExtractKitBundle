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
        yield 'PAN + expiry' => ['4111 1111 1111 1111 12/26', '**** **** **** 1111 12/26'];
        yield 'compact PAN + expiry digits' => ['4111111111111111 0526', '************1111 0526'];
        yield 'PAN + CVV' => ['Card 4111 1111 1111 1111 123', 'Card **** **** **** 1111 123'];
        // The longest Luhn-valid window wins: when the card and its trailing group also pass (one time in ten), both
        // are masked as one number and the last four shown are the window's.
        yield 'PAN + CVV, longer window valid' => ['Card 5555 5555 5555 4444 737', 'Card **** **** **** ***4 737'];
        yield 'PAN + amount' => ['4111111111111111 25.00 EUR', '************1111 25.00 EUR'];
        yield 'PAN + date' => ['5555555555554444 20/11/2026', '************4444 20/11/2026'];
        yield '4-4-4-4 with a trailing group' => ['4242 4242 4242 4242 0001', '**** **** **** 4242 0001'];
        yield 'amex 4-6-5 + CVV' => ['3782 822463 10005 1234', '**** ****** *0005 1234'];
        yield 'amex 4-6-5 + expiry, longer window valid' => ['3782 822463 10005 0927', '**** ****** ***** 0927'];
        yield 'dashes + trailing group' => ['4111-1111-1111-1111 123', '****-****-****-1111 123'];
        yield 'amount before the PAN' => ['12.50 4111 1111 1111 1111', '12.50 **** **** **** 1111'];
        yield 'two compact cards in one chain' => ['4111111111111111 5555555555554444', '************1111 ************4444'];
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
        // Digits next to other digits that are not cards (a window that is only part of its chain must start with 2-6).
        yield 'Spanish account number 4-4-2-10' => ['2100 0418 45 0200051332'];
        yield 'phone and postal code' => ['Tel 900 123 456 28001 Madrid'];
        yield 'date digits then a reference' => ['2026 11 20 0418450200051332'];
        yield 'reference starting with 0 before an expiry' => ['0000000000000000 12/26'];
        yield 'reference starting with 7 before a CVV' => ['7000000000000006 123'];
        yield 'spaced IBAN then digits' => ['ES91 2100 0418 4502 0005 1332 25'];
        yield 'IBAN then a card-like amount' => ['DE89370400440532013000 4111'];
        yield 'BIC and CUPS with digits after' => ['CAIXESBBXXX ES0021000000000001RK 2026'];
        yield 'end-to-end id' => ['E2E-2026-4111111111111111'];
        yield 'invoice number with a trailing group' => ['INV-4111111111111111 12'];
        yield 'hyphen-joined id after digits' => ['2026-4111111111111111'];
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
