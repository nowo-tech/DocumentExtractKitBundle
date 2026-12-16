<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Tests\Fixtures\App;

use Nowo\DocumentExtractKitBundle\Domain\Model\TenantId;
use Nowo\DocumentExtractKitBundle\Domain\Port\TenantResolverInterface;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Multi-tenant host: the tenant of the `X-Tenant` request header (none ⇒ no tenant). Keeps nothing between requests.
 */
final readonly class HeaderTenantResolver implements TenantResolverInterface
{
    public function __construct(private RequestStack $requests)
    {
    }

    public function current(): ?TenantId
    {
        $value = $this->requests->getCurrentRequest()?->headers->get('X-Tenant');

        return $value === null || $value === '' ? null : new TenantId($value);
    }
}
