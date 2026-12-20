<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Application;

use Closure;
use Nowo\DocumentExtractKitBundle\Domain\Audit\AuditEntry;
use Nowo\DocumentExtractKitBundle\Domain\Document\PartyKeys;
use Nowo\DocumentExtractKitBundle\Domain\Event\DocumentErased;
use Nowo\DocumentExtractKitBundle\Domain\Exception\ExtractionNotFoundException;
use Nowo\DocumentExtractKitBundle\Domain\Model\ActorId;
use Nowo\DocumentExtractKitBundle\Domain\Model\DocumentId;
use Nowo\DocumentExtractKitBundle\Domain\Model\Extraction;
use Nowo\DocumentExtractKitBundle\Domain\Model\SubjectRef;
use Nowo\DocumentExtractKitBundle\Domain\Model\TenantId;
use Nowo\DocumentExtractKitBundle\Domain\Port\ExtractionStoreInterface;
use Nowo\DocumentExtractKitBundle\Domain\Port\IdGeneratorInterface;
use Nowo\DocumentExtractKitBundle\Domain\Port\SourceFileStoreInterface;
use Nowo\DocumentExtractKitBundle\Domain\Port\WriteRunnerInterface;
use Psr\Clock\ClockInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Throwable;
use UnexpectedValueException;

use function array_filter;
use function array_map;
use function array_values;
use function count;

use const DATE_ATOM;

/**
 * GDPR hooks for the host's data-subject requests and deletions:
 *
 * - an actor (uploader or reviewer): export what the bundle holds about them; erase their id (replaced by `erased`;
 *   the business documents stay);
 * - a host record (subject): export its documents; erase the documents linked only to it and unlink it from the
 *   others;
 * - a person who is not a host record: find the documents whose parties carry their tax id, IBAN or e-mail;
 * - one document, or a whole tenant: delete records, rows, links and source files.
 *
 * Erasures run in bounded batches until nothing matches and return an {@see ErasureResult}; one with rows remaining
 * (concurrent changes kept winning) is not complete. They read and write metadata only
 * ({@see ExtractionStoreInterface::writeMetadata()}), so a row whose extracted data cannot be decrypted is still
 * erased; only the party candidates need the data, and an unreadable row loses all of them (logged: id and exception
 * class).
 *
 * Every deletion dispatches {@see DocumentErased} after its commit and is audited.
 */
final readonly class PersonalData
{
    /** What an erased actor id becomes. */
    public const ERASED = 'erased';

    /** Extractions handled per batch. */
    public const BATCH = 500;

    /** Batches in a row without progress before an erasure gives up and reports what remains. */
    public const RETRIES = 3;

    /**
     * Collaborators.
     */
    public function __construct(
        private ExtractionStoreInterface $store,
        private SourceFileStoreInterface $sources,
        private IdGeneratorInterface $ids,
        private WriteRunnerInterface $writer,
        private EventDispatcherInterface $events,
        private Auditor $audit,
        private ClockInterface $clock,
        private PartyKeys $partyKeys = new PartyKeys(),
        private LoggerInterface $logger = new NullLogger(),
    ) {
    }

    /**
     * The extractions the actor uploaded or reviewed in the tenant, or in every tenant when `$tenant` is null (ids,
     * tenant, type, status, role, dates).
     *
     * @return list<array<string, string|null>>
     */
    public function export(?TenantId $tenant, ActorId $actor): array
    {
        return array_map(static fn (Extraction $e): array => [
            'document_id'   => $e->id->value,
            'tenant'        => $e->tenant->value,
            'document_type' => $e->documentType,
            'status'        => $e->status->value,
            'uploaded'      => $e->uploadedBy->value === $actor->value ? $e->createdAt->format(DATE_ATOM) : null,
            'reviewed'      => $e->reviewedBy?->value === $actor->value ? ($e->reviewedAt ?? $e->updatedAt)->format(DATE_ATOM) : null,
        ], $this->store->byActor($tenant, $actor, self::BATCH * 20));
    }

    /**
     * Replaces the actor's id on every extraction of the tenant (every tenant when `$tenant` is null: an explicit
     * operator choice); each change is audited.
     */
    public function eraseActor(?TenantId $tenant, ActorId $actor, ActorId $by): ErasureResult
    {
        if ($actor->value === self::ERASED) {
            // The placeholder itself: nothing personal, and replacing it with itself would match forever.
            $this->logger->notice('Document extract: "' . self::ERASED . '" is the placeholder of erased actors; nothing to erase.');

            return new ErasureResult(0);
        }
        $erased = new ActorId(self::ERASED);

        return $this->drain(
            fn (): array => $this->store->byActor($tenant, $actor, self::BATCH),
            function (Extraction $extraction) use ($actor, $erased, $by): bool {
                $uploader = $extraction->uploadedBy->value === $actor->value;
                $next     = ExtractionChanges::apply($extraction, [
                    'uploadedBy' => $uploader ? $erased : $extraction->uploadedBy,
                    'reviewedBy' => $extraction->reviewedBy?->value === $actor->value ? $erased : $extraction->reviewedBy,
                    // The retry key is unique per uploader: two erased uploaders must not collide on it.
                    'idempotencyKey' => $uploader ? null : $extraction->idempotencyKey,
                ], $this->clock->now());
                if (!$this->writer->write(fn (): bool => $this->store->writeMetadata($next, $extraction->version))) {
                    return false;
                }
                $this->audit->record(AuditEntry::ERASE, AuditEntry::OUTCOME_ALLOWED, $extraction->tenant, $by, $extraction->id, 'erase_actor');

                return true;
            },
        );
    }

    /**
     * The documents linked to a host record, with their extracted data (the record's access request), plus every
     * sibling of a split file one of them belongs to (the same source file).
     *
     * @return list<array<string, mixed>>
     */
    public function exportSubject(TenantId $tenant, SubjectRef $subject): array
    {
        $found = [];
        foreach ($this->store->search($tenant, [], null, $subject, 0, self::BATCH * 20) as $extraction) {
            $found[$extraction->id->value] = $extraction;
        }
        foreach ($found as $extraction) {
            foreach ($extraction->splitGroup instanceof DocumentId ? $this->store->splitGroup($tenant, $extraction->splitGroup) : [] as $part) {
                if (!isset($found[$part->id->value]) && ($sibling = $this->store->findForTenant($tenant, $part->id)) instanceof Extraction) {
                    $found[$part->id->value] = $sibling;
                }
            }
        }

        return array_map(self::describe(...), array_values($found));
    }

    /**
     * Erases the documents linked only to `$subject`, unlinks it from the others, then removes it from the party
     * candidates of every document of the tenant (linked or not).
     */
    public function eraseSubject(TenantId $tenant, SubjectRef $subject, ActorId $actor): ErasureResult
    {
        $linked = $this->drain(
            fn (): array => $this->store->linkedTo($tenant, $subject, self::BATCH),
            function (Extraction $extraction) use ($tenant, $subject, $actor): bool {
                if (count($extraction->subjects) <= 1) {
                    return $this->erase($extraction, $actor, DocumentErased::REASON_SUBJECT);
                }
                $next = ExtractionChanges::apply($extraction, [
                    'subjects' => array_values(array_filter($extraction->subjects, static fn (SubjectRef $s): bool => !$s->equals($subject))),
                ], $this->clock->now());
                if (!$this->writer->write(fn (): bool => $this->store->writeMetadata($next, $extraction->version))) {
                    return false;
                }
                $this->audit->record(AuditEntry::UNLINK, AuditEntry::OUTCOME_ALLOWED, $tenant, $actor, $extraction->id, 'erase_subject', ['subject_type' => $subject->type, 'subject_id' => $subject->id]);

                return true;
            },
        );
        $done      = $linked->done;
        $remaining = $linked->remaining;
        $after     = null;
        do {
            $ids = $this->store->idsOfTenant($tenant, self::BATCH, $after);
            foreach ($ids as $id) {
                $after   = $id;
                $outcome = $this->forgetCandidate($id, $subject);
                $done += $outcome === true ? 1 : 0;
                $remaining += $outcome === false ? 1 : 0;
            }
        } while (count($ids) === self::BATCH);

        return new ErasureResult($done, $remaining);
    }

    /**
     * The documents whose parties carry that tax id, IBAN or e-mail (a person who is not a host record), found by
     * keyed hash (current and previous party-key secrets).
     *
     * @throws UnexpectedValueException when party keys are off (no secret configured)
     *
     * @return list<array<string, mixed>>
     */
    public function findByPartyKey(TenantId $tenant, string $taxIdIbanOrEmail): array
    {
        return array_map(self::describe(...), $this->store->byPartyKey($tenant, $this->partyKeys->lookup($tenant, $taxIdIbanOrEmail), self::BATCH * 20));
    }

    /**
     * Deletes one extraction and its source file.
     *
     * @throws ExtractionNotFoundException
     */
    public function eraseDocument(TenantId $tenant, DocumentId $id, ActorId $actor): void
    {
        $extraction = $this->store->metadataOf($id);
        if (!$extraction instanceof Extraction || !$extraction->tenant->equals($tenant)) {
            throw new ExtractionNotFoundException();
        }
        $this->erase($extraction, $actor, DocumentErased::REASON_DOCUMENT);
    }

    /**
     * Deletes every extraction of the tenant (organisation deletion).
     */
    public function eraseTenant(TenantId $tenant, ActorId $actor): ErasureResult
    {
        return $this->drain(
            function () use ($tenant): array {
                $out = [];
                foreach ($this->store->idsOfTenant($tenant, self::BATCH) as $id) {
                    $extraction = $this->store->metadataOf($id);
                    if ($extraction instanceof Extraction) {
                        $out[] = $extraction;
                    }
                }

                return $out;
            },
            fn (Extraction $extraction): bool => $this->erase($extraction, $actor, DocumentErased::REASON_TENANT),
        );
    }

    /**
     * Runs batches until nothing matches. A batch where every row lost a race to a concurrent change is retried up to
     * {@see self::RETRIES} times; after that the rows still matching are reported as remaining.
     *
     * @param Closure(): list<Extraction> $fetch
     * @param Closure(Extraction): bool $handle
     */
    private function drain(Closure $fetch, Closure $handle): ErasureResult
    {
        $done  = 0;
        $stuck = 0;
        while (true) {
            $batch = $fetch();
            if ($batch === []) {
                return new ErasureResult($done);
            }
            $progress = 0;
            foreach ($batch as $extraction) {
                $progress += $handle($extraction) ? 1 : 0;
            }
            $done += $progress;
            $stuck = $progress === 0 ? $stuck + 1 : 0;
            if ($stuck >= self::RETRIES) {
                return new ErasureResult($done, count($batch));
            }
        }
    }

    /**
     * Removes `$subject` from the party candidates of one document: true when changed, null when there was nothing
     * to change, false when concurrent changes kept winning. A document whose data cannot be read loses all its
     * candidates (they cannot be filtered without reading them).
     */
    private function forgetCandidate(DocumentId $id, SubjectRef $subject): ?bool
    {
        for ($attempt = 0; $attempt < self::RETRIES; ++$attempt) {
            try {
                $extraction = $this->store->find($id);
            } catch (UnexpectedValueException $e) {
                $this->logger->warning('Document extract: the party candidates of a row that cannot be read are dropped.', ['document_id' => $id->value, 'exception_class' => $e::class]);
                $meta = $this->store->metadataOf($id);
                if (!$meta instanceof Extraction) {
                    return null;
                }
                $next = ExtractionChanges::apply($meta, [], $this->clock->now());
                if ($this->writer->write(fn (): bool => $this->store->writeMetadata($next, $meta->version, ['partyMatches']))) {
                    return true;
                }

                continue;
            }
            if (!$extraction instanceof Extraction) {
                return null;
            }
            $kept = PartyMatcher::without($extraction->partyMatches, $subject);
            if ($kept === $extraction->partyMatches) {
                return null;
            }
            $next = ExtractionChanges::apply($extraction, ['partyMatches' => $kept], $this->clock->now());
            if ($this->writer->write(fn (): bool => $this->store->update($next, $extraction->version))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Deletes an extraction and its file; dispatches the event and audits. The siblings of a split file share that
     * file: they are erased with it, in the same write unit, each audited and announced.
     */
    private function erase(Extraction $extraction, ActorId $actor, string $reason): bool
    {
        $parts = [$extraction->id->value => $extraction];
        if ($extraction->splitGroup instanceof DocumentId) {
            if (!$this->store->metadataOf($extraction->id) instanceof Extraction) {
                // Already erased with its group earlier in the same batch.
                return true;
            }
            foreach ($this->store->splitGroup($extraction->tenant, $extraction->splitGroup) as $part) {
                $parts[$part->id->value] ??= $part;
            }
        }
        // @igor-ignore - WriteRunnerInterface::write() runs the closure once inside a transaction and never keeps it.
        $this->writer->write(function () use ($parts): void {
            foreach ($parts as $part) {
                $this->store->delete($part->id);
            }
        });
        try {
            $this->sources->delete($extraction->tenant, $extraction->source->reference);
        } catch (Throwable $e) {
            $this->logger->warning('Document extract: an erased document file could not be deleted.', ['document_id' => $extraction->id->value, 'exception_class' => $e::class]);
        }
        foreach ($parts as $part) {
            $this->audit->record(AuditEntry::ERASE, AuditEntry::OUTCOME_ALLOWED, $part->tenant, $actor, $part->id, $reason);
            $this->events->dispatch(new DocumentErased($this->ids->uuid(), $this->clock->now(), $part->id, $part->tenant, $part->documentType, $part->subjects, $reason));
        }

        return true;
    }

    /**
     * A document as given to a data subject.
     *
     * @return array<string, mixed>
     */
    private static function describe(Extraction $e): array
    {
        return [
            'document_id'   => $e->id->value,
            'document_type' => $e->documentType,
            'status'        => $e->status->value,
            'uploaded_at'   => $e->createdAt->format(DATE_ATOM),
            'subjects'      => SubjectRef::listToArray($e->subjects),
            'data'          => $e->payload,
        ];
    }
}
