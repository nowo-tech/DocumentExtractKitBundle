<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Application;

use Nowo\DocumentExtractKitBundle\Domain\Exception\ExtractionNotFoundException;
use Nowo\DocumentExtractKitBundle\Domain\Model\ActorId;
use Nowo\DocumentExtractKitBundle\Domain\Model\DocumentId;
use Nowo\DocumentExtractKitBundle\Domain\Model\Extraction;
use Nowo\DocumentExtractKitBundle\Domain\Model\TenantId;
use Nowo\DocumentExtractKitBundle\Domain\Port\ExtractionStoreInterface;
use Nowo\DocumentExtractKitBundle\Domain\Port\SourceFileStoreInterface;
use Nowo\DocumentExtractKitBundle\Domain\Port\WriteRunnerInterface;
use Psr\Clock\ClockInterface;

use function array_map;

/**
 * GDPR hooks for the host's data-subject requests: what the bundle holds about an actor (uploads and reviews), erasing
 * an actor (their id is replaced by `erased` on every extraction; the business documents stay), and erasing one
 * document entirely (record, rows and source file).
 */
final readonly class PersonalData
{
    /** What an erased actor id becomes. */
    public const ERASED = 'erased';

    /** Extractions handled per call. */
    public const BATCH = 500;

    /**
     * Collaborators.
     */
    public function __construct(
        private ExtractionStoreInterface $store,
        private SourceFileStoreInterface $sources,
        private WriteRunnerInterface $writer,
        private ClockInterface $clock,
    ) {
    }

    /**
     * The extractions the actor uploaded or reviewed (ids, tenant, type, status, role, dates).
     *
     * @return list<array<string, string|null>>
     */
    public function export(ActorId $actor): array
    {
        return array_map(static fn (Extraction $e): array => [
            'document_id'   => $e->id->value,
            'tenant'        => $e->tenant->value,
            'document_type' => $e->documentType,
            'status'        => $e->status->value,
            'uploaded'      => $e->uploadedBy->value === $actor->value ? $e->createdAt->format(DATE_ATOM) : null,
            'reviewed'      => $e->reviewedBy?->value === $actor->value ? ($e->reviewedAt ?? $e->updatedAt)->format(DATE_ATOM) : null,
        ], $this->store->byActor($actor, self::BATCH * 20));
    }

    /**
     * Replaces the actor's id on every extraction; returns how many were changed. Call again while it returns
     * {@see self::BATCH} (a concurrent change is retried on the next call).
     */
    public function eraseActor(ActorId $actor): int
    {
        $erased  = new ActorId(self::ERASED);
        $changed = 0;
        foreach ($this->store->byActor($actor, self::BATCH) as $extraction) {
            $next = ExtractionChanges::apply($extraction, [
                'uploadedBy' => $extraction->uploadedBy->value === $actor->value ? $erased : $extraction->uploadedBy,
                'reviewedBy' => $extraction->reviewedBy?->value === $actor->value ? $erased : $extraction->reviewedBy,
            ], $this->clock->now());
            if ($this->writer->write(fn (): bool => $this->store->update($next, $extraction->version))) {
                ++$changed;
            }
        }

        return $changed;
    }

    /**
     * Deletes one extraction and its source file.
     *
     * @throws ExtractionNotFoundException
     */
    public function eraseDocument(TenantId $tenant, DocumentId $id): void
    {
        $extraction = $this->store->findForTenant($tenant, $id) ?? throw new ExtractionNotFoundException();
        $this->writer->write(function () use ($id): void {
            $this->store->delete($id);
        });
        $this->sources->delete($extraction->source->reference);
    }
}
