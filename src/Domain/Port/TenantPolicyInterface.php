<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Domain\Port;

use Nowo\DocumentExtractKitBundle\Domain\Model\TenantId;

/**
 * Per-tenant opt-ins: remote engines (documents leave the host only for tenants that agreed) and, since 0.2, the
 * automatic approval of documents (Q-DX2-7). The default reads the `remote.tenants` and `auto_approval.tenants` lists;
 * a host aliases this port to read its own per-organisation setting. Extend {@see AbstractTenantPolicy}: a policy that
 * implements this interface directly and has no `autoApproval()` method never auto-approves (the method becomes part
 * of the interface in 1.0).
 *
 * @method bool autoApproval(TenantId $tenant, string $type) whether the tenant opted in to auto-approval of that type
 */
interface TenantPolicyInterface
{
    /**
     * Whether the tenant opted in to the remote engine `$engine`.
     */
    public function allowsRemote(TenantId $tenant, string $engine): bool;
}
