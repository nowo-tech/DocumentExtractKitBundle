<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Domain\Port;

use Nowo\DocumentExtractKitBundle\Domain\Exception\EngineBudgetExceededException;
use Nowo\DocumentExtractKitBundle\Domain\Exception\EngineDeclinedException;
use Nowo\DocumentExtractKitBundle\Domain\Exception\EngineFailedException;
use Nowo\DocumentExtractKitBundle\Domain\Extraction\AbstractDocumentExtractor;
use Nowo\DocumentExtractKitBundle\Domain\Extraction\EngineCandidate;
use Nowo\DocumentExtractKitBundle\Domain\Extraction\EngineUsage;
use Nowo\DocumentExtractKitBundle\Domain\Extraction\ExtractionInput;
use Nowo\DocumentExtractKitBundle\Domain\Model\TenantId;
use Nowo\DocumentExtractKitBundle\Domain\Type\DocumentTypeInterface;

/**
 * An extraction engine: the built-in parsers, the text layer, local OCR and the AI provider adapter, or a host's own
 * engine tagged `nowo_document_extract_kit.extractor` (for example one calling the host's own AI connections, which
 * may be text only: it then requires {@see ExtractionInput::hasText()} in `supports()`). The routing policy treats
 * them all alike: remote engines run only when the kill switch, the tenant opt-in and the budget guard allow it.
 * Engines hold no per-request state and never log document content. {@see AbstractDocumentExtractor}
 * gives the defaults.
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
     * Whether it is configured and usable for the tenant now (binary found, key or connection set…).
     */
    public function isAvailable(TenantId $tenant): bool;

    /**
     * Data region of a remote engine for the tenant (`us`, `eu`, `global`…), null for local ones; recorded on the
     * extraction and shown to administrators.
     */
    public function region(TenantId $tenant): ?string;

    /**
     * Data retention of a remote engine for the tenant as stated by its terms (`none`, `30d`…), null for local ones.
     * An engine whose terms allow training on submitted data must not be registered.
     */
    public function retention(TenantId $tenant): ?string;

    /**
     * Whether the host already meters and caps this engine's calls (its own AI gateway): the bundle then skips its
     * budget guard and flags its usage events `hostMetered` so nothing is counted twice.
     */
    public function meteredByHost(): bool;

    /**
     * The model this engine would use for the tenant (passed to the budget guard to price a call), or null.
     */
    public function model(TenantId $tenant): ?string;

    /**
     * Whether it can read that input for that document type (media type, text present, structure sniffing). Cheap.
     */
    public function supports(ExtractionInput $input, DocumentTypeInterface $type): bool;

    /**
     * What a call may consume (pages, expected input tokens, most output tokens), for the budget guard.
     */
    public function estimate(ExtractionInput $input, DocumentTypeInterface $type): EngineUsage;

    /**
     * Reads the document.
     *
     * @throws EngineDeclinedException when it cannot read this input after all (the next engine is tried)
     * @throws EngineBudgetExceededException when a host cap refused the call (the document is deferred)
     * @throws EngineFailedException when it failed
     */
    public function extract(ExtractionInput $input, DocumentTypeInterface $type): EngineCandidate;
}
