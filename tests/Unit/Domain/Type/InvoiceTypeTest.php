<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Tests\Unit\Domain\Type;

use Nowo\DocumentExtractKitBundle\Domain\Type\InvoiceType;
use Nowo\DocumentExtractKitBundle\Tests\Unit\Domain\Fixtures\Dig;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Invoice document type: schema, text finders, validation issues, parties and CSV.
 */
#[CoversClass(InvoiceType::class)]
final class InvoiceTypeTest extends TestCase
{
    private InvoiceType $type;

    protected function setUp(): void
    {
        $this->type = new InvoiceType();
    }

    /** @return array<string, mixed> */
    private function good(): array
    {
        return $this->type->normalise([
            'kind'      => 'invoice', 'number' => 'F-1', 'issue_date' => '2025-03-15', 'due_date' => '2025-04-15', 'currency' => 'EUR',
            'issuer'    => ['name' => 'Acme', 'tax_id' => 'A58818501', 'iban' => 'ES9121000418450200051332'],
            'recipient' => ['name' => 'Bob', 'tax_id' => '12345678Z'],
            'lines'     => [['description' => 'W', 'quantity' => '2', 'unit_price' => '50', 'tax_rate' => '21', 'amount' => '100']],
            'taxes'     => [['rate' => '21', 'base' => '100', 'amount' => '21']],
            'subtotal'  => '100', 'tax_total' => '21', 'total' => '121',
        ]);
    }

    /**
     * @param array<string, mixed> $override
     * @param array<string, float> $engine
     *
     * @return list<string>
     */
    private function codes(array $override, array $engine = []): array
    {
        $payload = Dig::merge($this->good(), $override);

        return $this->type->validate($payload, $engine, 0.8)->codes();
    }

    public function testMetadata(): void
    {
        self::assertSame('invoice', $this->type->name());
        self::assertSame(1, $this->type->schemaVersion());
        self::assertStringContainsString('invoice', $this->type->instructions());
        $schema = $this->type->jsonSchema();
        self::assertSame('object', $schema['type']);
        self::assertContains('corrected_number', Dig::arr($schema, 'required'));
        self::assertContains('lines', array_keys(Dig::arr($schema, 'properties')));
        self::assertContains('lines.*.amount', $this->type->editableFields());
        self::assertContains('issuer.tax_id', $this->type->editableFields());
        self::assertSame(['lines' => 500, 'taxes' => 20], $this->type->editableCollections());
    }

    public function testFindFieldsOnSampleText(): void
    {
        $text = <<<'TXT'
            FACTURA Nº: F-2025/001
            Fecha de factura: 15/03/2025
            Vencimiento: 14/04/2025
            Emisor: ACME SL  CIF A58818501
            IBAN ES91 2100 0418 4502 0005 1332
            Cliente NIF 12345678Z
            Base imponible: 100,00 €
            IVA 21%: 21,00
            Retención IRPF: 15,00
            Total factura: 106,00 €
            TXT;
        $f = $this->type->findFields($text);
        self::assertSame('invoice', $f['kind']);
        self::assertSame('F-2025/001', $f['number']);
        self::assertSame('2025-03-15', $f['issue_date']);
        self::assertSame('2025-04-14', $f['due_date']);
        self::assertSame('EUR', $f['currency']);
        self::assertSame(['tax_id' => 'A58818501', 'iban' => 'ES9121000418450200051332'], $f['issuer']);
        self::assertSame(['tax_id' => '12345678Z'], $f['recipient']);
        self::assertSame('100.00', $f['subtotal']);
        self::assertSame('21.00', $f['tax_total']);
        self::assertSame('15.00', $f['withholding']);
        self::assertSame('106.00', $f['total']);
        self::assertNull($f['order_number']);
        self::assertSame('PO-77', $this->type->findFields("Factura\nSu pedido: PO-77")['order_number']);
        self::assertSame('4500012345', $this->type->findFields("Invoice\nP.O. # 4500012345")['order_number']);
        self::assertSame('A-1', $this->type->findFields('Nº pedido A-1')['order_number']);
        self::assertNull($this->type->findFields('Por favor, pague antes del día 5')['order_number']);
    }

    public function testFindFieldsCreditNoteAndSameDates(): void
    {
        $f = $this->type->findFields("Factura rectificativa\nFecha: 01/02/2025\nVencimiento: 01/02/2025");
        self::assertSame('credit_note', $f['kind']);
        self::assertSame('2025-02-01', $f['issue_date']);
        self::assertNull($f['due_date']);
        self::assertNull($f['number']);
        self::assertSame(['tax_id' => null, 'iban' => null], $f['issuer']);
        self::assertSame(['tax_id' => null], $f['recipient']);
        self::assertSame('credit_note', $this->type->findFields('Credit note')['kind']);
        self::assertSame('credit_note', $this->type->findFields('Abono')['kind']);
    }

    public function testValidInvoiceHasNoIssuesAndHighConfidence(): void
    {
        $report = $this->type->validate($this->good(), [], 0.8);
        self::assertSame([], $report->codes());
        self::assertSame(0.97, $report->fieldConfidence['total']);
        self::assertSame(0.97, $report->fieldConfidence['subtotal']);
        self::assertSame(0.97, $report->fieldConfidence['lines.0.amount']);
        self::assertSame(0.97, $report->fieldConfidence['taxes.0.amount']);
        self::assertSame(0.97, $report->fieldConfidence['issuer.tax_id']);
        self::assertSame(0.97, $report->fieldConfidence['issuer.iban']);
        self::assertSame(0.97, $report->fieldConfidence['recipient.tax_id']);
        self::assertSame(0.8, $report->fieldConfidence['number']);
        self::assertSame(0.0, $report->fieldConfidence['withholding']);
    }

    public function testEngineConfidenceIsUsed(): void
    {
        $report = $this->type->validate($this->good(), ['number' => 0.6], 0.8);
        self::assertSame(0.6, $report->fieldConfidence['number']);
    }

    public function testEmptyPayloadReportsMissingFields(): void
    {
        $codes = $this->type->validate([], [], 0.5)->codes();
        self::assertSame(['FIELD_MISSING', 'FIELD_MISSING', 'FIELD_MISSING', 'CURRENCY_MISSING', 'FIELD_MISSING'], $codes);
    }

    public function testLineAmountMismatch(): void
    {
        $r = $this->type->validate(Dig::merge($this->good(), ['lines' => [['amount' => '90.00']]]), [], 0.8);
        self::assertContains('LINE_AMOUNT_MISMATCH', $r->codes());
        self::assertSame(0.3, $r->fieldConfidence['lines.0.amount']);
    }

    public function testLinesSumMismatch(): void
    {
        self::assertSame(['LINES_SUM_MISMATCH', 'TAX_BASE_MISMATCH', 'TOTAL_MISMATCH'], $this->codes(['subtotal' => '150.00']));
    }

    public function testTaxAmountMismatch(): void
    {
        self::assertContains('TAX_AMOUNT_MISMATCH', $this->codes(['taxes' => [['amount' => '25.00']]]));
    }

    public function testTaxTotalMismatch(): void
    {
        self::assertSame(['TAX_TOTAL_MISMATCH', 'TOTAL_MISMATCH'], $this->codes(['tax_total' => '30.00']));
    }

    public function testTaxBaseMismatchIsAWarning(): void
    {
        $payload             = $this->good();
        $payload['lines']    = [];
        $payload['subtotal'] = '200.00';
        $payload['total']    = '221.00';
        $r                   = $this->type->validate($payload, [], 0.8);
        self::assertSame(['TAX_BASE_MISMATCH'], $r->codes());
        self::assertSame(0, $r->errorCount());
    }

    public function testTotalMismatch(): void
    {
        self::assertSame(['TOTAL_MISMATCH'], $this->codes(['total' => '130.00']));
    }

    public function testTotalWithWithholding(): void
    {
        self::assertSame([], $this->codes(['withholding' => '15.00', 'total' => '106.00']));
    }

    public function testTotalWithoutTaxTotalUsesZero(): void
    {
        $payload              = $this->good();
        $payload['tax_total'] = null;
        $payload['taxes']     = [];
        $payload['total']     = '100.00';
        self::assertSame([], $this->type->validate($payload, [], 0.8)->codes());
    }

    public function testDueBeforeIssue(): void
    {
        self::assertSame(['DUE_BEFORE_ISSUE'], $this->codes(['due_date' => '2025-03-01']));
    }

    public function testCreditNoteWithoutCorrectedNumber(): void
    {
        self::assertSame(['CORRECTED_INVOICE_MISSING'], $this->codes(['kind' => 'credit_note']));
        self::assertSame([], $this->codes(['kind' => 'credit_note', 'corrected_number' => 'F-0']));
    }

    public function testNegativeTotalOnPlainInvoice(): void
    {
        $payload              = $this->good();
        $payload['lines']     = [];
        $payload['taxes']     = [];
        $payload['subtotal']  = '-100.00';
        $payload['tax_total'] = '0.00';
        $payload['total']     = '-100.00';
        $r                    = $this->type->validate($payload, [], 0.8);
        self::assertSame(['NEGATIVE_TOTAL'], $r->codes());
        $payload['kind']             = 'credit_note';
        $payload['corrected_number'] = 'F-0';
        self::assertSame([], $this->type->validate($payload, [], 0.8)->codes());
    }

    public function testIssuerTaxIdMissingAndPartyChecks(): void
    {
        self::assertSame(['FIELD_MISSING'], $this->codes(['issuer' => ['tax_id' => null, 'iban' => null]]));
        self::assertSame(['TAX_ID_INVALID', 'IBAN_INVALID', 'TAX_ID_UNVERIFIED'], $this->codes([
            'issuer'    => ['tax_id' => 'A58818502', 'iban' => 'ES9121000418450200051333'],
            'recipient' => ['tax_id' => 'FR12345678901'],
        ]));
    }

    public function testCurrencyMissing(): void
    {
        self::assertSame(['CURRENCY_MISSING'], $this->codes(['currency' => null]));
    }

    public function testNormaliseAndHydrate(): void
    {
        $n = $this->type->normalise(['number' => ' F 1 ', 'total' => '1.234,50', 'currency' => '€']);
        self::assertSame('F 1', $n['number']);
        self::assertSame('1234.50', $n['total']);
        self::assertSame('EUR', $n['currency']);
        self::assertSame('F 1', $this->type->hydrate($n)->number);
    }

    public function testParties(): void
    {
        $parties = $this->type->parties($this->good());
        self::assertSame(['issuer', 'recipient'], array_keys($parties));
        $only = $this->type->parties(['issuer' => ['name' => 'Solo']]);
        self::assertSame(['issuer'], array_keys($only));
        self::assertSame([], $this->type->parties([]));
    }

    public function testCsv(): void
    {
        $tables = $this->type->csvTables();
        self::assertSame(['header', 'lines', 'taxes'], array_keys($tables));
        $payload = $this->good();
        $header  = $this->type->csvRows('header', $payload);
        self::assertCount(1, $header);
        self::assertSame($tables['header'], array_keys($header[0]));
        self::assertSame('F-1', Dig::at($header, 0, 'number'));
        self::assertSame('A58818501', Dig::at($header, 0, 'issuer_tax_id'));
        self::assertSame('121.00', Dig::at($header, 0, 'total'));
        $lines = $this->type->csvRows('lines', $payload);
        self::assertSame($tables['lines'], array_keys($lines[0]));
        self::assertSame('1', Dig::at($lines, 0, 'position'));
        self::assertSame('100.00', Dig::at($lines, 0, 'amount'));
        $taxes = $this->type->csvRows('taxes', $payload);
        self::assertSame($tables['taxes'], array_keys($taxes[0]));
        self::assertSame([], $this->type->csvRows('nope', $payload));
    }
}
