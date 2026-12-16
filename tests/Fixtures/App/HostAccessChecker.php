<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Tests\Fixtures\App;

use Nowo\DocumentExtractKitBundle\Domain\Model\ActorId;
use Nowo\DocumentExtractKitBundle\Domain\Model\Extraction;
use Nowo\DocumentExtractKitBundle\Domain\Model\TenantId;
use Nowo\DocumentExtractKitBundle\Domain\Port\AccessCheckerInterface;
use Nowo\DocumentExtractKitBundle\Domain\Port\DocumentAction;

/**
 * Host access checker: every actor may do everything, except that a document uploaded by `private` is visible to
 * `private` only, `reader` may only view, and `noapprove` may approve no document (but passes the page-level check).
 */
final class HostAccessChecker implements AccessCheckerInterface
{
    public function can(ActorId $actor, TenantId $tenant, DocumentAction $action, ?Extraction $document = null): bool
    {
        if ($document instanceof Extraction && $document->uploadedBy->value === 'private' && $actor->value !== 'private') {
            return false;
        }
        if ($actor->value === 'reader') {
            return $action === DocumentAction::View;
        }

        return !($actor->value === 'noapprove' && $action === DocumentAction::Approve && $document instanceof Extraction);
    }
}
