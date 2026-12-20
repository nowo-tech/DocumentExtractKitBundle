<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Domain\Extraction;

/**
 * What an engine read: raw fields (normalised and validated by the document type afterwards), per-field confidence
 * (self-reported by the engine; the validation caps it), what the call consumed and the text it read, which the
 * pipeline hands to the engines after it.
 */
final readonly class EngineCandidate
{
    /**
     * @param array<array-key, mixed> $fields raw values shaped like the document type's JSON schema
     * @param array<string, float> $fieldConfidence field path => 0..1 (missing paths take the engine default)
     * @param float $defaultConfidence confidence of fields the engine gave no figure for
     * @param string|null $text the document text the engine read (text layer, OCR), for the next engines
     * @param float|null $textConfidence 0..1 confidence of that text (OCR mean word confidence), when known
     * @param list<array<array-key, mixed>> $siblings raw fields of the further documents the same file holds (one per
     *                                                further account of a multi-account bank file, in file order), with
     *                                                the same confidences; the pipeline stores each as a sibling
     *                                                extraction (added in 0.2.0)
     */
    public function __construct(
        public array $fields,
        public array $fieldConfidence = [],
        public float $defaultConfidence = 0.5,
        public ?string $model = null,
        public EngineUsage $usage = new EngineUsage(),
        public ?string $text = null,
        public ?float $textConfidence = null,
        public array $siblings = [],
    ) {
    }
}
