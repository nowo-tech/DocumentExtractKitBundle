<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Infrastructure\Doctrine\Entity;

use Doctrine\ORM\Mapping as ORM;

/**
 * Read-only mapping of `<prefix>document_extraction_order_key` (0.2.1): the HMAC-SHA256 order key (under `three_way_match.key_secret`) of each invoice, purchase order and delivery note taking part in the three-way match (tenant and normalised purchase order number). Written through DBAL only. The prefix and the binary collations are added by the schema listener.
 */
#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'document_extraction_order_key')]
#[ORM\Index(name: 'document_extraction_order_lookup', columns: ['tenant', 'order_key'])]
class DocumentExtractionOrderKey
{
    /**
     * Mapping only; rows come from DBAL.
     */
    public function __construct(
        #[ORM\Id]
        #[ORM\Column(name: 'extraction_id', type: 'string', length: 36)]
        public readonly string $extractionId,
        #[ORM\Column(name: 'tenant', type: 'string', length: 128)]
        public readonly string $tenant,
        #[ORM\Column(name: 'document_type', type: 'string', length: 32)]
        public readonly string $documentType,
        #[ORM\Column(name: 'order_key', type: 'string', length: 64)]
        public readonly string $orderKey,
    ) {
    }
}
