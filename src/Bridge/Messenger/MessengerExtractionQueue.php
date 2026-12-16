<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Bridge\Messenger;

use Nowo\DocumentExtractKitBundle\Domain\Model\DocumentId;
use Nowo\DocumentExtractKitBundle\Domain\Port\ExtractionQueueInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;

/**
 * Dispatches {@see ProcessDocument} on the host's bus (route it to an async transport); a retry carries a delay.
 */
final readonly class MessengerExtractionQueue implements ExtractionQueueInterface
{
    /**
     * Collaborators.
     */
    public function __construct(private MessageBusInterface $bus)
    {
    }

    /**
     * {@inheritDoc}
     */
    public function enqueue(DocumentId $id, int $delaySeconds = 0): void
    {
        $this->bus->dispatch(new ProcessDocument($id->value), $delaySeconds > 0 ? [new DelayStamp($delaySeconds * 1000)] : []);
    }
}
