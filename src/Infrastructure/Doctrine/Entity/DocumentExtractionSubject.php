<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Infrastructure\Doctrine\Entity;

use Doctrine\ORM\Mapping as ORM;

/**
 * Read-only mapping of `<prefix>document_extraction_subject`: Links of an extraction to host records. Written through DBAL only; XML twin in
 * `Resources/config/doctrine`. The prefix and the binary collations are added by the schema listener.
 */
#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'document_extraction_subject', indexes: [new ORM\Index(name: 'document_extraction_subject_lookup', columns: ['tenant', 'subject_type', 'subject_id'])])]
class DocumentExtractionSubject
{
    /**
     * Mapping only; rows come from DBAL.
     */
    public function __construct(
        #[ORM\Id]
        #[ORM\Column(name: 'extraction_id', type: 'string', length: 36)]
        public readonly string $extractionId,
        #[ORM\Id]
        #[ORM\Column(name: 'subject_type', type: 'string', length: 64)]
        public readonly string $subjectType,
        #[ORM\Id]
        #[ORM\Column(name: 'subject_id', type: 'string', length: 128)]
        public readonly string $subjectId,
        #[ORM\Column(name: 'tenant', type: 'string', length: 128)]
        public readonly string $tenant,
    ) {
    }
}
