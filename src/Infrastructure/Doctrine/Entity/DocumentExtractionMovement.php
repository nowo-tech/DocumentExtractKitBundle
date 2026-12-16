<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Infrastructure\Doctrine\Entity;

use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

/**
 * Read-only mapping of `<prefix>document_extraction_movement`: Bank statement movements of an extraction. Written through DBAL only; XML twin in
 * `Resources/config/doctrine`. The prefix and the binary collations are added by the schema listener.
 */
#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'document_extraction_movement', indexes: [new ORM\Index(name: 'document_extraction_movement_tenant', columns: ['tenant', 'booking_date'])])]
class DocumentExtractionMovement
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
        #[ORM\Column(name: 'booking_date', type: 'date_immutable', nullable: true)]
        public readonly ?DateTimeImmutable $bookingDate,
        #[ORM\Column(name: 'value_date', type: 'date_immutable', nullable: true)]
        public readonly ?DateTimeImmutable $valueDate,
        #[ORM\Column(name: 'amount', type: 'decimal', precision: 19, scale: 4, nullable: true)]
        public readonly ?string $amount,
        #[ORM\Column(name: 'description', type: 'string', length: 500, nullable: true)]
        public readonly ?string $description,
        #[ORM\Column(name: 'reference', type: 'string', length: 64, nullable: true)]
        public readonly ?string $reference,
        #[ORM\Column(name: 'balance', type: 'decimal', precision: 19, scale: 4, nullable: true)]
        public readonly ?string $balance,
    ) {
    }
}
