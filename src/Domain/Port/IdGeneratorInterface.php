<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Domain\Port;

use Nowo\DocumentExtractKitBundle\Domain\Model\DocumentId;

/**
 * New extraction ids.
 */
interface IdGeneratorInterface
{
    /**
     * A new id.
     */
    public function next(): DocumentId;
}
