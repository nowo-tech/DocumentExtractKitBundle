<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Domain\Port;

use Nowo\DocumentExtractKitBundle\Domain\Model\DocumentId;
use Nowo\DocumentExtractKitBundle\Domain\Model\TenantId;

/**
 * What a remote engine call is about to spend: tenant, document, engine and pages.
 */
final readonly class BudgetRequest
{
    /**
     * Request figures.
     */
    public function __construct(
        public TenantId $tenant,
        public DocumentId $documentId,
        public string $engine,
        public int $pages,
    ) {
    }
}
