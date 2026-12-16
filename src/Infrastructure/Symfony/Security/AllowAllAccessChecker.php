<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Infrastructure\Symfony\Security;

use Nowo\DocumentExtractKitBundle\Domain\Model\ActorId;
use Nowo\DocumentExtractKitBundle\Domain\Model\Extraction;
use Nowo\DocumentExtractKitBundle\Domain\Model\TenantId;
use Nowo\DocumentExtractKitBundle\Domain\Port\AccessCheckerInterface;
use Nowo\DocumentExtractKitBundle\Domain\Port\DocumentAction;

/**
 * Grants everything. Only accepted with `security.allow_unauthenticated: true` (demos); never in production.
 */
final readonly class AllowAllAccessChecker implements AccessCheckerInterface
{
    /**
     * {@inheritDoc}
     */
    public function can(ActorId $actor, TenantId $tenant, DocumentAction $action, ?Extraction $document = null): bool
    {
        return true;
    }
}
