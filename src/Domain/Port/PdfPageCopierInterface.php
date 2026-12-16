<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Domain\Port;

/**
 * Rebuilds a PDF from its first pages as the PDF parser sees them, so a remote engine never receives more pages than
 * were counted and paid for: a page tree that lies about its count (`/Count 1` over 50 `/Kids`) is counted as 1 page
 * by the parser and is also cut to that 1 page here, whatever another reader would make of the original file.
 */
interface PdfPageCopierInterface
{
    /**
     * A new private copy (a {@see ScratchFilesInterface} file: remove it with {@see ScratchFilesInterface::remove()})
     * holding exactly the first `$pages` pages of the PDF at `$path`; null when it cannot be built (broken file,
     * tools missing or too slow). Never throws.
     */
    public function firstPages(string $path, int $pages): ?string;
}
