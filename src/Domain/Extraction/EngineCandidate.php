<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Domain\Extraction;

/**
 * What an engine read, before normalisation: the raw field values (untrusted; normalised and validated by the
 * document type), the engine's confidence per field path (0 to 1), the model id when it used one, the usage and the
 * text it worked from (kept for the next engine, never logged).
 */
final readonly class EngineCandidate
{
    /**
     * @param array<array-key, mixed> $fields raw values shaped like the document type's JSON schema
     * @param array<string, float> $fieldConfidence field path => 0..1 (missing paths take the engine default)
     * @param float $defaultConfidence confidence of fields the engine gave no figure for
     */
    public function __construct(
        public array $fields,
        public array $fieldConfidence = [],
        public float $defaultConfidence = 0.5,
        public ?string $model = null,
        public EngineUsage $usage = new EngineUsage(),
        public ?string $text = null,
    ) {
    }
}
