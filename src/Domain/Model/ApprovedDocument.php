<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Domain\Model;

use DateTimeImmutable;
use Nowo\DocumentExtractKitBundle\Domain\Document\BankStatement;
use Nowo\DocumentExtractKitBundle\Domain\Document\Invoice;
use Nowo\DocumentExtractKitBundle\Domain\Document\Receipt;

/**
 * An approved extraction as consumers read it: the typed document (an
 * {@see Invoice}, a
 * {@see Receipt}, a
 * {@see BankStatement} or a host type's object), its canonical
 * payload, the records it is linked to and who approved it when.
 */
final readonly class ApprovedDocument
{
    /**
     * @param array<string, mixed> $payload
     * @param list<SubjectRef> $subjects
     */
    public function __construct(
        public DocumentId $documentId,
        public TenantId $tenant,
        public string $documentType,
        public int $version,
        public object $document,
        public array $payload,
        public array $subjects,
        public ActorId $approvedBy,
        public DateTimeImmutable $approvedAt,
    ) {
    }
}
