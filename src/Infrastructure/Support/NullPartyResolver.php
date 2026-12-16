<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Infrastructure\Support;

use Nowo\DocumentExtractKitBundle\Domain\Document\Party;
use Nowo\DocumentExtractKitBundle\Domain\Model\ActorId;
use Nowo\DocumentExtractKitBundle\Domain\Model\TenantId;
use Nowo\DocumentExtractKitBundle\Domain\Port\PartyResolverInterface;

/**
 * The default party resolver: no host records, no candidates.
 */
final readonly class NullPartyResolver implements PartyResolverInterface
{
    /**
     * {@inheritDoc}
     */
    public function resolve(TenantId $tenant, ActorId $actor, string $documentType, string $role, Party $party): array
    {
        return [];
    }
}
