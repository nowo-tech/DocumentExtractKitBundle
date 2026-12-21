<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Tests\Unit\Domain\Support;

use Nowo\DocumentExtractKitBundle\Domain\Support\PanMasker;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionClassConstant;
use ReflectionMethod;

use function mb_chr;
use function sprintf;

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
        // ZNT-L5: Unicode digits and dashes are read as their ASCII forms first.
        yield 'full-width digits' => ["\u{FF14}\u{FF11}\u{FF11}\u{FF11}\u{FF11}\u{FF11}\u{FF11}\u{FF11}\u{FF11}\u{FF11}\u{FF11}\u{FF11}\u{FF11}\u{FF11}\u{FF11}\u{FF11}", '************1111'];
        yield 'Arabic-Indic digits, spaced' => ["\u{0664}\u{0661}\u{0661}\u{0661} \u{0661}\u{0661}\u{0661}\u{0661} \u{0661}\u{0661}\u{0661}\u{0661} \u{0661}\u{0661}\u{0661}\u{0661}", '**** **** **** 1111'];
        yield 'extended Arabic-Indic digits' => ["\u{06F5}\u{06F5}\u{06F5}\u{06F5}\u{06F5}\u{06F5}\u{06F5}\u{06F5}\u{06F5}\u{06F5}\u{06F5}\u{06F5}\u{06F4}\u{06F4}\u{06F4}\u{06F4}", '************4444'];
        yield 'Devanagari digits' => ["\u{096A}\u{0968}\u{096A}\u{0968}\u{096A}\u{0968}\u{096A}\u{0968}\u{096A}\u{0968}\u{096A}\u{0968}\u{096A}\u{0968}\u{096A}\u{0968}", '************4242'];
        yield 'mathematical digits (a range of fifty)' => ["\u{1D7DC}\u{1D7D9}\u{1D7D9}\u{1D7D9}\u{1D7D9}\u{1D7D9}\u{1D7D9}\u{1D7D9}\u{1D7D9}\u{1D7D9}\u{1D7D9}\u{1D7D9}\u{1D7D9}\u{1D7D9}\u{1D7D9}\u{1D7D9}", '************1111'];
        yield 'mixed digits' => ["4111 \u{FF11}\u{FF11}\u{FF11}\u{FF11} 1111 1111", '**** **** **** 1111'];
        yield 'en dash 4-4-4-4' => ["4111\u{2013}1111\u{2013}1111\u{2013}1111", '****-****-****-1111'];
        yield 'em dash 4-4-4-4' => ["5555\u{2014}5555\u{2014}5555\u{2014}4444", '****-****-****-4444'];
        yield 'minus sign 4-4-4-4' => ["4242\u{2212}4242\u{2212}4242\u{2212}4242", '****-****-****-4242'];
        yield 'non-breaking hyphen 4-4-4-4' => ["4111\u{2011}1111\u{2011}1111\u{2011}1111", '****-****-****-1111'];
        yield 'en dash 4-4-4-4-3' => ["6011\u{2013}0000\u{2013}0000\u{2013}0000\u{2013}001", '****-****-****-***0-001'];
        yield 'en dash in a sentence with other text' => ["Tarjeta 4111\u{2013}1111\u{2013}1111\u{2013}1111 \u{2013} 25,00 \u{20AC}", "Tarjeta ****-****-****-1111 \u{2013} 25,00 \u{20AC}"];
        // ZNT-v-I1: a dash after a word is not folded, so it never glues the card to the word.
        yield 'brand, en dash, spaced card' => ["VISA\u{2013}4111 1111 1111 1111", "VISA\u{2013}**** **** **** 1111"];
        // Only the ASCII hyphen glues a run to a word; after a Unicode dash the run is masked (the safe side).
        yield 'en dash after a word, compact run' => ["INV\u{2013}4111111111111111", "INV\u{2013}************1111"];
        yield 'brand, em dash, compact card' => ["MC\u{2014}5555555555554444", "MC\u{2014}************4444"];
        yield 'full-width digits around an en dash' => ["\u{FF14}\u{FF11}\u{FF11}\u{FF11}\u{2013}\u{FF11}\u{FF11}\u{FF11}\u{FF11}\u{2013}1111\u{2013}1111", '****-****-****-1111'];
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
        // ZNT-L5: a text with Unicode digits or dashes but no card number is returned exactly as it was.
        yield 'full-width digits, no card' => ["\u{FF11}\u{FF12}\u{FF13}\u{FF14}\u{FF15}\u{FF16}\u{FF17}\u{FF18}\u{FF19}\u{FF10}\u{FF11}\u{FF12}\u{FF13}"];
        yield 'Arabic-Indic date range' => ["\u{0662}\u{0660}\u{0662}\u{0666}\u{2013}\u{0662}\u{0660}\u{0662}\u{0667} \u{0661}\u{0662}\u{0663}\u{0664}\u{0665}\u{0666}\u{0667}\u{0668}\u{0669}"];
        yield 'en dash Luhn-invalid' => ["4111\u{2013}1111\u{2013}1111\u{2013}1112"];
        yield 'not valid UTF-8' => ["\xFF 4111\u{2013}1111\u{2013}1111\u{2013}1111"];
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

    #[Test]
    public function everyNonAsciiDigitRunIsInTheTableOrFoundByWalkingBack(): void
    {
        $value = new ReflectionMethod(PanMasker::class, 'digitValue');
        $runs  = new ReflectionClassConstant(PanMasker::class, 'DIGIT_RUNS');
        foreach ((array) $runs->getValue() as $first => $length) {
            self::assertIsInt($first);
            self::assertIsInt($length);
            self::assertSame(9, $value->invoke(null, mb_chr($first + 9, 'UTF-8')), sprintf('U+%X', $first));
            self::assertSame(7, $value->invoke(null, mb_chr($first + $length - 3, 'UTF-8')));
        }
        self::assertSame(3, $value->invoke(null, "\u{0663}", []), 'Arabic-Indic three, without the table');
        self::assertSame(5, $value->invoke(null, "\u{1D7D3}", []), 'mathematical bold five, without the table');
        self::assertSame('************1111', PanMasker::text("\u{0664}\u{0661}\u{0661}\u{0661}111111111111"), 'wide digits read through the table');
    }
}
