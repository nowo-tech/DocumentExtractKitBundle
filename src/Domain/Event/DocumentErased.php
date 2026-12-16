<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Domain\Event;

use DateTimeImmutable;
use Nowo\DocumentExtractKitBundle\Domain\Model\DocumentId;
use Nowo\DocumentExtractKitBundle\Domain\Model\SubjectRef;
use Nowo\DocumentExtractKitBundle\Domain\Model\TenantId;

/**
 * An extraction was deleted (data-subject request, tenant deletion, operator). Hosts drop their own links,
 * notifications and audit pointers. Dispatched after the commit, at least once (dedupe on `eventId`).
 */
final readonly class DocumentErased
{
    /** Erased on request for that one document. */
    public const REASON_DOCUMENT = 'document';

    /** Erased with every document of a host record. */
    public const REASON_SUBJECT = 'subject';

    /** Erased with the tenant. */
    public const REASON_TENANT = 'tenant';

    /**
     * @param list<SubjectRef> $subjects the records it was linked to
     */
    public function __construct(
        public string $eventId,
        public DateTimeImmutable $occurredAt,
        public DocumentId $documentId,
        public TenantId $tenant,
        public string $documentType,
        public array $subjects,
        public string $reason,
    ) {
    }
}
