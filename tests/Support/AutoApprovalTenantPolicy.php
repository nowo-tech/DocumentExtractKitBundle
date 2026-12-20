<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Tests\Support;

use Nowo\DocumentExtractKitBundle\Domain\Model\TenantId;
use Nowo\DocumentExtractKitBundle\Domain\Port\AbstractTenantPolicy;
use RuntimeException;

use function in_array;

/**
 * A tenant policy extending {@see AbstractTenantPolicy}: remote engines for everyone, auto-approval for the listed
 * tenants (every type); a switch makes `autoApproval()` throw. Records the questions.
 */
final class AutoApprovalTenantPolicy extends AbstractTenantPolicy
{
    public bool $fail = false;

    /** @var list<string> `tenant:type` */
    public array $asked = [];

    /**
     * @param list<string> $tenants
     */
    public function __construct(public array $tenants = ['acme'])
    {
    }

    public function allowsRemote(TenantId $tenant, string $engine): bool
    {
        return true;
    }

    public function autoApproval(TenantId $tenant, string $type): bool
    {
        $this->asked[] = $tenant->value . ':' . $type;
        if ($this->fail) {
            throw new RuntimeException('Policy down.');
        }

        return in_array($tenant->value, $this->tenants, true);
    }
}
