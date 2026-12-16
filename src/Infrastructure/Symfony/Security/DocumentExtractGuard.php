<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Infrastructure\Symfony\Security;

use Nowo\DocumentExtractKitBundle\Domain\Model\ActorId;
use Nowo\DocumentExtractKitBundle\Domain\Model\TenantId;
use Nowo\DocumentExtractKitBundle\Domain\Port\AccessCheckerInterface;
use Nowo\DocumentExtractKitBundle\Domain\Port\ActorResolverInterface;
use Nowo\DocumentExtractKitBundle\Domain\Port\DocumentAction;
use Nowo\DocumentExtractKitBundle\Domain\Port\TenantResolverInterface;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * The first step of every page (REQ-UI-002): no signed-in user ⇒ the firewall's entry point (302 to the login page
 * or 401) unless `allow_unauthenticated` (demos: actor `anonymous`); no tenant ⇒ 404; the access checker says no ⇒
 * 403. Stateless.
 */
final readonly class DocumentExtractGuard
{
    /**
     * Collaborators.
     */
    public function __construct(
        private ActorResolverInterface $actors,
        private TenantResolverInterface $tenants,
        private AccessCheckerInterface $checker,
        private bool $allowUnauthenticated = false,
    ) {
    }

    /**
     * The actor and tenant of the request when it may do `$action`.
     *
     * @return array{ActorId, TenantId}
     *
     * @throws AccessDeniedException|AccessDeniedHttpException|NotFoundHttpException
     */
    public function enter(DocumentAction $action): array
    {
        $actor = $this->actors->current();
        if ($actor === null) {
            if (!$this->allowUnauthenticated) {
                throw new AccessDeniedException();
            }
            $actor = new ActorId('anonymous');
        }
        $tenant = $this->tenants->current() ?? throw new NotFoundHttpException();
        if (!$this->checker->can($actor, $tenant, $action)) {
            throw new AccessDeniedHttpException();
        }

        return [$actor, $tenant];
    }

    /**
     * Whether the request may also do `$action` (to show or hide buttons).
     */
    public function may(ActorId $actor, TenantId $tenant, DocumentAction $action): bool
    {
        return $this->checker->can($actor, $tenant, $action);
    }
}
