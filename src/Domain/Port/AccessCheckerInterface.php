<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Domain\Port;

use Nowo\DocumentExtractKitBundle\Domain\Model\ActorId;
use Nowo\DocumentExtractKitBundle\Domain\Model\TenantId;

/**
 * Whether the signed-in actor may do something in a tenant. The default checks `security.access_roles` (any action)
 * and `security.review_roles` (review / export); a host aliases `security.access_checker` to its own.
 */
interface AccessCheckerInterface
{
    /**
     * Whether `$actor` may do `$action` in `$tenant`.
     */
    public function can(ActorId $actor, TenantId $tenant, DocumentAction $action): bool;
}
