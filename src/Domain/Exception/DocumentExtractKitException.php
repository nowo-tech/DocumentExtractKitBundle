<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Domain\Exception;

use RuntimeException;

/**
 * Base of the bundle's exceptions: a stable error code and a translation key. Messages are static: they never quote a
 * document value, a file name, a key or a model answer.
 */
abstract class DocumentExtractKitException extends RuntimeException
{
    /**
     * The stable error code (`DOCX_00n`).
     */
    abstract public function errorCode(): string;

    /**
     * The translation key of the message (domain `NowoDocumentExtractKitBundle`).
     */
    public function messageKey(): string
    {
        return 'document_extract.error.' . $this->errorCode();
    }
}
