<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Tests\Unit\Infrastructure\Engine;

use ArrayIterator;
use Nowo\DocumentExtractKitBundle\Domain\Exception\EngineDeclinedException;
use Nowo\DocumentExtractKitBundle\Domain\Model\TenantId;
use Nowo\DocumentExtractKitBundle\Domain\Type\BankStatementType;
use Nowo\DocumentExtractKitBundle\Infrastructure\Engine\CsvMapping;
use Nowo\DocumentExtractKitBundle\Infrastructure\Engine\CsvStatementParser;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Mapping-driven reading of bank CSV exports.
 */
#[CoversClass(CsvStatementParser::class)]
final class CsvStatementParserTest extends TestCase
{
    private static function signed(): CsvMapping
    {
        return new CsvMapping(
            'signed',
            'Fecha;Concepto;Referencia;Importe;Saldo',
            ['date' => 0, 'description' => 1, 'reference' => 2, 'amount' => 3, 'balance' => 4],
            ';',
            ',',
            '.',
            'd/m/Y',
            'EUR',
            'ES9121000418450200051332',
        );
    }

    private static function split(): CsvMapping
    {
        return new CsvMapping('split', 'Date,Description,Debit,Credit', ['date' => 0, 'description' => 1, 'debit' => 2, 'credit' => 3]);
    }

    public function testAvailabilityDependsOnConfiguredMappings(): void
    {
        $tenant = new TenantId('acme');

        self::assertSame('csv_mapping', (new CsvStatementParser())->name());
        self::assertFalse((new CsvStatementParser())->isAvailable($tenant));
        self::assertTrue((new CsvStatementParser([self::signed()]))->isAvailable($tenant));
    }

    public function testSupportsOnlyFilesWhoseHeaderMatchesAMapping(): void
    {
        $parser = new CsvStatementParser(new ArrayIterator([self::signed(), self::split()]));
        $bank   = new BankStatementType();

        self::assertTrue($parser->supports(Fixture::input('bank-semicolon.csv', 'text/csv'), $bank));
        self::assertTrue($parser->supports(Fixture::input('bank-debit-credit.csv', 'text/csv'), $bank));
        self::assertFalse($parser->supports(Fixture::input('unknown.csv', 'text/csv'), $bank));
        self::assertFalse((new CsvStatementParser())->supports(Fixture::input('bank-semicolon.csv', 'text/csv'), $bank));
    }

    public function testReadsSignedAmountsWithBalancesAndDerivesTheOpeningBalance(): void
    {
        $candidate = (new CsvStatementParser([self::signed()]))->extract(Fixture::input('bank-semicolon.csv', 'text/csv'), new BankStatementType());
        $fields    = $candidate->fields;

        self::assertSame(1.0, $candidate->defaultConfidence);
        self::assertSame(['iban' => 'ES9121000418450200051332'], $fields['account']);
        self::assertSame('EUR', $fields['currency']);
        self::assertSame('2026-01-05', $fields['period_start']);
        self::assertNull($fields['period_end'], 'the last row has an impossible date');
        // opening = first balance 974.50 - first amount (-25.50)
        self::assertSame('1000.00', $fields['opening_balance']);
        self::assertNull($fields['closing_balance'], 'the last row has no balance');
        self::assertCount(3, Fixture::rows($fields['movements']), 'blank lines are skipped');
        self::assertSame(
            ['date' => '2026-01-05', 'value_date' => null, 'amount' => '-25.50', 'description' => 'Pago proveedor', 'reference' => 'R1', 'balance' => '974.50'],
            Fixture::rows($fields['movements'])[0],
        );
        self::assertSame('Transferencia; recibida', Fixture::rows($fields['movements'])[1]['description'], 'quoted delimiter stays in the cell');
        self::assertSame('1274.50', Fixture::rows($fields['movements'])[1]['balance']);
        self::assertNull(Fixture::rows($fields['movements'])[2]['date']);
        self::assertNull(Fixture::rows($fields['movements'])[2]['amount']);
    }

    public function testClosingBalanceComesFromTheLastRow(): void
    {
        $mapping = new CsvMapping('b', 'Fecha;Concepto;Referencia;Importe;Saldo', ['date' => 0, 'amount' => 3, 'balance' => 4], ';', ',', '.', 'd/m/Y');
        $fields  = (new CsvStatementParser([$mapping]))->extract(Fixture::input('bank-semicolon.csv', 'text/csv'), new BankStatementType())->fields;

        self::assertNull($fields['closing_balance']);
        self::assertNull(Fixture::section($fields['account'])['iban']);
        self::assertNull($fields['currency']);
    }

    public function testDebitCreditColumnsAlwaysYieldNegativeOutflows(): void
    {
        $fields = (new CsvStatementParser([self::split()]))->extract(Fixture::input('bank-debit-credit.csv', 'text/csv'), new BankStatementType())->fields;

        self::assertSame(['-500.00', '20.00', '-5.00', '-3.00'], array_column(Fixture::rows($fields['movements']), 'amount'));
        self::assertNull($fields['opening_balance'], 'no balance column');
        self::assertNull($fields['closing_balance']);
        self::assertSame('2026-01-05', $fields['period_start']);
        self::assertSame('2026-01-08', $fields['period_end']);
    }

    public function testConvertsLatin1Files(): void
    {
        $fields = (new CsvStatementParser([self::split()]))->extract(Fixture::input('bank-latin1.csv', 'text/csv'), new BankStatementType())->fields;

        self::assertSame('Café', Fixture::rows($fields['movements'])[0]['description']);
    }

    public function testDeclinesAnUnknownHeader(): void
    {
        $this->expectException(EngineDeclinedException::class);

        (new CsvStatementParser([self::signed()]))->extract(Fixture::input('unknown.csv', 'text/csv'), new BankStatementType());
    }
}
