<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Tests\Support;

use Nowo\DocumentExtractKitBundle\Domain\Model\ActorId;
use Nowo\DocumentExtractKitBundle\Domain\Model\SubjectRef;
use Nowo\DocumentExtractKitBundle\Domain\Model\TenantId;
use Nowo\DocumentExtractKitBundle\Domain\Port\SubjectAccessInterface;

use function in_array;

/**
 * {@see SubjectAccessInterface}: every actor may link every record except the denied `type:id` pairs.
 */
final class ConfigurableSubjectAccess implements SubjectAccessInterface
{
    /** @var list<string> `type:id` */
    public array $denied = [];

    /** @var list<string> `actor|type:id` asked */
    public array $asked = [];

    public function deny(SubjectRef $subject): self
    {
        $this->denied[] = $subject->type . ':' . $subject->id;

        return $this;
    }

    public function canLink(ActorId $actor, TenantId $tenant, SubjectRef $subject): bool
    {
        $this->asked[] = $actor->value . '|' . $subject->type . ':' . $subject->id;

        return !in_array($subject->type . ':' . $subject->id, $this->denied, true);
    }

    public function label(ActorId $viewer, TenantId $tenant, SubjectRef $subject): ?string
    {
        return in_array($subject->type . ':' . $subject->id, $this->denied, true) ? null : $subject->type . ' ' . $subject->id;
    }
}
