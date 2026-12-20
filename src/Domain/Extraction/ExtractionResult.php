<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Domain\Extraction;

use Nowo\DocumentExtractKitBundle\Domain\Validation\ValidationReport;

/**
 * A normalised, validated candidate of one engine.
 */
final readonly class ExtractionResult
{
    /**
     * @param array<string, mixed> $payload canonical document (the type's `toArray()`)
     * @param list<array{payload: array<string, mixed>, report: ValidationReport}> $siblings the further documents of
     *                                                                                       the same file, normalised and
     *                                                                                       validated
     */
    public function __construct(
        public string $engine,
        public ?string $model,
        public array $payload,
        public ValidationReport $report,
        public ?string $region = null,
        public ?string $retention = null,
        public array $siblings = [],
    ) {
    }
}
