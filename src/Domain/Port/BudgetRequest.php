<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Domain\Port;

use Nowo\DocumentExtractKitBundle\Domain\Model\ActorId;
use Nowo\DocumentExtractKitBundle\Domain\Model\DocumentId;
use Nowo\DocumentExtractKitBundle\Domain\Model\SubjectRef;
use Nowo\DocumentExtractKitBundle\Domain\Model\TenantId;

/**
 * What a remote engine call is about to spend, asked before the call: who (tenant, uploader), for what (document,
 * subjects), with what (engine, model) and how much (pages; the engine's token estimate).
 */
final readonly class BudgetRequest
{
    /**
     * @param list<SubjectRef> $subjects
     * @param int $estimatedInputTokens the engine's estimate (0 when it gives none)
     * @param int $maxOutputTokens the most the call may produce (0 when unknown)
     */
    public function __construct(
        public TenantId $tenant,
        public DocumentId $documentId,
        public ActorId $actor,
        public array $subjects,
        public string $engine,
        public EngineKind $kind,
        public ?string $model,
        public int $pages,
        public int $estimatedInputTokens = 0,
        public int $maxOutputTokens = 0,
    ) {
    }
}
