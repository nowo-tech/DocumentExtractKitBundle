<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Infrastructure\Symfony\Security;

use Nowo\DocumentExtractKitBundle\Domain\Model\TenantId;
use Nowo\DocumentExtractKitBundle\Domain\Port\TenantResolverInterface;

/**
 * Single-tenant hosts: always the configured `tenant.default`.
 */
final readonly class DefaultTenantResolver implements TenantResolverInterface
{
    /**
     * @param string $tenant the configured tenant id
     */
    public function __construct(private string $tenant = TenantId::DEFAULT)
    {
    }

    /**
     * {@inheritDoc}
     */
    public function current(): TenantId
    {
        return new TenantId($this->tenant);
    }
}
