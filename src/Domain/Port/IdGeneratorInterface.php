<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Domain\Port;

use Nowo\DocumentExtractKitBundle\Domain\Model\DocumentId;

/**
 * New ids (UUID v7 by default): extractions, events and usage records.
 */
interface IdGeneratorInterface
{
    /**
     * A new extraction id.
     */
    public function next(): DocumentId;

    /**
     * A new event or usage id (RFC 4122 text).
     */
    public function uuid(): string;
}
