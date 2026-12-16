<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Domain\Extraction;

use Nowo\DocumentExtractKitBundle\Domain\Model\DocumentId;
use Nowo\DocumentExtractKitBundle\Domain\Model\TenantId;

/**
 * What an engine reads: the source bytes (untrusted) with their sniffed media type and page count, and — once a
 * previous step produced it — the text layer. The bytes live for one pipeline run only; engines never keep them.
 */
final readonly class ExtractionInput
{
    /**
     * @param string $bytes source file content
     * @param string|null $text text layer or OCR text, when already known
     */
    public function __construct(
        public DocumentId $documentId,
        public TenantId $tenant,
        public string $mediaType,
        public string $bytes,
        public int $pages,
        public ?string $text = null,
    ) {
    }

    /**
     * A copy with the text layer.
     */
    public function withText(string $text): self
    {
        return new self($this->documentId, $this->tenant, $this->mediaType, $this->bytes, $this->pages, $text);
    }

    /**
     * Whether the input is a PDF.
     */
    public function isPdf(): bool
    {
        return $this->mediaType === 'application/pdf';
    }

    /**
     * Whether the input is a raster image.
     */
    public function isImage(): bool
    {
        return \str_starts_with($this->mediaType, 'image/');
    }
}
