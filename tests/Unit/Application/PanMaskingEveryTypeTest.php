<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Tests\Unit\Application;

use Nowo\DocumentExtractKitBundle\Application\Auditor;
use Nowo\DocumentExtractKitBundle\Application\DocumentTypeRegistry;
use Nowo\DocumentExtractKitBundle\Application\EngineRegistry;
use Nowo\DocumentExtractKitBundle\Application\ExtractionPipeline;
use Nowo\DocumentExtractKitBundle\Application\PartyMatcher;
use Nowo\DocumentExtractKitBundle\Application\Settings;
use Nowo\DocumentExtractKitBundle\Domain\Port\EngineKind;
use Nowo\DocumentExtractKitBundle\Domain\Support\PanMasker;
use Nowo\DocumentExtractKitBundle\Domain\Type\BankStatementType;
use Nowo\DocumentExtractKitBundle\Domain\Type\CardStatementType;
use Nowo\DocumentExtractKitBundle\Domain\Type\InvoiceType;
use Nowo\DocumentExtractKitBundle\Domain\Type\ReceiptType;
use Nowo\DocumentExtractKitBundle\Domain\Type\TransferReceiptType;
use Nowo\DocumentExtractKitBundle\Domain\Type\UtilityBillType;
use Nowo\DocumentExtractKitBundle\Tests\Support\ConfigurableTenantPolicy;
use Nowo\DocumentExtractKitBundle\Tests\Support\Extractions;
use Nowo\DocumentExtractKitBundle\Tests\Support\FakeConfigProvider;
use Nowo\DocumentExtractKitBundle\Tests\Support\ImmediateWriteRunner;
use Nowo\DocumentExtractKitBundle\Tests\Support\InMemoryExtractionStore;
use Nowo\DocumentExtractKitBundle\Tests\Support\RecordingAuditSink;
use Nowo\DocumentExtractKitBundle\Tests\Support\RecordingEventDispatcher;
use Nowo\DocumentExtractKitBundle\Tests\Support\RecordingQueue;
use Nowo\DocumentExtractKitBundle\Tests\Support\ScriptedBudgetGuard;
use Nowo\DocumentExtractKitBundle\Tests\Support\ScriptedExtractor;
use Nowo\DocumentExtractKitBundle\Tests\Support\ScriptedPartyResolver;
use Nowo\DocumentExtractKitBundle\Tests\Support\SequentialIdGenerator;
use Nowo\DocumentExtractKitBundle\Tests\Support\TempDirSourceFileStore;
use Nowo\DocumentExtractKitBundle\Tests\Support\TempScratchFiles;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

use function json_encode;

use const JSON_THROW_ON_ERROR;

/**
 * Q-DX2-11 on every built-in type: a card number in any text field of an engine's answer is stored with its last four
 * digits only, while the IBANs, tax ids and document numbers of the same answer are kept as they are.
 */
#[CoversClass(ExtractionPipeline::class)]
#[CoversClass(PanMasker::class)]
final class PanMaskingEveryTypeTest extends TestCase
{
    private const PAN    = '4111 1111 1111 1111';
    private const MASKED = '**** **** **** 1111';
    private const IBAN   = 'ES9121000418450200051332';

    /**
     * @return iterable<string, array{string, array<string, mixed>, list<string>}>
     */
    public static function types(): iterable
    {
        $party = ['name' => 'Paid with card ' . self::PAN, 'tax_id' => 'B12345674', 'iban' => self::IBAN];

        yield 'receipt' => ['receipt', ['merchant' => $party, 'number' => 'T-2026-0001', 'date' => '2026-11-20', 'currency' => 'EUR', 'total' => '10.00', 'lines' => [['description' => 'Card ' . self::PAN, 'amount' => '10.00']]], ['T-2026-0001']];
        yield 'invoice' => ['invoice', ['number' => 'INV-2026-000123', 'issue_date' => '2026-11-20', 'currency' => 'EUR', 'issuer' => $party, 'total' => '10.00', 'lines' => [['description' => 'Card ' . self::PAN, 'amount' => '10.00']]], ['INV-2026-000123']];
        yield 'bank_statement' => ['bank_statement', ['account' => $party, 'currency' => 'EUR', 'opening_balance' => '0.00', 'closing_balance' => '-10.00', 'movements' => [['date' => '2026-11-20', 'amount' => '-10.00', 'description' => 'CARD ' . self::PAN, 'reference' => '0000000000000000001']]], ['0000000000000000001']];
        yield 'transfer_receipt' => ['transfer_receipt', ['ordering_party' => $party, 'beneficiary' => ['name' => 'Acme', 'iban' => self::IBAN, 'bic' => 'CAIXESBBXXX'], 'amount' => '10.00', 'currency' => 'EUR', 'execution_date' => '2026-11-20', 'remittance_info' => 'Card ' . self::PAN, 'end_to_end_id' => 'E2E-2026-0001'], ['E2E-2026-0001', 'CAIXESBBXXX']];
        yield 'card_statement' => ['card_statement', ['issuer' => 'Bank', 'card_last_four' => '1111', 'holder_name' => 'Card ' . self::PAN, 'currency' => 'EUR', 'movements' => [['date' => '2026-11-20', 'merchant' => 'Shop ' . self::PAN, 'amount' => '10.00']]], ['1111']];
        yield 'utility_bill' => ['utility_bill', ['supplier' => $party, 'customer' => ['name' => 'Jane', 'iban' => self::IBAN], 'number' => 'FE-2026-000001', 'issue_date' => '2026-11-20', 'currency' => 'EUR', 'supply_address' => 'Card ' . self::PAN, 'supply_point_id' => 'ES0021000000000001JN', 'total' => '10.00'], ['FE-2026-000001', 'ES0021000000000001JN']];
    }

    /**
     * @param array<string, mixed> $fields
     * @param list<string> $kept
     */
    #[DataProvider('types')]
    public function testACardNumberIsMaskedAndOtherNumbersAreKept(string $type, array $fields, array $kept): void
    {
        $store   = new InMemoryExtractionStore();
        $sources = new TempDirSourceFileStore();
        $scratch = new TempScratchFiles();
        $doc     = $store->put(Extractions::make(1, documentType: $type, mediaType: 'text/plain'));
        $sources->seed($doc->source->reference, 'bytes');
        $engine = new ScriptedExtractor('model', EngineKind::Local, [ScriptedExtractor::candidate($fields, default: 0.95)]);

        try {
            (new ExtractionPipeline(
                $store,
                $sources,
                $scratch,
                new DocumentTypeRegistry([new ReceiptType(), new InvoiceType(), new BankStatementType(), new TransferReceiptType(), new CardStatementType(), new UtilityBillType(true)]),
                new EngineRegistry([$engine]),
                new Settings(new FakeConfigProvider()),
                new ConfigurableTenantPolicy(),
                new ScriptedBudgetGuard(),
                new PartyMatcher(new ScriptedPartyResolver()),
                new SequentialIdGenerator(10),
                new ImmediateWriteRunner(),
                new RecordingQueue(),
                new RecordingEventDispatcher(),
                new Auditor(new RecordingAuditSink()),
                new MockClock(Extractions::NOW),
            ))->process(SequentialIdGenerator::id(1));
        } finally {
            $sources->cleanUp();
        }

        $json = json_encode($store->get(SequentialIdGenerator::id(1))?->payload, JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString(self::PAN, $json);
        self::assertStringNotContainsString('4111111111111111', $json);
        self::assertStringContainsString(self::MASKED, $json);
        foreach ([...$kept, ...($type === 'card_statement' ? [] : [self::IBAN])] as $value) {
            self::assertStringContainsString($value, $json, $value . ' is not a card number');
        }
    }
}
