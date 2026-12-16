<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Infrastructure\Doctrine\Entity;

use Doctrine\ORM\Mapping as ORM;

/**
 * Read-only mapping of `<prefix>document_extraction_party_key`: keyed HMAC-SHA256 search keys of the parties of an extraction (tax id, IBAN, e-mail). Written through DBAL only. The prefix and the binary collations are added by the schema listener.
 */
#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'document_extraction_party_key')]
#[ORM\Index(name: 'document_extraction_party_lookup', columns: ['tenant', 'party_key'])]
class DocumentExtractionPartyKey
{
    /**
     * Mapping only; rows come from DBAL.
     */
    public function __construct(
        #[ORM\Id]
        #[ORM\Column(name: 'extraction_id', type: 'string', length: 36)]
        public readonly string $extractionId,
        #[ORM\Id]
        #[ORM\Column(name: 'party_key', type: 'string', length: 64)]
        public readonly string $partyKey,
        #[ORM\Column(name: 'key_id', type: 'string', length: 16)]
        public readonly string $keyId,
        #[ORM\Column(name: 'tenant', type: 'string', length: 128)]
        public readonly string $tenant,
    ) {
    }
}
