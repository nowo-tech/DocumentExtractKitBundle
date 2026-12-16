<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Domain\Extraction;

use Nowo\DocumentExtractKitBundle\Domain\Model\PartyMatch;
use Nowo\DocumentExtractKitBundle\Domain\Validation\ValidationReport;

/**
 * A normalised and validated extraction, ready to store for review.
 */
final readonly class ExtractionResult
{
    /**
     * @param array<string, mixed> $payload canonical document (the type's `toArray()`)
     * @param array<string, PartyMatch> $partyMatches party role => host match
     */
    public function __construct(
        public string $engine,
        public ?string $model,
        public array $payload,
        public ValidationReport $report,
        public array $partyMatches = [],
    ) {
    }
}
