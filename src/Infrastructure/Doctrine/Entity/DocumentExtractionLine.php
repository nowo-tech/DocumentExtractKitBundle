<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Infrastructure\Doctrine\Entity;

use Doctrine\ORM\Mapping as ORM;

/**
 * Read-only mapping of `<prefix>document_extraction_line`: Invoice and receipt lines of an extraction. Written through DBAL only; XML twin in
 * `Resources/config/doctrine`. The prefix and the binary collations are added by the schema listener.
 */
#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'document_extraction_line', indexes: [new ORM\Index(name: 'document_extraction_line_tenant', columns: ['tenant'])])]
class DocumentExtractionLine
{
    /**
     * Mapping only; rows come from DBAL.
     */
    public function __construct(
        #[ORM\Id]
        #[ORM\Column(name: 'extraction_id', type: 'string', length: 36)]
        public readonly string $extractionId,
        #[ORM\Id]
        #[ORM\Column(name: 'line_no', type: 'integer')]
        public readonly int $lineNo,
        #[ORM\Column(name: 'tenant', type: 'string', length: 128)]
        public readonly string $tenant,
        #[ORM\Column(name: 'description', type: 'string', length: 500, nullable: true)]
        public readonly ?string $description,
        #[ORM\Column(name: 'quantity', type: 'decimal', precision: 19, scale: 4, nullable: true)]
        public readonly ?string $quantity,
        #[ORM\Column(name: 'unit_price', type: 'decimal', precision: 19, scale: 4, nullable: true)]
        public readonly ?string $unitPrice,
        #[ORM\Column(name: 'tax_rate', type: 'decimal', precision: 19, scale: 4, nullable: true)]
        public readonly ?string $taxRate,
        #[ORM\Column(name: 'amount', type: 'decimal', precision: 19, scale: 4, nullable: true)]
        public readonly ?string $amount,
    ) {
    }
}
