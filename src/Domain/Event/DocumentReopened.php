<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Domain\Event;

use DateTimeImmutable;
use Nowo\DocumentExtractKitBundle\Domain\Model\ActorId;
use Nowo\DocumentExtractKitBundle\Domain\Model\DocumentId;
use Nowo\DocumentExtractKitBundle\Domain\Model\SubjectRef;
use Nowo\DocumentExtractKitBundle\Domain\Model\TenantId;

/**
 * A person reopened an automatic approval within `auto_approval.reopen_hours` (Q-DX2-8): the extraction is back in
 * `pending_review`, so a host that acted on the earlier {@see DocumentApproved} (version `approvedVersion`) can undo
 * that effect. Ids only; dispatched after the commit, at least once (dedupe on `eventId`).
 */
final readonly class DocumentReopened
{
    /**
     * @param int $extractionVersion the version after the reopen (pending review)
     * @param ActorId $actor who reopened it
     * @param int $approvedVersion the version the automatic approval wrote
     * @param list<SubjectRef> $subjects
     */
    public function __construct(
        public string $eventId,
        public DateTimeImmutable $occurredAt,
        public DocumentId $documentId,
        public TenantId $tenant,
        public int $extractionVersion,
        public string $documentType,
        public ActorId $actor,
        public int $approvedVersion,
        public array $subjects,
    ) {
    }
}
