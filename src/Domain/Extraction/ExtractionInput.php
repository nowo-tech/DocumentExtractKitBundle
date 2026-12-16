<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Domain\Extraction;

use Nowo\DocumentExtractKitBundle\Domain\Model\ActorId;
use Nowo\DocumentExtractKitBundle\Domain\Model\DocumentId;
use Nowo\DocumentExtractKitBundle\Domain\Model\SubjectRef;
use Nowo\DocumentExtractKitBundle\Domain\Model\TenantId;
use RuntimeException;

use function file_get_contents;
use function str_starts_with;

/**
 * What an engine reads: the document (a private temporary copy of the source file, read on demand so a large PDF is
 * not held several times in worker memory), who uploaded it (off-request runs have no session: the actor travels
 * with the work) and the best text read so far by an earlier engine (text layer or OCR), so a text-only engine can
 * run after them.
 */
final readonly class ExtractionInput
{
    /**
     * @param string $path readable private copy of the source file
     * @param list<SubjectRef> $subjects host records the document is linked to
     * @param string|null $text text layer or OCR text, when an earlier engine read it
     * @param float|null $textConfidence 0..1 confidence of that text, when known (OCR)
     */
    public function __construct(
        public DocumentId $documentId,
        public TenantId $tenant,
        public ActorId $actor,
        public string $mediaType,
        public string $path,
        public int $pages,
        public array $subjects = [],
        public ?string $text = null,
        public ?float $textConfidence = null,
    ) {
    }

    /**
     * A copy with the text read by an engine.
     */
    public function withText(string $text, ?float $confidence = null): self
    {
        return new self($this->documentId, $this->tenant, $this->actor, $this->mediaType, $this->path, $this->pages, $this->subjects, $text, $confidence);
    }

    /**
     * A copy reading another file (the PDF cut to its counted pages before a remote call).
     */
    public function withPath(string $path): self
    {
        return new self($this->documentId, $this->tenant, $this->actor, $this->mediaType, $path, $this->pages, $this->subjects, $this->text, $this->textConfidence);
    }

    /**
     * The document's bytes.
     *
     * @throws RuntimeException when the copy cannot be read
     */
    public function bytes(): string
    {
        $bytes = @file_get_contents($this->path);

        return $bytes !== false ? $bytes : throw new RuntimeException('The document copy cannot be read.');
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
        return str_starts_with($this->mediaType, 'image/');
    }

    /**
     * Whether an earlier engine read text from it.
     */
    public function hasText(): bool
    {
        return $this->text !== null && $this->text !== '';
    }
}
