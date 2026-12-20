<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Tests\Unit\Domain\Type;

use Nowo\DocumentExtractKitBundle\Domain\Type\ReceiptType;
use Nowo\DocumentExtractKitBundle\Tests\Unit\Domain\Fixtures\Dig;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Receipt document type: schema, text finders, validation issues, parties and CSV.
 */
#[CoversClass(ReceiptType::class)]
final class ReceiptTypeTest extends TestCase
{
    private ReceiptType $type;

    protected function setUp(): void
    {
        $this->type = new ReceiptType();
    }

    /** @return array<string, mixed> */
    private function good(): array
    {
        return $this->type->normalise([
            'merchant'  => ['name' => 'Shop', 'tax_id' => 'A58818501'],
            'number'    => 'T-1', 'date' => '2025-03-15', 'currency' => 'EUR',
            'lines'     => [['description' => 'Coffee', 'quantity' => '2', 'unit_price' => '1.5', 'amount' => '3']],
            'taxes'     => [['rate' => '10', 'base' => '2.73', 'amount' => '0.27']],
            'tax_total' => '0.27', 'total' => '3', 'payment_method' => 'card',
        ]);
    }

    /**
     * @param array<string, mixed> $override
     *
     * @return list<string>
     */
    private function codes(array $override): array
    {
        return $this->type->validate(Dig::merge($this->good(), $override), [], 0.8)->codes();
    }

    public function testMetadata(): void
    {
        self::assertSame('receipt', $this->type->name());
        self::assertSame(1, $this->type->schemaVersion());
        self::assertStringContainsString('receipt', $this->type->instructions());
        $schema = $this->type->jsonSchema();
        self::assertSame(['merchant', 'number', 'date', 'currency', 'lines', 'taxes', 'tax_total', 'total', 'payment_method'], $schema['required']);
        $lineProps = Dig::at($schema, 'properties', 'lines', 'items', 'properties');
        self::assertStringContainsString('including tax', Dig::str($lineProps, 'amount', 'description'));
        self::assertStringContainsString('including tax', Dig::str($lineProps, 'unit_price', 'description'));
        self::assertContains('merchant.tax_id', $this->type->editableFields());
        self::assertSame(['lines' => 500, 'taxes' => 20], $this->type->editableCollections());
    }

    public function testFindFields(): void
    {
        $text = "TICKET: 000123\nSUPERMERCADO SA CIF A58818501\nFecha: 15/03/2025\nIVA 10%: 0,27\nTotal a pagar: 3,00 €\nPago con tarjeta VISA";
        $f    = $this->type->findFields($text);
        self::assertSame(['tax_id' => 'A58818501'], $f['merchant']);
        self::assertSame('000123', $f['number']);
        self::assertSame('2025-03-15', $f['date']);
        self::assertSame('EUR', $f['currency']);
        self::assertSame('0.27', $f['tax_total']);
        self::assertSame('3.00', $f['total']);
        self::assertSame('card', $f['payment_method']);
        self::assertSame('cash', $this->type->findFields('Pagado en efectivo')['payment_method']);
        self::assertSame('cash', $this->type->findFields('cash')['payment_method']);
        $empty = $this->type->findFields('hello');
        self::assertNull($empty['payment_method']);
        self::assertNull($empty['number']);
        self::assertNull(Dig::at($empty, 'merchant', 'tax_id'));
    }

    public function testValidReceipt(): void
    {
        $r = $this->type->validate($this->good(), [], 0.8);
        self::assertSame([], $r->codes());
        self::assertSame(0.97, $r->fieldConfidence['total']);
        self::assertSame(0.97, $r->fieldConfidence['tax_total']);
        self::assertSame(0.97, $r->fieldConfidence['lines.0.amount']);
        self::assertSame(0.97, $r->fieldConfidence['taxes.0.amount']);
        self::assertSame(0.97, $r->fieldConfidence['merchant.tax_id']);
    }

    public function testMissingFields(): void
    {
        self::assertSame(['FIELD_MISSING', 'FIELD_MISSING', 'CURRENCY_MISSING'], $this->type->validate([], [], 0.5)->codes());
    }

    public function testLineAndSumMismatch(): void
    {
        self::assertContains('LINE_AMOUNT_MISMATCH', $this->codes(['lines' => [['amount' => '9.00']]]));
        self::assertContains('LINES_SUM_MISMATCH', $this->codes(['total' => '5.00']));
    }

    public function testTaxMismatches(): void
    {
        self::assertContains('TAX_AMOUNT_MISMATCH', $this->codes(['taxes' => [['amount' => '0.50']]]));
        self::assertContains('TAX_TOTAL_MISMATCH', $this->codes(['tax_total' => '0.50']));
    }

    public function testTaxExceedsTotal(): void
    {
        $payload              = $this->good();
        $payload['lines']     = [];
        $payload['taxes']     = [];
        $payload['tax_total'] = '5.00';
        self::assertSame(['TAX_EXCEEDS_TOTAL'], $this->type->validate($payload, [], 0.8)->codes());
        $payload['total'] = '-1.00';
        self::assertSame([], $this->type->validate($payload, [], 0.8)->codes());
    }

    public function testMerchantChecks(): void
    {
        self::assertSame(['TAX_ID_INVALID'], $this->codes(['merchant' => ['tax_id' => 'A58818502']]));
    }

    public function testNormaliseHydrateParties(): void
    {
        self::assertSame('card', $this->good()['payment_method']);
        self::assertSame('T-1', $this->type->hydrate($this->good())->number);
        self::assertSame(['merchant'], array_keys($this->type->parties($this->good())));
        self::assertSame([], $this->type->parties([]));
    }

    public function testCsv(): void
    {
        $tables = $this->type->csvTables();
        self::assertSame(['header', 'lines', 'taxes'], array_keys($tables));
        $header = $this->type->csvRows('header', $this->good());
        self::assertSame($tables['header'], array_keys($header[0]));
        self::assertSame('card', Dig::at($header, 0, 'payment_method'));
        self::assertSame('Shop', Dig::at($header, 0, 'merchant_name'));
        $lines = $this->type->csvRows('lines', $this->good());
        self::assertSame($tables['lines'], array_keys($lines[0]));
        self::assertSame('Coffee', Dig::at($lines, 0, 'description'));
        $taxes = $this->type->csvRows('taxes', $this->good());
        self::assertSame($tables['taxes'], array_keys($taxes[0]));
        self::assertSame([], $this->type->csvRows('x', []));
    }
}
