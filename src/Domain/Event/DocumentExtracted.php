<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Domain\Event;

use Nowo\DocumentExtractKitBundle\Domain\Model\DocumentId;
use Nowo\DocumentExtractKitBundle\Domain\Model\ExtractionStatus;
use Nowo\DocumentExtractKitBundle\Domain\Model\SubjectRef;
use Nowo\DocumentExtractKitBundle\Domain\Model\TenantId;

/**
 * A document was extracted and is waiting for review (or failed). Dispatched after the transaction committed; carries
 * ids and figures only, never document content. Listeners load the extraction through the store when they need it.
 */
final readonly class DocumentExtracted
{
    /**
     * Event data.
     */
    public function __construct(
        public DocumentId $documentId,
        public TenantId $tenant,
        public string $documentType,
        public ExtractionStatus $status,
        public ?string $engine,
        public ?float $confidence,
        public int $errorCount,
        public ?SubjectRef $subject,
    ) {
    }
}
