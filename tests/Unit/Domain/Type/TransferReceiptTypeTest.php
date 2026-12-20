<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Tests\Unit\Domain\Type;

use Nowo\DocumentExtractKitBundle\Domain\Type\TransferReceiptType;
use Nowo\DocumentExtractKitBundle\Domain\Validation\Issue;
use Nowo\DocumentExtractKitBundle\Tests\Unit\Domain\Fixtures\Dig;
use Nowo\DocumentExtractKitBundle\Tests\Unit\Infrastructure\Engine\Fixture;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

use function array_keys;
use function array_map;
use function date;
use function file_get_contents;
use function strtotime;

/**
 * Transfer receipt document type: schema, text finders, amount / date / IBAN / BIC validation, parties and CSV.
 */
#[CoversClass(TransferReceiptType::class)]
final class TransferReceiptTypeTest extends TestCase
{
    private TransferReceiptType $type;

    protected function setUp(): void
    {
        $this->type = new TransferReceiptType(new MockClock('2026-01-20 23:30:00', 'Europe/Madrid'));
    }

    /** @return array<string, mixed> */
    private function good(): array
    {
        return $this->type->normalise([
            'ordering_party'  => ['name' => 'Payer SL', 'tax_id' => 'B12345674', 'iban' => 'ES9121000418450200051332'],
            'beneficiary'     => ['name' => 'Payee GmbH', 'iban' => 'DE89370400440532013000', 'bic' => 'DEMODEFFXXX'],
            'amount'          => '1250.00', 'currency' => 'EUR', 'execution_date' => '2026-01-15',
            'remittance_info' => 'Invoice F-2026-001', 'end_to_end_id' => 'E2E-2026-0001', 'scheme' => 'sepa_ct',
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
        self::assertSame('transfer_receipt', $this->type->name());
        self::assertSame(TransferReceiptType::NAME, $this->type->name());
        self::assertSame(1, $this->type->schemaVersion());
        self::assertStringContainsString('transfer receipt', $this->type->instructions());
        $schema = $this->type->jsonSchema();
        self::assertSame(['ordering_party', 'beneficiary', 'amount', 'currency', 'execution_date', 'remittance_info', 'end_to_end_id', 'scheme'], array_keys(Dig::arr($schema, 'properties')));
        self::assertSame(['name', 'tax_id', 'iban', 'email', 'country', 'bic'], Dig::at($schema, 'properties', 'beneficiary', 'required'));
        self::assertFalse(Dig::at($schema, 'properties', 'beneficiary', 'additionalProperties'));
        self::assertContains('beneficiary.bic', $this->type->editableFields());
        self::assertSame([], $this->type->editableCollections());
    }

    public function testFindFieldsInFixture(): void
    {
        $f = $this->type->findFields((string) file_get_contents(Fixture::path('transfer-receipt.txt')));
        self::assertSame(['name' => 'Empresa Ejemplo SL', 'iban' => 'ES9121000418450200051332', 'tax_id' => 'B12345674'], $f['ordering_party']);
        self::assertSame(['name' => 'Proveedor Demo GmbH', 'iban' => 'DE89370400440532013000', 'tax_id' => null, 'bic' => 'DEMODEFFXXX'], $f['beneficiary']);
        self::assertSame('1250.00', $f['amount']);
        self::assertSame('EUR', $f['currency']);
        self::assertSame('2026-01-15', $f['execution_date']);
        self::assertSame('Factura F-2026-001', $f['remittance_info']);
        self::assertSame('E2E-2026-0001', $f['end_to_end_id']);
        self::assertSame('sepa_ct', $f['scheme']);
        self::assertSame([], $this->codes($this->type->normalise($f)));
    }

    public function testFindFieldsEnglishAndEmpty(): void
    {
        $f = $this->type->findFields("SEPA Instant transfer\nPayer: Acme Ltd\nPayee: Demo BV\nPayee account DE89 3704 0044 0532 0130 00\nSWIFT/BIC... no\nAmount: 10.00 EUR\nEnd-to-end ID: ABC/1\nRemittance information: Rent");
        self::assertSame('Acme Ltd', Dig::at($f, 'ordering_party', 'name'));
        self::assertSame('Demo BV', Dig::at($f, 'beneficiary', 'name'));
        self::assertSame('DE89370400440532013000', Dig::at($f, 'beneficiary', 'iban'));
        self::assertNull(Dig::at($f, 'beneficiary', 'bic'));
        self::assertSame('ABC/1', $f['end_to_end_id']);
        self::assertSame('Rent', $f['remittance_info']);
        self::assertSame('sepa_inst', $f['scheme']);

        $empty = $this->type->findFields('nothing');
        self::assertSame(['name' => null], $empty['ordering_party']);
        self::assertSame(['name' => null, 'bic' => null], $empty['beneficiary']);
        self::assertNull($empty['end_to_end_id']);
        self::assertNull($empty['scheme']);
    }

    public function testValidReceiptConfirmsChecks(): void
    {
        $r = $this->type->validate($this->good(), [], 0.8);
        self::assertSame([], $r->codes());
        self::assertSame(0.97, $r->fieldConfidence['beneficiary.bic']);
        self::assertSame(0.97, $r->fieldConfidence['beneficiary.iban']);
        self::assertSame(0.97, $r->fieldConfidence['ordering_party.iban']);
        self::assertSame(0.97, $r->fieldConfidence['ordering_party.tax_id']);
        self::assertSame(0.8, $r->fieldConfidence['amount']);
    }

    public function testEmptyPayload(): void
    {
        $r = $this->type->validate($this->type->normalise([]), [], 0.8);
        self::assertSame(['FIELD_MISSING', 'FIELD_MISSING', 'CURRENCY_MISSING', 'FIELD_MISSING'], $r->codes());
        self::assertSame(['amount', 'execution_date', 'currency', 'beneficiary.iban'], array_map(static fn (Issue $i): string => $i->field, $r->issues));
        self::assertSame('warning', $r->issues[3]->severity->value);
    }

    public function testAmountNotPositive(): void
    {
        $p           = $this->good();
        $p['amount'] = '0.00';
        self::assertSame(['AMOUNT_NOT_POSITIVE'], $this->codes($p));
        $p['amount'] = '-5.00';
        self::assertSame(['AMOUNT_NOT_POSITIVE'], $this->codes($p));
    }

    public function testDateInFutureUsesClockTimeZone(): void
    {
        $p                   = $this->good();
        $p['execution_date'] = '2026-01-20';
        self::assertSame([], $this->codes($p));
        $p['execution_date'] = '2026-01-21';
        self::assertSame(['DATE_IN_FUTURE'], $this->codes($p));
        // 23:30 in Madrid is already the 21st in Tokyo.
        $tokyo = new TransferReceiptType((new MockClock('2026-01-20 23:30:00', 'Europe/Madrid'))->withTimeZone('Asia/Tokyo'));
        self::assertSame([], $tokyo->validate($p, [], 0.8)->codes());
        $p['execution_date'] = '2026-01-22';
        self::assertSame(['DATE_IN_FUTURE'], $tokyo->validate($p, [], 0.8)->codes());
    }

    public function testSystemClockByDefault(): void
    {
        $type                = new TransferReceiptType();
        $p                   = $this->good();
        $p['execution_date'] = date('Y-m-d', strtotime('+2 days'));
        self::assertSame(['DATE_IN_FUTURE'], $type->validate($p, [], 0.8)->codes());
    }

    public function testBicAndIbanChecks(): void
    {
        $p = Dig::set($this->good(), ['beneficiary', 'bic'], 'DEMOZZFFXXX');
        self::assertSame(['BIC_INVALID'], $this->codes($p));
        $p = Dig::set($this->good(), ['beneficiary', 'bic'], null);
        $r = $this->type->validate($p, [], 0.8);
        self::assertSame([], $r->codes());
        self::assertSame(0.0, $r->fieldConfidence['beneficiary.bic']);
        $p = Dig::set($this->good(), ['beneficiary', 'iban'], 'DE89370400440532013001');
        self::assertSame(['IBAN_INVALID'], $this->codes($p));
        $p = Dig::set($this->good(), ['ordering_party', 'iban'], 'ES9121000418450200051333');
        self::assertSame(['IBAN_INVALID'], $this->codes($p));
        $p = Dig::set($this->good(), ['ordering_party', 'tax_id'], 'B12345675');
        self::assertSame(['TAX_ID_INVALID'], $this->codes($p));
    }

    public function testNormaliseHydrateParties(): void
    {
        self::assertSame('DEMODEFFXXX', $this->type->hydrate($this->good())->beneficiaryBic);
        self::assertSame(['ordering_party', 'beneficiary'], array_keys($this->type->parties($this->good())));
        self::assertSame('Payee GmbH', $this->type->parties($this->good())['beneficiary']->name);
        self::assertSame([], $this->type->parties([]));
    }

    public function testCsv(): void
    {
        $tables = $this->type->csvTables();
        self::assertSame(['header'], array_keys($tables));
        $header = $this->type->csvRows('header', $this->good());
        self::assertSame($tables['header'], array_keys($header[0]));
        self::assertSame('Payer SL', Dig::at($header, 0, 'ordering_party_name'));
        self::assertSame('DE89370400440532013000', Dig::at($header, 0, 'beneficiary_iban'));
        self::assertSame('DEMODEFFXXX', Dig::at($header, 0, 'beneficiary_bic'));
        self::assertSame('1250.00', Dig::at($header, 0, 'amount'));
        self::assertSame('sepa_ct', Dig::at($header, 0, 'scheme'));
        self::assertNull(Dig::at($this->type->csvRows('header', []), 0, 'beneficiary_bic'));
        self::assertSame([], $this->type->csvRows('movements', $this->good()));
    }
}
