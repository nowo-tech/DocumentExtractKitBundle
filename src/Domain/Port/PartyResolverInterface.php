<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Domain\Port;

use Nowo\DocumentExtractKitBundle\Domain\Document\Party;
use Nowo\DocumentExtractKitBundle\Domain\Model\PartyMatch;
use Nowo\DocumentExtractKitBundle\Domain\Model\TenantId;

/**
 * Matches a document party (issuer, recipient, merchant, account holder) to a host record (a CRM company, a supplier,
 * a contact). Called after validation; the match is stored and shown on the review page as the host's label. It is a
 * suggestion only: implementations must never create or change host records. The default matches nothing.
 */
interface PartyResolverInterface
{
    /**
     * The host record of the party, or null.
     *
     * @param string $role `issuer`, `recipient`, `merchant`, `account` (or a host type's role)
     */
    public function resolve(TenantId $tenant, string $documentType, string $role, Party $party): ?PartyMatch;
}
