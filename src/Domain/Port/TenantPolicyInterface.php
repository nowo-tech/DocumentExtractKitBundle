<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Domain\Port;

use Nowo\DocumentExtractKitBundle\Domain\Model\TenantId;

/**
 * Per-tenant opt-in of remote engines (documents leave the host only for tenants that agreed). The default reads the
 * `remote.tenants` list; a host aliases this port to read its own per-organisation setting.
 */
interface TenantPolicyInterface
{
    /**
     * Whether the tenant opted in to the remote engine `$engine`.
     */
    public function allowsRemote(TenantId $tenant, string $engine): bool;
}
