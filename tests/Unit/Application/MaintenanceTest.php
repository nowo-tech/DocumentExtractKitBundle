<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Tests\Unit\Application;

use DateTimeImmutable;
use Nowo\DocumentExtractKitBundle\Application\ExtractionChanges;
use Nowo\DocumentExtractKitBundle\Application\Maintenance;
use Nowo\DocumentExtractKitBundle\Application\Settings;
use Nowo\DocumentExtractKitBundle\Domain\Model\Extraction;
use Nowo\DocumentExtractKitBundle\Domain\Model\ExtractionStatus;
use Nowo\DocumentExtractKitBundle\Domain\Model\PartyMatch;
use Nowo\DocumentExtractKitBundle\Domain\Model\SubjectRef;
use Nowo\DocumentExtractKitBundle\Domain\Validation\Issue;
use Nowo\DocumentExtractKitBundle\Tests\Support\Extractions;
use Nowo\DocumentExtractKitBundle\Tests\Support\FakeConfigProvider;
use Nowo\DocumentExtractKitBundle\Tests\Support\ImmediateWriteRunner;
use Nowo\DocumentExtractKitBundle\Tests\Support\InMemoryExtractionStore;
use Nowo\DocumentExtractKitBundle\Tests\Support\RecordingLogger;
use Nowo\DocumentExtractKitBundle\Tests\Support\RecordingQueue;
use Nowo\DocumentExtractKitBundle\Tests\Support\SequentialIdGenerator;
use Nowo\DocumentExtractKitBundle\Tests\Support\TempDirSourceFileStore;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Clock\MockClock;

use function array_column;

/**
 * Upkeep: source and data purges (tombstones), re-queueing within the processing lease, idempotency-key expiry.
 */
#[CoversClass(Maintenance::class)]
final class MaintenanceTest extends TestCase
{
    private InMemoryExtractionStore $store;

    private TempDirSourceFileStore $sources;

    private RecordingQueue $queue;

    private RecordingLogger $logger;

    private MockClock $clock;

    protected function setUp(): void
    {
        $this->store   = new InMemoryExtractionStore();
        $this->sources = new TempDirSourceFileStore();
        $this->queue   = new RecordingQueue();
        $this->logger  = new RecordingLogger();
        $this->clock   = new MockClock('2026-03-01 12:00:00');
    }

    protected function tearDown(): void
    {
        $this->sources->cleanUp();
    }

    public function testPurgesDueSourceFiles(): void
    {
        $due = $this->store->put(Extractions::make(1, status: ExtractionStatus::Approved, sourcePurgeAfter: new DateTimeImmutable('2026-03-01 11:00:00')));
        $this->sources->seed($due->source->reference, 'x');
        $this->store->put(Extractions::make(2, status: ExtractionStatus::Approved, sourcePurgeAfter: new DateTimeImmutable('2026-03-02')));
        $this->store->put(Extractions::make(3, status: ExtractionStatus::Approved, sourcePurgedAt: new DateTimeImmutable('2026-02-02'), sourcePurgeAfter: new DateTimeImmutable('2026-02-01')));

        self::assertSame(1, $this->service()->purgeSources());

        self::assertFalse($this->sources->has($due->source->reference));
        $purged = $this->get(1);
        self::assertEquals(new DateTimeImmutable('2026-03-01 12:00:00'), $purged->sourcePurgedAt);
        self::assertSame(2, $purged->version);
        self::assertSame(0, $this->service()->purgeSources());
    }

    public function testASplitFileIsPurgedOnlyWhenNoSiblingNeedsItAnyMore(): void
    {
        $due = new DateTimeImmutable('2026-03-01 11:00:00');
        // One source file, three documents: part 1 decided and due, part 2 still waiting for review, part 3 due.
        $first = $this->store->put(Extractions::make(1, status: ExtractionStatus::Approved, sourcePurgeAfter: $due, reference: 'acme/file', splitGroup: 1, splitPart: 1));
        $this->store->put(Extractions::make(2, status: ExtractionStatus::PendingReview, sourcePurgeAfter: new DateTimeImmutable('2026-06-01'), reference: 'acme/file', splitGroup: 1, splitPart: 2));
        $this->store->put(Extractions::make(3, status: ExtractionStatus::Rejected, sourcePurgeAfter: $due, reference: 'acme/file', splitGroup: 1, splitPart: 3));
        $this->sources->seed($first->source->reference, 'x');

        self::assertSame(0, $this->service()->purgeSources());
        self::assertTrue($this->sources->has('acme/file'));
        self::assertNull($this->get(1)->sourcePurgeAfter, 'a due part drops its own date while a sibling needs the file');
        self::assertNull($this->get(3)->sourcePurgeAfter);
        self::assertNull($this->get(1)->sourcePurgedAt);

        // The last part is decided and becomes due: it purges the file for every part.
        $this->store->put(ExtractionChanges::apply($this->get(2), ['status' => ExtractionStatus::Approved, 'sourcePurgeAfter' => $due], $due));
        self::assertSame(3, $this->service()->purgeSources());
        self::assertFalse($this->sources->has('acme/file'));
        foreach ([1, 2, 3] as $n) {
            self::assertEquals(new DateTimeImmutable('2026-03-01 12:00:00'), $this->get($n)->sourcePurgedAt);
        }
        self::assertSame(0, $this->service()->purgeSources());
    }

    public function testEveryPartOfASplitFileDueAtOnceIsPurgedOnce(): void
    {
        $due = new DateTimeImmutable('2026-03-01 11:00:00');
        $this->store->put(Extractions::make(1, status: ExtractionStatus::Approved, sourcePurgeAfter: $due, reference: 'acme/file', splitGroup: 1, splitPart: 1));
        $this->store->put(Extractions::make(2, status: ExtractionStatus::Approved, sourcePurgeAfter: $due, reference: 'acme/file', splitGroup: 1, splitPart: 2));
        $this->store->put(Extractions::make(3, status: ExtractionStatus::Approved, sourcePurgedAt: $due, reference: 'acme/file', splitGroup: 1, splitPart: 3));
        $this->sources->seed('acme/file', 'x');

        self::assertSame(2, $this->service()->purgeSources());
        self::assertFalse($this->sources->has('acme/file'));
        self::assertEquals($due, $this->get(3)->sourcePurgedAt, 'a part already purged is left alone');
        self::assertSame([], $this->logger->lines());
    }

    /**
     * ZLA-v-L-1: rows whose extracted data cannot be decrypted are read and written as metadata only, so they never
     * stop a run: their source is purged, they are re-queued, and their data purge clears the sealed data unread.
     */
    public function testRowsThatCannotBeDecryptedNeverStopTheRun(): void
    {
        $at = new DateTimeImmutable('2026-03-01 11:00:00');
        $this->store->put(Extractions::make(1, status: ExtractionStatus::Approved, payload: ['total' => '1'], sourcePurgeAfter: $at));
        $this->store->put(Extractions::make(2, status: ExtractionStatus::Approved, payload: ['total' => '2'], sourcePurgeAfter: $at));
        $this->store->put(Extractions::make(3, status: ExtractionStatus::Queued, updatedAt: '2026-03-01 11:00:00', payload: ['total' => '3']));
        $this->store->put(Extractions::make(4, status: ExtractionStatus::PendingReview, payload: ['total' => '4'], dataPurgeAfter: $at));
        foreach ([1, 3, 4] as $n) {
            $this->store->unreadable[SequentialIdGenerator::id($n)->value] = true;
        }

        self::assertSame(2, $this->service()->purgeSources());
        self::assertSame(1, $this->service()->requeueStalled(30));
        self::assertSame(1, $this->service()->purgeData());

        self::assertSame(['total' => '1'], $this->get(1)->payload, 'a source purge leaves the data as stored');
        self::assertNotNull($this->get(1)->sourcePurgedAt);
        self::assertSame([ExtractionStatus::Queued, 2, ['total' => '3']], [$this->get(3)->status, $this->get(3)->version, $this->get(3)->payload]);
        self::assertSame([ExtractionStatus::Failed, 'review_expired', []], [$this->get(4)->status, $this->get(4)->failure, $this->get(4)->payload]);
        self::assertNotNull($this->store->find(SequentialIdGenerator::id(4)), 'every data column cleared: the row reads again');
        self::assertSame([[], [], [], ['payload', 'issues', 'fieldConfidence', 'partyMatches']], array_column($this->store->metadataWrites, 2));
        self::assertSame([], $this->logger->lines());
    }

    public function testASourceThatCannotBeDeletedStaysDue(): void
    {
        $this->store->put(Extractions::make(1, sourcePurgeAfter: new DateTimeImmutable('2026-01-01')));
        $this->sources->deleteFailure = new RuntimeException('busy');

        self::assertSame(0, $this->service()->purgeSources());
        self::assertNull($this->get(1)->sourcePurgedAt);
        self::assertSame(['warning: Document extract: a source file could not be purged.'], $this->logger->lines());
    }

    public function testALostRaceIsNotCounted(): void
    {
        $this->store->put(Extractions::make(1, sourcePurgeAfter: new DateTimeImmutable('2026-01-01'), dataPurgeAfter: new DateTimeImmutable('2026-01-01')));
        $this->store->updateOutcomes = [false, false];

        self::assertSame(0, $this->service()->purgeSources());
        self::assertSame(0, $this->service()->purgeData());
    }

    public function testRespectsTheLimit(): void
    {
        foreach ([1, 2, 3] as $n) {
            $this->store->put(Extractions::make($n, sourcePurgeAfter: new DateTimeImmutable('2026-01-01'), dataPurgeAfter: new DateTimeImmutable('2026-01-01')));
        }

        self::assertSame(2, $this->service()->purgeSources(2));
        self::assertSame(1, $this->service()->purgeData(0));
    }

    public function testAnUnreviewedDocumentPastItsPendingRetentionEndsFailed(): void
    {
        $this->store->put(Extractions::make(1, status: ExtractionStatus::PendingReview, payload: ['total' => '1'], dataPurgeAfter: new DateTimeImmutable('2026-03-01 12:00:00')));

        self::assertSame(1, $this->service()->purgeData());

        $tomb = $this->get(1);
        self::assertSame([ExtractionStatus::Failed, 'review_expired', []], [$tomb->status, $tomb->failure, $tomb->payload]);
        self::assertTrue($tomb->isDataPurged());
    }

    public function testPurgesDataLeavingATombstone(): void
    {
        $subjects = [new SubjectRef('client', '1')];
        $this->store->put(Extractions::make(1, status: ExtractionStatus::Rejected, subjects: $subjects, payload: ['total' => '1'], issues: [Issue::warning('ODD', 'total')], fieldConfidence: ['total' => 0.5], partyMatches: ['vendor' => [new PartyMatch(new SubjectRef('supplier', 's'), 0.5, PartyMatch::NAME_SIMILAR)]], engine: 'ocr', confidence: 0.5, dataPurgeAfter: new DateTimeImmutable('2026-03-01 12:00:00')));
        $this->store->put(Extractions::make(2, dataPurgeAfter: new DateTimeImmutable('2026-03-01 12:00:01')));

        self::assertSame(1, $this->service()->purgeData());

        $tomb = $this->get(1);
        self::assertSame([[], [], [], []], [$tomb->payload, $tomb->issues, $tomb->fieldConfidence, $tomb->partyMatches]);
        self::assertTrue($tomb->isDataPurged());
        self::assertSame([ExtractionStatus::Rejected, 'fake', 'ocr', 0.5], [$tomb->status, $tomb->documentType, $tomb->engine, $tomb->confidence]);
        self::assertSame($subjects, $tomb->subjects);
        self::assertSame(0, $this->service()->purgeData());
    }

    public function testRequeuesStalledDocumentsButNeverOneWithinItsLease(): void
    {
        // processing lease 600 s, waiting threshold 30 min
        $this->store->put(Extractions::make(1, status: ExtractionStatus::Queued, updatedAt: '2026-03-01 11:00:00'));
        $this->store->put(Extractions::make(2, status: ExtractionStatus::Queued, updatedAt: '2026-03-01 11:45:00'));
        $this->store->put(Extractions::make(3, status: ExtractionStatus::Processing, claimedAt: new DateTimeImmutable('2026-03-01 11:49:00')));
        $this->store->put(Extractions::make(4, status: ExtractionStatus::Processing, claimedAt: new DateTimeImmutable('2026-03-01 11:55:00')));
        $this->store->put(Extractions::make(5, status: ExtractionStatus::Deferred, updatedAt: '2026-03-01 11:58:00', failure: 'budget', retryAfter: new DateTimeImmutable('2026-03-01 11:59:00')));
        $this->store->put(Extractions::make(6, status: ExtractionStatus::Deferred, updatedAt: '2026-01-01 00:00:00', failure: 'budget', retryAfter: new DateTimeImmutable('2026-03-01 13:00:00')));
        $this->store->put(Extractions::make(7, status: ExtractionStatus::PendingReview, updatedAt: '2026-01-01 00:00:00'));

        self::assertSame(3, $this->service(processingLease: 600)->requeueStalled(30));

        self::assertSame([SequentialIdGenerator::id(1)->value, SequentialIdGenerator::id(3)->value, SequentialIdGenerator::id(5)->value], array_column($this->queue->queued, 0));
        foreach ([1, 3, 5] as $n) {
            $doc = $this->get($n);
            self::assertSame([ExtractionStatus::Queued, null, null, 2], [$doc->status, $doc->claimedAt, $doc->retryAfter, $doc->version]);
        }
        self::assertSame(ExtractionStatus::Processing, $this->get(4)->status, 'still within its lease');
        self::assertSame(1, $this->get(6)->version);
    }

    public function testTheStoreIsAskedWithTheLeaseAndTheWaitingThreshold(): void
    {
        $this->service(processingLease: 0)->requeueStalled(0, 0);
        $this->service(processingLease: 900)->requeueStalled(45, 7);

        $format = static fn (DateTimeImmutable $now, DateTimeImmutable $waiting, DateTimeImmutable $lease, int $limit): array => [$now->format('H:i:s'), $waiting->format('H:i:s'), $lease->format('H:i:s'), $limit];
        self::assertSame(['12:00:00', '11:59:00', '11:59:59', 1], $format(...$this->store->stalledQueries[0]));
        self::assertSame(['12:00:00', '11:15:00', '11:45:00', 7], $format(...$this->store->stalledQueries[1]));
    }

    public function testARequeueThatLostTheRaceIsNotQueued(): void
    {
        $this->store->put(Extractions::make(1, status: ExtractionStatus::Queued, updatedAt: '2026-01-01 00:00:00'));
        $this->store->updateOutcomes = [false];

        self::assertSame(0, $this->service()->requeueStalled());
        self::assertSame([], $this->queue->queued);
    }

    public function testForgetsIdempotencyKeysOlderThanADay(): void
    {
        $this->store->put(Extractions::make(1, createdAt: '2026-02-28 11:59:59', idempotencyKey: 'old'));
        $this->store->put(Extractions::make(2, createdAt: '2026-02-28 12:00:01', idempotencyKey: 'fresh'));
        $this->store->put(Extractions::make(3, createdAt: '2026-01-01 00:00:00'));

        self::assertSame(1, $this->service()->forgetIdempotencyKeys());
        self::assertNull($this->get(1)->idempotencyKey);
        self::assertSame('fresh', $this->get(2)->idempotencyKey);
    }

    private function get(int $n): Extraction
    {
        return $this->store->get(SequentialIdGenerator::id($n)) ?? throw new RuntimeException('missing');
    }

    private function service(int $processingLease = 1800): Maintenance
    {
        return new Maintenance($this->store, $this->sources, new Settings(new FakeConfigProvider(), processingLease: $processingLease), new ImmediateWriteRunner(), $this->queue, $this->clock, $this->logger);
    }
}
