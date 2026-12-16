<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Domain\Port;

use Nowo\DocumentExtractKitBundle\Domain\Model\ActorId;

/**
 * The current actor (signed-in user) of a web request; null when nobody is signed in.
 */
interface ActorResolverInterface
{
    /**
     * The actor, or null.
     */
    public function current(): ?ActorId;
}
