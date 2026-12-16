<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Domain\Port;

use Nowo\DocumentExtractKitBundle\Domain\Model\ApprovedDocument;
use Nowo\DocumentExtractKitBundle\Domain\Model\DocumentId;
use Nowo\DocumentExtractKitBundle\Domain\Model\TenantId;

/**
 * The public read side for consumers of approved data (billing, expenses…), instead of the store: the approved
 * document of an id, typed by its document type.
 */
interface ExtractionReaderInterface
{
    /**
     * The approved document, or null (unknown, other tenant, not approved, or its data purged).
     */
    public function approved(TenantId $tenant, DocumentId $id): ?ApprovedDocument;
}
