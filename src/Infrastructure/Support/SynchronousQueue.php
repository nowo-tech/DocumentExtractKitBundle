<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Infrastructure\Support;

use Closure;
use Nowo\DocumentExtractKitBundle\Application\ExtractionPipeline;
use Nowo\DocumentExtractKitBundle\Domain\Model\DocumentId;
use Nowo\DocumentExtractKitBundle\Domain\Port\ExtractionQueueInterface;

/**
 * Processes a document at once, in the calling request (no Messenger). A delayed retry is left for
 * `nowo:document-extract:requeue` (the document stays `deferred`). Suitable for small volumes and the console;
 * enable `messenger` for web uploads of scans.
 */
final readonly class SynchronousQueue implements ExtractionQueueInterface
{
    /**
     * @param Closure(): ExtractionPipeline $pipeline lazy (the pipeline depends on the queue)
     */
    public function __construct(private Closure $pipeline)
    {
    }

    /**
     * {@inheritDoc}
     */
    public function enqueue(DocumentId $id, int $delaySeconds = 0): void
    {
        if ($delaySeconds > 0) {
            return;
        }
        ($this->pipeline)()->process($id);
    }
}
