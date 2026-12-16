<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Domain\Exception;

/**
 * An export that cannot be produced: unknown format or table, or a document type without that table.
 */
final class ExportRefusedException extends DocumentExtractKitException
{
    /**
     * Static message.
     */
    public function __construct()
    {
        parent::__construct('The export cannot be produced.');
    }

    /**
     * {@inheritDoc}
     */
    public function errorCode(): string
    {
        return 'DOCX_007';
    }
}
