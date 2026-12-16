<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Domain\Exception;

/**
 * The actor may not do this (review without the review role, …).
 */
final class AccessDeniedException extends DocumentExtractKitException
{
    /**
     * Static message.
     */
    public function __construct()
    {
        parent::__construct('Access denied.');
    }

    /**
     * {@inheritDoc}
     */
    public function errorCode(): string
    {
        return 'DOCX_008';
    }
}
