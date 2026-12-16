<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Domain\Exception;

/**
 * No extraction with that id in that tenant (a foreign id answers the same, so ids cannot be probed).
 */
final class ExtractionNotFoundException extends DocumentExtractKitException
{
    /**
     * Static message.
     */
    public function __construct()
    {
        parent::__construct('No such extraction.');
    }

    /**
     * {@inheritDoc}
     */
    public function errorCode(): string
    {
        return 'DOCX_002';
    }
}
