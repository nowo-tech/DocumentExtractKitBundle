<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Tests\Unit\Application;

use Nowo\DocumentExtractKitBundle\Application\Auditor;
use Nowo\DocumentExtractKitBundle\Application\ThreeWayMatcher;
use Nowo\DocumentExtractKitBundle\Domain\Exception\ExtractionNotFoundException;
use Nowo\DocumentExtractKitBundle\Domain\Exception\InvalidReviewDataException;
use Nowo\DocumentExtractKitBundle\Domain\Exception\StaleExtractionException;
use Nowo\DocumentExtractKitBundle\Domain\Model\ActorId;
use Nowo\DocumentExtractKitBundle\Domain\Model\Extraction;
use Nowo\DocumentExtractKitBundle\Domain\Model\ExtractionStatus;
use Nowo\DocumentExtractKitBundle\Domain\Model\MatchDecision;
use Nowo\DocumentExtractKitBundle\Domain\Model\TenantId;
use Nowo\DocumentExtractKitBundle\Domain\Model\ThreeWayMatch;
use Nowo\DocumentExtractKitBundle\Domain\Port\WriteRunnerInterface;
use Nowo\DocumentExtractKitBundle\Tests\Support\Extractions;
use Nowo\DocumentExtractKitBundle\Tests\Support\ImmediateWriteRunner;
use Nowo\DocumentExtractKitBundle\Tests\Support\InMemoryExtractionStore;
use Nowo\DocumentExtractKitBundle\Tests\Support\InMemoryThreeWayMatchStore;
use Nowo\DocumentExtractKitBundle\Tests\Support\RecordingAuditSink;
use Nowo\DocumentExtractKitBundle\Tests\Support\RecordingLogger;
use Nowo\DocumentExtractKitBundle\Tests\Support\SequentialIdGenerator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

use function array_column;
use function array_keys;
use function array_map;
use function count;

#[CoversClass(ThreeWayMatcher::class)]
#[CoversClass(ThreeWayMatch::class)]
final class ThreeWayMatcherTest extends TestCase
{
    private InMemoryExtractionStore $store;
    private InMemoryThreeWayMatchStore $matches;
    private RecordingAuditSink $audit;
    private RecordingLogger $logger;
    private TenantId $tenant;

    protected function setUp(): void
    {
        $this->store   = new InMemoryExtractionStore();
        $this->matches = new InMemoryThreeWayMatchStore();
        $this->audit   = new RecordingAuditSink();
        $this->logger  = new RecordingLogger();
        $this->tenant  = new TenantId('acme');
    }

    #[Test]
    public function offItDoesNothing(): void
    {
        $matcher = $this->matcher(false);
        $invoice = $this->put(1, 'invoice', self::invoice());
        $matcher->refresh($invoice);

        self::assertFalse($matcher->enabled());
        self::assertSame([], $this->matches->keys);
        self::assertSame([], $matcher->matchesFor($this->tenant, $invoice));
        $this->expectException(ExtractionNotFoundException::class);
        $matcher->decide($this->tenant, $invoice->id, 1, new ActorId('bob'), SequentialIdGenerator::id(2), MatchDecision::Confirmed);
    }

    #[Test]
    public function otherTypesAreLeftOut(): void
    {
        $matcher = $this->matcher();
        $matcher->refresh($this->put(1, 'receipt', ['order_number' => 'PO-1']));

        self::assertTrue($matcher->enabled());
        self::assertSame([], $this->matches->keys);
    }

    #[Test]
    public function anInvoiceAnOrderAndADeliveryNoteOfOneSupplierAreProposedWithTheirLineIssues(): void
    {
        $matcher = $this->matcher();
        $order   = $this->put(1, 'purchase_order', self::order());
        $note    = $this->put(2, 'delivery_note', self::note());
        $invoice = $this->put(3, 'invoice', self::invoice());
        foreach ([$order, $note, $invoice] as $doc) {
            $matcher->refresh($doc);
        }

        self::assertSame(ThreeWayMatcher::orderKey($this->tenant, 'po 1'), $this->matches->orderKeyOf($this->tenant, $invoice->id));
        self::assertNull(ThreeWayMatcher::orderKey($this->tenant, ' - '));
        self::assertNull(ThreeWayMatcher::orderKey($this->tenant, null));
        self::assertNotSame(ThreeWayMatcher::orderKey(new TenantId('other'), 'PO-1'), ThreeWayMatcher::orderKey($this->tenant, 'PO-1'));
        self::assertCount(3, $this->matches->matches);

        // Invoice against the order: price of line 0 off, line 1 invoiced above the order, line 2 not ordered.
        $io = $this->matches->find($this->tenant, $invoice->id, $order->id);
        self::assertNotNull($io);
        self::assertSame(['purchase_order', 'invoice'], [$io->extractionType, $io->relatedType]);
        self::assertSame(MatchDecision::Proposed, $io->decision);
        self::assertSame([
            ['code' => 'price_mismatch', 'line' => 0, 'related_line' => 0],
            ['code' => 'quantity_mismatch', 'line' => 1, 'related_line' => 1],
            ['code' => 'not_ordered', 'line' => 2, 'related_line' => null],
        ], $io->issuesFor($invoice->id));
        self::assertSame('purchase_order', $io->otherType($invoice->id));
        self::assertSame('invoice', $io->otherType($order->id));
        self::assertSame($order->id->value, $io->other($invoice->id)->value);
        self::assertSame($invoice->id->value, $io->other($order->id)->value);

        // Order against the delivery note: line 1 (WIDGET-B) delivered above the order, line 2 not delivered; the extra
        // delivery note line is on neither.
        $on = $this->matches->find($this->tenant, $order->id, $note->id);
        self::assertNotNull($on);
        self::assertSame([
            ['code' => 'not_ordered', 'line' => null, 'related_line' => 2],
            ['code' => 'quantity_mismatch', 'line' => 1, 'related_line' => 1],
            ['code' => 'not_delivered', 'line' => 2, 'related_line' => null],
        ], $on->issuesFor($order->id));

        // Invoice against the delivery note: line 0 invoiced 10, delivered 8.
        $in = $this->matches->find($this->tenant, $note->id, $invoice->id);
        self::assertNotNull($in);
        self::assertSame([
            ['code' => 'not_ordered', 'line' => null, 'related_line' => 2],
            ['code' => 'quantity_mismatch', 'line' => 0, 'related_line' => 0],
            ['code' => 'not_delivered', 'line' => 2, 'related_line' => null],
        ], $in->issuesFor($invoice->id));

        $listed = $matcher->matchesFor($this->tenant, $invoice);
        self::assertSame([$order->id->value, $note->id->value], array_map(static fn (array $e): string => $e['related']->id->value, $listed));
        self::assertSame([], $matcher->matchesFor(new TenantId('other'), $invoice), 'tenant-scoped');
    }

    #[Test]
    public function anInvoiceWithALowerIdThanItsOrderGetsTheSameIssues(): void
    {
        $matcher = $this->matcher();
        $invoice = $this->put(1, 'invoice', self::invoice(currency: 'USD'));
        $order   = $this->put(2, 'purchase_order', self::order());
        $matcher->refresh($invoice);
        $matcher->refresh($order);

        $match = $this->matches->find($this->tenant, $invoice->id, $order->id);
        self::assertNotNull($match);
        self::assertSame('invoice', $match->extractionType);
        self::assertSame(['price_mismatch', 'price_mismatch', 'quantity_mismatch', 'not_ordered'], array_column($match->issues, 'code'));
        self::assertSame(['code' => 'price_mismatch', 'line' => null, 'related_line' => null], $match->issues[0], 'another currency');
    }

    #[Test]
    public function aDeliveryNoteWithALowerIdKeepsTheIssuesOfTheOtherDocument(): void
    {
        $matcher = $this->matcher(quantityTolerance: '5');
        $note    = $this->put(1, 'delivery_note', self::note());
        $order   = $this->put(2, 'purchase_order', self::order());
        $matcher->refresh($note);
        $matcher->refresh($order);

        $match = $this->matches->find($this->tenant, $note->id, $order->id);
        self::assertNotNull($match);
        self::assertSame('delivery_note', $match->extractionType);
        self::assertSame([
            ['code' => 'not_ordered', 'line' => 2, 'related_line' => null],
            ['code' => 'not_delivered', 'line' => null, 'related_line' => 2],
        ], $match->issues, 'within the quantity tolerance');
    }

    #[Test]
    public function suppliersMustAgree(): void
    {
        $matcher = $this->matcher();
        $order   = $this->put(1, 'purchase_order', self::order(supplier: ['name' => 'Acme Supplies, S.L.']));
        $byName  = $this->put(2, 'invoice', self::invoice(issuer: ['name' => 'ACME supplies SL']));
        $other   = $this->put(3, 'delivery_note', self::note(supplier: ['name' => 'Other', 'tax_id' => 'B99999999']));
        $none    = $this->put(4, 'delivery_note', self::note(supplier: []));
        foreach ([$order, $byName, $other, $none] as $doc) {
            $matcher->refresh($doc);
        }

        self::assertSame([ThreeWayMatch::keyOf($order->id, $byName->id)], array_keys($this->matches->matches), 'same name; another tax id; no supplier');
        $taxIds = $this->put(5, 'invoice', self::invoice(issuer: ['name' => 'Acme', 'tax_id' => 'B99999999']));
        $matcher->refresh($taxIds);
        self::assertNotNull($this->matches->find($this->tenant, $other->id, $taxIds->id), 'the tax ids agree');
        self::assertNull($this->matches->find($this->tenant, $byName->id, $taxIds->id), 'two invoices');
    }

    #[Test]
    public function linesPairByCodeThenDescriptionThenPosition(): void
    {
        $matcher = $this->matcher();
        $order   = $this->put(1, 'purchase_order', self::order(lines: [
            ['code' => 'X1', 'description' => 'Bolts', 'quantity' => '5', 'unit_price' => '1.00'],
            ['code' => null, 'description' => 'Nuts', 'quantity' => '5', 'unit_price' => '1.00'],
            ['code' => null, 'description' => null, 'quantity' => '5', 'unit_price' => '1.00'],
        ]));
        $note = $this->put(2, 'delivery_note', self::note(lines: [
            ['code' => null, 'description' => '???', 'quantity' => '5'],
            ['code' => null, 'description' => ' nuts ', 'quantity' => '5'],
            ['code' => 'x1', 'description' => 'Something else', 'quantity' => '5'],
        ]));
        $matcher->refresh($order);
        $matcher->refresh($note);

        $match = $this->matches->find($this->tenant, $order->id, $note->id);
        self::assertNotNull($match);
        self::assertSame([], $match->issues, 'X1 by code, nuts by description, the blank line by position');
    }

    #[Test]
    public function aDocumentThatDropsOutOrChangesItsOrderIsMatchedAgain(): void
    {
        $matcher = $this->matcher();
        $order   = $this->put(1, 'purchase_order', self::order());
        $invoice = $this->put(2, 'invoice', self::invoice());
        $note    = $this->put(3, 'delivery_note', self::note());
        foreach ([$order, $invoice, $note] as $doc) {
            $matcher->refresh($doc);
        }
        self::assertCount(3, $this->matches->matches);
        $before = $this->matches->find($this->tenant, $order->id, $invoice->id);
        $matcher->refresh($invoice);
        self::assertSame($before, $this->matches->find($this->tenant, $order->id, $invoice->id), 'nothing changed, nothing written');

        $moved = $this->put(2, 'invoice', self::invoice(orderNumber: 'PO-2'));
        $matcher->refresh($moved);
        self::assertSame([ThreeWayMatch::keyOf($order->id, $note->id)], array_keys($this->matches->matches));
        self::assertSame(ThreeWayMatcher::orderKey($this->tenant, 'PO-2'), $this->matches->orderKeyOf($this->tenant, $invoice->id));

        $rejected = $this->put(1, 'purchase_order', self::order(), ExtractionStatus::Rejected);
        $matcher->refresh($rejected);
        self::assertSame([], $this->matches->matches);
        self::assertNull($this->matches->orderKeyOf($this->tenant, $order->id));

        $this->put(3, 'delivery_note', [], ExtractionStatus::Approved);
        $this->store->unreadable[$invoice->id->value] = true;
        $matcher->refresh($this->put(4, 'purchase_order', self::order(number: 'PO-2')));
        self::assertSame([], $this->matches->matches, 'an unreadable document is left out');
        self::assertCount(1, $this->logger->records);
    }

    #[Test]
    public function aDocumentThatIsGoneIsLeftOutOfItsGroup(): void
    {
        $matcher = $this->matcher();
        $order   = $this->put(1, 'purchase_order', self::order());
        $invoice = $this->put(2, 'invoice', self::invoice());
        $matcher->refresh($order);
        $matcher->refresh($invoice);
        self::assertCount(1, $matcher->matchesFor($this->tenant, $order));

        $this->store->unreadable[$invoice->id->value] = true;
        self::assertSame([], $matcher->matchesFor($this->tenant, $order));
        $receipt = $this->put(3, 'receipt', ['order_number' => 'PO-1']);
        $this->matches->writeOrderKey($this->tenant, $receipt->id, 'receipt', ThreeWayMatcher::orderKey($this->tenant, 'PO-1'));
        $matcher->refresh($order);
        self::assertSame([], $this->matches->matches);
    }

    #[Test]
    public function aReviewerConfirmsOrRejectsAProposal(): void
    {
        $matcher = $this->matcher();
        $order   = $this->put(1, 'purchase_order', self::order());
        $note    = $this->put(2, 'delivery_note', self::note());
        $invoice = $this->put(3, 'invoice', self::invoice());
        foreach ([$order, $note, $invoice] as $doc) {
            $matcher->refresh($doc);
        }

        $confirmed = $matcher->decide($this->tenant, $invoice->id, 1, new ActorId('bob'), $order->id, MatchDecision::Confirmed);
        self::assertSame(MatchDecision::Confirmed, $confirmed->decision);
        self::assertEquals((new MockClock('2026-01-05 09:00:00'))->now(), $confirmed->decidedAt);
        self::assertSame(['match:allowed'], $this->audit->summary());
        self::assertSame(['related_id' => $order->id->value, 'decision' => 'confirmed'], $this->audit->entries[0]->context);

        // Rejecting the delivery note: nothing is delivered any more for the order and the invoice.
        $matcher->decide($this->tenant, $note->id, 1, new ActorId('bob'), $order->id, MatchDecision::Rejected);
        $io = $this->matches->find($this->tenant, $order->id, $invoice->id);
        self::assertSame(MatchDecision::Confirmed, $io?->decision, 'decisions survive a refresh');
        $in = $this->matches->find($this->tenant, $note->id, $invoice->id);
        self::assertSame(['not_ordered', 'quantity_mismatch', 'not_delivered'], array_column($in->issues ?? [], 'code'), 'the invoice still has this delivery note');
        $on = $this->matches->find($this->tenant, $order->id, $note->id);
        self::assertSame(MatchDecision::Rejected, $on?->decision);
        self::assertSame(['not_ordered', 'not_delivered', 'not_delivered', 'not_delivered'], array_column($on->issues, 'code'));
    }

    #[Test]
    public function decisionsAreChecked(): void
    {
        $matcher = $this->matcher();
        $order   = $this->put(1, 'purchase_order', self::order());
        $invoice = $this->put(2, 'invoice', self::invoice());
        $matcher->refresh($order);
        $matcher->refresh($invoice);
        $bob = new ActorId('bob');

        foreach ([
            [fn (): ThreeWayMatch => $matcher->decide($this->tenant, $invoice->id, 1, $bob, $order->id, MatchDecision::Proposed), InvalidReviewDataException::class],
            [fn (): ThreeWayMatch => $matcher->decide($this->tenant, $invoice->id, 2, $bob, $order->id, MatchDecision::Confirmed), StaleExtractionException::class],
            [fn (): ThreeWayMatch => $matcher->decide($this->tenant, SequentialIdGenerator::id(9), 1, $bob, $order->id, MatchDecision::Confirmed), ExtractionNotFoundException::class],
            [static fn (): ThreeWayMatch => $matcher->decide(new TenantId('other'), $invoice->id, 1, $bob, $order->id, MatchDecision::Confirmed), ExtractionNotFoundException::class],
            [fn (): ThreeWayMatch => $matcher->decide($this->tenant, $invoice->id, 1, $bob, SequentialIdGenerator::id(9), MatchDecision::Confirmed), ExtractionNotFoundException::class],
            [fn (): ThreeWayMatch => $this->matcher(writer: new class implements WriteRunnerInterface {
                /**
                 * @template T
                 *
                 * @param callable(): T $work
                 *
                 * @return T
                 */
                public function write(callable $work): mixed
                {
                    /** @var T $lost */
                    $lost = false;

                    return $lost;
                }
            })->decide($this->tenant, $invoice->id, 1, $bob, $order->id, MatchDecision::Confirmed), StaleExtractionException::class],
        ] as $i => [$call, $exception]) {
            try {
                $call();
                self::fail('case ' . $i);
            } catch (ExtractionNotFoundException|InvalidReviewDataException|StaleExtractionException $e) {
                self::assertSame($exception, $e::class, 'case ' . $i);
            }
        }
        self::assertSame([], $this->audit->entries);

        // A document whose order key is gone (purged meanwhile) only stores the decision.
        $this->matches->writeOrderKey($this->tenant, $invoice->id, 'invoice', null);
        self::assertSame(MatchDecision::Rejected, $matcher->decide($this->tenant, $invoice->id, 1, $bob, $order->id, MatchDecision::Rejected)->decision);
    }

    #[Test]
    public function theGroupIsBounded(): void
    {
        $matcher = $this->matcher(maxGroup: 2);
        $docs    = [$this->put(1, 'purchase_order', self::order()), $this->put(2, 'invoice', self::invoice()), $this->put(3, 'delivery_note', self::note())];
        foreach ($docs as $doc) {
            $matcher->refresh($doc);
        }

        self::assertCount(1, $this->matches->matches);
    }

    #[Test]
    public function theProposalModelReadsOnlyKnownIssues(): void
    {
        self::assertSame([
            ['code' => 'not_ordered', 'line' => 1, 'related_line' => null],
        ], ThreeWayMatch::issuesFromArray([['code' => 'not_ordered', 'line' => 1, 'related_line' => 'x'], ['code' => 'evil'], 'x', ['line' => 2]]));
        self::assertSame([], ThreeWayMatch::issuesFromArray('x'));
        $now   = (new MockClock('2026-01-05 09:00:00'))->now();
        $match = ThreeWayMatch::pair($this->tenant, SequentialIdGenerator::id(2), 'invoice', SequentialIdGenerator::id(1), 'purchase_order', [['code' => 'not_ordered', 'line' => 3, 'related_line' => null]], $now);
        self::assertSame(SequentialIdGenerator::id(1)->value, $match->extractionId->value);
        self::assertSame([['code' => 'not_ordered', 'line' => null, 'related_line' => 3]], $match->issues);
        self::assertSame([['code' => 'not_ordered', 'line' => 3, 'related_line' => null]], $match->issuesFor(SequentialIdGenerator::id(2)));
        self::assertSame(1, count($match->withIssues([], $now)->issues) + 1);
    }

    private function matcher(bool $enabled = true, string $quantityTolerance = '0', int $maxGroup = 20, ?WriteRunnerInterface $writer = null): ThreeWayMatcher
    {
        return new ThreeWayMatcher($this->store, $this->matches, $writer ?? new ImmediateWriteRunner(), new Auditor($this->audit), new MockClock('2026-01-05 09:00:00'), $enabled, '0.01', $quantityTolerance, $maxGroup, $this->logger);
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function put(int $id, string $type, array $payload, ExtractionStatus $status = ExtractionStatus::PendingReview): Extraction
    {
        return $this->store->put(Extractions::make($id, status: $status, tenant: 'acme', documentType: $type, payload: $payload));
    }

    /**
     * @param array<string, mixed> $supplier
     * @param list<array<string, mixed>>|null $lines
     *
     * @return array<string, mixed>
     */
    private static function order(array $supplier = ['name' => 'Acme', 'tax_id' => 'B12345674'], ?array $lines = null, string $number = 'PO-1'): array
    {
        return ['number' => $number, 'currency' => 'EUR', 'supplier' => $supplier, 'lines' => $lines ?? [
            ['code' => 'W-A', 'description' => 'Widget A', 'quantity' => '10', 'unit_price' => '2.00'],
            ['code' => 'W-B', 'description' => 'Widget B', 'quantity' => '4', 'unit_price' => '5.00'],
            ['code' => 'W-C', 'description' => 'Widget C', 'quantity' => '1', 'unit_price' => '9.00'],
        ]];
    }

    /**
     * @param array<string, mixed> $supplier
     * @param list<array<string, mixed>>|null $lines
     *
     * @return array<string, mixed>
     */
    private static function note(array $supplier = ['name' => 'Acme', 'tax_id' => 'B12345674'], ?array $lines = null): array
    {
        return ['number' => 'DN-1', 'order_number' => 'po 1', 'supplier' => $supplier, 'lines' => $lines ?? [
            ['code' => 'W-A', 'description' => 'Widget A', 'quantity' => '8'],
            ['code' => 'W-B', 'description' => 'Widget B', 'quantity' => '6'],
            ['code' => 'W-Z', 'description' => 'Widget Z', 'quantity' => '1'],
        ]];
    }

    /**
     * @param array<string, mixed> $issuer
     *
     * @return array<string, mixed>
     */
    private static function invoice(array $issuer = ['name' => 'Acme', 'tax_id' => 'B12345674'], string $currency = 'EUR', string $orderNumber = 'PO-1'): array
    {
        return ['number' => 'F-1', 'currency' => $currency, 'order_number' => $orderNumber, 'issuer' => $issuer, 'lines' => [
            ['description' => 'Widget A', 'quantity' => '10', 'unit_price' => '2.50'],
            ['description' => 'Widget B', 'quantity' => '5', 'unit_price' => '5.00'],
            ['description' => 'Freight', 'quantity' => '1', 'unit_price' => '3.00'],
        ]];
    }
}
