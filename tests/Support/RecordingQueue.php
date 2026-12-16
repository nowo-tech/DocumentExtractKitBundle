<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Tests\Support;

use Nowo\DocumentExtractKitBundle\Domain\Model\DocumentId;
use Nowo\DocumentExtractKitBundle\Domain\Port\ExtractionQueueInterface;

/**
 * {@see ExtractionQueueInterface} that records what was queued: list of [document id, delay seconds].
 */
final class RecordingQueue implements ExtractionQueueInterface
{
    /** @var list<array{string, int}> */
    public array $queued = [];

    public function enqueue(DocumentId $id, int $delaySeconds = 0): void
    {
        $this->queued[] = [$id->value, $delaySeconds];
    }
}
