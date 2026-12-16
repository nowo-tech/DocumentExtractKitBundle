<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Domain\Port;

use DateTimeImmutable;
use Nowo\DocumentExtractKitBundle\Domain\Document\PartyKeys;
use Nowo\DocumentExtractKitBundle\Domain\Model\ActorId;
use Nowo\DocumentExtractKitBundle\Domain\Model\DocumentId;
use Nowo\DocumentExtractKitBundle\Domain\Model\Extraction;
use Nowo\DocumentExtractKitBundle\Domain\Model\ExtractionStatus;
use Nowo\DocumentExtractKitBundle\Domain\Model\SubjectRef;
use Nowo\DocumentExtractKitBundle\Domain\Model\TenantId;

/**
 * Persistence of extractions with their subject links, party keys and line / movement rows. Every change is
 * conditional on the version read (optimistic concurrency): a write that lost the race changes nothing and returns
 * false.
 */
interface ExtractionStoreInterface
{
    /**
     * Inserts a new extraction; when it carries an idempotency key the tenant and uploader already used, nothing is
     * inserted and the earlier extraction is returned.
     */
    public function insert(Extraction $extraction): Extraction;

    /**
     * The most recent extraction of the same file (SHA-256) and document type in the tenant, or null.
     */
    public function latestOfFile(TenantId $tenant, string $sha256, string $documentType): ?Extraction;

    /**
     * The extraction the uploader created with that idempotency key (keys are cleared after a day), or null.
     */
    public function byIdempotencyKey(TenantId $tenant, ActorId $actor, string $key): ?Extraction;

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
     * @param SubjectRef|null $subject only those linked to that record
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
     * Extractions whose source file is due for purge (`sourcePurgeAfter` passed, not purged yet).
     *
     * @return list<Extraction>
     */
    public function dueForSourcePurge(DateTimeImmutable $now, int $limit): array;

    /**
     * Extractions whose extracted data is due for purge (`dataPurgeAfter` passed, not purged yet).
     *
     * @return list<Extraction>
     */
    public function dueForDataPurge(DateTimeImmutable $now, int $limit): array;

    /**
     * Extractions to hand to the queue again: `queued` or `deferred` (not for budget) and untouched since
     * `$waitingBefore`; `deferred` for budget whose `retryAfter` passed (or is unknown and untouched since
     * `$waitingBefore`); `processing` claimed before `$leaseBefore` (the worker died: its lease expired).
     *
     * @return list<Extraction>
     */
    public function stalled(DateTimeImmutable $now, DateTimeImmutable $waitingBefore, DateTimeImmutable $leaseBefore, int $limit): array;

    /**
     * Clears idempotency keys of extractions created before `$before`; returns how many.
     */
    public function clearIdempotencyKeys(DateTimeImmutable $before, int $limit): int;

    /**
     * Extractions uploaded or reviewed by the actor in the tenant, or in every tenant when `$tenant` is null (an
     * explicit operator choice), for personal-data export and erasure.
     *
     * @return list<Extraction>
     */
    public function byActor(?TenantId $tenant, ActorId $actor, int $limit): array;

    /**
     * Extractions whose parties carry one of those keyed search keys ({@see PartyKeys::lookup()}).
     *
     * @param list<string> $keys
     *
     * @return list<Extraction>
     */
    public function byPartyKey(TenantId $tenant, array $keys, int $limit): array;

    /**
     * Ids of extractions of the tenant, oldest first (tenant erasure, batched).
     *
     * @return list<DocumentId>
     */
    public function idsOfTenant(TenantId $tenant, int $limit): array;

    /**
     * Deletes the extraction with its links and rows.
     */
    public function delete(DocumentId $id): void;
}
