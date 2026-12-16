<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Domain\Port;

use Nowo\DocumentExtractKitBundle\Domain\Model\DocumentId;

/**
 * Hands a stored document to the pipeline: a Messenger message (asynchronous) or a direct run (synchronous). Called
 * only after the intake transaction committed.
 */
interface ExtractionQueueInterface
{
    /**
     * Schedules processing of the document; `$delaySeconds` > 0 for a later retry.
     */
    public function enqueue(DocumentId $id, int $delaySeconds = 0): void;
}
