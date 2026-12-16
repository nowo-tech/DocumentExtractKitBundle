<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Tests\Fixtures\App;

use Nowo\DocumentExtractKitBundle\Domain\Model\ActorId;
use Nowo\DocumentExtractKitBundle\Domain\Model\SubjectRef;
use Nowo\DocumentExtractKitBundle\Domain\Model\TenantId;
use Nowo\DocumentExtractKitBundle\Domain\Port\SubjectAccessInterface;

/**
 * Host subject access: records with id `locked` may not be linked; records with id `hidden` (or of type `secret`) are
 * not labelled (hidden from the viewer); others read "Customer <id>".
 */
final class HostSubjectAccess implements SubjectAccessInterface
{
    public function canLink(ActorId $actor, TenantId $tenant, SubjectRef $subject): bool
    {
        return $subject->id !== 'locked';
    }

    public function label(ActorId $viewer, TenantId $tenant, SubjectRef $subject): ?string
    {
        return $subject->id === 'hidden' || $subject->type === 'secret' ? null : 'Customer ' . $subject->id;
    }
}
