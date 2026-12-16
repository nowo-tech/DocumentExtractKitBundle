<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Domain\Event;

use Nowo\DocumentExtractKitBundle\Domain\Model\ActorId;
use Nowo\DocumentExtractKitBundle\Domain\Model\DocumentId;
use Nowo\DocumentExtractKitBundle\Domain\Model\SubjectRef;
use Nowo\DocumentExtractKitBundle\Domain\Model\TenantId;

/**
 * A reviewer approved an extraction: its data may now be booked by the host. Dispatched after the commit, once per
 * approval; carries ids only.
 */
final readonly class DocumentApproved
{
    /**
     * Event data.
     */
    public function __construct(
        public DocumentId $documentId,
        public TenantId $tenant,
        public string $documentType,
        public ActorId $reviewer,
        public ?SubjectRef $subject,
    ) {
    }
}
