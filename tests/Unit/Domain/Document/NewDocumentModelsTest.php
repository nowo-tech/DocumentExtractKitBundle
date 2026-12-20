<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Tests\Unit\Domain\Document;

use Nowo\DocumentExtractKitBundle\Domain\Document\CardMovement;
use Nowo\DocumentExtractKitBundle\Domain\Document\CardStatement;
use Nowo\DocumentExtractKitBundle\Domain\Document\TransferReceipt;
use Nowo\DocumentExtractKitBundle\Domain\Document\UtilityBill;
use Nowo\DocumentExtractKitBundle\Tests\Unit\Domain\Fixtures\Dig;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

use function array_fill;
use function array_keys;
use function str_repeat;
use function strlen;

/**
 * Transfer receipt, card statement and utility bill documents: lenient hydration and canonical serialisation.
 */
#[CoversClass(TransferReceipt::class)]
#[CoversClass(CardStatement::class)]
#[CoversClass(CardMovement::class)]
#[CoversClass(UtilityBill::class)]
final class NewDocumentModelsTest extends TestCase
{
    public function testTransferReceipt(): void
    {
        $t = TransferReceipt::fromArray([
            'ordering_party'  => ['name' => 'Payer', 'iban' => 'ES91 2100 0418 4502 0005 1332'],
            'beneficiary'     => ['name' => 'Payee', 'iban' => 'DE89370400440532013000', 'bic' => ' demo de ff xxx '],
            'amount'          => '1.250,00', 'currency' => 'eur', 'execution_date' => '15/01/2026',
            'remittance_info' => "  Invoice\n F-1 ", 'end_to_end_id' => ' E2E/2026-01 (A) ', 'scheme' => 'sepa_inst',
        ]);
        self::assertSame('DEMODEFFXXX', $t->beneficiaryBic);
        self::assertSame([
            'ordering_party'  => ['name' => 'Payer', 'tax_id' => null, 'iban' => 'ES9121000418450200051332', 'email' => null, 'country' => null],
            'beneficiary'     => ['name' => 'Payee', 'tax_id' => null, 'iban' => 'DE89370400440532013000', 'email' => null, 'country' => null, 'bic' => 'DEMODEFFXXX'],
            'amount'          => '1250.00',
            'currency'        => 'EUR',
            'execution_date'  => '2026-01-15',
            'remittance_info' => 'Invoice F-1',
            'end_to_end_id'   => 'E2E/2026-01 (A)',
            'scheme'          => 'sepa_inst',
        ], $t->toArray());

        $empty = TransferReceipt::fromArray(['beneficiary' => 'x', 'scheme' => 'wire', 'end_to_end_id' => str_repeat('A', 40), 'remittance_info' => str_repeat('b', 200)]);
        self::assertNull($empty->beneficiaryBic);
        self::assertNull($empty->scheme);
        self::assertSame(35, strlen((string) $empty->endToEndId));
        self::assertSame(140, strlen((string) $empty->remittanceInfo));
        self::assertNull(TransferReceipt::fromArray(['beneficiary' => ['bic' => 'DEMODEFFXXXX']])->beneficiaryBic);
    }

    public function testCardStatement(): void
    {
        $s = CardStatement::fromArray([
            'issuer'           => 'Bank', 'card_last_four' => '**** **** **** 4242', 'holder_name' => 'Holder', 'currency' => 'EUR',
            'period_start'     => '2026-01-01', 'period_end' => '2026-01-31',
            'previous_balance' => '200', 'new_balance' => '350.5', 'amount_due' => '350.50', 'payment_due_date' => '05/02/2026',
            'movements'        => [['date' => '2026-01-05', 'merchant' => ' Shop ', 'amount' => '120.5', 'currency' => 'usd', 'original_amount' => '130'], 'x'],
        ]);
        $a = $s->toArray();
        self::assertSame('4242', $a['card_last_four']);
        self::assertSame('350.50', $a['new_balance']);
        self::assertSame('2026-02-05', $a['payment_due_date']);
        self::assertSame(['date' => '2026-01-05', 'merchant' => 'Shop', 'amount' => '120.50', 'currency' => 'USD', 'original_amount' => '130.00'], Dig::at($a, 'movements', 0));
        self::assertSame(['date' => null, 'merchant' => null, 'amount' => null, 'currency' => null, 'original_amount' => null], Dig::at($a, 'movements', 1));
        self::assertSame(['issuer', 'card_last_four', 'holder_name', 'currency', 'period_start', 'period_end', 'previous_balance', 'new_balance', 'amount_due', 'payment_due_date', 'movements'], array_keys($a));

        self::assertSame('1111', CardStatement::fromArray(['card_last_four' => '4000 1234 5678 1111'])->cardLastFour);
        self::assertSame('4242', CardStatement::fromArray(['card_last_four' => 4242])->cardLastFour);
        self::assertNull(CardStatement::fromArray(['card_last_four' => '*42'])->cardLastFour);
        self::assertNull(CardStatement::fromArray(['card_last_four' => ['4242']])->cardLastFour);
        self::assertCount(CardStatement::MAX_MOVEMENTS, CardStatement::fromArray(['movements' => array_fill(0, CardStatement::MAX_MOVEMENTS + 1, [])])->movements);
    }

    public function testUtilityBill(): void
    {
        $b = UtilityBill::fromArray([
            'supplier'       => ['name' => 'Power', 'tax_id' => 'A58818501'], 'customer' => ['name' => 'Client', 'iban' => 'ES7620770024003102575766'],
            'number'         => 'UB-1', 'issue_date' => '2026-02-10', 'due_date' => '2026-02-20', 'currency' => 'EUR',
            'supply_address' => ' Street 1 ', 'supply_point_id' => 'es 0021 0000 0000 0001 rk 0f',
            'period_start'   => '2026-01-01', 'period_end' => '2026-01-31', 'consumption' => ['value' => '350.5', 'unit' => 'kWh'],
            'subtotal'       => '70', 'taxes' => [['rate' => '21', 'base' => '70', 'amount' => '14.7']], 'tax_total' => '14.70', 'total' => '84.70',
        ]);
        $a = $b->toArray();
        self::assertSame('ES0021000000000001RK0F', $a['supply_point_id']);
        self::assertSame(['value' => '350.50', 'unit' => 'kWh'], $a['consumption']);
        self::assertSame('Street 1', $a['supply_address']);
        self::assertSame([['rate' => '21.00', 'base' => '70.00', 'amount' => '14.70']], $a['taxes']);
        self::assertSame(['supplier', 'customer', 'number', 'issue_date', 'due_date', 'currency', 'supply_address', 'supply_point_id', 'period_start', 'period_end', 'consumption', 'subtotal', 'taxes', 'tax_total', 'total'], array_keys($a));

        $empty = UtilityBill::fromArray(['consumption' => 'x', 'taxes' => 'x']);
        self::assertSame(['value' => null, 'unit' => null], Dig::at($empty->toArray(), 'consumption'));
        self::assertSame([], $empty->taxes);
    }
}
