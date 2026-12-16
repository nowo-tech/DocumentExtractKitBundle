<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Domain\Exception;

/**
 * Corrections a reviewer submitted do not fit the document type's schema.
 */
final class InvalidReviewDataException extends DocumentExtractKitException
{
    /**
     * @param list<string> $fields the field paths refused (paths only, never values)
     */
    public function __construct(public readonly array $fields = [])
    {
        parent::__construct('The corrected fields do not fit the document type.');
    }

    /**
     * {@inheritDoc}
     */
    public function errorCode(): string
    {
        return 'DOCX_004';
    }
}
