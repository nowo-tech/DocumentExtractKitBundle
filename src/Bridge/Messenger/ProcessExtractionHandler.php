<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Bridge\Messenger;

use Nowo\DocumentExtractKitBundle\Application\ExtractionPipeline;
use Nowo\DocumentExtractKitBundle\Domain\Model\DocumentId;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Runs the pipeline for a {@see ProcessExtraction}. Idempotent: a redelivered message finds the document claimed or
 * processed and does nothing. Engine and provider errors never leave the pipeline (no exception chain with provider
 * details reaches the transport's failure store); a database failure is rethrown so Messenger retries.
 *
 * Declared with `#[AsMessageHandler]` (REQ-SF-003) while the bundle still defines the service and its
 * `messenger.message_handler` tag itself, only when `messenger.enabled` is on: the handler stays opt-in.
 */
#[AsMessageHandler(handles: ProcessExtraction::class)]
final readonly class ProcessExtractionHandler
{
    /**
     * Collaborators.
     */
    public function __construct(private ExtractionPipeline $pipeline)
    {
    }

    /**
     * Handles the message.
     */
    public function __invoke(ProcessExtraction $message): void
    {
        if (!DocumentId::isValid($message->extractionId)) {
            return;
        }
        $this->pipeline->process(new DocumentId($message->extractionId));
    }
}
