<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Tests\Unit\Domain\Type;

use Nowo\DocumentExtractKitBundle\Domain\Type\BankStatementType;
use Nowo\DocumentExtractKitBundle\Tests\Unit\Domain\Fixtures\Dig;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Bank statement document type: schema, text finders, balance validation, parties and CSV.
 */
#[CoversClass(BankStatementType::class)]
final class BankStatementTypeTest extends TestCase
{
    private BankStatementType $type;

    protected function setUp(): void
    {
        $this->type = new BankStatementType();
    }

    /** @return array<string, mixed> */
    private function good(): array
    {
        return $this->type->normalise([
            'account'         => ['name' => 'Ann', 'iban' => 'ES9121000418450200051332'],
            'bank'            => 'Bank', 'currency' => 'EUR', 'period_start' => '2025-01-01', 'period_end' => '2025-01-31',
            'opening_balance' => '100', 'closing_balance' => '85',
            'movements'       => [
                ['date' => '2025-01-05', 'amount' => '-10', 'description' => 'A', 'balance' => '90'],
                ['date' => '2025-01-10', 'amount' => '-5', 'description' => 'B', 'balance' => '85'],
            ],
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
        self::assertSame('bank_statement', $this->type->name());
        self::assertSame(1, $this->type->schemaVersion());
        self::assertStringContainsString('bank statement', $this->type->instructions());
        $schema = $this->type->jsonSchema();
        self::assertSame('object', $schema['type']);
        self::assertSame('array', Dig::at($schema, 'properties', 'movements', 'type'));
        self::assertContains('movements.*.balance', $this->type->editableFields());
        self::assertSame(['movements' => 5000], $this->type->editableCollections());
    }

    public function testFindFields(): void
    {
        $text = "Extracto desde 01/01/2025 hasta 31/01/2025\nIBAN ES91 2100 0418 4502 0005 1332\nSaldo inicial: 1.000,00 €\nSaldo final: 850,50";
        $f    = $this->type->findFields($text);
        self::assertSame(['iban' => 'ES9121000418450200051332'], $f['account']);
        self::assertSame('EUR', $f['currency']);
        self::assertSame('2025-01-01', $f['period_start']);
        self::assertSame('2025-01-31', $f['period_end']);
        self::assertSame('1000.00', $f['opening_balance']);
        self::assertSame('850.50', $f['closing_balance']);
        $empty = $this->type->findFields('nothing');
        self::assertNull($empty['period_end']);
        self::assertNull(Dig::at($empty, 'account', 'iban'));
    }

    public function testValidStatement(): void
    {
        $r = $this->type->validate($this->good(), [], 0.8);
        self::assertSame([], $r->codes());
        self::assertSame(0.97, $r->fieldConfidence['opening_balance']);
        self::assertSame(0.97, $r->fieldConfidence['closing_balance']);
        self::assertSame(0.97, $r->fieldConfidence['movements.0.balance']);
        self::assertSame(0.97, $r->fieldConfidence['movements.1.amount']);
        self::assertSame(0.97, $r->fieldConfidence['account.iban']);
    }

    public function testEmptyPayload(): void
    {
        self::assertSame(['FIELD_MISSING', 'FIELD_MISSING', 'FIELD_MISSING', 'CURRENCY_MISSING', 'NO_MOVEMENTS'], $this->codes([]));
    }

    public function testPeriodInvalid(): void
    {
        $p                 = $this->good();
        $p['period_start'] = '2025-02-01';
        self::assertContains('PERIOD_INVALID', $this->codes($p));
    }

    public function testBalanceMismatch(): void
    {
        $p                    = $this->good();
        $p['closing_balance'] = '50.00';
        self::assertSame(['BALANCE_MISMATCH'], $this->codes($p));
    }

    public function testOpeningPlusNoMovementsMatchesClosing(): void
    {
        $p                    = $this->good();
        $p['movements']       = [];
        $p['closing_balance'] = '100.00';
        self::assertSame(['NO_MOVEMENTS'], $this->codes($p));
    }

    public function testUnreadableMovementAmountBlocksReconciliation(): void
    {
        $p     = $this->good();
        $p     = Dig::set($p, ['movements', 0, 'amount'], null);
        $codes = $this->codes($p);
        self::assertContains('FIELD_MISSING', $codes);
        self::assertNotContains('BALANCE_MISMATCH', $codes);
        // First movement lacks an amount; the running balance is reset, so the second is not compared to a guess.
        self::assertNotContains('BALANCE_CONTINUITY', $codes);
    }

    public function testBalanceContinuity(): void
    {
        $p = $this->good();
        $p = Dig::set($p, ['movements', 1, 'balance'], '70.00');
        self::assertSame(['BALANCE_CONTINUITY'], $this->codes($p));
    }

    public function testBalanceWithoutOpeningIsNotCompared(): void
    {
        $p                    = $this->good();
        $p['opening_balance'] = null;
        $r                    = $this->type->validate($p, [], 0.8);
        self::assertSame(['FIELD_MISSING'], $r->codes());
        self::assertSame(0.8, $r->fieldConfidence['movements.0.balance']);
    }

    public function testMovementDates(): void
    {
        $p = $this->good();
        $p = Dig::set($p, ['movements', 0, 'date'], null);
        $p = Dig::set($p, ['movements', 1, 'date'], '2025-02-10');
        self::assertSame(['FIELD_MISSING', 'MOVEMENT_OUT_OF_PERIOD'], $this->codes($p));
        $p = Dig::set($p, ['movements', 1, 'date'], '2024-12-31');
        self::assertContains('MOVEMENT_OUT_OF_PERIOD', $this->codes($p));
    }

    public function testMovementWithoutRunningBalanceNeedsNoContinuity(): void
    {
        $p = $this->good();
        $p = Dig::set($p, ['movements', 0, 'balance'], null);
        $p = Dig::set($p, ['movements', 1, 'balance'], null);
        self::assertSame([], $this->codes($p));
    }

    public function testAccountIbanChecks(): void
    {
        $p = $this->good();
        $p = Dig::set($p, ['account', 'iban'], 'ES9121000418450200051333');
        self::assertSame(['IBAN_INVALID'], $this->codes($p));
        $p = Dig::set($p, ['account', 'iban'], null);
        self::assertSame(['FIELD_MISSING'], $this->codes($p));
    }

    public function testNormaliseHydrateParties(): void
    {
        self::assertSame('Bank', $this->type->hydrate($this->good())->bank);
        self::assertSame(['account'], array_keys($this->type->parties($this->good())));
        self::assertSame([], $this->type->parties([]));
    }

    public function testCsv(): void
    {
        $tables = $this->type->csvTables();
        self::assertSame(['header', 'movements'], array_keys($tables));
        $header = $this->type->csvRows('header', $this->good());
        self::assertSame($tables['header'], array_keys($header[0]));
        self::assertSame('Ann', Dig::at($header, 0, 'account_name'));
        self::assertSame('85.00', Dig::at($header, 0, 'closing_balance'));
        $rows = $this->type->csvRows('movements', $this->good());
        self::assertCount(2, $rows);
        self::assertSame($tables['movements'], array_keys($rows[0]));
        self::assertSame('-10.00', Dig::at($rows, 0, 'amount'));
        self::assertSame('2', Dig::at($rows, 1, 'position'));
        self::assertSame([], $this->type->csvRows('x', []));
    }
}
