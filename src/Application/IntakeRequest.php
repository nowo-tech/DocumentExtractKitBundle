<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Application;

use Nowo\DocumentExtractKitBundle\Domain\Model\ActorId;
use Nowo\DocumentExtractKitBundle\Domain\Model\SubjectRef;
use Nowo\DocumentExtractKitBundle\Domain\Model\TenantId;

/**
 * An upload: who, where, which type, the file, the host records it belongs to and an optional idempotency key (a
 * retried upload with the same key, by the same uploader within a day, returns the same extraction).
 */
final readonly class IntakeRequest
{
    /**
     * @param list<SubjectRef> $subjects
     * @param string|null $idempotencyKey `[A-Za-z0-9._:-]{1,64}`
     */
    public function __construct(
        public TenantId $tenant,
        public ActorId $actor,
        public string $documentType,
        public string $path,
        public array $subjects = [],
        public ?string $idempotencyKey = null,
    ) {
    }
}
