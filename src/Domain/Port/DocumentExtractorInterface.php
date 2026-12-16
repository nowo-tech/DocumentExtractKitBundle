<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Domain\Port;

use Nowo\DocumentExtractKitBundle\Domain\Exception\EngineDeclinedException;
use Nowo\DocumentExtractKitBundle\Domain\Exception\EngineFailedException;
use Nowo\DocumentExtractKitBundle\Domain\Extraction\EngineCandidate;
use Nowo\DocumentExtractKitBundle\Domain\Extraction\ExtractionInput;
use Nowo\DocumentExtractKitBundle\Domain\Type\DocumentTypeInterface;

/**
 * An extraction engine: the built-in parsers, the text layer, local OCR and the AI provider adapter, or a host's own
 * engine tagged `nowo_document_extract_kit.extractor` (for example one calling the host's own AI connections). The
 * routing policy treats them all alike: remote engines run only when the kill switch, the tenant opt-in and the budget
 * guard allow it. Engines hold no per-request state and never log document content.
 */
interface DocumentExtractorInterface
{
    /**
     * Unique engine id, `[a-z][a-z0-9_]{0,31}` (`norma43`, `pdf_text`, `tesseract`, `anthropic`…).
     */
    public function name(): string;

    /**
     * Where it runs.
     */
    public function kind(): EngineKind;

    /**
     * Whether it is configured and usable now (binary found, key set…). Unavailable engines are skipped.
     */
    public function isAvailable(): bool;

    /**
     * Data region of a remote engine (`us`, `eu`, `global`…), null for local ones; shown to administrators.
     */
    public function region(): ?string;

    /**
     * Data retention of a remote engine as stated by its terms (`none`, `30d`, `abuse_monitoring_30d`…), null for
     * local ones. An engine whose terms allow training on submitted data must not be registered.
     */
    public function retention(): ?string;

    /**
     * Whether it can read that input for that document type (media type, structure sniffing). Cheap, no I/O.
     */
    public function supports(ExtractionInput $input, DocumentTypeInterface $type): bool;

    /**
     * Reads the document.
     *
     * @throws EngineDeclinedException when it cannot read this input after all (the next engine is tried)
     * @throws EngineFailedException when it failed
     */
    public function extract(ExtractionInput $input, DocumentTypeInterface $type): EngineCandidate;
}
