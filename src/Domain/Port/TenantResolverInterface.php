<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Domain\Port;

use Nowo\DocumentExtractKitBundle\Domain\Model\TenantId;

/**
 * The tenant of the current web request. The default answers the configured `tenant.default`; a multi-tenant host
 * aliases this port to its own (organisation of the signed-in user…). Returns null when the request has no tenant
 * (the pages then answer 404).
 */
interface TenantResolverInterface
{
    /**
     * The tenant, or null.
     */
    public function current(): ?TenantId;
}
