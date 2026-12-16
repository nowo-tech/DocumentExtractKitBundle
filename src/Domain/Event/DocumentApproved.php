<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Domain\Event;

use DateTimeImmutable;
use Nowo\DocumentExtractKitBundle\Domain\Model\ActorId;
use Nowo\DocumentExtractKitBundle\Domain\Model\DocumentId;
use Nowo\DocumentExtractKitBundle\Domain\Model\SubjectRef;
use Nowo\DocumentExtractKitBundle\Domain\Model\TenantId;
use Nowo\DocumentExtractKitBundle\Domain\Port\ExtractionReaderInterface;

/**
 * A reviewer approved an extraction. Ids only; dispatched after the commit, at least once (dedupe on `eventId`).
 * Read the approved data through {@see ExtractionReaderInterface}.
 */
final readonly class DocumentApproved
{
    /**
     * @param list<SubjectRef> $subjects
     */
    public function __construct(
        public string $eventId,
        public DateTimeImmutable $occurredAt,
        public DocumentId $documentId,
        public TenantId $tenant,
        public int $extractionVersion,
        public string $documentType,
        public ActorId $reviewer,
        public array $subjects,
    ) {
    }
}
