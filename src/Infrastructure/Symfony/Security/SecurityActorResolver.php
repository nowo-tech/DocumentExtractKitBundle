<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Infrastructure\Symfony\Security;

use InvalidArgumentException;
use Nowo\DocumentExtractKitBundle\Domain\Model\ActorId;
use Nowo\DocumentExtractKitBundle\Domain\Port\ActorResolverInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

use function in_array;

/**
 * The signed-in user's identifier as the actor (null without a user, or for the reserved `system` / `erased` ids).
 * Reads the token on every call; keeps nothing.
 */
final readonly class SecurityActorResolver implements ActorResolverInterface
{
    /**
     * @param TokenStorageInterface|null $tokens null without SecurityBundle
     */
    public function __construct(private ?TokenStorageInterface $tokens = null)
    {
    }

    /**
     * {@inheritDoc}
     */
    public function current(): ?ActorId
    {
        $identifier = $this->tokens?->getToken()?->getUserIdentifier();
        if (in_array($identifier, [null, ActorId::SYSTEM, 'erased'], true)) {
            return null;
        }
        try {
            return new ActorId($identifier);
        } catch (InvalidArgumentException) {
            return null;
        }
    }
}
