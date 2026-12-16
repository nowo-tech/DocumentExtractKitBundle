<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Domain\Exception;

/**
 * An engine looked at the input and cannot handle it (a PDF without a text layer, a bank file of an unknown format):
 * the routing policy moves on to the next engine. Not an error.
 */
final class EngineDeclinedException extends DocumentExtractKitException
{
    /**
     * Static message.
     */
    public function __construct()
    {
        parent::__construct('The engine declined the document.');
    }

    /**
     * {@inheritDoc}
     */
    public function errorCode(): string
    {
        return 'DOCX_006';
    }
}
