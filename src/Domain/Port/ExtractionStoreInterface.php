<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Domain\Port;

use DateTimeImmutable;
use Nowo\DocumentExtractKitBundle\Domain\Document\PartyKeys;
use Nowo\DocumentExtractKitBundle\Domain\Model\ActorId;
use Nowo\DocumentExtractKitBundle\Domain\Model\DocumentId;
use Nowo\DocumentExtractKitBundle\Domain\Model\Extraction;
use Nowo\DocumentExtractKitBundle\Domain\Model\ExtractionStatus;
use Nowo\DocumentExtractKitBundle\Domain\Model\ListCursor;
use Nowo\DocumentExtractKitBundle\Domain\Model\SubjectRef;
use Nowo\DocumentExtractKitBundle\Domain\Model\TenantId;

/**
 * Persistence of extractions with their subject links, party keys and line / movement rows. Every change is
 * conditional on the version read (optimistic concurrency): a write that lost the race changes nothing and returns
 * false.
 *
 * Metadata reads (maintenance and erasure: {@see self::dueForSourcePurge()}, {@see self::dueForDataPurge()},
 * {@see self::stalled()}, {@see self::byActor()}, {@see self::linkedTo()}, {@see self::metadataOf()},
 * {@see self::splitGroup()}) never read
 * the extracted data: payload, issues, field confidences and party candidates come back empty and are never
 * decrypted, so a row whose data cannot be decrypted is still listed, purged, re-queued and erased instead of
 * stopping the run for every tenant. Such an extraction is only ever written back with {@see self::writeMetadata()},
 * never with {@see self::update()} (that would store the empty data).
 */
interface ExtractionStoreInterface
{
    /** The extracted-data fields {@see self::writeMetadata()} can clear (Extraction property names). */
    public const DATA_FIELDS = ['payload', 'issues', 'fieldConfidence', 'partyMatches'];

    /**
     * Inserts a new extraction; when it carries an idempotency key the tenant and uploader already used, nothing is
     * inserted and the earlier extraction is returned.
     */
    public function insert(Extraction $extraction): Extraction;

    /**
     * The most recent extraction of the same file (SHA-256) and document type in the tenant, or null. Siblings of a
     * split file (part 2 and later) are never returned: the first part stands for the file.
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
     * Like {@see self::update()} but leaves the extracted data as stored (not read, not decrypted, not rewritten)
     * except the fields named in `$clear`, which are emptied; clearing `payload` also drops the party keys and the
     * line / movement rows derived from it. The subject links are rewritten from `$next`.
     *
     * @param list<'fieldConfidence'|'issues'|'partyMatches'|'payload'> $clear see {@see self::DATA_FIELDS}
     */
    public function writeMetadata(Extraction $next, int $expectedVersion, array $clear = []): bool;

    /**
     * The extraction with that id, any tenant, metadata only (see the class description), or null.
     */
    public function metadataOf(DocumentId $id): ?Extraction;

    /**
     * Extractions of the tenant linked to the record, oldest first, metadata only (record erasure, batched).
     *
     * @return list<Extraction>
     */
    public function linkedTo(TenantId $tenant, SubjectRef $subject, int $limit): array;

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
     * Up to `$limit` extractions of the tenant, newest first (creation time, then id, descending), strictly after the
     * keyset position `$after` (null: from the newest). `$from` / `$to` bound the creation time (both inclusive).
     * Added in 0.2.0 for the REST API list.
     *
     * @param list<ExtractionStatus> $statuses empty = all
     *
     * @return list<Extraction>
     */
    public function searchAfter(TenantId $tenant, array $statuses, ?string $documentType, ?DateTimeImmutable $from, ?DateTimeImmutable $to, int $limit, ?ListCursor $after = null): array;

    /**
     * The number of matches of {@see self::search()}.
     *
     * @param list<ExtractionStatus> $statuses
     */
    public function count(TenantId $tenant, array $statuses, ?string $documentType, ?SubjectRef $subject): int;

    /**
     * Extractions whose source file is due for purge (`sourcePurgeAfter` passed, not purged yet); metadata only.
     *
     * @return list<Extraction>
     */
    public function dueForSourcePurge(DateTimeImmutable $now, int $limit): array;

    /**
     * Extractions whose extracted data is due for purge (`dataPurgeAfter` passed, not purged yet); metadata only.
     *
     * @return list<Extraction>
     */
    public function dueForDataPurge(DateTimeImmutable $now, int $limit): array;

    /**
     * Extractions to hand to the queue again: `queued` or `deferred` (not for budget) and untouched since
     * `$waitingBefore`; `deferred` for budget whose `retryAfter` passed (or is unknown and untouched since
     * `$waitingBefore`); `processing` claimed before `$leaseBefore` (the worker died: its lease expired). Metadata
     * only.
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
     * explicit operator choice), for personal-data export and erasure; metadata only.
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
     * Ids of extractions of the tenant in id order, after `$after` when given (tenant erasure and scans, batched).
     *
     * @return list<DocumentId>
     */
    public function idsOfTenant(TenantId $tenant, int $limit, ?DocumentId $after = null): array;

    /**
     * Every extraction of a split file in the tenant (`splitGroup` = `$group`, the first part included), in part
     * order, metadata only; empty for another tenant's group. Added in 0.2.0.
     *
     * @return list<Extraction>
     */
    public function splitGroup(TenantId $tenant, DocumentId $group): array;

    /**
     * Deletes the extraction with its links and rows.
     */
    public function delete(DocumentId $id): void;
}
