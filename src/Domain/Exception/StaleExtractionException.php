<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Domain\Exception;

/**
 * The extraction changed since the reviewer loaded it (another reviewer approved, rejected or corrected it, or it is
 * no longer pending review). Domain conflict (409, body code `DOCX_003`, no `X-Conflict-Code`): read it again, do not
 * repeat the request.
 */
final class StaleExtractionException extends DocumentExtractKitException
{
    /**
     * Static message.
     */
    public function __construct()
    {
        parent::__construct('The extraction changed since it was loaded.');
    }

    /**
     * {@inheritDoc}
     */
    public function errorCode(): string
    {
        return 'DOCX_003';
    }
}
