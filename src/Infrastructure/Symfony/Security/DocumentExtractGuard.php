<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Infrastructure\Symfony\Security;

use Nowo\DocumentExtractKitBundle\Application\Auditor;
use Nowo\DocumentExtractKitBundle\Domain\Audit\AuditEntry;
use Nowo\DocumentExtractKitBundle\Domain\Model\ActorId;
use Nowo\DocumentExtractKitBundle\Domain\Model\Extraction;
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
 * 403; refusals are audited. {@see self::document()} then checks the document itself. Stateless.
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
        private Auditor $audit,
        private bool $allowUnauthenticated = false,
    ) {
    }

    /**
     * The actor and tenant of the request when it may do `$action`.
     *
     * @throws AccessDeniedException|AccessDeniedHttpException|NotFoundHttpException
     *
     * @return array{ActorId, TenantId}
     */
    public function enter(DocumentAction $action): array
    {
        $actor = $this->actors->current();
        if (!$actor instanceof ActorId) {
            if (!$this->allowUnauthenticated) {
                throw new AccessDeniedException();
            }
            $actor = new ActorId('anonymous');
        }
        $tenant = $this->tenants->current() ?? throw new NotFoundHttpException();
        if (!$this->checker->can($actor, $tenant, $action)) {
            $this->audit->record(AuditEntry::ACCESS, AuditEntry::OUTCOME_DENIED, $tenant, $actor, null, $action->value);

            throw new AccessDeniedHttpException();
        }

        return [$actor, $tenant];
    }

    /**
     * Checks the action on one document: a document the actor may not even view answers 404 (its existence is not
     * revealed); a visible document the actor may not act on answers 403. Refusals are audited.
     *
     * @throws AccessDeniedHttpException|NotFoundHttpException
     */
    public function document(ActorId $actor, TenantId $tenant, DocumentAction $action, Extraction $document): void
    {
        if (!$this->checker->can($actor, $tenant, DocumentAction::View, $document)) {
            $this->audit->record(AuditEntry::ACCESS, AuditEntry::OUTCOME_DENIED, $tenant, $actor, $document->id, DocumentAction::View->value);

            throw new NotFoundHttpException();
        }
        if ($action !== DocumentAction::View && !$this->checker->can($actor, $tenant, $action, $document)) {
            $this->audit->record(AuditEntry::ACCESS, AuditEntry::OUTCOME_DENIED, $tenant, $actor, $document->id, $action->value);

            throw new AccessDeniedHttpException();
        }
    }

    /**
     * Whether the request may also do `$action` (to show or hide buttons).
     */
    public function may(ActorId $actor, TenantId $tenant, DocumentAction $action, ?Extraction $document = null): bool
    {
        return $this->checker->can($actor, $tenant, $action, $document);
    }
}
