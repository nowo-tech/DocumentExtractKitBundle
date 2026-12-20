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
 * A reviewer approved an extraction, or the fenced auto-approval did (`automatic`, Q-DX2-7: `reviewer` is then the
 * configured system actor). Ids only; dispatched after the commit, at least once (dedupe on `eventId`). Read the
 * approved data through {@see ExtractionReaderInterface}. A host that acts on approvals may route automatic ones to a
 * second check; an automatic approval can be reopened within `auto_approval.reopen_hours` ({@see DocumentReopened}).
 */
final readonly class DocumentApproved
{
    /**
     * @param list<SubjectRef> $subjects
     * @param bool $automatic whether the auto-approval decided (no person reviewed it)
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
        public bool $automatic = false,
    ) {
    }
}
