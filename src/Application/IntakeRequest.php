<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Application;

use Nowo\DocumentExtractKitBundle\Domain\Model\ActorId;
use Nowo\DocumentExtractKitBundle\Domain\Model\SubjectRef;
use Nowo\DocumentExtractKitBundle\Domain\Model\TenantId;

/**
 * An upload to take in: the local temporary file (never the client's file name), the document type, who uploaded it,
 * for which tenant and, optionally, the host record it belongs to.
 */
final readonly class IntakeRequest
{
    /**
     * Request data.
     */
    public function __construct(
        public TenantId $tenant,
        public ActorId $actor,
        public string $documentType,
        public string $path,
        public ?SubjectRef $subject = null,
    ) {
    }
}
