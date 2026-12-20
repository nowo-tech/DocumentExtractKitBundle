<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Domain\Exception;

/**
 * An upload refused before anything is stored or processed; {@see self::$reason} says why.
 */
final class IntakeRefusedException extends DocumentExtractKitException
{
    /** The content is not an accepted media type (sniffed from the bytes, never the name). */
    public const TYPE = 'type';

    /** Larger than `intake.max_bytes`. */
    public const SIZE = 'size';

    /** More pages than `max_pages`. */
    public const PAGES = 'pages';

    /** A PDF whose structure cannot be read (broken, encrypted, too slow, or an ambiguous page count). */
    public const PDF_UNREADABLE = 'pdf_unreadable';

    /** The PDF parser (pdfinfo) is not installed: an operator problem, never the document's fault. */
    public const PDF_INSPECTOR_MISSING = 'pdf_inspector_missing';

    /** Empty or unreadable file. */
    public const EMPTY = 'empty';

    /** The scanner found malware. */
    public const INFECTED = 'infected';

    /** The scanner could not give a verdict (fail closed). */
    public const SCAN_FAILED = 'scan_failed';

    /** No registered document type has that name. */
    public const DOCUMENT_TYPE = 'document_type';

    /** The source store failed. */
    public const STORAGE = 'storage';

    /** The image format needs converting before upload (HEIC / HEIF). */
    public const CONVERTER = 'converter';

    /** Too many subjects, or a subject the uploader may not link to. */
    public const SUBJECT = 'subject';

    /** Malformed idempotency key. */
    public const IDEMPOTENCY_KEY = 'idempotency_key';

    /** The idempotency key was already used, within a day, for another file, type or set of records (409 in the API). */
    public const IDEMPOTENCY_CONFLICT = 'idempotency_conflict';

    /**
     * @param string $reason one of the constants
     */
    public function __construct(public readonly string $reason)
    {
        parent::__construct('The document was refused at intake (' . $reason . ').');
    }

    /**
     * {@inheritDoc}
     */
    public function errorCode(): string
    {
        return 'DOCX_001';
    }

    /**
     * {@inheritDoc}
     */
    public function messageKey(): string
    {
        return 'document_extract.error.intake.' . $this->reason;
    }
}
