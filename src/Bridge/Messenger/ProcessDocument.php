<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Bridge\Messenger;

/**
 * Message: process the stored document with that id. Carries the id only (no content, no personal data).
 */
final readonly class ProcessDocument
{
    /**
     * @param string $documentId the extraction id (UUID)
     */
    public function __construct(public string $documentId)
    {
    }
}
