<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Domain\Model;

use DateTimeImmutable;
use Nowo\DocumentExtractKitBundle\Domain\Validation\Issue;
use Nowo\DocumentExtractKitBundle\Domain\Validation\Severity;

/**
 * One uploaded document and what was read from it. Immutable: every change is a new version written conditionally on
 * the previous one (optimistic concurrency). Confidences are on one scale, 0..1 with 3 decimals, for the document,
 * each field and each party match.
 */
final readonly class Extraction
{
    /** Hard cap of linked host records (the configured cap is lower or equal). */
    public const MAX_SUBJECTS = 50;

    /**
     * @param list<SubjectRef> $subjects host records the document is linked to
     * @param array<string, mixed> $payload canonical document; empty until processed and after the data purge
     * @param list<Issue> $issues
     * @param array<string, float> $fieldConfidence
     * @param array<string, list<PartyMatch>> $partyMatches party role => ranked candidates
     * @param string|null $failure static failure / deferral reason code
     * @param DocumentId|null $duplicateOf an earlier extraction of the same file and type in the tenant
     * @param string|null $idempotencyKey the uploader's retry key (cleared after a day)
     * @param DateTimeImmutable|null $claimedAt when a worker claimed it (the processing lease starts here)
     * @param DateTimeImmutable|null $retryAfter when a budget deferral may be retried
     * @param DateTimeImmutable|null $sourcePurgeAfter when the source file is due for purge (set on the decision)
     * @param DateTimeImmutable|null $dataPurgeAfter when the extracted data is due for purge (null: kept)
     * @param DateTimeImmutable|null $dataPurgedAt when the extracted data was purged (the row stays as a tombstone)
     * @param string|null $region data region of the engine that read it (remote engines)
     * @param string|null $retention data retention of the engine that read it (remote engines)
     * @param string|null $remoteSkipped why a remote engine was skipped although a local result needed review (budget
     *                                   cap reason); null when no remote engine was refused
     * @param DateTimeImmutable|null $remoteRetryAfter when that cap frees up, when the refusal said so
     * @param string|null $requestFingerprint SHA-256 of the upload request (file SHA-256, type, sorted subjects) kept
     *                                        with the idempotency key, so a retry with another file is refused; null
     *                                        for uploads without a key and rows written before 0.2
     * @param DocumentId|null $splitGroup the first extraction of a file that held several documents (a Norma 43 file
     *                                    with several accounts, Q-DX2-6): every sibling, the first included, carries
     *                                    its id; null for a file read as one document
     * @param int|null $splitPart the position of this document in its file, 1 for the first; null when not split
     * @param bool $decidedAutomatically whether the decision was the fenced auto-approval (Q-DX2-7), not a person
     * @param DateTimeImmutable|null $reopenUntil until when an automatic approval may be reopened (Q-DX2-8); null for
     *                                            manual decisions and when reopening is off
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
        public array $subjects = [],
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
        public ?DocumentId $duplicateOf = null,
        public ?string $idempotencyKey = null,
        public ?DateTimeImmutable $claimedAt = null,
        public ?DateTimeImmutable $retryAfter = null,
        public ?DateTimeImmutable $sourcePurgeAfter = null,
        public ?DateTimeImmutable $dataPurgeAfter = null,
        public ?DateTimeImmutable $dataPurgedAt = null,
        public ?string $region = null,
        public ?string $retention = null,
        public ?string $remoteSkipped = null,
        public ?DateTimeImmutable $remoteRetryAfter = null,
        public ?string $requestFingerprint = null,
        public ?DocumentId $splitGroup = null,
        public ?int $splitPart = null,
        public bool $decidedAutomatically = false,
        public ?DateTimeImmutable $reopenUntil = null,
    ) {
    }

    /**
     * Whether an automatic approval may still be reopened at `$now` (approved automatically, inside the window, data
     * not purged). Manual decisions are final.
     */
    public function isReopenable(DateTimeImmutable $now): bool
    {
        return $this->status === ExtractionStatus::Approved && $this->decidedAutomatically && $this->reopenUntil instanceof DateTimeImmutable && $now < $this->reopenUntil && !$this->isDataPurged();
    }

    /**
     * Whether the source file was purged by retention.
     */
    public function isSourcePurged(): bool
    {
        return $this->sourcePurgedAt instanceof DateTimeImmutable;
    }

    /**
     * Whether the extracted data was purged by retention.
     */
    public function isDataPurged(): bool
    {
        return $this->dataPurgedAt instanceof DateTimeImmutable;
    }

    /**
     * Whether the document is linked to that host record.
     */
    public function hasSubject(SubjectRef $subject): bool
    {
        foreach ($this->subjects as $linked) {
            if ($linked->equals($subject)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Number of issues of severity error.
     */
    public function errorCount(): int
    {
        $n = 0;
        foreach ($this->issues as $issue) {
            $n += $issue->severity === Severity::Error ? 1 : 0;
        }

        return $n;
    }
}
