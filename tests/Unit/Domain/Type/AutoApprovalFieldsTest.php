<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Tests\Unit\Domain\Type;

use Nowo\DocumentExtractKitBundle\Domain\Type\AbstractDocumentType;
use Nowo\DocumentExtractKitBundle\Domain\Type\BankStatementType;
use Nowo\DocumentExtractKitBundle\Domain\Type\CardStatementType;
use Nowo\DocumentExtractKitBundle\Domain\Type\InvoiceType;
use Nowo\DocumentExtractKitBundle\Domain\Type\ReceiptType;
use Nowo\DocumentExtractKitBundle\Domain\Type\TransferReceiptType;
use Nowo\DocumentExtractKitBundle\Domain\Type\UtilityBillType;
use Nowo\DocumentExtractKitBundle\Tests\Support\RowListDocumentType;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The material fields of the auto-approval (0.2.1, owner decision B): every built-in type names its amounts, dates,
 * IBAN and counterparty, each one an editable field; a host type names none unless it opts in.
 */
#[CoversClass(AbstractDocumentType::class)]
#[CoversClass(BankStatementType::class)]
#[CoversClass(CardStatementType::class)]
#[CoversClass(InvoiceType::class)]
#[CoversClass(ReceiptType::class)]
#[CoversClass(TransferReceiptType::class)]
#[CoversClass(UtilityBillType::class)]
final class AutoApprovalFieldsTest extends TestCase
{
    #[Test]
    public function everyBuiltInTypeNamesEditableMaterialFields(): void
    {
        $expected = [
            'invoice'          => ['number', 'issue_date', 'currency', 'issuer.name', 'issuer.tax_id', 'total'],
            'receipt'          => ['date', 'currency', 'merchant.name', 'total'],
            'bank_statement'   => ['account.iban', 'currency', 'opening_balance', 'closing_balance', 'movements.*.date', 'movements.*.amount'],
            'transfer_receipt' => ['ordering_party.iban', 'beneficiary.name', 'beneficiary.iban', 'amount', 'currency', 'execution_date'],
            'card_statement'   => ['card_last_four', 'currency', 'new_balance', 'movements.*.date', 'movements.*.amount'],
            'utility_bill'     => ['supplier.name', 'supplier.tax_id', 'number', 'issue_date', 'currency', 'total'],
        ];
        foreach ([new InvoiceType(), new ReceiptType(), new BankStatementType(), new TransferReceiptType(), new CardStatementType(), new UtilityBillType()] as $type) {
            self::assertSame($expected[$type->name()], $type->autoApprovalFields(), $type->name());
            $editable = $type->editableFields();
            foreach ($type->autoApprovalFields() as $field) {
                if ($type->name() === 'bank_statement' || $type->name() === 'card_statement') {
                    continue; // movements and balances come from bank files and are not all editable
                }
                self::assertContains($field, $editable, $type->name() . ' ' . $field);
            }
        }
        self::assertSame([], (new RowListDocumentType([], []))->autoApprovalFields(), 'a host type opts in');
    }
}
