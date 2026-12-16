<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Bridge\Messenger;

/**
 * Process one stored document. Carries the extraction id only: tenant, uploader and file are read from the store
 * (no content or personal data on the transport).
 */
final readonly class ProcessExtraction
{
    /**
     * @param string $extractionId UUID
     */
    public function __construct(public string $extractionId)
    {
    }
}
