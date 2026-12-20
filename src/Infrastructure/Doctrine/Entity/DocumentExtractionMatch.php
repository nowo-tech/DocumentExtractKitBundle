<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Infrastructure\Doctrine\Entity;

use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

/**
 * Read-only mapping of `<prefix>document_extraction_match` (0.2.1): three-way match proposals between two extractions of one tenant, once per pair (lower id first), with the reviewer's decision and the issue codes found (JSON, codes and line positions only). Written through DBAL only. The prefix and the binary collations are added by the schema listener.
 */
#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'document_extraction_match')]
#[ORM\Index(name: 'document_extraction_match_tenant', columns: ['tenant', 'extraction_id'])]
#[ORM\Index(name: 'document_extraction_match_related', columns: ['tenant', 'related_id'])]
class DocumentExtractionMatch
{
    /**
     * Mapping only; rows come from DBAL.
     */
    public function __construct(
        #[ORM\Id]
        #[ORM\Column(name: 'extraction_id', type: 'string', length: 36)]
        public readonly string $extractionId,
        #[ORM\Id]
        #[ORM\Column(name: 'related_id', type: 'string', length: 36)]
        public readonly string $relatedId,
        #[ORM\Column(name: 'tenant', type: 'string', length: 128)]
        public readonly string $tenant,
        #[ORM\Column(name: 'extraction_type', type: 'string', length: 32)]
        public readonly string $extractionType,
        #[ORM\Column(name: 'related_type', type: 'string', length: 32)]
        public readonly string $relatedType,
        #[ORM\Column(name: 'decision', type: 'string', length: 16)]
        public readonly string $decision,
        #[ORM\Column(name: 'result', type: 'text')]
        public readonly string $result,
        #[ORM\Column(name: 'decided_at', type: 'datetime_immutable', nullable: true)]
        public readonly ?DateTimeImmutable $decidedAt,
        #[ORM\Column(name: 'created_at', type: 'datetime_immutable')]
        public readonly DateTimeImmutable $createdAt,
        #[ORM\Column(name: 'updated_at', type: 'datetime_immutable')]
        public readonly DateTimeImmutable $updatedAt,
    ) {
    }
}
