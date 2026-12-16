<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Domain\Extraction;

/**
 * What one engine call consumed: pages read, provider tokens (null for local engines) and the estimated cost in
 * micro-units of the cost currency (null when unknown). Never content.
 */
final readonly class EngineUsage
{
    /**
     * Usage figures.
     */
    public function __construct(
        public int $pages = 0,
        public ?int $inputTokens = null,
        public ?int $outputTokens = null,
        public ?int $estimatedCostMicros = null,
        public ?string $costCurrency = null,
    ) {
    }
}
