<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Domain\Port;

use Nowo\DocumentExtractKitBundle\Domain\Model\TenantId;

/**
 * Base of tenant policies: extend it instead of implementing {@see TenantPolicyInterface} directly, so methods added
 * to the policy later come with a safe default. Today that is {@see self::autoApproval()} (off).
 */
abstract class AbstractTenantPolicy implements TenantPolicyInterface
{
    /**
     * Whether the tenant opted in to the automatic approval of documents of type `$type` (Q-DX2-7). Default: no.
     * Auto-approval also needs `auto_approval.enabled`, the type in `auto_approval.document_types` and every
     * condition on the document itself.
     */
    public function autoApproval(TenantId $tenant, string $type): bool
    {
        return false;
    }
}
