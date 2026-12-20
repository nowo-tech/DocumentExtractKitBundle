<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Domain\Event;

use DateTimeImmutable;
use Nowo\DocumentExtractKitBundle\Domain\Model\ActorId;
use Nowo\DocumentExtractKitBundle\Domain\Model\DocumentId;
use Nowo\DocumentExtractKitBundle\Domain\Model\SubjectRef;
use Nowo\DocumentExtractKitBundle\Domain\Model\TenantId;

/**
 * A reviewer corrected an extraction pending review: fields of the header, or rows of a list (`lines`, `taxes`,
 * `movements`) added, changed or removed. Ids and counts only, never values; dispatched after the commit, at least once
 * (dedupe on `eventId`). `collection` names the row list of a row correction, null for header fields.
 */
final readonly class DocumentCorrected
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
        public int $fieldsChanged = 0,
        public ?string $collection = null,
        public int $rowsAdded = 0,
        public int $rowsRemoved = 0,
        public int $rowsChanged = 0,
    ) {
    }
}
