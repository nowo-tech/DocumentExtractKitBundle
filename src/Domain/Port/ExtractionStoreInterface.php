<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Domain\Port;

use DateTimeImmutable;
use Nowo\DocumentExtractKitBundle\Domain\Model\ActorId;
use Nowo\DocumentExtractKitBundle\Domain\Model\DocumentId;
use Nowo\DocumentExtractKitBundle\Domain\Model\Extraction;
use Nowo\DocumentExtractKitBundle\Domain\Model\ExtractionStatus;
use Nowo\DocumentExtractKitBundle\Domain\Model\SubjectRef;
use Nowo\DocumentExtractKitBundle\Domain\Model\TenantId;

/**
 * Persistence of extractions (with their line and movement rows). Every change is conditional on the version read
 * (optimistic concurrency): a write that lost the race changes nothing and returns false.
 */
interface ExtractionStoreInterface
{
    /**
     * Inserts a new extraction unless the tenant already has one for the same file (SHA-256) and document type;
     * returns the stored one (the new one, or the existing one when it was a duplicate).
     */
    public function insertOnce(Extraction $extraction): Extraction;

    /**
     * The extraction with that id, any tenant (pipeline, worker).
     */
    public function find(DocumentId $id): ?Extraction;

    /**
     * The extraction with that id in that tenant (UI, API); another tenant's id answers null.
     */
    public function findForTenant(TenantId $tenant, DocumentId $id): ?Extraction;

    /**
     * Replaces the stored extraction when its version is still `$expectedVersion`; the new version must be
     * `$expectedVersion + 1`.
     */
    public function update(Extraction $next, int $expectedVersion): bool;

    /**
     * A page of the tenant's extractions, newest first.
     *
     * @param list<ExtractionStatus> $statuses empty = all
     *
     * @return list<Extraction>
     */
    public function search(TenantId $tenant, array $statuses, ?string $documentType, ?SubjectRef $subject, int $offset, int $limit): array;

    /**
     * The number of matches of {@see self::search()}.
     *
     * @param list<ExtractionStatus> $statuses
     */
    public function count(TenantId $tenant, array $statuses, ?string $documentType, ?SubjectRef $subject): int;

    /**
     * Extractions whose source file is due for purge: decided (approved or rejected) before `$decidedBefore`, or
     * failed and last updated before it, source not purged yet.
     *
     * @return list<Extraction>
     */
    public function dueForSourcePurge(DateTimeImmutable $decidedBefore, int $limit): array;

    /**
     * Extractions left `queued`, `deferred` or stuck `processing` since before `$before`.
     *
     * @return list<Extraction>
     */
    public function stalled(DateTimeImmutable $before, int $limit): array;

    /**
     * Extractions uploaded or reviewed by the actor (personal-data export and erasure).
     *
     * @return list<Extraction>
     */
    public function byActor(ActorId $actor, int $limit): array;

    /**
     * Deletes the extraction (and its rows).
     */
    public function delete(DocumentId $id): void;
}
