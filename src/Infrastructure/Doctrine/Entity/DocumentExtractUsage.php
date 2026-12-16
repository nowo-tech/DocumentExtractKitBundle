<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Infrastructure\Doctrine\Entity;

use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;

/**
 * Read-only mapping of `<prefix>document_extract_usage`: Per-tenant daily counters of remote engine calls. Written through DBAL only; XML twin in
 * `Resources/config/doctrine`. The prefix and the binary collations are added by the schema listener.
 */
#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'document_extract_usage')]
class DocumentExtractUsage
{
    /**
     * Mapping only; rows come from DBAL.
     */
    public function __construct(
        #[ORM\Id]
        #[ORM\Column(name: 'tenant', type: 'string', length: 128)]
        public readonly string $tenant,
        #[ORM\Id]
        #[ORM\Column(name: 'usage_day', type: 'date_immutable')]
        public readonly DateTimeImmutable $usageDay,
        #[ORM\Column(name: 'calls', type: 'integer')]
        public readonly int $calls,
        #[ORM\Column(name: 'pages', type: 'integer')]
        public readonly int $pages,
    ) {
    }
}
