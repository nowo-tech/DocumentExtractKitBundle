<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Domain\Event;

use Nowo\DocumentExtractKitBundle\Domain\Model\DocumentId;
use Nowo\DocumentExtractKitBundle\Domain\Model\SubjectRef;
use Nowo\DocumentExtractKitBundle\Domain\Model\TenantId;
use Nowo\DocumentExtractKitBundle\Domain\Port\EngineKind;

/**
 * One engine call finished (successfully or not): what it consumed. For a host's usage reporting and cost control.
 * Figures and ids only, never content or personal data.
 */
final readonly class ExtractionUsageRecorded
{
    /**
     * @param int|null $estimatedCostMicros estimated cost in millionths of `$costCurrency`; null when unknown
     */
    public function __construct(
        public DocumentId $documentId,
        public TenantId $tenant,
        public string $engine,
        public EngineKind $kind,
        public ?string $model,
        public int $pages,
        public ?int $inputTokens,
        public ?int $outputTokens,
        public ?int $estimatedCostMicros,
        public ?string $costCurrency,
        public bool $succeeded,
        public ?SubjectRef $subject,
    ) {
    }
}
