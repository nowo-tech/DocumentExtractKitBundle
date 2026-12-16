<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Application;

use finfo;
use Nowo\DocumentExtractKitBundle\Domain\Exception\IntakeRefusedException;
use Nowo\DocumentExtractKitBundle\Domain\Model\Extraction;
use Nowo\DocumentExtractKitBundle\Domain\Model\ExtractionStatus;
use Nowo\DocumentExtractKitBundle\Domain\Model\SourceFile;
use Nowo\DocumentExtractKitBundle\Domain\Port\ExtractionQueueInterface;
use Nowo\DocumentExtractKitBundle\Domain\Port\ExtractionStoreInterface;
use Nowo\DocumentExtractKitBundle\Domain\Port\IdGeneratorInterface;
use Nowo\DocumentExtractKitBundle\Domain\Port\MalwareScannerInterface;
use Nowo\DocumentExtractKitBundle\Domain\Port\ScanVerdict;
use Nowo\DocumentExtractKitBundle\Domain\Port\SourceFileStoreInterface;
use Nowo\DocumentExtractKitBundle\Domain\Port\WriteRunnerInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Throwable;

use function file_get_contents;
use function hash;
use function is_file;
use function is_readable;
use function strlen;

use const FILEINFO_MIME_TYPE;

/**
 * Takes in an upload: checks the document type, sniffs the media type from the bytes, enforces the size and page
 * limits, scans it (mandatory, fail closed), stores it and records a `queued` extraction, then queues it after the
 * commit. The same file (SHA-256) uploaded again for the same tenant and type returns the existing extraction
 * (idempotent; the second copy is not kept).
 */
final readonly class IntakeService
{
    /**
     * Collaborators.
     */
    public function __construct(
        private ExtractionStoreInterface $store,
        private SourceFileStoreInterface $sources,
        private MalwareScannerInterface $scanner,
        private DocumentTypeRegistry $types,
        private Settings $settings,
        private IdGeneratorInterface $ids,
        private WriteRunnerInterface $writer,
        private ExtractionQueueInterface $queue,
        private ClockInterface $clock,
        private LoggerInterface $logger = new NullLogger(),
    ) {
    }

    /**
     * Takes in the file.
     *
     * @throws IntakeRefusedException
     */
    public function intake(IntakeRequest $request): Extraction
    {
        if ($this->types->get($request->documentType) === null) {
            throw new IntakeRefusedException(IntakeRefusedException::DOCUMENT_TYPE);
        }
        if (!is_file($request->path) || !is_readable($request->path)) {
            throw new IntakeRefusedException(IntakeRefusedException::EMPTY);
        }
        $bytes = (string) file_get_contents($request->path);
        $size  = strlen($bytes);
        if ($size === 0) {
            throw new IntakeRefusedException(IntakeRefusedException::EMPTY);
        }
        if ($size > $this->settings->maxBytes()) {
            throw new IntakeRefusedException(IntakeRefusedException::SIZE);
        }
        $sniffed   = (string) (new finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
        $mediaType = MediaTypes::canonical($sniffed);
        if (!MediaTypes::accepts($sniffed)) {
            throw new IntakeRefusedException(IntakeRefusedException::TYPE);
        }
        if (MediaTypes::needsConversion($mediaType)) {
            // HEIC / HEIF: no engine reads them; the uploader converts to JPEG or PDF first.
            throw new IntakeRefusedException(IntakeRefusedException::CONVERTER);
        }
        $pages = MediaTypes::pages($mediaType, $bytes);
        if ($pages > $this->settings->maxPages()) {
            throw new IntakeRefusedException(IntakeRefusedException::PAGES);
        }
        $verdict = $this->scanner->scan($request->path);
        if ($verdict !== ScanVerdict::Clean) {
            $this->logger->warning('Document extract: upload refused by the malware scan.', ['verdict' => $verdict->value]);

            throw new IntakeRefusedException($verdict === ScanVerdict::Infected ? IntakeRefusedException::INFECTED : IntakeRefusedException::SCAN_FAILED);
        }

        $id = $this->ids->next();
        try {
            $reference = $this->sources->put($request->tenant, $id, $request->path, $mediaType);
        } catch (Throwable $e) {
            $this->logger->error('Document extract: the source store failed.', ['exception_class' => $e::class]);

            throw new IntakeRefusedException(IntakeRefusedException::STORAGE);
        }
        $now        = $this->clock->now();
        $extraction = new Extraction(
            $id,
            $request->tenant,
            $request->documentType,
            ExtractionStatus::Queued,
            new SourceFile($reference, $mediaType, $size, hash('sha256', $bytes), $pages),
            $request->actor,
            $now,
            $now,
            subject: $request->subject,
        );
        try {
            $stored = $this->writer->write(fn (): Extraction => $this->store->insertOnce($extraction));
        } catch (Throwable $e) {
            $this->sources->delete($reference);

            throw $e;
        }
        if ($stored->id->value !== $id->value) {
            // Same file already taken in: keep the first copy only.
            $this->sources->delete($reference);

            return $stored;
        }
        $this->queue->enqueue($id);

        return $stored;
    }
}
