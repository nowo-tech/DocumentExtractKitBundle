<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Tests\Unit\Application;

use Nowo\DocumentExtractKitBundle\Application\Auditor;
use Nowo\DocumentExtractKitBundle\Application\DocumentTypeRegistry;
use Nowo\DocumentExtractKitBundle\Application\PartyMatcher;
use Nowo\DocumentExtractKitBundle\Application\ReviewService;
use Nowo\DocumentExtractKitBundle\Application\Settings;
use Nowo\DocumentExtractKitBundle\Domain\Event\DocumentCorrected;
use Nowo\DocumentExtractKitBundle\Domain\Exception\ExtractionNotFoundException;
use Nowo\DocumentExtractKitBundle\Domain\Exception\InvalidReviewDataException;
use Nowo\DocumentExtractKitBundle\Domain\Exception\StaleExtractionException;
use Nowo\DocumentExtractKitBundle\Domain\Model\ActorId;
use Nowo\DocumentExtractKitBundle\Domain\Model\Extraction;
use Nowo\DocumentExtractKitBundle\Domain\Model\ExtractionStatus;
use Nowo\DocumentExtractKitBundle\Domain\Model\TenantId;
use Nowo\DocumentExtractKitBundle\Domain\Type\BankStatementType;
use Nowo\DocumentExtractKitBundle\Domain\Type\InvoiceType;
use Nowo\DocumentExtractKitBundle\Domain\Validation\Issue;
use Nowo\DocumentExtractKitBundle\Tests\Support\ConfigurableSubjectAccess;
use Nowo\DocumentExtractKitBundle\Tests\Support\Extractions;
use Nowo\DocumentExtractKitBundle\Tests\Support\FakeConfigProvider;
use Nowo\DocumentExtractKitBundle\Tests\Support\FakeDocumentType;
use Nowo\DocumentExtractKitBundle\Tests\Support\ImmediateWriteRunner;
use Nowo\DocumentExtractKitBundle\Tests\Support\InMemoryExtractionStore;
use Nowo\DocumentExtractKitBundle\Tests\Support\RecordingAuditSink;
use Nowo\DocumentExtractKitBundle\Tests\Support\RecordingEventDispatcher;
use Nowo\DocumentExtractKitBundle\Tests\Support\RowListDocumentType;
use Nowo\DocumentExtractKitBundle\Tests\Support\ScriptedPartyResolver;
use Nowo\DocumentExtractKitBundle\Tests\Support\SequentialIdGenerator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

use function array_column;
use function array_filter;
use function array_map;
use function array_values;
use function str_repeat;

/**
 * Row corrections: add, change, move and remove rows of the editable lists, with the version check, the whole payload
 * normalised and validated again, the field confidence following the rows, audits with counts and the event.
 */
#[CoversClass(ReviewService::class)]
final class ReviewServiceRowsTest extends TestCase
{
    private InMemoryExtractionStore $store;

    private RecordingEventDispatcher $events;

    private RecordingAuditSink $audit;

    private TenantId $tenant;

    private ActorId $bob;

    private RowListDocumentType $rows;

    protected function setUp(): void
    {
        $this->store  = new InMemoryExtractionStore();
        $this->events = new RecordingEventDispatcher();
        $this->audit  = new RecordingAuditSink();
        $this->tenant = new TenantId('acme');
        $this->bob    = new ActorId('bob');
        $this->rows   = new RowListDocumentType(['items' => 3, 'nofields' => 5, 'zero' => 0], ['total', 'items.*.amount', 'items.*.note', 'zero.*.amount', 'other.*.amount', 'items.*.Bad']);
    }

    public function testListsTheEditableRowListsOfAType(): void
    {
        $service = $this->service();

        self::assertSame([], $service->collections(new FakeDocumentType()), 'a type that does not extend the abstract type has none');
        self::assertSame(['items' => ['max' => 3, 'fields' => ['amount', 'note']]], $service->collections($this->rows), 'lists without fields or rows are left out');
        self::assertSame([
            'lines' => ['max' => 500, 'fields' => ['description', 'quantity', 'unit_price', 'tax_rate', 'amount']],
            'taxes' => ['max' => 20, 'fields' => ['rate', 'base', 'amount']],
        ], $service->collections(new InvoiceType()));
        self::assertSame(['movements' => ['max' => 5000, 'fields' => ['date', 'value_date', 'amount', 'description', 'reference', 'balance']]], $service->collections(new BankStatementType()));
    }

    public function testAddsARowAtTheEndAndValidatesTheWholeDocumentAgain(): void
    {
        $this->seedInvoice();

        $next = $this->service()->addRow($this->tenant, SequentialIdGenerator::id(1), 3, $this->bob, 'lines', ['description' => ' Delivery ', 'amount' => '5.00']);

        self::assertSame(4, $next->version);
        $lines = $next->payload['lines'];
        self::assertIsArray($lines);
        self::assertCount(2, $lines);
        self::assertSame(['description' => 'Delivery', 'quantity' => null, 'unit_price' => null, 'tax_rate' => null, 'amount' => '5.00'], $lines[1]);
        self::assertSame(['LINES_SUM_MISMATCH'], array_map(static fn (Issue $i): string => $i->code, array_values(array_filter($next->issues, static fn (Issue $i): bool => $i->field === 'subtotal'))));
        self::assertSame(1.0, $next->fieldConfidence['lines.1.amount']);
        self::assertSame(1.0, $next->fieldConfidence['lines.1.description']);
        self::assertSame(0.0, $next->fieldConfidence['lines.1.quantity'], 'an empty field of the new row is not confirmed');
        self::assertSame('bob', $next->reviewedBy?->value);
        self::assertSame($next, $this->store->get(SequentialIdGenerator::id(1)));
        self::assertSame(['correct:allowed'], $this->audit->summary());
        self::assertSame(['collection' => 'lines', 'rows_added' => 1, 'rows_removed' => 0, 'rows_changed' => 0], $this->audit->entries[0]->context, 'counts only, never values');
        $event = $this->events->ofClass(DocumentCorrected::class)[0];
        self::assertSame(4, $event->extractionVersion);
        self::assertSame('invoice', $event->documentType);
        self::assertSame('lines', $event->collection);
        self::assertSame([0, 1, 0, 0], [$event->fieldsChanged, $event->rowsAdded, $event->rowsRemoved, $event->rowsChanged]);
    }

    public function testACardNumberInANewRowIsMasked(): void
    {
        $this->seedInvoice();

        $next = $this->service()->addRow($this->tenant, SequentialIdGenerator::id(1), 3, $this->bob, 'lines', ['description' => 'Card 5555555555554444', 'amount' => '5.00']);

        $lines = $next->payload['lines'];
        self::assertIsArray($lines);
        self::assertIsArray($lines[1]);
        self::assertSame('Card ************4444', $lines[1]['description']);
    }

    public function testAddingAtAPositionMovesTheConfidenceOfTheFollowingRows(): void
    {
        $this->seedRows([['amount' => '1', 'note' => 'a'], ['amount' => '2', 'note' => null]], ['items.0.amount' => 0.4, 'items.0.note' => 0.3, 'items.1.amount' => 0.2, 'items.1' => 0.1, 'total' => 0.9, 'itemsx.0.amount' => 0.5]);

        $next = $this->service()->addRow($this->tenant, SequentialIdGenerator::id(1), 3, $this->bob, 'items', ['amount' => '9'], 0);

        self::assertSame([['amount' => '9', 'note' => null], ['amount' => '1', 'note' => 'a'], ['amount' => '2', 'note' => null]], $next->payload['items']);
        self::assertSame(['items.1.amount' => 0.4, 'items.1.note' => 0.3, 'items.2.amount' => 0.2, 'items.2' => 0.1, 'total' => 0.9, 'itemsx.0.amount' => 0.5, 'items.0.amount' => 1.0], $next->fieldConfidence);
    }

    public function testAddsTheFirstRowOfAMissingList(): void
    {
        $this->seedRows(null);

        $next = $this->service()->addRow($this->tenant, SequentialIdGenerator::id(1), 3, $this->bob, 'items', ['note' => 'x']);

        self::assertSame([['amount' => null, 'note' => 'x']], $next->payload['items']);
    }

    /**
     * @return iterable<string, array{string, array<string, string|null>, int|null, list<string>}>
     */
    public static function refusedAdds(): iterable
    {
        yield 'list not editable' => ['zero', ['amount' => '1'], null, ['zero']];
        yield 'unknown list' => ['nope', ['amount' => '1'], null, ['nope']];
        yield 'unknown field' => ['items', ['amount' => '1', 'bogus' => 'x'], null, ['items.*.bogus']];
        yield 'too long' => ['items', ['note' => str_repeat('x', 501)], null, ['items.*.note']];
        yield 'empty row' => ['items', ['amount' => null], null, ['items']];
        yield 'before the start' => ['items', ['amount' => '1'], -1, ['items']];
        yield 'after the end' => ['items', ['amount' => '1'], 3, ['items']];
    }

    /**
     * @param array<string, string|null> $values
     * @param list<string> $refused
     */
    #[DataProvider('refusedAdds')]
    public function testRefusesRowsThatDoNotFit(string $collection, array $values, ?int $position, array $refused): void
    {
        $this->seedRows([['amount' => '1'], ['amount' => '2']]);

        try {
            $this->service()->addRow($this->tenant, SequentialIdGenerator::id(1), 3, $this->bob, $collection, $values, $position);
            self::fail('Expected a refusal.');
        } catch (InvalidReviewDataException $e) {
            self::assertSame($refused, $e->fields);
        }
        self::assertSame(3, $this->store->get(SequentialIdGenerator::id(1))?->version);
        self::assertSame([], $this->audit->entries);
        self::assertSame([], $this->events->events);
    }

    public function testRefusesARowOverTheMaximum(): void
    {
        $this->seedRows([['amount' => '1'], ['amount' => '2'], ['amount' => '3']]);

        $this->expectException(InvalidReviewDataException::class);
        $this->service()->addRow($this->tenant, SequentialIdGenerator::id(1), 3, $this->bob, 'items', ['amount' => '4']);
    }

    public function testChangesARowAndMovesItDown(): void
    {
        $this->seedRows([['amount' => '1', 'note' => 'a'], ['amount' => '2'], ['amount' => '3']], ['items.0.amount' => 0.1, 'items.0.note' => 0.2, 'items.1.amount' => 0.3, 'items.2.amount' => 0.4]);

        $next = $this->service()->editRow($this->tenant, SequentialIdGenerator::id(1), 3, $this->bob, 'items', 0, ['amount' => '1', 'note' => 'b'], 2);

        self::assertSame([['amount' => '2'], ['amount' => '3'], ['amount' => '1', 'note' => 'b']], $next->payload['items']);
        self::assertSame(['items.2.amount' => 0.1, 'items.2.note' => 1.0, 'items.0.amount' => 0.3, 'items.1.amount' => 0.4], $next->fieldConfidence);
        self::assertSame(['collection' => 'items', 'rows_added' => 0, 'rows_removed' => 0, 'rows_changed' => 1], $this->audit->entries[0]->context);
        self::assertSame(1, $this->events->ofClass(DocumentCorrected::class)[0]->rowsChanged);
    }

    public function testMovesARowUpWithoutChangingIt(): void
    {
        $this->seedRows([['amount' => '1'], ['amount' => '2'], 'scalar'], ['items.0.amount' => 0.1, 'items.1.amount' => 0.2]);

        $next = $this->service()->editRow($this->tenant, SequentialIdGenerator::id(1), 3, $this->bob, 'items', 2, [], 0);

        self::assertSame([[], ['amount' => '1'], ['amount' => '2']], $next->payload['items'], 'a malformed row is kept as an empty row');
        self::assertSame(['items.1.amount' => 0.1, 'items.2.amount' => 0.2], $next->fieldConfidence);
    }

    public function testChangesARowInPlace(): void
    {
        $this->seedRows([['amount' => '1'], ['amount' => '2']], ['items.0.amount' => 0.1, 'items.1.amount' => 0.2]);

        $next = $this->service()->editRow($this->tenant, SequentialIdGenerator::id(1), 3, $this->bob, 'items', 1, ['amount' => null]);

        self::assertSame([['amount' => '1'], ['amount' => null]], $next->payload['items']);
        self::assertSame(['items.0.amount' => 0.1, 'items.1.amount' => 1.0], $next->fieldConfidence);
    }

    public function testAnEditWithoutChangesWritesNothing(): void
    {
        $current = $this->seedRows([['amount' => '1', 'note' => null]]);

        $same = $this->service()->editRow($this->tenant, SequentialIdGenerator::id(1), 3, $this->bob, 'items', 0, ['amount' => '1', 'note' => null], 0);

        self::assertSame($current, $same);
        self::assertSame([], $this->audit->entries);
        self::assertSame([], $this->events->events);
    }

    /**
     * @return iterable<string, array{int, array<string, string|null>, int|null}>
     */
    public static function refusedEdits(): iterable
    {
        yield 'missing row' => [5, ['amount' => '1'], null];
        yield 'moved past the end' => [0, ['amount' => '1'], 2];
        yield 'moved before the start' => [0, ['amount' => '1'], -1];
        yield 'unknown field' => [0, ['bogus' => '1'], null];
    }

    /**
     * @param array<string, string|null> $values
     */
    #[DataProvider('refusedEdits')]
    public function testRefusesEditsThatDoNotFit(int $index, array $values, ?int $position): void
    {
        $this->seedRows([['amount' => '1'], ['amount' => '2']]);

        $this->expectException(InvalidReviewDataException::class);
        $this->service()->editRow($this->tenant, SequentialIdGenerator::id(1), 3, $this->bob, 'items', $index, $values, $position);
    }

    public function testRemovesARowAndTheFollowingRowsMoveUp(): void
    {
        $this->seedRows([['amount' => '1'], ['amount' => '2'], ['amount' => '3']], ['items.0.amount' => 0.1, 'items.1.amount' => 0.2, 'items.2.amount' => 0.3]);

        $next = $this->service()->removeRow($this->tenant, SequentialIdGenerator::id(1), 3, $this->bob, 'items', 1);

        self::assertSame([['amount' => '1'], ['amount' => '3']], $next->payload['items']);
        self::assertSame(['items.0.amount' => 0.1, 'items.1.amount' => 0.3], $next->fieldConfidence);
        self::assertSame(['collection' => 'items', 'rows_added' => 0, 'rows_removed' => 1, 'rows_changed' => 0], $this->audit->entries[0]->context);
        self::assertSame(1, $this->events->ofClass(DocumentCorrected::class)[0]->rowsRemoved);
    }

    public function testRemovingTheLastMovementOfAStatementIsValidatedAgain(): void
    {
        $this->store->put(Extractions::make(1, status: ExtractionStatus::PendingReview, documentType: 'bank_statement', version: 3, payload: (new BankStatementType())->normalise([
            'opening_balance' => '10.00', 'closing_balance' => '15.00', 'currency' => 'EUR', 'account' => ['iban' => 'ES9121000418450200051332'],
            'movements'       => [['date' => '2026-01-02', 'amount' => '5.00']],
        ])));

        $next = $this->service()->removeRow($this->tenant, SequentialIdGenerator::id(1), 3, $this->bob, 'movements', 0);

        self::assertSame([], $next->payload['movements']);
        self::assertContains('BALANCE_MISMATCH', array_column(array_map(static fn (Issue $i): array => ['code' => $i->code], $next->issues), 'code'));
        self::assertContains('NO_MOVEMENTS', array_column(array_map(static fn (Issue $i): array => ['code' => $i->code], $next->issues), 'code'));
    }

    public function testRefusesToRemoveARowThatDoesNotExistOrOfAListThatIsNotEditable(): void
    {
        $this->seedRows([['amount' => '1']]);
        $service = $this->service();

        foreach ([['items', 1], ['zero', 0]] as [$collection, $index]) {
            try {
                $service->removeRow($this->tenant, SequentialIdGenerator::id(1), 3, $this->bob, $collection, $index);
                self::fail('Expected a refusal.');
            } catch (InvalidReviewDataException $e) {
                self::assertSame([$collection], $e->fields);
            }
        }
    }

    public function testRowChangesNameTheVersionTheReviewerSaw(): void
    {
        $this->seedRows([['amount' => '1']]);
        $service = $this->service();
        $id      = SequentialIdGenerator::id(1);

        $calls = [
            fn (): Extraction => $service->addRow($this->tenant, $id, 2, $this->bob, 'items', ['amount' => '1']),
            fn (): Extraction => $service->editRow($this->tenant, $id, 4, $this->bob, 'items', 0, ['amount' => '2']),
            fn (): Extraction => $service->removeRow($this->tenant, $id, 2, $this->bob, 'items', 0),
        ];
        foreach ($calls as $call) {
            try {
                $call();
                self::fail('Expected a stale version.');
            } catch (StaleExtractionException) {
            }
        }

        $this->expectException(ExtractionNotFoundException::class);
        $service->removeRow(new TenantId('other'), $id, 3, $this->bob, 'items', 0);
    }

    public function testRowsOfADecidedDocumentCannotChange(): void
    {
        $this->seedRows([['amount' => '1']], status: ExtractionStatus::Approved);

        $this->expectException(StaleExtractionException::class);
        $this->service()->removeRow($this->tenant, SequentialIdGenerator::id(1), 3, $this->bob, 'items', 0);
    }

    public function testALostRaceWritesNothingAndIsStale(): void
    {
        $this->seedRows([['amount' => '1']]);
        $this->store->updateOutcomes = [false];

        try {
            $this->service()->removeRow($this->tenant, SequentialIdGenerator::id(1), 3, $this->bob, 'items', 0);
            self::fail('Expected a stale version.');
        } catch (StaleExtractionException) {
        }
        self::assertSame([], $this->audit->entries);
        self::assertSame([], $this->events->events);
        self::assertSame([['amount' => '1']], $this->store->get(SequentialIdGenerator::id(1))?->payload['items']);
    }

    /**
     * An invoice with one line of 10.00 (subtotal 10.00).
     */
    private function seedInvoice(): Extraction
    {
        $payload = (new InvoiceType())->normalise([
            'number'   => 'F-1', 'issue_date' => '2026-01-02', 'currency' => 'EUR',
            'lines'    => [['description' => 'Work', 'quantity' => '1', 'unit_price' => '10.00', 'amount' => '10.00']],
            'subtotal' => '10.00', 'tax_total' => '0.00', 'total' => '10.00',
        ]);

        return $this->store->put(Extractions::make(1, status: ExtractionStatus::PendingReview, documentType: 'invoice', version: 3, payload: $payload, fieldConfidence: ['lines.0.amount' => 0.97]));
    }

    /**
     * An extraction of the row-list type.
     *
     * @param list<mixed>|null $items
     * @param array<string, float> $confidence
     */
    private function seedRows(?array $items, array $confidence = [], ExtractionStatus $status = ExtractionStatus::PendingReview): Extraction
    {
        $payload = ['total' => '1'] + ($items === null ? [] : ['items' => $items]);

        return $this->store->put(Extractions::make(1, status: $status, documentType: 'rows', version: 3, payload: $payload, fieldConfidence: $confidence));
    }

    private function service(): ReviewService
    {
        return new ReviewService(
            $this->store,
            new DocumentTypeRegistry([new FakeDocumentType(), new InvoiceType(), new BankStatementType(), $this->rows]),
            new PartyMatcher(new ScriptedPartyResolver()),
            new Settings(new FakeConfigProvider()),
            new ConfigurableSubjectAccess(),
            new SequentialIdGenerator(),
            new ImmediateWriteRunner(),
            $this->events,
            new Auditor($this->audit),
            new MockClock('2026-01-05 09:00:00'),
        );
    }
}
