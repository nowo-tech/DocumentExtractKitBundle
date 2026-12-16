<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Infrastructure\Support;

use Nowo\DocumentExtractKitBundle\Domain\Model\TenantId;
use Nowo\DocumentExtractKitBundle\Domain\Port\TenantPolicyInterface;

use function in_array;

/**
 * The default tenant policy: the tenants listed in `remote.tenants` opted in to every remote engine; nobody else.
 */
final readonly class ConfiguredTenantPolicy implements TenantPolicyInterface
{
    /**
     * @param list<string> $tenants
     */
    public function __construct(private array $tenants = [])
    {
    }

    /**
     * {@inheritDoc}
     */
    public function allowsRemote(TenantId $tenant, string $engine): bool
    {
        return in_array($tenant->value, $this->tenants, true);
    }
}
