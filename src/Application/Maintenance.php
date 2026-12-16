<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Application;

use DateInterval;
use Nowo\DocumentExtractKitBundle\Domain\Model\ExtractionStatus;
use Nowo\DocumentExtractKitBundle\Domain\Port\ExtractionQueueInterface;
use Nowo\DocumentExtractKitBundle\Domain\Port\ExtractionStoreInterface;
use Nowo\DocumentExtractKitBundle\Domain\Port\SourceFileStoreInterface;
use Nowo\DocumentExtractKitBundle\Domain\Port\WriteRunnerInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Throwable;

/**
 * Scheduled upkeep: purge source files past retention (`retention_days` after the decision; failed documents too),
 * and re-queue documents left waiting (`queued`, `deferred` — a budget deferral waits for the next day) or stuck in
 * `processing` (a worker died mid-run).
 */
final readonly class Maintenance
{
    /**
     * Collaborators.
     */
    public function __construct(
        private ExtractionStoreInterface $store,
        private SourceFileStoreInterface $sources,
        private Settings $settings,
        private WriteRunnerInterface $writer,
        private ExtractionQueueInterface $queue,
        private ClockInterface $clock,
        private LoggerInterface $logger = new NullLogger(),
    ) {
    }

    /**
     * Purges up to `$limit` source files due; returns how many were purged.
     */
    public function purgeSources(int $limit = 500): int
    {
        $now    = $this->clock->now();
        $before = $now->sub(new DateInterval('P' . $this->settings->retentionDays() . 'D'));
        $purged = 0;
        foreach ($this->store->dueForSourcePurge($before, $limit) as $extraction) {
            try {
                $this->sources->delete($extraction->source->reference);
            } catch (Throwable $e) {
                $this->logger->warning('Document extract: a source file could not be purged.', ['document_id' => $extraction->id->value, 'exception_class' => $e::class]);
                continue;
            }
            $next = ExtractionChanges::apply($extraction, ['sourcePurgedAt' => $now], $now);
            if ($this->writer->write(fn (): bool => $this->store->update($next, $extraction->version))) {
                ++$purged;
            }
        }

        return $purged;
    }

    /**
     * Re-queues documents waiting or stuck for longer than `$minutes`; returns how many.
     */
    public function requeueStalled(int $minutes = 30, int $limit = 500): int
    {
        $now     = $this->clock->now();
        $before  = $now->sub(new DateInterval('PT' . \max(1, $minutes) . 'M'));
        $count   = 0;
        foreach ($this->store->stalled($before, $limit) as $extraction) {
            $next = ExtractionChanges::apply($extraction, ['status' => ExtractionStatus::Queued], $now);
            if ($this->writer->write(fn (): bool => $this->store->update($next, $extraction->version))) {
                $this->queue->enqueue($extraction->id);
                ++$count;
            }
        }

        return $count;
    }
}
