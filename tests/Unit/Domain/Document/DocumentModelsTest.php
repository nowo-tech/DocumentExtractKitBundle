<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Tests\Unit\Domain\Document;

use Nowo\DocumentExtractKitBundle\Domain\Document\BankStatement;
use Nowo\DocumentExtractKitBundle\Domain\Document\Invoice;
use Nowo\DocumentExtractKitBundle\Domain\Document\InvoiceLine;
use Nowo\DocumentExtractKitBundle\Domain\Document\Movement;
use Nowo\DocumentExtractKitBundle\Domain\Document\Receipt;
use Nowo\DocumentExtractKitBundle\Domain\Document\TaxLine;
use Nowo\DocumentExtractKitBundle\Tests\Unit\Domain\Fixtures\Dig;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

use function strlen;

/**
 * Typed documents: lenient hydration from engine arrays and canonical serialisation.
 */
#[CoversClass(Invoice::class)]
#[CoversClass(InvoiceLine::class)]
#[CoversClass(TaxLine::class)]
#[CoversClass(Receipt::class)]
#[CoversClass(BankStatement::class)]
#[CoversClass(Movement::class)]
final class DocumentModelsTest extends TestCase
{
    public function testTaxLine(): void
    {
        $t = TaxLine::fromArray(['rate' => '21', 'base' => '100,00', 'amount' => 21]);
        self::assertSame(['rate' => '21.00', 'base' => '100.00', 'amount' => '21.00'], $t->toArray());
        self::assertSame(['rate' => null, 'base' => null, 'amount' => null], TaxLine::fromArray('x')->toArray());
    }

    public function testInvoiceLine(): void
    {
        $l = InvoiceLine::fromArray(['description' => ' Widget ', 'quantity' => '2', 'unit_price' => '10.5', 'tax_rate' => '21', 'amount' => '21']);
        self::assertSame(['description' => 'Widget', 'quantity' => '2.00', 'unit_price' => '10.50', 'tax_rate' => '21.00', 'amount' => '21.00'], $l->toArray());
        self::assertSame(['description' => null, 'quantity' => null, 'unit_price' => null, 'tax_rate' => null, 'amount' => null], InvoiceLine::fromArray(null)->toArray());
    }

    public function testMovement(): void
    {
        $m = Movement::fromArray(['date' => '31/01/2025', 'value_date' => '2025-02-01', 'amount' => '-5,5', 'description' => 'Coffee', 'reference' => str_repeat('r', 100), 'balance' => '10']);
        self::assertSame('2025-01-31', $m->date);
        self::assertSame(64, strlen((string) $m->reference));
        self::assertSame('-5.50', $m->toArray()['amount']);
        self::assertSame('10.00', $m->toArray()['balance']);
        self::assertSame(['date' => null, 'value_date' => null, 'amount' => null, 'description' => null, 'reference' => null, 'balance' => null], Movement::fromArray(1)->toArray());
    }

    public function testInvoiceRoundTrip(): void
    {
        $data = [
            'kind'     => 'credit_note', 'number' => 'F-1', 'issue_date' => '2025-01-02', 'due_date' => '2025-02-02', 'currency' => '€',
            'issuer'   => ['name' => 'A', 'tax_id' => 'B12345678'], 'recipient' => ['name' => 'B'],
            'lines'    => [5 => ['description' => 'x', 'quantity' => '1', 'unit_price' => '10', 'amount' => '10']],
            'taxes'    => [['rate' => '21', 'base' => '10', 'amount' => '2.1']],
            'subtotal' => '10', 'tax_total' => '2.10', 'withholding' => '1', 'total' => '11.10', 'corrected_number' => 'F-0',
        ];
        $i = Invoice::fromArray($data);
        self::assertTrue($i->isCreditNote());
        self::assertSame('EUR', $i->currency);
        self::assertSame([0], array_keys($i->lines));
        $arr = $i->toArray();
        self::assertSame('credit_note', $arr['kind']);
        self::assertSame('B12345678', Dig::at($arr, 'issuer', 'tax_id'));
        self::assertSame('10.00', $arr['subtotal']);
        self::assertSame('1.00', $arr['withholding']);
        self::assertSame('F-0', $arr['corrected_number']);
        self::assertSame($arr, Invoice::fromArray($arr)->toArray());
    }

    public function testInvoiceDefaultsAndCaps(): void
    {
        $i = Invoice::fromArray(['kind' => 'bogus', 'lines' => 'x', 'taxes' => null]);
        self::assertFalse($i->isCreditNote());
        self::assertSame('invoice', $i->kind);
        self::assertSame([], $i->lines);
        self::assertSame([], $i->taxes);

        $big = Invoice::fromArray(['lines' => array_fill(0, Invoice::MAX_LINES + 10, ['description' => 'x']), 'taxes' => array_fill(0, 30, [])]);
        self::assertCount(Invoice::MAX_LINES, $big->lines);
        self::assertCount(20, $big->taxes);
    }

    public function testReceipt(): void
    {
        $r = Receipt::fromArray([
            'merchant'  => ['name' => 'Shop'], 'number' => 'T1', 'date' => '2025-03-04', 'currency' => 'eur',
            'lines'     => [['description' => 'x', 'amount' => '3']], 'taxes' => [['rate' => '10']],
            'tax_total' => '0.27', 'total' => '3', 'payment_method' => 'card',
        ]);
        $arr = $r->toArray();
        self::assertSame('card', $arr['payment_method']);
        self::assertSame('Shop', Dig::at($arr, 'merchant', 'name'));
        self::assertSame('3.00', $arr['total']);
        self::assertSame('0.27', $arr['tax_total']);
        self::assertSame($arr, Receipt::fromArray($arr)->toArray());

        $d = Receipt::fromArray(['payment_method' => 'bitcoin', 'lines' => 5, 'taxes' => 5]);
        self::assertNull($d->paymentMethod);
        self::assertSame([], $d->lines);
        self::assertSame([], $d->taxes);
        self::assertCount(Invoice::MAX_LINES, Receipt::fromArray(['lines' => array_fill(0, 600, [])])->lines);
        self::assertCount(20, Receipt::fromArray(['taxes' => array_fill(0, 30, [])])->taxes);
        foreach (['cash', 'transfer', 'other'] as $method) {
            self::assertSame($method, Receipt::fromArray(['payment_method' => $method])->paymentMethod);
        }
    }

    public function testBankStatement(): void
    {
        $s = BankStatement::fromArray([
            'account'      => ['iban' => 'ES9121000418450200051332'], 'bank' => 'Bank', 'currency' => 'EUR',
            'period_start' => '2025-01-01', 'period_end' => '2025-01-31', 'opening_balance' => '100', 'closing_balance' => '90.5',
            'movements'    => [3 => ['date' => '2025-01-05', 'amount' => '-9.5']],
        ]);
        $arr = $s->toArray();
        self::assertSame('ES9121000418450200051332', Dig::at($arr, 'account', 'iban'));
        self::assertSame('90.50', $arr['closing_balance']);
        self::assertSame('-9.50', Dig::at($arr, 'movements', 0, 'amount'));
        self::assertSame($arr, BankStatement::fromArray($arr)->toArray());

        self::assertSame([], BankStatement::fromArray(['movements' => 'x'])->movements);
        self::assertCount(BankStatement::MAX_MOVEMENTS, BankStatement::fromArray(['movements' => array_fill(0, BankStatement::MAX_MOVEMENTS + 5, [])])->movements);
        self::assertNull((new BankStatement())->bank);
    }
}
