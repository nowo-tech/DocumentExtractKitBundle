<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Domain\Port;

use Nowo\DocumentExtractKitBundle\Domain\Model\ActorId;
use Nowo\DocumentExtractKitBundle\Domain\Model\Extraction;
use Nowo\DocumentExtractKitBundle\Domain\Model\TenantId;

/**
 * Whether an actor may do something in a tenant, and with a given document (its subjects let a host answer "may see
 * this document because they may see its company or deal"). Asked for every page, every source download, every
 * exported row and every review decision. The default checks `security.access_roles` (view, upload) and
 * `security.review_roles` (everything else); a host aliases `security.access_checker` to its own.
 */
interface AccessCheckerInterface
{
    /**
     * Whether `$actor` may do `$action` in `$tenant` (on `$document` when given).
     */
    public function can(ActorId $actor, TenantId $tenant, DocumentAction $action, ?Extraction $document = null): bool;
}
