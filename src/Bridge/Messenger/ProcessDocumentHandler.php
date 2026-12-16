<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Bridge\Messenger;

use Nowo\DocumentExtractKitBundle\Application\ExtractionPipeline;
use Nowo\DocumentExtractKitBundle\Domain\Model\DocumentId;

/**
 * Handles {@see ProcessDocument}. Idempotent: the pipeline claims the document with a conditional update, so a
 * redelivered or duplicated message finds it already claimed or done and does nothing. A malformed id is dropped.
 */
final readonly class ProcessDocumentHandler
{
    /**
     * Collaborators.
     */
    public function __construct(private ExtractionPipeline $pipeline)
    {
    }

    /**
     * Processes the document.
     */
    public function __invoke(ProcessDocument $message): void
    {
        if (!DocumentId::isValid($message->documentId)) {
            return;
        }
        $this->pipeline->process(new DocumentId($message->documentId));
    }
}
