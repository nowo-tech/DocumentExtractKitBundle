<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Tests\Support;

use Nowo\DocumentExtractKitBundle\Domain\Model\TenantId;
use Nowo\DocumentExtractKitBundle\Domain\Port\TenantPolicyInterface;

/**
 * {@see TenantPolicyInterface} with one switch for every tenant and engine; records the questions.
 */
final class ConfigurableTenantPolicy implements TenantPolicyInterface
{
    /** @var list<string> `tenant:engine` */
    public array $asked = [];

    public function __construct(public bool $allowsRemote = true)
    {
    }

    public function allowsRemote(TenantId $tenant, string $engine): bool
    {
        $this->asked[] = $tenant->value . ':' . $engine;

        return $this->allowsRemote;
    }
}
