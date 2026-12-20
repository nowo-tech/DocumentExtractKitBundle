<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Tests\Unit\Domain\Type;

use Nowo\DocumentExtractKitBundle\Domain\Type\UtilityBillType;
use Nowo\DocumentExtractKitBundle\Tests\Unit\Domain\Fixtures\Dig;
use Nowo\DocumentExtractKitBundle\Tests\Unit\Infrastructure\Engine\Fixture;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

use function array_keys;
use function file_get_contents;

/**
 * Utility bill document type: schema, text finders, totals / tax / CUPS validation, parties and CSV (supply address
 * only when configured).
 */
#[CoversClass(UtilityBillType::class)]
final class UtilityBillTypeTest extends TestCase
{
    private UtilityBillType $type;

    protected function setUp(): void
    {
        $this->type = new UtilityBillType();
    }

    /** @return array<string, mixed> */
    private function good(): array
    {
        return $this->type->normalise([
            'supplier'       => ['name' => 'Power SA', 'tax_id' => 'A58818501'],
            'customer'       => ['name' => 'Client', 'tax_id' => '12345678Z', 'iban' => 'ES7620770024003102575766'],
            'number'         => 'UB-1', 'issue_date' => '2026-02-10', 'due_date' => '2026-02-20', 'currency' => 'EUR',
            'supply_address' => 'Street 1', 'supply_point_id' => 'ES0021000000000001RK0F',
            'period_start'   => '2026-01-01', 'period_end' => '2026-01-31', 'consumption' => ['value' => '350', 'unit' => 'kWh'],
            'subtotal'       => '70.00', 'taxes' => [['rate' => '21', 'base' => '70.00', 'amount' => '14.70']], 'tax_total' => '14.70', 'total' => '84.70',
        ]);
    }

    /**
     * @param array<string, mixed> $payload
     *
     * @return list<string>
     */
    private function codes(array $payload): array
    {
        return $this->type->validate($payload, [], 0.8)->codes();
    }

    public function testMetadata(): void
    {
        self::assertSame('utility_bill', $this->type->name());
        self::assertSame(1, $this->type->schemaVersion());
        self::assertStringContainsString('utility bill', $this->type->instructions());
        $schema = $this->type->jsonSchema();
        self::assertSame(['value', 'unit'], Dig::at($schema, 'properties', 'consumption', 'required'));
        self::assertSame('array', Dig::at($schema, 'properties', 'taxes', 'type'));
        self::assertContains('consumption.unit', $this->type->editableFields());
        self::assertContains('supply_address', $this->type->editableFields());
        self::assertSame(['taxes' => 20], $this->type->editableCollections());
    }

    public function testFindFieldsInFixture(): void
    {
        $f = $this->type->findFields((string) file_get_contents(Fixture::path('utility-bill.txt')));
        self::assertSame(['name' => 'Energia Ejemplo SA', 'tax_id' => 'A58818501'], $f['supplier']);
        self::assertSame(['name' => 'Cliente Ejemplo', 'tax_id' => '12345678Z', 'iban' => 'ES7620770024003102575766'], $f['customer']);
        self::assertSame('UB-2026-0042', $f['number']);
        self::assertSame('2026-02-10', $f['issue_date']);
        self::assertSame('2026-02-20', $f['due_date']);
        self::assertSame('EUR', $f['currency']);
        self::assertSame('Calle Ejemplo 1, 28000 Madrid', $f['supply_address']);
        self::assertSame('ES0021000000000001RK0F', $f['supply_point_id']);
        self::assertSame('2026-01-01', $f['period_start']);
        self::assertSame('2026-01-31', $f['period_end']);
        self::assertSame(['value' => '350.00', 'unit' => 'kWh'], $f['consumption']);
        self::assertSame('70.00', $f['subtotal']);
        self::assertSame('14.70', $f['tax_total']);
        self::assertSame('84.70', $f['total']);
        self::assertSame([], $this->codes($this->type->normalise($f)));
    }

    public function testFindFieldsEnglishAndEmpty(): void
    {
        $f = $this->type->findFields("Bill number: W-77\nMeter number: MTR 0099 1234\nWater consumption: 12,5 m³\nBilling period 01/03/2026 - 31/03/2026\nTotal due 40,00 EUR");
        self::assertSame('W-77', $f['number']);
        self::assertSame('MTR00991234', $f['supply_point_id']);
        self::assertSame(['value' => '12.50', 'unit' => 'm³'], $f['consumption']);
        self::assertSame('2026-03-31', $f['period_end']);
        self::assertSame('40.00', $f['total']);
        $empty = $this->type->findFields('nothing');
        self::assertSame(['value' => null, 'unit' => null], $empty['consumption']);
        self::assertNull($empty['period_start']);
        self::assertNull($empty['supply_point_id']);
        self::assertNull($empty['number']);
        self::assertNull($empty['issue_date']);
        self::assertNull(Dig::at($empty, 'supplier', 'name'));
    }

    public function testValidBillConfirmsChecks(): void
    {
        $r = $this->type->validate($this->good(), [], 0.8);
        self::assertSame([], $r->codes());
        foreach (['supply_point_id', 'subtotal', 'tax_total', 'total', 'taxes.0.amount', 'supplier.tax_id', 'customer.tax_id', 'customer.iban'] as $field) {
            self::assertSame(0.97, $r->fieldConfidence[$field], $field);
        }
    }

    public function testEmptyPayload(): void
    {
        self::assertSame(['FIELD_MISSING', 'CURRENCY_MISSING'], $this->codes($this->type->normalise([])));
    }

    public function testTotalsAndTaxes(): void
    {
        $p          = $this->good();
        $p['total'] = '90.00';
        self::assertSame(['TOTAL_MISMATCH'], $this->codes($p));
        $p = Dig::set($this->good(), ['taxes', 0, 'amount'], '15.00');
        self::assertSame(['TAX_AMOUNT_MISMATCH', 'TAX_TOTAL_MISMATCH'], $this->codes($p));
        $p              = $this->good();
        $p['tax_total'] = null;
        $p['total']     = '70.00';
        self::assertSame([], $this->codes($p));
    }

    public function testDatesAndPeriod(): void
    {
        $p             = $this->good();
        $p['due_date'] = '2026-02-01';
        self::assertSame(['DUE_BEFORE_ISSUE'], $this->codes($p));
        $p                 = $this->good();
        $p['period_start'] = '2026-02-01';
        self::assertSame(['PERIOD_INVALID'], $this->codes($p));
    }

    public function testSupplyPointChecks(): void
    {
        $p                    = $this->good();
        $p['supply_point_id'] = 'ES0021000000000001KR0F';
        self::assertSame(['CUPS_INVALID'], $this->codes($p));
        $p['supply_point_id'] = 'METER12345';
        $r                    = $this->type->validate($p, [], 0.8);
        self::assertSame([], $r->codes());
        self::assertSame(0.8, $r->fieldConfidence['supply_point_id']);
    }

    public function testPartyChecks(): void
    {
        $p = Dig::set($this->good(), ['customer', 'iban'], 'ES7620770024003102575767');
        self::assertSame(['IBAN_INVALID'], $this->codes($p));
        $p = Dig::set($this->good(), ['supplier', 'tax_id'], 'A58818502');
        self::assertSame(['TAX_ID_INVALID'], $this->codes($p));
    }

    public function testNormaliseHydrateParties(): void
    {
        self::assertSame('UB-1', $this->type->hydrate($this->good())->number);
        self::assertSame(['supplier', 'customer'], array_keys($this->type->parties($this->good())));
        self::assertSame([], $this->type->parties([]));
    }

    public function testCsvWithoutAddress(): void
    {
        $tables = $this->type->csvTables();
        self::assertSame(['header', 'taxes'], array_keys($tables));
        self::assertNotContains('supply_address', $tables['header']);
        $header = $this->type->csvRows('header', $this->good());
        self::assertSame($tables['header'], array_keys($header[0]));
        self::assertSame('350.00', Dig::at($header, 0, 'consumption_value'));
        self::assertSame('kWh', Dig::at($header, 0, 'consumption_unit'));
        self::assertSame('A58818501', Dig::at($header, 0, 'supplier_tax_id'));
        self::assertNull(Dig::at($this->type->csvRows('header', []), 0, 'consumption_value'));
        $rows = $this->type->csvRows('taxes', $this->good());
        self::assertSame($tables['taxes'], array_keys($rows[0]));
        self::assertSame('14.70', Dig::at($rows, 0, 'amount'));
        self::assertSame([], $this->type->csvRows('x', []));
    }

    public function testCsvWithAddress(): void
    {
        $type   = new UtilityBillType(true);
        $tables = $type->csvTables();
        self::assertContains('supply_address', $tables['header']);
        $header = $type->csvRows('header', $this->good());
        self::assertSame($tables['header'], array_keys($header[0]));
        self::assertSame('Street 1', Dig::at($header, 0, 'supply_address'));
    }
}
