<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Bridge\Messenger;

use Nowo\DocumentExtractKitBundle\Domain\Model\DocumentId;
use Nowo\DocumentExtractKitBundle\Domain\Port\ExtractionQueueInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Messenger\Stamp\StampInterface;
use Symfony\Component\Messenger\Stamp\TransportNamesStamp;

/**
 * Queues documents as {@see ProcessExtraction} messages: on the configured transport when one is named (else the
 * host's routing), with a {@see DelayStamp} for retries. The upload request returns at once; engines run in the
 * worker.
 */
final readonly class MessengerExtractionQueue implements ExtractionQueueInterface
{
    /**
     * @param string|null $transport transport name (`messenger.transport`), or null for the host's routing
     */
    public function __construct(private MessageBusInterface $bus, private ?string $transport = null)
    {
    }

    /**
     * {@inheritDoc}
     */
    public function enqueue(DocumentId $id, int $delaySeconds = 0): void
    {
        /** @var list<StampInterface> $stamps */
        $stamps = [];
        if ($delaySeconds > 0) {
            $stamps[] = new DelayStamp($delaySeconds * 1000);
        }
        if ($this->transport !== null) {
            $stamps[] = new TransportNamesStamp([$this->transport]);
        }
        $this->bus->dispatch(new ProcessExtraction($id->value), $stamps);
    }
}
