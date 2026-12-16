<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Domain\Port;

use Nowo\DocumentExtractKitBundle\Domain\Model\Extraction;
use Nowo\DocumentExtractKitBundle\Domain\Type\DocumentTypeInterface;

/**
 * An export format (`json`, `csv`, or a host's own tagged `nowo_document_extract_kit.export_formatter`). Formatters
 * write approved extractions only and hold no state.
 */
interface ExportFormatterInterface
{
    /**
     * Format id, `[a-z][a-z0-9_]{0,31}`.
     */
    public function name(): string;

    /**
     * Media type of the output (`application/json`, `text/csv; charset=utf-8`).
     */
    public function mediaType(): string;

    /**
     * File name extension without dot.
     */
    public function extension(): string;

    /**
     * Writes the extractions (all of the same document type) to `$out`.
     *
     * @param iterable<Extraction> $extractions
     * @param resource $out writable stream
     * @param string $table the CSV table (`header`, `lines`, `movements`…); ignored by formats with one output
     *
     * @return int the number of extractions written
     */
    public function write(iterable $extractions, DocumentTypeInterface $type, $out, string $table = 'header', ExportOptions $options = new ExportOptions()): int;
}
