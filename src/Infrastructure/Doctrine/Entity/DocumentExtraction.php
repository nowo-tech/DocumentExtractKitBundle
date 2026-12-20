<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Infrastructure\Doctrine\Entity;

use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

/**
 * Read-only mapping of `<prefix>document_extraction`: One uploaded document and what was read from it. Written through DBAL only. The prefix and the binary collations are added by the schema listener.
 */
#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'document_extraction')]
#[ORM\Index(name: 'document_extraction_list', columns: ['tenant', 'status', 'created_at'])]
#[ORM\Index(name: 'document_extraction_file', columns: ['tenant', 'sha256', 'document_type'])]
#[ORM\Index(name: 'document_extraction_waiting', columns: ['status', 'updated_at'])]
#[ORM\Index(name: 'document_extraction_uploader', columns: ['uploaded_by'])]
#[ORM\Index(name: 'document_extraction_reviewer', columns: ['reviewed_by'])]
#[ORM\Index(name: 'document_extraction_source_due', columns: ['source_purge_after'])]
#[ORM\Index(name: 'document_extraction_data_due', columns: ['data_purge_after'])]
#[ORM\UniqueConstraint(name: 'document_extraction_retry_key', columns: ['tenant', 'uploaded_by', 'idempotency_key'])]
#[ORM\UniqueConstraint(name: 'document_extraction_split', columns: ['tenant', 'split_group', 'split_part'])]
class DocumentExtraction
{
    /**
     * Mapping only; rows come from DBAL.
     */
    public function __construct(
        #[ORM\Id]
        #[ORM\Column(name: 'id', type: 'string', length: 36)]
        public readonly string $id,
        #[ORM\Column(name: 'tenant', type: 'string', length: 128)]
        public readonly string $tenant,
        #[ORM\Column(name: 'document_type', type: 'string', length: 32)]
        public readonly string $documentType,
        #[ORM\Column(name: 'status', type: 'string', length: 16)]
        public readonly string $status,
        #[ORM\Column(name: 'version', type: 'integer')]
        public readonly int $version,
        #[ORM\Column(name: 'source_ref', type: 'string', length: 255)]
        public readonly string $sourceRef,
        #[ORM\Column(name: 'media_type', type: 'string', length: 100)]
        public readonly string $mediaType,
        #[ORM\Column(name: 'size_bytes', type: 'bigint')]
        public readonly int $sizeBytes,
        #[ORM\Column(name: 'sha256', type: 'string', length: 64)]
        public readonly string $sha256,
        #[ORM\Column(name: 'pages', type: 'integer')]
        public readonly int $pages,
        #[ORM\Column(name: 'uploaded_by', type: 'string', length: 128)]
        public readonly string $uploadedBy,
        #[ORM\Column(name: 'reviewed_by', type: 'string', length: 128, nullable: true)]
        public readonly ?string $reviewedBy,
        #[ORM\Column(name: 'engine', type: 'string', length: 32, nullable: true)]
        public readonly ?string $engine,
        #[ORM\Column(name: 'model', type: 'string', length: 64, nullable: true)]
        public readonly ?string $model,
        #[ORM\Column(name: 'confidence', type: 'decimal', precision: 4, scale: 3, nullable: true)]
        public readonly ?string $confidence,
        #[ORM\Column(name: 'payload', type: 'text', nullable: true)]
        public readonly ?string $payload,
        #[ORM\Column(name: 'issues', type: 'text', nullable: true)]
        public readonly ?string $issues,
        #[ORM\Column(name: 'field_confidence', type: 'text', nullable: true)]
        public readonly ?string $fieldConfidence,
        #[ORM\Column(name: 'party_matches', type: 'text', nullable: true)]
        public readonly ?string $partyMatches,
        #[ORM\Column(name: 'failure', type: 'string', length: 32, nullable: true)]
        public readonly ?string $failure,
        #[ORM\Column(name: 'attempts', type: 'integer')]
        public readonly int $attempts,
        #[ORM\Column(name: 'duplicate_of', type: 'string', length: 36, nullable: true)]
        public readonly ?string $duplicateOf,
        #[ORM\Column(name: 'idempotency_key', type: 'string', length: 64, nullable: true)]
        public readonly ?string $idempotencyKey,
        #[ORM\Column(name: 'region', type: 'string', length: 32, nullable: true)]
        public readonly ?string $region,
        #[ORM\Column(name: 'retention', type: 'string', length: 64, nullable: true)]
        public readonly ?string $retention,
        #[ORM\Column(name: 'remote_skipped', type: 'string', length: 64, nullable: true)]
        public readonly ?string $remoteSkipped,
        #[ORM\Column(name: 'remote_retry_after', type: 'datetime_immutable', nullable: true)]
        public readonly ?DateTimeImmutable $remoteRetryAfter,
        #[ORM\Column(name: 'created_at', type: 'datetime_immutable')]
        public readonly DateTimeImmutable $createdAt,
        #[ORM\Column(name: 'updated_at', type: 'datetime_immutable')]
        public readonly DateTimeImmutable $updatedAt,
        #[ORM\Column(name: 'reviewed_at', type: 'datetime_immutable', nullable: true)]
        public readonly ?DateTimeImmutable $reviewedAt,
        #[ORM\Column(name: 'claimed_at', type: 'datetime_immutable', nullable: true)]
        public readonly ?DateTimeImmutable $claimedAt,
        #[ORM\Column(name: 'retry_after', type: 'datetime_immutable', nullable: true)]
        public readonly ?DateTimeImmutable $retryAfter,
        #[ORM\Column(name: 'source_purge_after', type: 'datetime_immutable', nullable: true)]
        public readonly ?DateTimeImmutable $sourcePurgeAfter,
        #[ORM\Column(name: 'source_purged_at', type: 'datetime_immutable', nullable: true)]
        public readonly ?DateTimeImmutable $sourcePurgedAt,
        #[ORM\Column(name: 'data_purge_after', type: 'datetime_immutable', nullable: true)]
        public readonly ?DateTimeImmutable $dataPurgeAfter,
        #[ORM\Column(name: 'data_purged_at', type: 'datetime_immutable', nullable: true)]
        public readonly ?DateTimeImmutable $dataPurgedAt,
        // 0.2.0: SHA-256 of the upload request kept with the idempotency key (Q-DX2-3).
        #[ORM\Column(name: 'request_fingerprint', type: 'string', length: 64, nullable: true, options: ['fixed' => true])]
        public readonly ?string $requestFingerprint = null,
        // 0.2.0: siblings of a file with several accounts (Q-DX2-6): the first part's id and the part number.
        #[ORM\Column(name: 'split_group', type: 'string', length: 36, nullable: true)]
        public readonly ?string $splitGroup = null,
        #[ORM\Column(name: 'split_part', type: 'smallint', nullable: true)]
        public readonly ?int $splitPart = null,
        // 0.2.0: the fenced auto-approval (Q-DX2-7) and the window to reopen it (Q-DX2-8).
        #[ORM\Column(name: 'decided_automatically', type: 'boolean', options: ['default' => false])]
        public readonly bool $decidedAutomatically = false,
        #[ORM\Column(name: 'reopen_until', type: 'datetime_immutable', nullable: true)]
        public readonly ?DateTimeImmutable $reopenUntil = null,
    ) {
    }
}
