<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Domain\Event;

use DateTimeImmutable;
use Nowo\DocumentExtractKitBundle\Domain\Model\DocumentId;
use Nowo\DocumentExtractKitBundle\Domain\Model\ExtractionStatus;
use Nowo\DocumentExtractKitBundle\Domain\Model\SubjectRef;
use Nowo\DocumentExtractKitBundle\Domain\Model\TenantId;

/**
 * A document was processed: it waits for review (`pending_review`), waits for a retry or the budget (`deferred`, with
 * the reason) or could not be read (`failed`). Ids and codes only: no document content, no names. Dispatched after
 * the commit, at least once (dedupe on `eventId`).
 */
final readonly class DocumentExtracted
{
    /**
     * @param list<SubjectRef> $subjects
     * @param string|null $reason failure or deferral reason code (`budget`, `engine_unavailable`, `no_engine`…)
     * @param DateTimeImmutable|null $retryAfter when a budget deferral is retried, when known
     * @param DocumentId|null $splitGroup the first extraction of the file when the file held several documents (each
     *                                    sibling is announced with its own event); null otherwise (added in 0.2.0)
     */
    public function __construct(
        public string $eventId,
        public DateTimeImmutable $occurredAt,
        public DocumentId $documentId,
        public TenantId $tenant,
        public int $extractionVersion,
        public string $documentType,
        public ExtractionStatus $status,
        public ?string $engine,
        public ?float $confidence,
        public int $errorCount,
        public array $subjects,
        public ?string $reason = null,
        public ?DateTimeImmutable $retryAfter = null,
        public ?DocumentId $splitGroup = null,
    ) {
    }
}
