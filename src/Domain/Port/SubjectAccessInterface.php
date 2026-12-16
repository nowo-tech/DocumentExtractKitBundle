<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Domain\Port;

use Nowo\DocumentExtractKitBundle\Domain\Model\ActorId;
use Nowo\DocumentExtractKitBundle\Domain\Model\SubjectRef;
use Nowo\DocumentExtractKitBundle\Domain\Model\TenantId;

/**
 * The host's view of its own records (subjects): whether an actor may link a document to one (asked at upload and on
 * every link), and the label the review page shows for one — null hides it from that viewer (no access, or erased).
 * The default allows every link and shows `type #id`.
 */
interface SubjectAccessInterface
{
    /**
     * Whether `$actor` may link a document to `$subject`.
     */
    public function canLink(ActorId $actor, TenantId $tenant, SubjectRef $subject): bool;

    /**
     * The label of `$subject` for `$viewer`, or null when the viewer must not see it.
     */
    public function label(ActorId $viewer, TenantId $tenant, SubjectRef $subject): ?string;
}
