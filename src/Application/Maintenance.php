<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Application;

use DateInterval;
use DateTimeImmutable;
use Nowo\DocumentExtractKitBundle\Domain\Model\DocumentId;
use Nowo\DocumentExtractKitBundle\Domain\Model\Extraction;
use Nowo\DocumentExtractKitBundle\Domain\Model\ExtractionStatus;
use Nowo\DocumentExtractKitBundle\Domain\Port\ExtractionQueueInterface;
use Nowo\DocumentExtractKitBundle\Domain\Port\ExtractionStoreInterface;
use Nowo\DocumentExtractKitBundle\Domain\Port\SourceFileStoreInterface;
use Nowo\DocumentExtractKitBundle\Domain\Port\WriteRunnerInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Throwable;

use function array_filter;
use function max;

/**
 * Scheduled upkeep:
 *
 * - purge source files past their retention (set when the document was decided or failed);
 * - purge extracted data past its retention (payload, issues, confidences, candidates, rows), leaving the row as a
 *   tombstone (ids, type, status, dates) for the audit trail;
 * - re-queue documents left waiting: `queued` / `deferred` untouched for a while, budget deferrals whose
 *   `retryAfter` passed, and `processing` documents whose lease expired (the worker died) — never one still within
 *   its lease, so a slow paid call is not started twice;
 * - forget idempotency keys older than a day.
 *
 * Every step reads metadata only and writes metadata only ({@see ExtractionStoreInterface::writeMetadata()}): a row
 * whose extracted data cannot be decrypted is purged, re-queued and erased like any other, and never stops a run.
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
     * Purges up to `$limit` source files due; returns how many were purged. The siblings of a split file share one
     * source file: it is deleted only when no other sibling still needs it (a sibling needs it while its own purge date
     * lies ahead, e.g. one still waiting for review). Until then a sibling that is due drops its own purge date (null:
     * released), and the last one to come due purges the file and marks every sibling purged.
     */
    public function purgeSources(int $limit = 500): int
    {
        $now    = $this->clock->now();
        $purged = 0;
        $done   = [];
        foreach ($this->store->dueForSourcePurge($now, max(1, $limit)) as $extraction) {
            if (isset($done[$extraction->id->value])) {
                continue;
            }
            $others = [];
            if ($extraction->splitGroup instanceof DocumentId) {
                foreach ($this->store->splitGroup($extraction->tenant, $extraction->splitGroup) as $sibling) {
                    if ($sibling->id->value !== $extraction->id->value && !$sibling->isSourcePurged()) {
                        $others[] = $sibling;
                    }
                }
                if (array_filter($others, static fn (Extraction $s): bool => $s->sourcePurgeAfter instanceof DateTimeImmutable && $s->sourcePurgeAfter >= $now) !== []) {
                    $next = ExtractionChanges::apply($extraction, ['sourcePurgeAfter' => null], $now);
                    $this->writer->write(fn (): bool => $this->store->writeMetadata($next, $extraction->version));

                    continue;
                }
            }
            try {
                $this->sources->delete($extraction->tenant, $extraction->source->reference);
            } catch (Throwable $e) {
                $this->logger->warning('Document extract: a source file could not be purged.', ['document_id' => $extraction->id->value, 'exception_class' => $e::class]);
                continue;
            }
            foreach ([$extraction, ...$others] as $part) {
                $done[$part->id->value] = true;
                $next                   = ExtractionChanges::apply($part, ['sourcePurgedAt' => $now], $now);
                if ($this->writer->write(fn (): bool => $this->store->writeMetadata($next, $part->version))) {
                    ++$purged;
                }
            }
        }

        return $purged;
    }

    /**
     * Purges the extracted data of up to `$limit` documents due; returns how many.
     */
    public function purgeData(int $limit = 500): int
    {
        $now    = $this->clock->now();
        $purged = 0;
        foreach ($this->store->dueForDataPurge($now, max(1, $limit)) as $extraction) {
            $changes = ['dataPurgedAt' => $now];
            if ($extraction->status === ExtractionStatus::PendingReview) {
                // Never reviewed within the pending retention: it can no longer be decided.
                $changes += ['status' => ExtractionStatus::Failed, 'failure' => 'review_expired'];
            }
            $next = ExtractionChanges::apply($extraction, $changes, $now);
            if ($this->writer->write(fn (): bool => $this->store->writeMetadata($next, $extraction->version, ExtractionStoreInterface::DATA_FIELDS))) {
                ++$purged;
            }
        }

        return $purged;
    }

    /**
     * Re-queues waiting documents untouched for `$minutes`, due budget deferrals and expired leases; returns how many.
     */
    public function requeueStalled(int $minutes = 30, int $limit = 500): int
    {
        $now     = $this->clock->now();
        $waiting = $now->sub(new DateInterval('PT' . max(1, $minutes) . 'M'));
        $lease   = $now->sub(new DateInterval('PT' . max(1, $this->settings->processingLease) . 'S'));
        $count   = 0;
        foreach ($this->store->stalled($now, $waiting, $lease, max(1, $limit)) as $extraction) {
            $next = ExtractionChanges::apply($extraction, ['status' => ExtractionStatus::Queued, 'claimedAt' => null, 'retryAfter' => null], $now);
            if ($this->writer->write(fn (): bool => $this->store->writeMetadata($next, $extraction->version))) {
                $this->queue->enqueue($extraction->id);
                ++$count;
            }
        }

        return $count;
    }

    /**
     * Forgets idempotency keys older than a day; returns how many.
     */
    public function forgetIdempotencyKeys(int $limit = 5000): int
    {
        $before = $this->clock->now()->sub(new DateInterval('PT' . Settings::IDEMPOTENCY_HOURS . 'H'));

        // @igor-ignore - clearIdempotencyKeys() is a database write through the stateless store; nothing is kept in memory.
        return $this->writer->write(fn (): int => $this->store->clearIdempotencyKeys($before, max(1, $limit)));
    }
}
