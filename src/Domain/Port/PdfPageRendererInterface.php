<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Domain\Port;

use Nowo\DocumentExtractKitBundle\Domain\Exception\EngineFailedException;

/**
 * Renders the pages of a PDF as PNG images for an engine that reads images only (the local vision model). The
 * renderer runs out of process with the bundle's resolution, pixel and time limits, in a private directory removed
 * before it returns; nothing is decoded in the PHP process.
 */
interface PdfPageRendererInterface
{
    /**
     * The PNG bytes of the first `$maxPages` pages, in page order.
     *
     * @param string $pdf readable private copy of the PDF
     * @param int $maxPages most pages rendered (≥ 1)
     *
     * @throws EngineFailedException with a static reason (`unreadable`, `too_large`, `timeout`, `process`, `work_dir`)
     *
     * @return list<string>
     */
    public function renderPng(string $pdf, int $maxPages): array;

    /**
     * Whether the renderer's program is installed.
     */
    public function available(): bool;
}
