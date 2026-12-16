<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Domain\Port;

/**
 * Reads the structure of a PDF with a real parser (page count and page sizes), never a byte-pattern guess: intake
 * limits, remote page caps, budgets and the OCR pixel limits rest on it.
 */
interface PdfInspectorInterface
{
    /**
     * The page count of the PDF at `$path` and the sizes of its first `$sizes` pages (at least one); null when the
     * file cannot be read (broken, encrypted, parser missing or too slow). Never throws.
     */
    public function inspect(string $path, int $sizes = 1): ?PdfFacts;
}
