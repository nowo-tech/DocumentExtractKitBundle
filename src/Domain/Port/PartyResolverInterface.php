<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Domain\Port;

use Nowo\DocumentExtractKitBundle\Domain\Document\Party;
use Nowo\DocumentExtractKitBundle\Domain\Model\ActorId;
use Nowo\DocumentExtractKitBundle\Domain\Model\PartyMatch;
use Nowo\DocumentExtractKitBundle\Domain\Model\TenantId;

/**
 * Suggests host records (a company, a supplier, a contact) for a document party (issuer, recipient, merchant,
 * account holder): ranked candidates with a confidence and the reason they match. Called after validation and after
 * every correction, as the uploader (off-request runs have no session). Candidates are stored by reference only; the
 * review page asks {@see SubjectAccessInterface::label()} for the label at view time. Suggestions only: an
 * implementation never creates, changes or links host records. The default suggests nothing.
 */
interface PartyResolverInterface
{
    /**
     * Ranked candidates, best first (the pipeline keeps {@see PartyMatch::MAX_PER_PARTY}).
     *
     * @param string $role `issuer`, `recipient`, `merchant`, `account` (or a host type's role)
     *
     * @return list<PartyMatch>
     */
    public function resolve(TenantId $tenant, ActorId $actor, string $documentType, string $role, Party $party): array;
}
