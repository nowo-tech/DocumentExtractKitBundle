<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Application;

use DateInterval;
use finfo;
use Nowo\DocumentExtractKitBundle\Domain\Audit\AuditEntry;
use Nowo\DocumentExtractKitBundle\Domain\Exception\IntakeRefusedException;
use Nowo\DocumentExtractKitBundle\Domain\Model\Extraction;
use Nowo\DocumentExtractKitBundle\Domain\Model\ExtractionStatus;
use Nowo\DocumentExtractKitBundle\Domain\Model\SourceFile;
use Nowo\DocumentExtractKitBundle\Domain\Model\SubjectRef;
use Nowo\DocumentExtractKitBundle\Domain\Port\ExtractionQueueInterface;
use Nowo\DocumentExtractKitBundle\Domain\Port\ExtractionStoreInterface;
use Nowo\DocumentExtractKitBundle\Domain\Port\IdGeneratorInterface;
use Nowo\DocumentExtractKitBundle\Domain\Port\MalwareScannerInterface;
use Nowo\DocumentExtractKitBundle\Domain\Port\PdfFacts;
use Nowo\DocumentExtractKitBundle\Domain\Port\PdfInspectorInterface;
use Nowo\DocumentExtractKitBundle\Domain\Port\ScanVerdict;
use Nowo\DocumentExtractKitBundle\Domain\Port\SourceFileStoreInterface;
use Nowo\DocumentExtractKitBundle\Domain\Port\SubjectAccessInterface;
use Nowo\DocumentExtractKitBundle\Domain\Port\WriteRunnerInterface;
use Nowo\DocumentExtractKitBundle\Domain\Type\DocumentTypeInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Throwable;

use function array_map;
use function count;
use function file_get_contents;
use function filesize;
use function hash;
use function hash_equals;
use function hash_file;
use function implode;
use function is_file;
use function is_readable;
use function max;
use function preg_match;
use function sort;

use const FILEINFO_MIME_TYPE;
use const SORT_STRING;

/**
 * Takes a document in: checks type and size against the tenant's limits, sniffs the media type (HEIC / HEIF only when
 * the image converter is on; the scan then runs on the original file), scans it
 * (mandatory, fail closed), counts the pages of a scanned PDF with {@see PdfInspectorInterface} (refused when they
 * cannot be counted or exceed the limit), checks the uploader may link it to the given host records, stores it and queues it
 * after the commit. Every outcome is audited.
 *
 * A retried upload with the same idempotency key (same tenant and uploader, within a day) returns the first
 * extraction when it carries the same request (same file, type and records, compared by {@see self::fingerprint()});
 * the same key with another request is refused (`idempotency_conflict`), so a client bug never gets another
 * document back. Rows stored before 0.2 have no fingerprint and compare by key only. A file already taken in (same SHA-256 and type in the tenant) gives a new extraction marked
 * `duplicateOf` the earlier one — unless duplicates are reused (`intake.reuse_duplicates`) and the earlier one was
 * uploaded by the same person for the same records and is neither rejected nor failed: then that one is returned. An
 * upload never returns another uploader's document.
 */
final readonly class IntakeService
{
    /**
     * Collaborators.
     *
     * @param bool $convertsImages whether HEIC / HEIF uploads are taken in for conversion before OCR
     *                             (`engines.heic.enabled`, Q-DX2-10); off: refused with `converter`
     */
    public function __construct(
        private ExtractionStoreInterface $store,
        private SourceFileStoreInterface $sources,
        private MalwareScannerInterface $scanner,
        private DocumentTypeRegistry $types,
        private Settings $settings,
        private SubjectAccessInterface $subjects,
        private IdGeneratorInterface $ids,
        private WriteRunnerInterface $writer,
        private ExtractionQueueInterface $queue,
        private Auditor $audit,
        private ClockInterface $clock,
        private PdfInspectorInterface $pdfs,
        private LoggerInterface $logger = new NullLogger(),
        private bool $convertsImages = false,
    ) {
    }

    /**
     * Takes in the file.
     *
     * @throws IntakeRefusedException
     */
    public function intake(IntakeRequest $request): Extraction
    {
        return $this->submit($request)->extraction;
    }

    /**
     * Takes in the file and tells whether this request stored a new extraction (false: an idempotent retry or a
     * reused duplicate returned an earlier one).
     *
     * @throws IntakeRefusedException
     */
    public function submit(IntakeRequest $request): IntakeOutcome
    {
        try {
            return $this->take($request);
        } catch (IntakeRefusedException $e) {
            $this->audit->record(AuditEntry::UPLOAD, AuditEntry::OUTCOME_DENIED, $request->tenant, $request->actor, null, $e->reason, ['document_type' => $request->documentType]);

            throw $e;
        }
    }

    /**
     * The checks and the write.
     *
     * @throws IntakeRefusedException
     */
    private function take(IntakeRequest $request): IntakeOutcome
    {
        $tenant = $request->tenant;
        if (!$this->types->get($request->documentType) instanceof DocumentTypeInterface) {
            throw new IntakeRefusedException(IntakeRefusedException::DOCUMENT_TYPE);
        }
        if ($request->idempotencyKey !== null && preg_match('/\A[A-Za-z0-9._:-]{1,64}\z/D', $request->idempotencyKey) !== 1) {
            throw new IntakeRefusedException(IntakeRefusedException::IDEMPOTENCY_KEY);
        }
        $subjects = SubjectRef::unique($request->subjects);
        if (count($subjects) > $this->settings->maxSubjects) {
            throw new IntakeRefusedException(IntakeRefusedException::SUBJECT);
        }
        foreach ($subjects as $subject) {
            if (!$this->subjects->canLink($request->actor, $tenant, $subject)) {
                throw new IntakeRefusedException(IntakeRefusedException::SUBJECT);
            }
        }
        if (!is_file($request->path) || !is_readable($request->path)) {
            throw new IntakeRefusedException(IntakeRefusedException::EMPTY);
        }
        $size = (int) filesize($request->path);
        if ($size === 0) {
            throw new IntakeRefusedException(IntakeRefusedException::EMPTY);
        }
        if ($size > $this->settings->maxBytes($tenant)) {
            throw new IntakeRefusedException(IntakeRefusedException::SIZE);
        }
        $sniffed   = (string) (new finfo(FILEINFO_MIME_TYPE))->file($request->path);
        $mediaType = MediaTypes::canonical($sniffed);
        if (!MediaTypes::accepts($sniffed)) {
            throw new IntakeRefusedException(IntakeRefusedException::TYPE);
        }
        if (!$this->convertsImages && MediaTypes::needsConversion($mediaType)) {
            // HEIC / HEIF without the converter: no engine reads them; the uploader converts to JPEG or PDF first.
            throw new IntakeRefusedException(IntakeRefusedException::CONVERTER);
        }
        $sha256      = (string) hash_file('sha256', $request->path);
        $fingerprint = $request->idempotencyKey === null ? null : self::fingerprint($sha256, $request->documentType, $subjects);

        $earlier = $this->retried($request, $fingerprint) ?? $this->reusable($request, $sha256, $subjects);
        if ($earlier instanceof Extraction) {
            return new IntakeOutcome($earlier, false);
        }

        $verdict = $this->scanner->scan($request->path);
        if ($verdict !== ScanVerdict::Clean) {
            $this->logger->warning('Document extract: upload refused by the malware scan.', ['verdict' => $verdict->value]);

            throw new IntakeRefusedException($verdict === ScanVerdict::Infected ? IntakeRefusedException::INFECTED : IntakeRefusedException::SCAN_FAILED);
        }
        $pages = $this->pages($mediaType, $request->path);
        if ($pages > $this->settings->maxPages($tenant)) {
            throw new IntakeRefusedException(IntakeRefusedException::PAGES);
        }

        $id = $this->ids->next();
        try {
            $reference = $this->sources->put($tenant, $id, $request->path, $mediaType);
        } catch (Throwable $e) {
            $this->logger->error('Document extract: the source store failed.', ['exception_class' => $e::class]);

            throw new IntakeRefusedException(IntakeRefusedException::STORAGE);
        }
        $now        = $this->clock->now();
        $duplicate  = $this->store->latestOfFile($tenant, $sha256, $request->documentType);
        $extraction = new Extraction(
            $id,
            $tenant,
            $request->documentType,
            ExtractionStatus::Queued,
            new SourceFile($reference, $mediaType, $size, $sha256, $pages),
            $request->actor,
            $now,
            $now,
            subjects: $subjects,
            duplicateOf: $duplicate?->id,
            idempotencyKey: $request->idempotencyKey,
            requestFingerprint: $fingerprint,
        );
        try {
            $stored = $this->writer->write(fn (): Extraction => $this->store->insert($extraction));
        } catch (Throwable $e) {
            $this->deleteQuietly($extraction);

            throw $e;
        }
        if ($stored->id->value !== $id->value) {
            // A concurrent retry with the same idempotency key won: keep its copy only, when it is the same request.
            $this->deleteQuietly($extraction);
            self::sameRequest($stored, $fingerprint);

            return new IntakeOutcome($stored, false);
        }
        $this->audit->record(AuditEntry::UPLOAD, AuditEntry::OUTCOME_ALLOWED, $tenant, $request->actor, $id, null, ['document_type' => $request->documentType, 'duplicate' => $duplicate instanceof Extraction, 'subjects' => count($subjects)]);
        $this->queue->enqueue($id);

        return new IntakeOutcome($stored, true);
    }

    /**
     * SHA-256 of an upload request: the file's SHA-256, the document type and the sorted records. Holds no content.
     *
     * @param list<SubjectRef> $subjects
     */
    public static function fingerprint(string $sha256, string $documentType, array $subjects): string
    {
        $parts = array_map(static fn (SubjectRef $s): string => $s->type . "\x1f" . $s->id, $subjects);
        sort($parts, SORT_STRING);

        return hash('sha256', $sha256 . "\x1e" . $documentType . "\x1e" . implode("\x1d", $parts));
    }

    /**
     * Refuses an earlier extraction stored for another request with the same key (one without a fingerprint, from
     * before 0.2, compares by key only).
     *
     * @throws IntakeRefusedException
     */
    private static function sameRequest(Extraction $earlier, ?string $fingerprint): void
    {
        if ($earlier->requestFingerprint !== null && $fingerprint !== null && !hash_equals($earlier->requestFingerprint, $fingerprint)) {
            throw new IntakeRefusedException(IntakeRefusedException::IDEMPOTENCY_CONFLICT);
        }
    }

    /**
     * The extraction of an earlier upload with the same idempotency key (same tenant and uploader, within a day),
     * when it carries the same request.
     *
     * @throws IntakeRefusedException
     */
    private function retried(IntakeRequest $request, ?string $fingerprint): ?Extraction
    {
        if ($request->idempotencyKey === null) {
            return null;
        }
        $earlier = $this->store->byIdempotencyKey($request->tenant, $request->actor, $request->idempotencyKey);
        if (!$earlier instanceof Extraction) {
            return null;
        }
        $now = $this->clock->now();
        if ($earlier->createdAt >= $now->sub(new DateInterval('PT' . Settings::IDEMPOTENCY_HOURS . 'H'))) {
            self::sameRequest($earlier, $fingerprint);

            return $earlier;
        }
        // Expired but not swept yet: free the key so this upload is stored as a new extraction (a lost race means a
        // concurrent change of that row; the insert then reports the conflict).
        $cleared = ExtractionChanges::apply($earlier, ['idempotencyKey' => null, 'requestFingerprint' => null], $now);
        $this->writer->write(fn (): bool => $this->store->update($cleared, $earlier->version));

        return null;
    }

    /**
     * The earlier extraction of the same file to reuse, when reuse is on and it is the uploader's own for the same
     * records, and still useful.
     *
     * @param list<SubjectRef> $subjects
     */
    private function reusable(IntakeRequest $request, string $sha256, array $subjects): ?Extraction
    {
        if (!$this->settings->reuseDuplicates) {
            return null;
        }
        $earlier = $this->store->latestOfFile($request->tenant, $sha256, $request->documentType);
        if (!$earlier instanceof Extraction
            || $earlier->uploadedBy->value !== $request->actor->value
            || $earlier->status === ExtractionStatus::Rejected
            || $earlier->status === ExtractionStatus::Failed
            || $earlier->isDataPurged()
            || count($earlier->subjects) !== count($subjects)) {
            return null;
        }
        foreach ($subjects as $subject) {
            if (!$earlier->hasSubject($subject)) {
                return null;
            }
        }

        return $earlier;
    }

    /**
     * Deletes a stored copy that is not used, logging a failure.
     */
    private function deleteQuietly(Extraction $extraction): void
    {
        try {
            $this->sources->delete($extraction->tenant, $extraction->source->reference);
        } catch (Throwable $e) {
            $this->logger->warning('Document extract: an unused source copy could not be deleted.', ['exception_class' => $e::class]);
        }
    }

    /**
     * Pages of the file: a PDF is counted by the PDF inspector (a real parser) and refused when it cannot be counted
     * (`pdf_unreadable`, or `pdf_inspector_missing` when the parser is not installed);
     * page objects visible in the bytes act as a lower bound. Anything else is one page.
     *
     * @throws IntakeRefusedException
     */
    private function pages(string $mediaType, string $path): int
    {
        if ($mediaType !== 'application/pdf') {
            return 1;
        }
        $facts = $this->pdfs->inspect($path);
        if (!$facts instanceof PdfFacts) {
            if (!$this->pdfs->available()) {
                $this->logger->error('Document extract: upload refused, the PDF inspector (pdfinfo) is not installed; see nowo:document-extract:engines.');

                throw new IntakeRefusedException(IntakeRefusedException::PDF_INSPECTOR_MISSING);
            }
            $this->logger->warning('Document extract: upload refused, the PDF pages cannot be counted.');

            throw new IntakeRefusedException(IntakeRefusedException::PDF_UNREADABLE);
        }

        return max($facts->pages, MediaTypes::pageObjects((string) @file_get_contents($path)));
    }
}
