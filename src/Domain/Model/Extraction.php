<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Domain\Model;

use DateTimeImmutable;
use Nowo\DocumentExtractKitBundle\Domain\Validation\Issue;

/**
 * A stored extraction (one uploaded document): who, what, where it is in its life cycle, the canonical payload, the
 * validation findings and the review decision. `version` grows on every change and guards reviews against lost updates.
 */
final readonly class Extraction
{
    /**
     * @param array<string, mixed> $payload canonical document; empty until processed
     * @param list<Issue> $issues
     * @param array<string, float> $fieldConfidence
     * @param array<string, PartyMatch> $partyMatches
     * @param string|null $failure static failure / deferral reason code
     */
    public function __construct(
        public DocumentId $id,
        public TenantId $tenant,
        public string $documentType,
        public ExtractionStatus $status,
        public SourceFile $source,
        public ActorId $uploadedBy,
        public DateTimeImmutable $createdAt,
        public DateTimeImmutable $updatedAt,
        public int $version = 1,
        public ?SubjectRef $subject = null,
        public ?string $engine = null,
        public ?string $model = null,
        public ?float $confidence = null,
        public array $payload = [],
        public array $issues = [],
        public array $fieldConfidence = [],
        public array $partyMatches = [],
        public ?ActorId $reviewedBy = null,
        public ?DateTimeImmutable $reviewedAt = null,
        public ?string $failure = null,
        public int $attempts = 0,
        public ?DateTimeImmutable $sourcePurgedAt = null,
    ) {
    }

    /**
     * Whether the source file was purged by retention.
     */
    public function isSourcePurged(): bool
    {
        return $this->sourcePurgedAt !== null;
    }

    /**
     * Number of issues of severity error.
     */
    public function errorCount(): int
    {
        $n = 0;
        foreach ($this->issues as $issue) {
            $n += $issue->severity->value === 'error' ? 1 : 0;
        }

        return $n;
    }
}
