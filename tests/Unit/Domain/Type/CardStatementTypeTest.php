<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Tests\Unit\Domain\Type;

use Nowo\DocumentExtractKitBundle\Domain\Type\CardStatementType;
use Nowo\DocumentExtractKitBundle\Tests\Unit\Domain\Fixtures\Dig;
use Nowo\DocumentExtractKitBundle\Tests\Unit\Infrastructure\Engine\Fixture;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

use function array_keys;
use function file_get_contents;

/**
 * Card statement document type: schema, text finders, balance validation, parties and CSV.
 */
#[CoversClass(CardStatementType::class)]
final class CardStatementTypeTest extends TestCase
{
    private CardStatementType $type;

    protected function setUp(): void
    {
        $this->type = new CardStatementType();
    }

    /** @return array<string, mixed> */
    private function good(): array
    {
        return $this->type->normalise([
            'issuer'           => 'Bank', 'card_last_four' => '4242', 'holder_name' => 'Holder', 'currency' => 'EUR',
            'period_start'     => '2026-01-01', 'period_end' => '2026-01-31',
            'previous_balance' => '200.00', 'new_balance' => '300.50', 'amount_due' => '300.50', 'payment_due_date' => '2026-02-05',
            'movements'        => [
                ['date' => '2026-01-05', 'merchant' => 'Shop', 'amount' => '120.50'],
                ['date' => '2026-01-10', 'merchant' => 'Hotel', 'amount' => '30.00', 'currency' => 'USD', 'original_amount' => '32.80'],
                ['date' => '2026-01-20', 'merchant' => 'Payment', 'amount' => '-50.00'],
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
        self::assertSame('card_statement', $this->type->name());
        self::assertSame(1, $this->type->schemaVersion());
        self::assertStringContainsString('last four digits', $this->type->instructions());
        $schema = $this->type->jsonSchema();
        self::assertSame('array', Dig::at($schema, 'properties', 'movements', 'type'));
        self::assertSame(['date', 'merchant', 'amount', 'currency', 'original_amount'], Dig::at($schema, 'properties', 'movements', 'items', 'required'));
        self::assertStringContainsString('last four digits', Dig::str($schema, 'properties', 'card_last_four', 'description'));
        self::assertContains('movements.*.original_amount', $this->type->editableFields());
        self::assertSame(['movements' => 5000], $this->type->editableCollections());
    }

    public function testFindFieldsInFixture(): void
    {
        $f = $this->type->findFields((string) file_get_contents(Fixture::path('card-statement.txt')));
        self::assertSame([
            'issuer'           => 'Banco Ejemplo',
            'card_last_four'   => '4242',
            'holder_name'      => 'Cliente Ejemplo',
            'currency'         => 'EUR',
            'period_start'     => '2026-01-01',
            'period_end'       => '2026-01-31',
            'previous_balance' => '200.00',
            'new_balance'      => '350.50',
            'amount_due'       => '350.50',
            'payment_due_date' => '2026-02-05',
        ], $f);
        $empty = $this->type->findFields('nothing');
        self::assertNull($empty['card_last_four']);
        self::assertNull($empty['issuer']);
        self::assertNull($empty['holder_name']);
        self::assertNull($empty['period_end']);
        self::assertNull($empty['payment_due_date']);
    }

    public function testValidStatement(): void
    {
        $r = $this->type->validate($this->good(), [], 0.8);
        self::assertSame([], $r->codes());
        self::assertSame(0.97, $r->fieldConfidence['previous_balance']);
        self::assertSame(0.97, $r->fieldConfidence['new_balance']);
    }

    public function testEmptyPayload(): void
    {
        self::assertSame(['FIELD_MISSING', 'FIELD_MISSING', 'FIELD_MISSING', 'CURRENCY_MISSING', 'NO_MOVEMENTS'], $this->codes($this->type->normalise([])));
    }

    public function testNoMovementsBalances(): void
    {
        $p                = $this->good();
        $p['movements']   = [];
        $p['new_balance'] = '200.00';
        $p['amount_due']  = '200.00';
        self::assertSame(['NO_MOVEMENTS'], $this->codes($p));
    }

    public function testBalanceMismatch(): void
    {
        $p                = $this->good();
        $p['new_balance'] = '300.52';
        $p['amount_due']  = null;
        self::assertSame(['BALANCE_MISMATCH'], $this->codes($p));
        $p['new_balance'] = '300.51';
        self::assertSame([], $this->codes($p));
    }

    public function testMissingMovementAmountSkipsBalance(): void
    {
        $p = Dig::set($this->good(), ['movements', 1, 'amount'], null);
        $r = $this->type->validate($p, [], 0.8);
        self::assertSame(['FIELD_MISSING'], $r->codes());
        self::assertSame('movements.1.amount', $r->issues[0]->field);
        self::assertSame(0.8, $r->fieldConfidence['new_balance']);
    }

    public function testPeriodAndMovementDates(): void
    {
        $p                 = $this->good();
        $p['period_start'] = '2026-02-01';
        self::assertContains('PERIOD_INVALID', $this->codes($p));
        $p = Dig::set($this->good(), ['movements', 0, 'date'], null);
        $p = Dig::set($p, ['movements', 1, 'date'], '2026-02-10');
        $p = Dig::set($p, ['movements', 2, 'date'], '2025-12-31');
        self::assertSame(['FIELD_MISSING', 'MOVEMENT_OUT_OF_PERIOD', 'MOVEMENT_OUT_OF_PERIOD'], $this->codes($p));
    }

    public function testCardLastFourMissingAndAmountDue(): void
    {
        $p                   = $this->good();
        $p['card_last_four'] = null;
        $p['amount_due']     = '300.51';
        $r                   = $this->type->validate($p, [], 0.8);
        self::assertSame(['FIELD_MISSING', 'AMOUNT_DUE_EXCEEDS_BALANCE'], $r->codes());
        self::assertSame(['card_last_four', 'amount_due'], [$r->issues[0]->field, $r->issues[1]->field]);
        // A credit balance (negative) is never compared with the amount due.
        $p                = $this->good();
        $p['movements']   = [['date' => '2026-01-05', 'amount' => '-300.00']];
        $p['new_balance'] = '-100.00';
        $p['amount_due']  = '0.00';
        self::assertSame([], $this->codes($p));
    }

    public function testNormaliseHydrateParties(): void
    {
        self::assertSame('4242', $this->type->hydrate($this->good())->cardLastFour);
        $parties = $this->type->parties($this->good());
        self::assertSame(['holder'], array_keys($parties));
        self::assertSame('Holder', $parties['holder']->name);
        self::assertSame([], $this->type->parties([]));
    }

    public function testCsv(): void
    {
        $tables = $this->type->csvTables();
        self::assertSame(['header', 'movements'], array_keys($tables));
        $header = $this->type->csvRows('header', $this->good());
        self::assertSame($tables['header'], array_keys($header[0]));
        self::assertSame('4242', Dig::at($header, 0, 'card_last_four'));
        self::assertSame('300.50', Dig::at($header, 0, 'new_balance'));
        $rows = $this->type->csvRows('movements', $this->good());
        self::assertCount(3, $rows);
        self::assertSame($tables['movements'], array_keys($rows[0]));
        self::assertSame('USD', Dig::at($rows, 1, 'currency'));
        self::assertSame('32.80', Dig::at($rows, 1, 'original_amount'));
        self::assertSame('3', Dig::at($rows, 2, 'position'));
        self::assertSame([], $this->type->csvRows('x', []));
    }
}
