<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Tests\Unit\Domain\Type;

use Nowo\DocumentExtractKitBundle\Domain\Document\Party;
use Nowo\DocumentExtractKitBundle\Domain\Support\Decimal;
use Nowo\DocumentExtractKitBundle\Domain\Type\AbstractDocumentType;
use Nowo\DocumentExtractKitBundle\Domain\Validation\Issue;
use Nowo\DocumentExtractKitBundle\Tests\Unit\Domain\Type\Fixtures\TypeHarness;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Shared helpers of the document types: confidence, validators, text finders and CSV cells.
 */
#[CoversClass(AbstractDocumentType::class)]
final class AbstractDocumentTypeTest extends TestCase
{
    private TypeHarness $h;

    protected function setUp(): void
    {
        $this->h = new TypeHarness();
    }

    public function testNoRowListIsEditableByDefault(): void
    {
        self::assertSame([], $this->h->editableCollections());
    }

    public function testBaseConfidenceFlattensAndClamps(): void
    {
        $out = $this->h->xBase(['a' => 'x', 'n' => null, 'p' => ['q' => 'y', 'r' => ['s' => 'z']], 'hi' => 'v', 'lo' => 'w'], ['a' => 0.8, 'p.q' => 0.4, 'hi' => 7.0, 'lo' => -3.0], 0.5);
        self::assertSame(['a' => 0.8, 'n' => 0.0, 'p.q' => 0.4, 'p.r.s' => 0.5, 'hi' => 1.0, 'lo' => 0.0], $out);
    }

    public function testConfirmOnlyRaisesKnownNonZeroFields(): void
    {
        $out = $this->h->xConfirm(['a' => 0.5, 'b' => 0.0, 'c' => 0.99], ['a', 'b', 'c', 'missing']);
        self::assertSame(['a' => 0.97, 'b' => 0.0, 'c' => 0.99], $out);
    }

    public function testTolerance(): void
    {
        self::assertSame('0.01', $this->h->xTolerance(0)->format());
        self::assertSame('0.03', $this->h->xTolerance(3)->format());
        self::assertSame('0.05', $this->h->xTolerance(99)->format());
    }

    public function testDecimalHelper(): void
    {
        self::assertInstanceOf(Decimal::class, $this->h->xDecimal(['a' => '1.5'], 'a'));
        self::assertNull($this->h->xDecimal(['a' => '1,5'], 'a'));
        self::assertNull($this->h->xDecimal(['a' => 5], 'a'));
        self::assertNull($this->h->xDecimal([], 'a'));
    }

    public function testCheckParty(): void
    {
        $conf   = ['r.tax_id' => 0.5, 'r.iban' => 0.5];
        $issues = $this->h->xCheckParty(new Party(taxId: '12345678Z', iban: 'ES9121000418450200051332'), 'r', $conf);
        self::assertSame([], $issues);
        self::assertSame(['r.tax_id' => 0.97, 'r.iban' => 0.97], $conf);

        $conf   = [];
        $issues = $this->h->xCheckParty(new Party(taxId: '12345678A', iban: 'ES9121000418450200051333'), 'r', $conf);
        self::assertSame(['TAX_ID_INVALID', 'IBAN_INVALID'], array_map(static fn (Issue $i): string => $i->code, $issues));
        self::assertSame('r.tax_id', $issues[0]->field);

        $issues = $this->h->xCheckParty(new Party(taxId: 'FR12345678901'), 'r', $conf);
        self::assertSame('TAX_ID_UNVERIFIED', $issues[0]->code);
        self::assertSame('warning', $issues[0]->severity->value);

        self::assertSame([], $this->h->xCheckParty(new Party(), 'r', $conf));
    }

    public function testCell(): void
    {
        self::assertNull($this->h->xCell(null));
        self::assertNull($this->h->xCell([1]));
        self::assertSame('1', $this->h->xCell(true));
        self::assertSame('0', $this->h->xCell(false));
        self::assertSame('12', $this->h->xCell(12));
        self::assertSame('1.5', $this->h->xCell(1.5));
        self::assertSame('x', $this->h->xCell('x'));
    }

    public function testPartyCells(): void
    {
        self::assertSame(
            ['p_name' => 'A', 'p_tax_id' => null, 'p_iban' => null, 'p_email' => 'a@b.test', 'p_country' => null],
            $this->h->xPartyCells(['p' => ['name' => 'A', 'email' => 'a@b.test']], 'p'),
        );
        self::assertSame(['p_name' => null, 'p_tax_id' => null, 'p_iban' => null, 'p_email' => null, 'p_country' => null], $this->h->xPartyCells(['p' => 'str'], 'p'));
    }

    public function testFindTaxIds(): void
    {
        self::assertSame(['A58818501', '12345678Z', 'X1234567L'], $this->h->xTaxIds('CIF a-58818501, NIF 12345678-z; NIE X1234567L y otra vez 12345678Z'));
        self::assertSame(['ESB12345678'], $this->h->xTaxIds('ESB12345678'));
        self::assertSame([], $this->h->xTaxIds('no ids here 123'));
    }

    public function testFindIban(): void
    {
        self::assertSame('ES9121000418450200051332', $this->h->xIban("Pay to es91 2100 0418 4502 0005 1332\nplease"));
        self::assertNull($this->h->xIban('ES91 2100 0418 4502 0005 1333'));
        self::assertNull($this->h->xIban('nothing'));
        self::assertSame('GB82WEST12345698765432', $this->h->xIban("ES00 0000 0000 0000 0000 0000\nGB82 WEST 1234 5698 7654 32"));
    }

    public function testFindAmountAfter(): void
    {
        self::assertSame('1234.56', $this->h->xAmount("Total: 1.234,56 €\n", 'total'));
        self::assertSame('5.00', $this->h->xAmount('Total 5', 'total'));
        self::assertSame('-12.50', $this->h->xAmount('Saldo: -12,50', 'saldo'));
        self::assertSame('9.00', $this->h->xAmount("Total 1,00\nTotal 9,00", 'total'));
        self::assertNull($this->h->xAmount('Total: n/a', 'total'));
        self::assertNull($this->h->xAmount('nothing', 'total'));
        self::assertNull($this->h->xAmount('Total: 1.234', 'total'));
    }

    public function testFindDate(): void
    {
        self::assertSame('2025-03-15', $this->h->xDate('Fecha: 15/03/2025'));
        self::assertSame('2025-04-01', $this->h->xDate('Emitida 2025-03-15, vence: 01-04-2025', 'vence'));
        self::assertSame('2025-03-15', $this->h->xDate('Emitida 2025-03-15', 'vence'));
        self::assertNull($this->h->xDate('no dates'));
        self::assertNull($this->h->xDate('99/99/2025'));
    }

    public function testFindCurrency(): void
    {
        self::assertSame('EUR', $this->h->xCurrency('Total 5 €'));
        self::assertSame('EUR', $this->h->xCurrency('Total 5 EUR'));
        self::assertSame('USD', $this->h->xCurrency('Total $5'));
        self::assertSame('USD', $this->h->xCurrency('USD 5'));
        self::assertSame('GBP', $this->h->xCurrency('£5'));
        self::assertSame('GBP', $this->h->xCurrency('5 GBP'));
        self::assertNull($this->h->xCurrency('five'));
    }

    public function testListRows(): void
    {
        $rows = $this->h->xRows(['l' => [['a' => 1, 'b' => true], 'junk', ['a' => 'z']]], 'l', ['a', 'b']);
        self::assertSame([
            ['position' => '1', 'a' => '1', 'b' => '1'],
            ['position' => '2', 'a' => null, 'b' => null],
            ['position' => '3', 'a' => 'z', 'b' => null],
        ], $rows);
        self::assertSame([], $this->h->xRows([], 'l', ['a']));
        self::assertSame([], $this->h->xRows(['l' => 'x'], 'l', ['a']));
    }

    public function testSum(): void
    {
        self::assertNull($this->h->xSum([], 'v'));
        self::assertSame('3.50', $this->h->xSum([['v' => '1.25'], ['v' => '2.25']], 'v')?->format());
        self::assertNull($this->h->xSum([['v' => '1'], ['v' => null]], 'v'));
        self::assertNull($this->h->xSum(['junk'], 'v'));
    }

    public function testCountAndItems(): void
    {
        self::assertSame(2, $this->h->xCount(['l' => [1, 2]], 'l'));
        self::assertSame(0, $this->h->xCount(['l' => 'x'], 'l'));
        self::assertSame(0, $this->h->xCount([], 'l'));
        self::assertSame([['a' => 1], []], $this->h->xItems(['l' => [5 => ['a' => 1], 7 => 'junk']], 'l'));
        self::assertSame([], $this->h->xItems(['l' => 3], 'l'));
    }
}
