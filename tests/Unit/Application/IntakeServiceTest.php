<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Tests\Unit\Application;

use DateTimeImmutable;
use Nowo\DocumentExtractKitBundle\Application\Auditor;
use Nowo\DocumentExtractKitBundle\Application\DocumentTypeRegistry;
use Nowo\DocumentExtractKitBundle\Application\ExtractionChanges;
use Nowo\DocumentExtractKitBundle\Application\IntakeOutcome;
use Nowo\DocumentExtractKitBundle\Application\IntakeRequest;
use Nowo\DocumentExtractKitBundle\Application\IntakeService;
use Nowo\DocumentExtractKitBundle\Application\Settings;
use Nowo\DocumentExtractKitBundle\Domain\Audit\AuditEntry;
use Nowo\DocumentExtractKitBundle\Domain\Exception\IntakeRefusedException;
use Nowo\DocumentExtractKitBundle\Domain\Model\ActorId;
use Nowo\DocumentExtractKitBundle\Domain\Model\ExtractionStatus;
use Nowo\DocumentExtractKitBundle\Domain\Model\SubjectRef;
use Nowo\DocumentExtractKitBundle\Domain\Model\TenantId;
use Nowo\DocumentExtractKitBundle\Domain\Port\PdfFacts;
use Nowo\DocumentExtractKitBundle\Domain\Port\ScanVerdict;
use Nowo\DocumentExtractKitBundle\Tests\Support\ConfigurableSubjectAccess;
use Nowo\DocumentExtractKitBundle\Tests\Support\Extractions;
use Nowo\DocumentExtractKitBundle\Tests\Support\FakeConfigProvider;
use Nowo\DocumentExtractKitBundle\Tests\Support\FakeDocumentType;
use Nowo\DocumentExtractKitBundle\Tests\Support\FakePdfInspector;
use Nowo\DocumentExtractKitBundle\Tests\Support\FakeScanner;
use Nowo\DocumentExtractKitBundle\Tests\Support\Files;
use Nowo\DocumentExtractKitBundle\Tests\Support\ImmediateWriteRunner;
use Nowo\DocumentExtractKitBundle\Tests\Support\InMemoryExtractionStore;
use Nowo\DocumentExtractKitBundle\Tests\Support\RecordingAuditSink;
use Nowo\DocumentExtractKitBundle\Tests\Support\RecordingLogger;
use Nowo\DocumentExtractKitBundle\Tests\Support\RecordingQueue;
use Nowo\DocumentExtractKitBundle\Tests\Support\SequentialIdGenerator;
use Nowo\DocumentExtractKitBundle\Tests\Support\TempDirSourceFileStore;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Clock\MockClock;

use function count;
use function file_get_contents;
use function hash_file;
use function str_repeat;

/**
 * Intake: limits, sniffing, scan (fail closed), subject access, idempotency, duplicates, write order and audits.
 */
#[CoversClass(IntakeService::class)]
#[CoversClass(IntakeOutcome::class)]
#[CoversClass(IntakeRequest::class)]
final class IntakeServiceTest extends TestCase
{
    private InMemoryExtractionStore $store;

    private TempDirSourceFileStore $sources;

    private FakeScanner $scanner;

    private FakeConfigProvider $config;

    private ConfigurableSubjectAccess $access;

    private RecordingQueue $queue;

    private RecordingAuditSink $audit;

    private RecordingLogger $logger;

    private MockClock $clock;

    private Files $files;

    private SequentialIdGenerator $ids;

    private FakePdfInspector $pdfs;

    protected function setUp(): void
    {
        $this->ids     = new SequentialIdGenerator();
        $this->store   = new InMemoryExtractionStore();
        $this->sources = new TempDirSourceFileStore();
        $this->scanner = new FakeScanner();
        $this->config  = new FakeConfigProvider(maxPages: 3, maxBytes: 4096);
        $this->access  = new ConfigurableSubjectAccess();
        $this->queue   = new RecordingQueue();
        $this->audit   = new RecordingAuditSink();
        $this->logger  = new RecordingLogger();
        $this->clock   = new MockClock(Extractions::NOW);
        $this->files   = new Files();
        $this->pdfs    = new FakePdfInspector();
    }

    protected function tearDown(): void
    {
        $this->sources->cleanUp();
        $this->files->cleanUp();
    }

    public function testTakesInAPdf(): void
    {
        $path     = $this->files->pdf(2);
        $subjects = [new SubjectRef('client', '7'), new SubjectRef('client', '7'), new SubjectRef('project', 'p1')];

        $extraction = $this->service()->intake(new IntakeRequest(new TenantId('acme'), new ActorId('alice'), 'fake', $path, $subjects, 'retry-1'));

        self::assertSame(SequentialIdGenerator::id(1)->value, $extraction->id->value);
        self::assertSame(ExtractionStatus::Queued, $extraction->status);
        self::assertSame('acme', $extraction->tenant->value);
        self::assertSame('alice', $extraction->uploadedBy->value);
        self::assertSame('application/pdf', $extraction->source->mediaType);
        self::assertSame(2, $extraction->source->pages);
        self::assertSame(hash_file('sha256', $path), $extraction->source->sha256);
        self::assertSame('acme/' . $extraction->id->value, $extraction->source->reference);
        self::assertSame('retry-1', $extraction->idempotencyKey);
        self::assertNull($extraction->duplicateOf);
        self::assertCount(2, $extraction->subjects);
        self::assertEquals(new DateTimeImmutable(Extractions::NOW), $extraction->createdAt);
        self::assertSame($extraction, $this->store->get($extraction->id));
        self::assertTrue($this->sources->has($extraction->source->reference));
        self::assertSame([$path], $this->scanner->scanned);
        self::assertSame([[$extraction->id->value, 0]], $this->queue->queued);
        self::assertSame(['alice|client:7', 'alice|project:p1'], $this->access->asked);
        self::assertSame(['upload:allowed'], $this->audit->summary());
        self::assertSame(['document_type' => 'fake', 'duplicate' => false, 'subjects' => 2], $this->audit->entries[0]->context);
        self::assertSame($extraction->id->value, $this->audit->entries[0]->documentId?->value);
    }

    public function testCanonicalisesAndCountsAnImageAsOnePage(): void
    {
        $extraction = $this->service()->intake($this->request($this->files->png()));

        self::assertSame('image/png', $extraction->source->mediaType);
        self::assertSame(1, $extraction->source->pages);
    }

    public function testRefusesAnUnknownDocumentTypeAndAuditsTheDenial(): void
    {
        $this->assertRefused(IntakeRefusedException::DOCUMENT_TYPE, new IntakeRequest(new TenantId('acme'), new ActorId('alice'), 'nope', $this->files->pdf()));

        self::assertSame(['upload:denied'], $this->audit->summary());
        self::assertSame(IntakeRefusedException::DOCUMENT_TYPE, $this->audit->entries[0]->reason);
        self::assertSame(['document_type' => 'nope'], $this->audit->entries[0]->context);
        self::assertNull($this->audit->entries[0]->documentId);
    }

    #[DataProvider('badKeys')]
    public function testRefusesAMalformedIdempotencyKey(string $key): void
    {
        $this->assertRefused(IntakeRefusedException::IDEMPOTENCY_KEY, $this->request($this->files->pdf(), key: $key));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function badKeys(): iterable
    {
        yield 'empty' => [''];
        yield 'space' => ['a b'];
        yield 'long' => [str_repeat('k', 65)];
        yield 'unicode' => ['clé'];
    }

    public function testRefusesMoreSubjectsThanAllowedAfterRemovingDuplicates(): void
    {
        $settings = new Settings($this->config, maxSubjects: 2);
        $path     = $this->files->pdf();
        $twice    = [new SubjectRef('client', '1'), new SubjectRef('client', '1'), new SubjectRef('client', '2')];

        self::assertCount(2, $this->service($settings)->intake($this->request($path, $twice))->subjects);
        $this->assertRefused(IntakeRefusedException::SUBJECT, $this->request($path, [new SubjectRef('client', '1'), new SubjectRef('client', '2'), new SubjectRef('client', '3')]), $settings);
    }

    public function testRefusesASubjectTheUploaderMayNotLink(): void
    {
        $this->access->deny(new SubjectRef('client', 'secret'));

        $this->assertRefused(IntakeRefusedException::SUBJECT, $this->request($this->files->pdf(), [new SubjectRef('client', 'ok'), new SubjectRef('client', 'secret')]));
        self::assertSame([], $this->scanner->scanned);
    }

    public function testRefusesAMissingOrEmptyFile(): void
    {
        $this->assertRefused(IntakeRefusedException::EMPTY, $this->request('/nonexistent/docx-file'));
        $this->assertRefused(IntakeRefusedException::EMPTY, $this->request($this->files->write('')));
    }

    public function testRefusesAFileOverTheSizeLimit(): void
    {
        $this->config->maxBytes = 1024;

        $this->assertRefused(IntakeRefusedException::SIZE, $this->request($this->files->pdf(1, str_repeat('x', 1100))));
    }

    public function testRefusesAnUnacceptedSniffedType(): void
    {
        $this->assertRefused(IntakeRefusedException::TYPE, $this->request($this->files->binary()));
    }

    public function testRefusesHeicForConversion(): void
    {
        $this->assertRefused(IntakeRefusedException::CONVERTER, $this->request($this->files->heic()));
    }

    public function testTakesHeicInWhenTheConverterIsOn(): void
    {
        $extraction = $this->service(convertsImages: true)->intake($this->request($this->files->heic()));

        self::assertSame('image/heic', $extraction->source->mediaType, 'stored as uploaded; converted by the pipeline');
        self::assertCount(1, $this->scanner->scanned, 'the original file is scanned');
        self::assertSame(['upload:allowed'], $this->audit->summary());
    }

    public function testRefusesTooManyPages(): void
    {
        $this->assertRefused(IntakeRefusedException::PAGES, $this->request($this->files->pdf(4)));
    }

    public function testCountsThePagesWithTheInspectorAfterTheScan(): void
    {
        // Pages hidden in a compressed object stream: no page object in the bytes, the parser counts 50.
        $path                   = $this->files->pdf(0);
        $this->pdfs             = new FakePdfInspector(new PdfFacts(50));
        $this->config->maxPages = 60;

        $extraction = $this->service()->intake($this->request($path));

        self::assertSame(50, $extraction->source->pages);
        self::assertSame([[$path, 1]], $this->pdfs->inspected);
        self::assertSame([$path], $this->scanner->scanned);

        $this->config->maxPages = 49;
        $this->assertRefused(IntakeRefusedException::PAGES, $this->request($this->files->pdf(0, 'other')));
    }

    public function testVisiblePageObjectsAreALowerBound(): void
    {
        $this->pdfs = new FakePdfInspector(new PdfFacts(1));

        self::assertSame(3, $this->service()->intake($this->request($this->files->pdf(3)))->source->pages);
        $this->assertRefused(IntakeRefusedException::PAGES, $this->request($this->files->pdf(4)));
    }

    public function testRefusesAPdfWhosePagesCannotBeCounted(): void
    {
        $this->pdfs = new FakePdfInspector(null);

        $this->assertRefused(IntakeRefusedException::PDF_UNREADABLE, $this->request($this->files->pdf()));
        self::assertSame([], $this->store->all());
        self::assertContains('warning: Document extract: upload refused, the PDF pages cannot be counted.', $this->logger->lines());
    }

    public function testAMissingPdfInspectorIsItsOwnReasonNotTooManyPages(): void
    {
        $this->pdfs = new FakePdfInspector(null, available: false);

        $this->assertRefused(IntakeRefusedException::PDF_INSPECTOR_MISSING, $this->request($this->files->pdf()));
        self::assertSame([], $this->store->all());
        self::assertContains('error: Document extract: upload refused, the PDF inspector (pdfinfo) is not installed; see nowo:document-extract:engines.', $this->logger->lines());
        self::assertSame('document_extract.error.intake.pdf_inspector_missing', (new IntakeRefusedException(IntakeRefusedException::PDF_INSPECTOR_MISSING))->messageKey());
    }

    public function testDoesNotInspectImages(): void
    {
        $this->pdfs = new FakePdfInspector(null);

        self::assertSame(1, $this->service()->intake($this->request($this->files->png()))->source->pages);
        self::assertSame([], $this->pdfs->inspected);
    }

    public function testRefusesAnInfectedFileBeforeStoringIt(): void
    {
        $this->scanner->verdict = ScanVerdict::Infected;

        $this->assertRefused(IntakeRefusedException::INFECTED, $this->request($this->files->pdf()));
        self::assertSame([], $this->sources->calls);
        self::assertSame([], $this->store->all());
        self::assertSame(['warning: Document extract: upload refused by the malware scan.'], $this->logger->lines());
        self::assertSame(['verdict' => 'infected'], $this->logger->records[0][2]);
    }

    public function testFailsClosedWhenTheScanFails(): void
    {
        $this->scanner->verdict = ScanVerdict::Error;

        $this->assertRefused(IntakeRefusedException::SCAN_FAILED, $this->request($this->files->pdf()));
        self::assertSame([], $this->sources->calls);
    }

    public function testRefusesWhenTheSourceStoreFails(): void
    {
        $this->sources->putFailure = new RuntimeException('disk full');

        $this->assertRefused(IntakeRefusedException::STORAGE, $this->request($this->files->pdf()));
        self::assertSame([], $this->store->all());
        self::assertSame([], $this->queue->queued);
        self::assertSame(['error: Document extract: the source store failed.'], $this->logger->lines());
    }

    public function testDeletesTheStoredCopyWhenTheInsertFails(): void
    {
        $failure                    = new RuntimeException('db down');
        $this->store->insertFailure = $failure;

        try {
            $this->service()->intake($this->request($this->files->pdf()));
            self::fail('Expected the insert failure.');
        } catch (RuntimeException $e) {
            self::assertSame($failure, $e);
        }
        $reference = 'acme/' . SequentialIdGenerator::id(1)->value;
        self::assertSame(['put', 'delete:' . $reference], $this->sources->calls);
        self::assertFalse($this->sources->has($reference));
        self::assertSame([], $this->queue->queued);
        self::assertSame([], $this->audit->entries);
    }

    public function testLogsAnUnusedCopyThatCannotBeDeleted(): void
    {
        $this->store->insertFailure   = new RuntimeException('db down');
        $this->sources->deleteFailure = new RuntimeException('busy');

        try {
            $this->service()->intake($this->request($this->files->pdf()));
            self::fail('Expected the insert failure.');
        } catch (RuntimeException) {
        }
        self::assertSame(['warning: Document extract: an unused source copy could not be deleted.'], $this->logger->lines());
    }

    public function testRetryWithTheSameKeyReturnsTheFirstExtractionWithinADay(): void
    {
        $service = $this->service();
        $first   = $service->intake($this->request($this->files->pdf(), key: 'k-1'));
        $this->clock->modify('+23 hours');

        $again = $service->intake($this->request($this->files->pdf(), key: 'k-1'));

        self::assertSame($first, $again);
        self::assertFalse($service->submit($this->request($this->files->pdf(), key: 'k-1'))->created);
        self::assertCount(1, $this->store->all());
        self::assertCount(1, $this->scanner->scanned);
        self::assertCount(1, $this->queue->queued);
        self::assertSame(IntakeService::fingerprint((string) hash_file('sha256', $this->files->pdf()), 'fake', []), $first->requestFingerprint);
    }

    public function testTheSameKeyWithAnotherFileTypeOrRecordsIsRefused(): void
    {
        $service = $this->service();
        $service->intake($this->request($this->files->pdf(), key: 'k-1'));

        try {
            $service->intake($this->request($this->files->pdf(1, 'other bytes'), key: 'k-1'));
            self::fail('Expected the conflict.');
        } catch (IntakeRefusedException $e) {
            self::assertSame(IntakeRefusedException::IDEMPOTENCY_CONFLICT, $e->reason);
        }
        self::assertCount(1, $this->store->all());
        self::assertSame('idempotency_conflict', $this->audit->entries[1]->reason ?? null);
    }

    public function testARowWithoutAFingerprintComparesByKeyOnly(): void
    {
        $service = $this->service();
        $first   = $service->intake($this->request($this->files->pdf(), key: 'k-1'));
        $this->store->put(ExtractionChanges::apply($first, ['requestFingerprint' => null], $first->updatedAt));

        $again = $service->intake($this->request($this->files->pdf(1, 'other bytes'), key: 'k-1'));

        self::assertSame($first->id->value, $again->id->value);
    }

    public function testTheFingerprintIgnoresTheOrderOfTheRecords(): void
    {
        $a = new SubjectRef('customer', '1');
        $b = new SubjectRef('order', '2');

        self::assertSame(IntakeService::fingerprint('x', 'receipt', [$a, $b]), IntakeService::fingerprint('x', 'receipt', [$b, $a]));
        self::assertNotSame(IntakeService::fingerprint('x', 'receipt', [$a]), IntakeService::fingerprint('x', 'invoice', [$a]));
        self::assertMatchesRegularExpression('/\A[0-9a-f]{64}\z/', IntakeService::fingerprint('x', 'receipt', []));
    }

    public function testAKeyIsNeverSharedWithAnotherUploader(): void
    {
        $service = $this->service();
        $first   = $service->intake($this->request($this->files->pdf(), key: 'k-1'));

        $other = $service->intake(new IntakeRequest(new TenantId('acme'), new ActorId('mallory'), 'fake', $this->files->pdf(), [], 'k-1'));

        self::assertNotSame($first->id->value, $other->id->value);
        self::assertSame('mallory', $other->uploadedBy->value);
        self::assertSame($first->id->value, $other->duplicateOf?->value);
    }

    public function testAnExpiredKeyIsFreedForANewUpload(): void
    {
        // The key is older than a day and not swept yet: the old row lets it go and the upload is a new extraction.
        $old = $this->store->put(Extractions::make(99, createdAt: '2025-12-31 09:00:00', idempotencyKey: 'k-1', content: 'old'));

        $result = $this->service()->intake($this->request($this->files->pdf(), key: 'k-1'));

        self::assertNotSame($old->id->value, $result->id->value);
        self::assertSame('k-1', $result->idempotencyKey);
        self::assertNull($this->store->get($old->id)?->idempotencyKey);
        self::assertSame($result->id->value, $this->queue->queued[0][0] ?? null);
    }

    public function testAnExpiredKeyWhoseRowChangedConcurrentlyReturnsTheConcurrentWinner(): void
    {
        // Freeing the key lost a race: the insert then meets the key and returns the row that holds it.
        $old                         = $this->store->put(Extractions::make(99, createdAt: '2025-12-31 09:00:00', idempotencyKey: 'k-1', content: 'old'));
        $this->store->updateOutcomes = [false];

        $result = $this->service()->intake($this->request($this->files->pdf(), key: 'k-1'));

        self::assertSame($old, $result);
        self::assertSame(['put', 'delete:acme/' . SequentialIdGenerator::id(1)->value], $this->sources->calls);
        self::assertSame([], $this->queue->queued);
    }

    public function testAConcurrentWinnerForAnotherRequestIsAConflict(): void
    {
        // The insert meets the key held by a row of another request: the copy is dropped and the upload refused.
        $old = Extractions::make(99, createdAt: '2025-12-31 09:00:00', idempotencyKey: 'k-1', content: 'old');
        $this->store->put(ExtractionChanges::apply($old, ['requestFingerprint' => str_repeat('f', 64)], $old->updatedAt));
        $this->store->updateOutcomes = [false];

        try {
            $this->service()->intake($this->request($this->files->pdf(), key: 'k-1'));
            self::fail('Expected the conflict.');
        } catch (IntakeRefusedException $e) {
            self::assertSame(IntakeRefusedException::IDEMPOTENCY_CONFLICT, $e->reason);
        }
        self::assertSame(['put', 'delete:acme/' . SequentialIdGenerator::id(1)->value], $this->sources->calls);
        self::assertSame([], $this->queue->queued);
    }

    public function testADuplicateFileGetsANewExtractionMarkedAsDuplicate(): void
    {
        $path    = $this->files->pdf();
        $service = $this->service();
        $first   = $service->intake($this->request($path));
        $this->clock->modify('+1 minute');

        $second = $service->intake($this->request($path));

        self::assertNotSame($first->id->value, $second->id->value);
        self::assertSame($first->id->value, $second->duplicateOf?->value);
        self::assertTrue($this->audit->entries[1]->context['duplicate']);
    }

    public function testReusesTheUploadersOwnDuplicateForTheSameRecordsWhenEnabled(): void
    {
        $settings = new Settings($this->config, reuseDuplicates: true);
        $path     = $this->files->pdf();
        $subjects = [new SubjectRef('client', '1'), new SubjectRef('client', '2')];
        $first    = $this->service($settings)->intake($this->request($path, $subjects));

        $again = $this->service($settings)->intake($this->request($path, [new SubjectRef('client', '2'), new SubjectRef('client', '1')]));

        self::assertSame($first, $again);
        self::assertCount(1, $this->store->all());
        self::assertCount(1, $this->scanner->scanned);
    }

    /**
     * @return iterable<string, array{string, ExtractionStatus, list<SubjectRef>, bool}>
     */
    public static function notReusable(): iterable
    {
        $one = [new SubjectRef('client', '1')];

        yield 'another uploader' => ['bob', ExtractionStatus::PendingReview, $one, false];
        yield 'rejected' => ['alice', ExtractionStatus::Rejected, $one, false];
        yield 'failed' => ['alice', ExtractionStatus::Failed, $one, false];
        yield 'data purged' => ['alice', ExtractionStatus::Approved, $one, true];
        yield 'other subject set' => ['alice', ExtractionStatus::PendingReview, [new SubjectRef('client', '1'), new SubjectRef('client', '2')], false];
        yield 'other subject' => ['alice', ExtractionStatus::PendingReview, [new SubjectRef('client', '9')], false];
    }

    /**
     * @param list<SubjectRef> $earlierSubjects
     */
    #[DataProvider('notReusable')]
    public function testDoesNotReuseADuplicateThatIsNotTheUploadersOwnUsefulOne(string $uploader, ExtractionStatus $status, array $earlierSubjects, bool $purged): void
    {
        $path    = $this->files->pdf();
        $earlier = $this->store->put(Extractions::make(50, status: $status, uploadedBy: $uploader, createdAt: '2025-12-31 10:00:00', subjects: $earlierSubjects, dataPurgedAt: $purged ? new DateTimeImmutable('2025-12-01') : null, content: (string) file_get_contents($path)));

        $result = $this->service(new Settings($this->config, reuseDuplicates: true))->intake($this->request($path, [new SubjectRef('client', '1')]));

        self::assertNotSame($earlier, $result);
        self::assertSame($earlier->id->value, $result->duplicateOf?->value);
    }

    public function testAnotherTenantsFileIsNotADuplicate(): void
    {
        $path = $this->files->pdf();
        $this->store->put(Extractions::make(50, tenant: 'other', content: (string) file_get_contents($path)));

        self::assertNull($this->service()->intake($this->request($path))->duplicateOf);
    }

    private function assertRefused(string $reason, IntakeRequest $request, ?Settings $settings = null): void
    {
        try {
            $this->service($settings)->intake($request);
            self::fail('Expected a refusal: ' . $reason);
        } catch (IntakeRefusedException $e) {
            self::assertSame($reason, $e->reason);
        }
        $last = $this->audit->entries[count($this->audit->entries) - 1];
        self::assertSame([AuditEntry::UPLOAD, AuditEntry::OUTCOME_DENIED, $reason], [$last->action, $last->outcome, $last->reason]);
    }

    /**
     * @param list<SubjectRef> $subjects
     */
    private function request(string $path, array $subjects = [], ?string $key = null): IntakeRequest
    {
        return new IntakeRequest(new TenantId('acme'), new ActorId('alice'), 'fake', $path, $subjects, $key);
    }

    private function service(?Settings $settings = null, bool $convertsImages = false): IntakeService
    {
        return new IntakeService(
            $this->store,
            $this->sources,
            $this->scanner,
            new DocumentTypeRegistry([new FakeDocumentType()]),
            $settings ?? new Settings($this->config),
            $this->access,
            $this->ids,
            new ImmediateWriteRunner(),
            $this->queue,
            new Auditor($this->audit),
            $this->clock,
            $this->pdfs,
            $this->logger,
            $convertsImages,
        );
    }
}
