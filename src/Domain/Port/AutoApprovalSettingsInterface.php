<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Domain\Port;

use Nowo\DocumentExtractKitBundle\Application\Settings;
use Nowo\DocumentExtractKitBundle\Domain\Model\TenantId;

/**
 * The per-tenant confidence threshold of the auto-approval (`auto_approval_min_confidence`, Q-DX2-7). A separate port
 * so that a host's own {@see DocumentExtractKitConfigProviderInterface} keeps working unchanged: when the host provider
 * also implements this interface it answers the threshold per tenant, else `auto_approval.min_confidence` applies.
 * Asked for every document, never cached; {@see Settings} clamps the answer to 0.90..1 and turns auto-approval off for
 * the document when the provider fails (fail closed). Whether auto-approval is on at all is configuration only
 * (`auto_approval.enabled`), never this port.
 */
interface AutoApprovalSettingsInterface
{
    /**
     * Lowest document confidence (0..1) an automatic approval needs for the tenant.
     */
    public function autoApprovalMinConfidence(TenantId $tenant): float;
}
