<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Infrastructure\Support;

use Nowo\DocumentExtractKitBundle\Domain\Model\TenantId;
use Nowo\DocumentExtractKitBundle\Domain\Port\AbstractTenantPolicy;

use function in_array;

/**
 * The default tenant policy: the tenants listed in `remote.tenants` opted in to every remote engine, the tenants listed
 * in `auto_approval.tenants` to the auto-approval of every type; nobody else.
 */
final class ConfiguredTenantPolicy extends AbstractTenantPolicy
{
    /**
     * @param list<string> $tenants tenants that opted in to remote engines
     * @param list<string> $autoApprovalTenants tenants that opted in to auto-approval
     */
    public function __construct(private readonly array $tenants = [], private readonly array $autoApprovalTenants = [])
    {
    }

    /**
     * {@inheritDoc}
     */
    public function allowsRemote(TenantId $tenant, string $engine): bool
    {
        return in_array($tenant->value, $this->tenants, true);
    }

    /**
     * {@inheritDoc}
     */
    public function autoApproval(TenantId $tenant, string $type): bool
    {
        return in_array($tenant->value, $this->autoApprovalTenants, true);
    }
}
