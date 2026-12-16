<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Domain\Port;

/**
 * Why {@see PdfPageCopierInterface::firstPages()} made no copy. Only {@see self::Unavailable} may succeed on a later
 * attempt (a timeout, a tool that did not start, an unwritable work directory); the others are properties of the file
 * and refuse it for good.
 */
enum PdfCopyFailure: string
{
    /** Timed out, a tool did not start, or the work directory could not be written: retry later. */
    case Unavailable = 'unavailable';

    /** A page file or the joined copy is larger than allowed (shared resources copied into every page). */
    case TooLarge = 'too_large';

    /** The copy holds another number of page objects than counted, or more than one page tree (hidden behind other references). */
    case PageCount = 'page_count';

    /** The tools refused the file (broken PDF, killed by a signal) or a page is missing. */
    case Broken = 'broken';

    /**
     * Whether a later attempt may succeed.
     */
    public function isTransient(): bool
    {
        return $this === self::Unavailable;
    }
}
