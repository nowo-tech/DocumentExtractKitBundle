<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Infrastructure\Support;

use Nowo\DocumentExtractKitBundle\Domain\Document\Party;
use Nowo\DocumentExtractKitBundle\Domain\Model\PartyMatch;
use Nowo\DocumentExtractKitBundle\Domain\Model\TenantId;
use Nowo\DocumentExtractKitBundle\Domain\Port\PartyResolverInterface;

/**
 * The default party resolver: matches nothing. A host aliases the port to its own.
 */
final readonly class NullPartyResolver implements PartyResolverInterface
{
    /**
     * {@inheritDoc}
     */
    public function resolve(TenantId $tenant, string $documentType, string $role, Party $party): ?PartyMatch
    {
        return null;
    }
}
