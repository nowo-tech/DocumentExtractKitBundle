<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Tests\Unit\Application;

use DateTimeImmutable;
use Nowo\DocumentExtractKitBundle\Application\Auditor;
use Nowo\DocumentExtractKitBundle\Application\AutoApproval;
use Nowo\DocumentExtractKitBundle\Application\DocumentTypeRegistry;
use Nowo\DocumentExtractKitBundle\Application\Settings;
use Nowo\DocumentExtractKitBundle\Domain\Audit\AuditEntry;
use Nowo\DocumentExtractKitBundle\Domain\Event\DocumentApproved;
use Nowo\DocumentExtractKitBundle\Domain\Model\Extraction;
use Nowo\DocumentExtractKitBundle\Domain\Model\ExtractionStatus;
use Nowo\DocumentExtractKitBundle\Domain\Model\PartyMatch;
use Nowo\DocumentExtractKitBundle\Domain\Model\SubjectRef;
use Nowo\DocumentExtractKitBundle\Domain\Model\TenantId;
use Nowo\DocumentExtractKitBundle\Domain\Port\TenantPolicyInterface;
use Nowo\DocumentExtractKitBundle\Domain\Type\AbstractDocumentType;
use Nowo\DocumentExtractKitBundle\Domain\Type\BankStatementType;
use Nowo\DocumentExtractKitBundle\Domain\Type\CardStatementType;
use Nowo\DocumentExtractKitBundle\Domain\Type\DeliveryNoteType;
use Nowo\DocumentExtractKitBundle\Domain\Type\InvoiceType;
use Nowo\DocumentExtractKitBundle\Domain\Type\PurchaseOrderType;
use Nowo\DocumentExtractKitBundle\Domain\Type\ReceiptType;
use Nowo\DocumentExtractKitBundle\Domain\Type\TransferReceiptType;
use Nowo\DocumentExtractKitBundle\Domain\Type\UtilityBillType;
use Nowo\DocumentExtractKitBundle\Domain\Validation\Issue;
use Nowo\DocumentExtractKitBundle\Infrastructure\Config\ConfiguredConfigProvider;
use Nowo\DocumentExtractKitBundle\Tests\Support\AutoApprovalTenantPolicy;
use Nowo\DocumentExtractKitBundle\Tests\Support\ConfigurableTenantPolicy;
use Nowo\DocumentExtractKitBundle\Tests\Support\Extractions;
use Nowo\DocumentExtractKitBundle\Tests\Support\FakeConfigProvider;
use Nowo\DocumentExtractKitBundle\Tests\Support\FakeDocumentType;
use Nowo\DocumentExtractKitBundle\Tests\Support\InMemoryExtractionStore;
use Nowo\DocumentExtractKitBundle\Tests\Support\RecordingAuditSink;
use Nowo\DocumentExtractKitBundle\Tests\Support\RecordingEventDispatcher;
use Nowo\DocumentExtractKitBundle\Tests\Support\RecordingLogger;
use Nowo\DocumentExtractKitBundle\Tests\Support\SequentialIdGenerator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

use function array_fill_keys;
use function array_keys;
use function array_map;
use function array_pop;
use function explode;
use function is_array;
use function str_contains;

/**
 * The fenced auto-approval (Q-DX2-7 / Q-DX2-8): off on three levels, every condition required, a conditional write on
 * the pending version, audited as automatic with engine and confidence, the event flagged automatic, the reopen window.
 */
#[CoversClass(AutoApproval::class)]
final class AutoApprovalTest extends TestCase
{
    private InMemoryExtractionStore $store;

    private FakeConfigProvider $config;

    private AutoApprovalTenantPolicy $policy;

    private RecordingAuditSink $audit;

    private RecordingEventDispatcher $events;

    private RecordingLogger $logger;

    protected function setUp(): void
    {
        $this->store  = new InMemoryExtractionStore();
        $this->config = new FakeConfigProvider(retentionDays: 30);
        $this->policy = new AutoApprovalTenantPolicy();
        $this->audit  = new RecordingAuditSink();
        $this->events = new RecordingEventDispatcher();
        $this->logger = new RecordingLogger();
    }

    public function testApprovesACleanBankFileAsTheSystemActorWithAReopenWindow(): void
    {
        $doc = $this->store->put(self::pending());

        $approved = $this->auto()->approve([$doc]);

        self::assertCount(1, $approved);
        $next = $approved[0];
        self::assertSame(ExtractionStatus::Approved, $next->status);
        self::assertSame(4, $next->version, 'a separate status change on the pending version');
        self::assertTrue($next->decidedAutomatically);
        self::assertSame('system:auto-approval', $next->reviewedBy?->value);
        self::assertEquals(new DateTimeImmutable(Extractions::NOW), $next->reviewedAt);
        self::assertEquals(new DateTimeImmutable('2026-01-04 10:00:00'), $next->reopenUntil, '72 hours');
        self::assertEquals(new DateTimeImmutable('2026-01-31 10:00:00'), $next->sourcePurgeAfter, 'the decision starts the retention');
        self::assertNull($next->dataPurgeAfter);
        self::assertSame($next, $this->store->get($doc->id));
        self::assertSame([[$next, 3, true]], $this->store->updates);
        self::assertSame(['acme:fake'], $this->policy->asked);
        self::assertSame([], $this->audit->entries, 'audited after the commit, by announce()');
    }

    public function testAnnounceAuditsTheAutomaticDecisionAndFlagsTheEvent(): void
    {
        $approved = $this->auto()->approve([$this->store->put(self::pending(subjects: [new SubjectRef('client', '7')]))]);

        $this->auto()->announce($approved);

        self::assertSame(['approve:automatic'], $this->audit->summary());
        $entry = $this->audit->entries[0];
        self::assertSame([AuditEntry::OUTCOME_AUTOMATIC, 'system:auto-approval', ['engine' => 'norma43', 'confidence' => 0.99, 'document_confidence' => 0.69]], [$entry->outcome, $entry->actor->value, $entry->context]);
        self::assertSame(SequentialIdGenerator::id(1)->value, $entry->documentId?->value);
        $event = $this->events->events[0];
        self::assertInstanceOf(DocumentApproved::class, $event);
        self::assertTrue($event->automatic);
        self::assertSame([4, 'system:auto-approval', 'fake'], [$event->extractionVersion, $event->reviewer->value, $event->documentType]);
        self::assertEquals([new SubjectRef('client', '7')], $event->subjects);
        self::assertContains('info: Document extract: approved automatically.', $this->logger->lines());
    }

    public function testAConfiguredActorAndNoReopenWindow(): void
    {
        $approved = $this->auto(actor: 'bot:books', reopenHours: 0)->approve([$this->store->put(self::pending())]);

        self::assertSame('bot:books', $approved[0]->reviewedBy?->value);
        self::assertNull($approved[0]->reopenUntil);
    }

    /**
     * @return iterable<string, array{Extraction, string}>
     */
    public static function refusals(): iterable
    {
        yield 'not pending review' => [self::pending(status: ExtractionStatus::Failed), 'status'];
        yield 'type not listed' => [self::pending(type: 'invoice'), 'document_type'];
        yield 'tenant not opted in' => [self::pending(tenant: 'globex'), 'tenant'];
        yield 'OCR engine' => [self::pending(engine: 'tesseract'), 'engine'];
        yield 'no engine' => [self::pending(engine: null), 'engine'];
        yield 'an error' => [self::pending(issues: [Issue::error('TOTAL_MISSING', 'total')]), 'issues'];
        yield 'a warning' => [self::pending(issues: [Issue::warning('TAX_ID_UNVERIFIED', 'vendor.tax_id')]), 'issues'];
        yield 'a masked card number' => [self::pending(issues: [Issue::warning('CARD_NUMBER_MASKED', 'number')]), 'issues'];
        yield 'a duplicate' => [self::pending(duplicateOf: 9), 'duplicate'];
        yield 'a party with two host matches' => [self::pending(partyMatches: ['vendor' => [new PartyMatch(new SubjectRef('supplier', 's1'), 0.9, PartyMatch::IBAN_EXACT), new PartyMatch(new SubjectRef('supplier', 's2'), 0.9, PartyMatch::IBAN_EXACT)]]), 'ambiguous_party'];
        yield 'below the threshold' => [self::pending(confidence: 0.979), 'confidence'];
        yield 'no confidence' => [self::pending(confidence: null), 'confidence'];
    }

    #[DataProvider('refusals')]
    public function testEveryConditionIsRequired(Extraction $doc, string $reason): void
    {
        $auto = $this->auto();
        self::assertSame($reason, $auto->refusal($doc));
        self::assertSame([], $auto->approve([$this->store->put($doc)]));
        self::assertSame([], $this->store->updates);
    }

    public function testTheReadConfidenceLeavesEmptyFieldsOut(): void
    {
        $doc = Extractions::make(1, payload: ['total' => '10.00', 'tax_id' => null, 'account' => ['iban' => 'ES00', 'email' => null], 'movements' => [['amount' => '1.00', 'balance' => null]]], fieldConfidence: ['total' => 1.0, 'tax_id' => 0.0, 'account.iban' => 0.96, 'account.email' => 0.0, 'movements.0.amount' => 1.0, 'movements.0.balance' => 0.0, 'gone.path' => 0.0, 'total.deeper' => 0.0], confidence: 0.4);

        self::assertSame(0.987, AutoApproval::readConfidence($doc));
        self::assertNull(AutoApproval::readConfidence(Extractions::make(1, payload: ['total' => null], fieldConfidence: ['total' => 0.0])), 'nothing read');
        self::assertNull(AutoApproval::readConfidence(Extractions::make(1, payload: ['total' => '1'])), 'no field confidence');
        self::assertNull($this->auto()->refusal(Extractions::make(1, status: ExtractionStatus::PendingReview, version: 3, payload: $doc->payload, fieldConfidence: $doc->fieldConfidence, engine: 'norma43', confidence: 0.4)), 'a low document confidence alone does not refuse');
    }

    public function testEmptyMaterialFieldsCountAsZero(): void
    {
        $doc = Extractions::make(1, payload: ['total' => '10.00', 'number' => null, 'movements' => [['amount' => null, 'date' => '2026-01-01'], ['amount' => '1.00']]], fieldConfidence: ['total' => 1.0, 'number' => 0.0, 'movements.0.amount' => 0.0, 'movements.0.date' => 1.0, 'movements.1.amount' => 1.0, 'note' => 0.0]);

        self::assertSame(1.0, AutoApproval::readConfidence($doc), 'optional fields left out');
        self::assertSame(0.5, AutoApproval::readConfidence($doc, ['number', 'total', 'movements.*.amount', 'currency']), 'number, the first amount and the currency (no confidence, no value) count 0');
        self::assertSame(0.6, AutoApproval::readConfidence($doc, ['number', 'total', 'movements.*.amount']));
        self::assertSame(1.0, AutoApproval::readConfidence($doc, ['total', 'movements.*.date']), 'a wildcard path without confidence is not counted');

        // Wired through the document type registry: a built-in type's material fields; a host type without any.
        $types = new DocumentTypeRegistry([new BankStatementType(), new FakeDocumentType()]);
        $auto  = new AutoApproval($this->policy, new Settings($this->config), $this->store, new SequentialIdGenerator(), $this->events, new Auditor($this->audit), new MockClock(Extractions::NOW), true, ['fake', 'bank_statement'], AutoApproval::DEFAULT_ENGINES, null, AutoApproval::DEFAULT_ACTOR, 72, $this->logger, $types);
        self::assertSame('material_missing', $auto->refusal(self::pending(type: 'bank_statement')), 'IBAN, currency and balances empty');
        self::assertNull($auto->refusal(self::pending()), 'a host type without material fields');
    }

    /**
     * ZNV-L4: the auditor's cases. Many well-read rows lift the mean above the threshold, but an empty counterparty
     * name is still refused, whatever the score.
     */
    public function testAnEmptyMaterialFieldRefusesWhateverTheScore(): void
    {
        $lines = [];
        for ($i = 0; $i < 30; ++$i) {
            $lines[] = ['description' => 'Item ' . $i, 'quantity' => '1', 'unit_price' => '1.00', 'amount' => '1.00'];
        }
        $invoice = ['number' => 'F-1', 'issue_date' => '2026-01-05', 'currency' => 'EUR', 'issuer' => ['name' => '', 'tax_id' => 'B12345674'], 'total' => '30.00', 'lines' => $lines];
        $receipt = ['date' => '2026-01-05', 'currency' => 'EUR', 'merchant' => ['name' => null], 'total' => '30.00', 'lines' => $lines];
        $auto    = new AutoApproval($this->policy, new Settings($this->config), $this->store, new SequentialIdGenerator(), $this->events, new Auditor($this->audit), new MockClock(Extractions::NOW), true, ['invoice', 'receipt'], AutoApproval::DEFAULT_ENGINES, null, AutoApproval::DEFAULT_ACTOR, 72, $this->logger, new DocumentTypeRegistry([new InvoiceType(), new ReceiptType()]));

        foreach (['invoice' => $invoice, 'receipt' => $receipt] as $type => $payload) {
            $doc  = Extractions::make(1, status: ExtractionStatus::PendingReview, tenant: 'acme', documentType: $type, version: 3, payload: $payload, fieldConfidence: array_fill_keys(self::paths($payload), 0.99), engine: 'norma43');
            $read = AutoApproval::readConfidence($doc, ($type === 'invoice' ? new InvoiceType() : new ReceiptType())->autoApprovalFields());
            self::assertGreaterThanOrEqual(0.98, $read, $type . ': the mean alone would pass');
            self::assertSame('material_missing', $auto->refusal($doc), $type);

            $filled                                                      = $payload;
            $filled[$type === 'invoice' ? 'issuer' : 'merchant']['name'] = 'Acme';
            $complete                                                    = Extractions::make(1, status: ExtractionStatus::PendingReview, tenant: 'acme', documentType: $type, version: 3, payload: $filled, fieldConfidence: array_fill_keys(self::paths($filled), 0.99), engine: 'norma43');
            self::assertNull($auto->refusal($complete), $type . ' with the name read');
        }
    }

    /**
     * @return iterable<string, array{AbstractDocumentType}>
     */
    public static function builtInTypes(): iterable
    {
        foreach ([new InvoiceType(), new ReceiptType(), new BankStatementType(), new TransferReceiptType(), new CardStatementType(), new UtilityBillType(), new PurchaseOrderType(), new DeliveryNoteType()] as $type) {
            yield $type->name() => [$type];
        }
    }

    /**
     * ZNV-L4: for every built-in type, a document with every material field read passes the gate, and blanking any
     * one of them (a scalar, or the field of one row among 30) refuses it.
     */
    #[DataProvider('builtInTypes')]
    public function testEveryMaterialFieldOfEveryBuiltInTypeIsAHardCondition(AbstractDocumentType $type): void
    {
        $fields   = $type->autoApprovalFields();
        $complete = [];
        foreach ($fields as $path) {
            self::put($complete, $path, 'x');
        }
        self::assertFalse(AutoApproval::materialMissing(Extractions::make(1, payload: $complete), $fields));

        foreach ($fields as $path) {
            foreach (['', '  ', null] as $empty) {
                $payload = $complete;
                self::put($payload, $path, $empty, 17);
                self::assertTrue(AutoApproval::materialMissing(Extractions::make(1, payload: $payload), $fields), $type->name() . ' ' . $path);
            }
        }
    }

    /**
     * ZNV-v-I2: a purchase order or delivery note without lines is complete in its material fields, but the type warns
     * `NO_LINES`, and a warning refuses the automatic approval like every issue.
     */
    public function testAnOrderOrDeliveryNoteWithoutLinesIsRefusedByItsWarning(): void
    {
        $auto     = new AutoApproval($this->policy, new Settings($this->config), $this->store, new SequentialIdGenerator(), $this->events, new Auditor($this->audit), new MockClock(Extractions::NOW), true, ['purchase_order', 'delivery_note'], AutoApproval::DEFAULT_ENGINES, null, AutoApproval::DEFAULT_ACTOR, 72, $this->logger, new DocumentTypeRegistry([new PurchaseOrderType(), new DeliveryNoteType()]));
        $payloads = [
            'purchase_order' => ['number' => 'PO-1', 'issue_date' => '2026-01-05', 'currency' => 'EUR', 'supplier' => ['name' => 'Acme'], 'total' => '0.00', 'lines' => []],
            'delivery_note'  => ['number' => 'DN-1', 'order_number' => 'PO-1', 'delivery_date' => '2026-01-05', 'supplier' => ['name' => 'Acme'], 'lines' => []],
        ];
        foreach ([new PurchaseOrderType(), new DeliveryNoteType()] as $type) {
            $payload = $type->normalise($payloads[$type->name()]);
            $report  = $type->validate($payload, [], 0.99);
            self::assertContains('NO_LINES', $report->codes(), $type->name());
            self::assertFalse(AutoApproval::materialMissing(Extractions::make(1, payload: $payload), $type->autoApprovalFields()), $type->name() . ': no row, nothing missing');
            $doc = Extractions::make(1, status: ExtractionStatus::PendingReview, tenant: 'acme', documentType: $type->name(), version: 3, payload: $payload, issues: $report->issues, fieldConfidence: array_fill_keys(self::paths($payload), 0.99), engine: 'norma43');
            self::assertSame('issues', $auto->refusal($doc), $type->name());
        }
    }

    public function testAListWithoutRowsIsLeftToTheValidation(): void
    {
        self::assertFalse(AutoApproval::materialMissing(Extractions::make(1, payload: ['movements' => []]), ['movements.*.amount']));
        self::assertFalse(AutoApproval::materialMissing(Extractions::make(1, payload: []), ['movements.*.amount']));
        self::assertTrue(AutoApproval::materialMissing(Extractions::make(1, payload: ['movements' => ['not a row']]), ['movements.*.amount']));
        self::assertFalse(AutoApproval::materialMissing(Extractions::make(1, payload: ['total' => '0']), ['total']), 'zero is a value');
    }

    /**
     * Sets a dotted path; a `*` path gets 30 rows, the one at `$row` holding `$value` (the others 'x').
     *
     * @param array<string, mixed> $payload
     */
    private static function put(array &$payload, string $path, mixed $value, ?int $row = null): void
    {
        if (str_contains($path, '.*.')) {
            [$list, $field] = explode('.*.', $path, 2);
            $rows           = is_array($payload[$list] ?? null) ? $payload[$list] : [];
            for ($i = 0; $i < 30; ++$i) {
                $current         = is_array($rows[$i] ?? null) ? $rows[$i] : [];
                $current[$field] = $row === null || $row === $i ? ($row === null ? 'x' : $value) : ($current[$field] ?? 'x');
                $rows[$i]        = $current;
            }
            $payload[$list] = $rows;

            return;
        }
        $keys = explode('.', $path);
        $last = array_pop($keys);
        $node = &$payload;
        foreach ($keys as $key) {
            if (!is_array($node[$key] ?? null)) {
                $node[$key] = [];
            }
            $node = &$node[$key];
        }
        $node[$last] = $row === null ? 'x' : $value;
    }

    /**
     * The dotted paths of the scalar leaves of a payload.
     *
     * @param array<array-key, mixed> $data
     *
     * @return list<string>
     */
    private static function paths(array $data, string $prefix = ''): array
    {
        $out = [];
        foreach ($data as $key => $value) {
            $path = $prefix . $key;
            if (is_array($value)) {
                foreach (self::paths($value, $path . '.') as $leaf) {
                    $out[] = $leaf;
                }
            } else {
                $out[] = $path;
            }
        }

        return $out;
    }

    public function testOneHostMatchPerPartyIsFine(): void
    {
        self::assertNull($this->auto()->refusal(self::pending(partyMatches: ['vendor' => [new PartyMatch(new SubjectRef('supplier', 's1'), 0.9, PartyMatch::IBAN_EXACT)]])));
    }

    public function testOffUnlessEnabledInTheConfiguration(): void
    {
        $doc  = $this->store->put(self::pending());
        $auto = $this->auto(enabled: false);

        self::assertSame('disabled', $auto->refusal($doc));
        self::assertSame([], $auto->approve([$doc]));
        self::assertSame([], $this->policy->asked, 'the tenant is not even asked');
    }

    public function testNoDocumentTypeListedMeansNone(): void
    {
        self::assertSame('document_type', $this->auto(types: [])->refusal(self::pending()));
    }

    public function testLlmAndOcrEnginesOnlyWhenListed(): void
    {
        self::assertNull($this->auto(engines: ['openai_compatible'])->refusal(self::pending(engine: 'openai_compatible')));
        self::assertSame('engine', $this->auto()->refusal(self::pending(engine: 'openai_compatible')));
    }

    public function testAPolicyWithoutTheMethodOrAFailingOneNeverApproves(): void
    {
        $direct = new class implements TenantPolicyInterface {
            public function allowsRemote(TenantId $tenant, string $engine): bool
            {
                return true;
            }
        };
        self::assertSame('tenant', $this->auto(policy: $direct)->refusal(self::pending()));
        self::assertSame('tenant', $this->auto(policy: new ConfigurableTenantPolicy())->refusal(self::pending()));

        $this->policy->fail = true;
        self::assertSame('tenant', $this->auto()->refusal(self::pending()));
        self::assertContains('warning: Document extract: the tenant policy failed; no automatic approval.', $this->logger->lines());
    }

    public function testTheThresholdComesFromTheProviderPerTenantAndFailsClosed(): void
    {
        $this->config->autoApprovalThresholds['acme'] = 0.995;
        self::assertSame('confidence', $this->auto()->refusal(self::pending()));

        $this->config->autoApprovalThresholds['acme'] = 0.5;
        self::assertSame('confidence', $this->auto()->refusal(self::pending(confidence: 0.899)), 'never below the 0.90 floor');
        self::assertNull($this->auto()->refusal(self::pending(confidence: 0.9)));

        $this->config->fail = true;
        self::assertSame('settings', $this->auto()->refusal(self::pending()));

        $configured = new AutoApproval($this->policy, new Settings(new ConfiguredConfigProvider(), autoApprovalMinConfidence: 0.95), $this->store, new SequentialIdGenerator(), $this->events, new Auditor($this->audit), new MockClock(Extractions::NOW), true, ['fake']);
        self::assertNull($configured->refusal(self::pending(confidence: 0.95)), 'auto_approval.min_confidence without a provider answer');
        self::assertSame('confidence', $configured->refusal(self::pending(confidence: 0.949)));
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string|null}>
     */
    public static function amounts(): iterable
    {
        yield 'total within' => [['total' => '100.00'], null];
        yield 'total at the ceiling' => [['total' => '100.0000'], null];
        yield 'total above' => [['total' => '100.01'], 'amount'];
        yield 'negative total above' => [['total' => '-100.01'], 'amount'];
        yield 'amount above' => [['amount' => '250'], 'amount'];
        yield 'movements summed as absolute values' => [['movements' => [['amount' => '60.00'], ['amount' => '-40.00']]], null];
        yield 'movements above' => [['movements' => [['amount' => '60.00'], ['amount' => '-40.01']]], 'amount'];
        yield 'a movement without an amount' => [['movements' => [['date' => '2026-01-01']]], 'amount'];
        yield 'a movement that is not a row' => [['movements' => ['60.00']], 'amount'];
        yield 'a total that is not a decimal' => [['total' => '1,000.00'], 'amount'];
        yield 'a total that is not text' => [['total' => 12], 'amount'];
        yield 'beyond the decimal range' => [['movements' => [['amount' => '999999999999999']]], 'amount'];
        yield 'no amount at all' => [['number' => 'A1'], null];
    }

    /**
     * @param array<string, mixed> $payload
     */
    #[DataProvider('amounts')]
    public function testTheCeilingCoversTotalsAmountsAndMovements(array $payload, ?string $reason): void
    {
        self::assertSame($reason, $this->auto(maxTotal: '100')->refusal(self::pending(payload: $payload)));
        self::assertNull($this->auto()->refusal(self::pending(payload: $payload)), 'no ceiling by default');
    }

    public function testASplitFileIsApprovedOnlyWhenEveryPartIsClean(): void
    {
        $first  = $this->store->put(self::pending(id: 1, splitGroup: 1, splitPart: 1));
        $second = $this->store->put(self::pending(id: 2, splitGroup: 1, splitPart: 2));
        $third  = $this->store->put(self::pending(id: 3, engine: 'tesseract', splitGroup: 1, splitPart: 3));

        $approved = $this->auto()->approve([$first, $second, $third]);
        self::assertSame([1, 2], array_map(static fn (Extraction $e): ?int => $e->splitPart, $approved), 'each part on its own conditions');

        $this->store = new InMemoryExtractionStore();
        $parts       = [$this->store->put(self::pending(id: 1, splitGroup: 1, splitPart: 1)), $this->store->put(self::pending(id: 2, issues: [Issue::error('BALANCE_MISMATCH', 'closing_balance')], splitGroup: 1, splitPart: 2))];
        self::assertSame([], $this->auto()->approve($parts), 'one part with an issue keeps the whole file for a person');
        self::assertSame('split_group', $this->auto()->refusal($parts[0], false));
    }

    /**
     * ZNT-L4: the earlier upload of the same file was never split (split_accounts off, too_many_accounts, a failure
     * before the split), so only part 1 of the re-upload is marked a duplicate; the other parts must not be approved.
     */
    public function testNoPartOfASplitFileIsApprovedWhenAnyPartIsADuplicate(): void
    {
        $parts = [
            $this->store->put(self::pending(id: 1, duplicateOf: 9, splitGroup: 1, splitPart: 1)),
            $this->store->put(self::pending(id: 2, splitGroup: 1, splitPart: 2)),
            $this->store->put(self::pending(id: 3, splitGroup: 1, splitPart: 3)),
        ];
        self::assertSame([], $this->auto()->approve($parts), 'a resubmitted file stays with a person');
        self::assertSame('duplicate', $this->auto()->refusal($parts[0], true, true));
        self::assertSame('split_duplicate', $this->auto()->refusal($parts[1], true, true));
        self::assertNull($this->auto()->refusal($parts[1]), 'on its own the part would pass');

        $this->store = new InMemoryExtractionStore();
        $last        = [$this->store->put(self::pending(id: 1, splitGroup: 1, splitPart: 1)), $this->store->put(self::pending(id: 2, duplicateOf: 8, splitGroup: 1, splitPart: 2))];
        self::assertSame([], $this->auto()->approve($last), 'a later duplicate part refuses the first one too');
    }

    public function testALostConditionalWriteApprovesNothing(): void
    {
        $doc                         = $this->store->put(self::pending());
        $this->store->updateOutcomes = [false];

        self::assertSame([], $this->auto()->approve([$doc]));
        self::assertSame(ExtractionStatus::PendingReview, $this->store->get($doc->id)?->status);
    }

    public function testAReviewerWhoChangedTheVersionWins(): void
    {
        $doc = $this->store->put(self::pending());
        $this->store->put(Extractions::make(1, status: ExtractionStatus::Rejected, version: 4, engine: 'norma43', confidence: 0.99));

        self::assertSame([], $this->auto()->approve([$doc]), 'the approval is conditional on the version it saw');
        self::assertSame(ExtractionStatus::Rejected, $this->store->get($doc->id)?->status);
    }

    /**
     * @param list<string>|null $types
     * @param list<string> $engines
     */
    private function auto(bool $enabled = true, ?array $types = null, array $engines = AutoApproval::DEFAULT_ENGINES, ?string $maxTotal = null, string $actor = AutoApproval::DEFAULT_ACTOR, int $reopenHours = 72, ?TenantPolicyInterface $policy = null): AutoApproval
    {
        return new AutoApproval(
            $policy ?? $this->policy,
            new Settings($this->config),
            $this->store,
            new SequentialIdGenerator(),
            $this->events,
            new Auditor($this->audit),
            new MockClock(Extractions::NOW),
            $enabled,
            $types ?? ['fake'],
            $engines,
            $maxTotal,
            $actor,
            $reopenHours,
            $this->logger,
        );
    }

    /**
     * @param array<string, mixed> $payload
     * @param list<Issue> $issues
     * @param array<string, list<PartyMatch>> $partyMatches
     * @param list<SubjectRef> $subjects
     */
    private static function pending(
        int $id = 1,
        ExtractionStatus $status = ExtractionStatus::PendingReview,
        string $tenant = 'acme',
        string $type = 'fake',
        ?string $engine = 'norma43',
        ?float $confidence = 0.99,
        array $payload = ['total' => '10.00'],
        array $issues = [],
        array $partyMatches = [],
        ?int $duplicateOf = null,
        array $subjects = [],
        ?int $splitGroup = null,
        ?int $splitPart = null,
    ): Extraction {
        // Every top-level field read with the given confidence; the document confidence is lower on purpose (empty
        // optional fields count as 0 there and are left out of the read confidence).
        $fieldConfidence = $confidence === null ? [] : array_fill_keys(array_map('strval', array_keys($payload)), $confidence);

        return Extractions::make($id, status: $status, tenant: $tenant, documentType: $type, version: 3, subjects: $subjects, payload: $payload, issues: $issues, fieldConfidence: $fieldConfidence, partyMatches: $partyMatches, engine: $engine, confidence: $confidence === null ? null : $confidence - 0.3, duplicateOf: $duplicateOf, splitGroup: $splitGroup, splitPart: $splitPart);
    }
}
