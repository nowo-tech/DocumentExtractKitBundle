<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Domain\Event;

use DateTimeImmutable;
use Nowo\DocumentExtractKitBundle\Domain\Model\ActorId;
use Nowo\DocumentExtractKitBundle\Domain\Model\DocumentId;
use Nowo\DocumentExtractKitBundle\Domain\Model\SubjectRef;
use Nowo\DocumentExtractKitBundle\Domain\Model\TenantId;
use Nowo\DocumentExtractKitBundle\Domain\Port\EngineKind;

/**
 * One engine call (every engine, successful or not), dispatched right after the call returns — before the result is
 * written — so a paid call is reported even when the run is then lost. At least once: dedupe on `usageId` (UUID v7,
 * chosen before the call). Figures and codes only: no document content, no names, no prompt.
 */
final readonly class ExtractionUsageRecorded
{
    /**
     * @param int $attempt the pipeline attempt of the document (1 = first)
     * @param int|null $estimatedCostMicros cost in millionths of `$costCurrency`; null when unknown
     * @param string|null $costCurrency ISO 4217, upper case
     * @param bool $costEstimated whether the cost is an estimate (true) or the provider's figure (false)
     * @param string|null $failureReason the engine's reason code when it failed or declined
     * @param bool $hostMetered whether the engine is metered and capped by the host (hosts do not record it twice)
     * @param list<SubjectRef> $subjects
     */
    public function __construct(
        public string $usageId,
        public DateTimeImmutable $occurredAt,
        public DocumentId $documentId,
        public TenantId $tenant,
        public ActorId $actor,
        public int $attempt,
        public string $engine,
        public EngineKind $kind,
        public ?string $model,
        public int $pages,
        public ?int $inputTokens,
        public ?int $outputTokens,
        public ?int $estimatedCostMicros,
        public ?string $costCurrency,
        public bool $costEstimated,
        public int $latencyMs,
        public bool $succeeded,
        public ?string $failureReason,
        public bool $hostMetered,
        public array $subjects,
    ) {
    }
}
