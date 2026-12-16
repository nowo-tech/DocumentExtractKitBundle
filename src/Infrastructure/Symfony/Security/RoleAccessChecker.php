<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Infrastructure\Symfony\Security;

use Nowo\DocumentExtractKitBundle\Domain\Model\ActorId;
use Nowo\DocumentExtractKitBundle\Domain\Model\Extraction;
use Nowo\DocumentExtractKitBundle\Domain\Model\TenantId;
use Nowo\DocumentExtractKitBundle\Domain\Port\AccessCheckerInterface;
use Nowo\DocumentExtractKitBundle\Domain\Port\DocumentAction;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

/**
 * The default access checker for web requests: the signed-in user needs one of `security.access_roles` for every
 * action, and also one of `security.review_roles` for everything but viewing and uploading (review, approve, link,
 * erase, export). Roles are checked on the current token (the
 * actor is that token's user); tenants are not distinguished (a multi-tenant host aliases its own checker).
 */
final readonly class RoleAccessChecker implements AccessCheckerInterface
{
    /**
     * @param list<string> $accessRoles
     * @param list<string> $reviewRoles
     */
    public function __construct(private AuthorizationCheckerInterface $authorization, private array $accessRoles, private array $reviewRoles)
    {
    }

    /**
     * {@inheritDoc}
     */
    public function can(ActorId $actor, TenantId $tenant, DocumentAction $action, ?Extraction $document = null): bool
    {
        if (!$this->any($this->accessRoles)) {
            return false;
        }

        return $action === DocumentAction::View || $action === DocumentAction::Upload || $this->any($this->reviewRoles);
    }

    /**
     * Whether the token has one of the roles (an empty list grants nothing).
     *
     * @param list<string> $roles
     */
    private function any(array $roles): bool
    {
        foreach ($roles as $role) {
            if ($this->authorization->isGranted($role)) {
                return true;
            }
        }

        return false;
    }
}
