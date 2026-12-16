<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Infrastructure\Support;

use Nowo\DocumentExtractKitBundle\Domain\Model\ActorId;
use Nowo\DocumentExtractKitBundle\Domain\Model\SubjectRef;
use Nowo\DocumentExtractKitBundle\Domain\Model\TenantId;
use Nowo\DocumentExtractKitBundle\Domain\Port\SubjectAccessInterface;

/**
 * The default subject access: every link is allowed (the page access check still applies) and a record shows as
 * `type #id`. Hosts whose records are scoped per person alias `subject_access` to their own.
 */
final readonly class OpenSubjectAccess implements SubjectAccessInterface
{
    /**
     * {@inheritDoc}
     */
    public function canLink(ActorId $actor, TenantId $tenant, SubjectRef $subject): bool
    {
        return true;
    }

    /**
     * {@inheritDoc}
     */
    public function label(ActorId $viewer, TenantId $tenant, SubjectRef $subject): string
    {
        return $subject->type . ' #' . $subject->id;
    }
}
