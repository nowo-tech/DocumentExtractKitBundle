<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Tests\Support;

use Closure;
use DateTimeImmutable;
use LogicException;
use Nowo\DocumentExtractKitBundle\Application\ExtractionChanges;
use Nowo\DocumentExtractKitBundle\Domain\Model\ActorId;
use Nowo\DocumentExtractKitBundle\Domain\Model\DocumentId;
use Nowo\DocumentExtractKitBundle\Domain\Model\Extraction;
use Nowo\DocumentExtractKitBundle\Domain\Model\ExtractionStatus;
use Nowo\DocumentExtractKitBundle\Domain\Model\ListCursor;
use Nowo\DocumentExtractKitBundle\Domain\Model\PartyMatch;
use Nowo\DocumentExtractKitBundle\Domain\Model\SubjectRef;
use Nowo\DocumentExtractKitBundle\Domain\Model\TenantId;
use Nowo\DocumentExtractKitBundle\Domain\Port\ExtractionStoreInterface;
use Nowo\DocumentExtractKitBundle\Domain\Validation\Issue;
use Nowo\DocumentExtractKitBundle\Infrastructure\Dbal\UnreadablePayloadException;
use Throwable;

use function array_filter;
use function array_intersect;
use function array_map;
use function array_reverse;
use function array_shift;
use function array_slice;
use function array_values;
use function count;
use function in_array;
use function usort;

/**
 * In-memory {@see ExtractionStoreInterface} with optimistic versioning and the query semantics documented on the port.
 * Test hooks: `$beforeUpdate` runs before every conditional update (to simulate a concurrent writer) and
 * `$updateOutcomes` forces the next results of `update()` (false = the write lost the race, nothing stored).
 */
final class InMemoryExtractionStore implements ExtractionStoreInterface
{
    /** @var array<string, Extraction> insertion order */
    private array $rows = [];

    /** @var array<string, list<string>> document id => party search keys */
    private array $partyKeys = [];

    /** @var list<bool> */
    public array $updateOutcomes = [];

    /** @var (Closure(Extraction, int): void)|null */
    public ?Closure $beforeUpdate = null;

    /** @var list<array{Extraction, int, bool}> every update call with its result */
    public array $updates = [];

    /** @var list<string> ids of every delete call */
    public array $deleted = [];

    public ?Throwable $insertFailure = null;

    /** @var list<array{DateTimeImmutable, DateTimeImmutable, DateTimeImmutable, int}> arguments of every stalled() call */
    public array $stalledQueries = [];

    /**
     * @var array<string, true> ids whose extracted data "cannot be decrypted": full reads throw (like the DBAL row
     *                          mapper), metadata reads and writes work; find() throws for a listed id even once the
     *                          row is gone (a row deleted between a failed read and the next step)
     */
    public array $unreadable = [];

    /** @var list<array{string, int, list<string>, bool}> every writeMetadata() call: id, expected version, cleared fields, result */
    public array $metadataWrites = [];

    /**
     * Stores a row as is (no version check), replacing any row with the same id.
     */
    public function put(Extraction $extraction): Extraction
    {
        $this->rows[$extraction->id->value] = $extraction;

        return $extraction;
    }

    /**
     * The stored row, or null.
     */
    public function get(DocumentId|string $id): ?Extraction
    {
        return $this->rows[$id instanceof DocumentId ? $id->value : $id] ?? null;
    }

    /**
     * Every stored row, in insertion order.
     *
     * @return list<Extraction>
     */
    public function all(): array
    {
        return array_values($this->rows);
    }

    /**
     * Sets the party search keys of a document (the DBAL store derives them from the payload).
     *
     * @param list<string> $keys
     */
    public function setPartyKeys(DocumentId $id, array $keys): void
    {
        $this->partyKeys[$id->value] = $keys;
    }

    public function insert(Extraction $extraction): Extraction
    {
        if ($this->insertFailure instanceof Throwable) {
            throw $this->insertFailure;
        }
        if ($extraction->idempotencyKey !== null) {
            $earlier = $this->byIdempotencyKey($extraction->tenant, $extraction->uploadedBy, $extraction->idempotencyKey);
            if ($earlier instanceof Extraction) {
                return $earlier;
            }
        }
        if (isset($this->rows[$extraction->id->value])) {
            throw new LogicException('Duplicate extraction id.');
        }
        $this->rows[$extraction->id->value] = $extraction;

        return $extraction;
    }

    public function latestOfFile(TenantId $tenant, string $sha256, string $documentType): ?Extraction
    {
        $latest = null;
        foreach ($this->rows as $row) {
            if ($row->tenant->equals($tenant) && $row->source->sha256 === $sha256 && $row->documentType === $documentType && ($row->splitPart ?? 1) === 1
                && (!$latest instanceof Extraction || $row->createdAt >= $latest->createdAt)) {
                $latest = $row;
            }
        }

        return $latest;
    }

    public function byIdempotencyKey(TenantId $tenant, ActorId $actor, string $key): ?Extraction
    {
        foreach ($this->rows as $row) {
            if ($row->tenant->equals($tenant) && $row->uploadedBy->value === $actor->value && $row->idempotencyKey === $key) {
                return $row;
            }
        }

        return null;
    }

    public function find(DocumentId $id): ?Extraction
    {
        if (isset($this->unreadable[$id->value])) {
            throw new UnreadablePayloadException('The extracted data of an extraction cannot be read.');
        }

        return $this->rows[$id->value] ?? null;
    }

    public function findForTenant(TenantId $tenant, DocumentId $id): ?Extraction
    {
        $row = $this->rows[$id->value] ?? null;

        return $row instanceof Extraction && $row->tenant->equals($tenant) ? $this->read($row) : null;
    }

    public function writeMetadata(Extraction $next, int $expectedVersion, array $clear = []): bool
    {
        if ($this->beforeUpdate instanceof Closure) {
            ($this->beforeUpdate)($next, $expectedVersion);
        }
        $current = $this->rows[$next->id->value] ?? null;
        $ok      = $current instanceof Extraction && $current->version === $expectedVersion && $next->version === $expectedVersion + 1;
        if ($this->updateOutcomes !== []) {
            $forced = array_shift($this->updateOutcomes);
            $ok     = $ok && $forced;
        }
        $stored = $next;
        if ($ok && $current instanceof Extraction) {
            $cleared = static fn (string $field): bool => in_array($field, $clear, true);
            $stored  = self::withData(
                $next,
                $cleared('payload') ? [] : $current->payload,
                $cleared('issues') ? [] : $current->issues,
                $cleared('fieldConfidence') ? [] : $current->fieldConfidence,
                $cleared('partyMatches') ? [] : $current->partyMatches,
            );
            $this->rows[$next->id->value] = $stored;
            if ($cleared('payload')) {
                unset($this->partyKeys[$next->id->value]);
            }
            if (count($clear) === count(ExtractionStoreInterface::DATA_FIELDS)) {
                unset($this->unreadable[$next->id->value]);
            }
        }
        $this->updates[]        = [$stored, $expectedVersion, $ok];
        $this->metadataWrites[] = [$next->id->value, $expectedVersion, $clear, $ok];

        return $ok;
    }

    public function metadataOf(DocumentId $id): ?Extraction
    {
        $row = $this->rows[$id->value] ?? null;

        return $row instanceof Extraction ? self::metadata($row) : null;
    }

    public function linkedTo(TenantId $tenant, SubjectRef $subject, int $limit): array
    {
        $out = [];
        foreach ($this->rows as $row) {
            if ($row->tenant->equals($tenant) && $row->hasSubject($subject)) {
                $out[] = self::metadata($row);
            }
        }

        return array_slice($out, 0, $limit);
    }

    public function update(Extraction $next, int $expectedVersion): bool
    {
        if ($this->beforeUpdate instanceof Closure) {
            ($this->beforeUpdate)($next, $expectedVersion);
        }
        $current = $this->rows[$next->id->value] ?? null;
        $ok      = $current instanceof Extraction && $current->version === $expectedVersion && $next->version === $expectedVersion + 1;
        if ($this->updateOutcomes !== []) {
            $forced = array_shift($this->updateOutcomes);
            $ok     = $ok && $forced;
        }
        if ($ok) {
            $this->rows[$next->id->value] = $next;
        }
        $this->updates[] = [$next, $expectedVersion, $ok];

        return $ok;
    }

    public function search(TenantId $tenant, array $statuses, ?string $documentType, ?SubjectRef $subject, int $offset, int $limit): array
    {
        return array_map(fn (Extraction $e): Extraction => $this->read($e) ?? $e, array_slice($this->matching($tenant, $statuses, $documentType, $subject), $offset, $limit));
    }

    public function searchAfter(TenantId $tenant, array $statuses, ?string $documentType, ?DateTimeImmutable $from, ?DateTimeImmutable $to, int $limit, ?ListCursor $after = null): array
    {
        $rows = $this->matching($tenant, $statuses, $documentType, null);
        usort($rows, static fn (Extraction $a, Extraction $b): int => [$b->createdAt, $b->id->value] <=> [$a->createdAt, $a->id->value]);
        $rows = array_filter($rows, static fn (Extraction $e): bool => (!$from instanceof DateTimeImmutable || $e->createdAt >= $from)
            && (!$to instanceof DateTimeImmutable || $e->createdAt <= $to)
            && (!$after instanceof ListCursor || $e->createdAt < $after->createdAt || ($e->createdAt == $after->createdAt && $e->id->value < $after->id->value)));

        return array_map(fn (Extraction $e): Extraction => $this->read($e) ?? $e, array_slice(array_values($rows), 0, $limit));
    }

    public function count(TenantId $tenant, array $statuses, ?string $documentType, ?SubjectRef $subject): int
    {
        return count($this->matching($tenant, $statuses, $documentType, $subject));
    }

    public function dueForSourcePurge(DateTimeImmutable $now, int $limit): array
    {
        return array_map(self::metadata(...), array_slice(array_values(array_filter(
            $this->rows,
            static fn (Extraction $e): bool => $e->sourcePurgeAfter instanceof DateTimeImmutable && $e->sourcePurgeAfter <= $now && !$e->isSourcePurged(),
        )), 0, $limit));
    }

    public function dueForDataPurge(DateTimeImmutable $now, int $limit): array
    {
        return array_map(self::metadata(...), array_slice(array_values(array_filter(
            $this->rows,
            static fn (Extraction $e): bool => $e->dataPurgeAfter instanceof DateTimeImmutable && $e->dataPurgeAfter <= $now && !$e->isDataPurged(),
        )), 0, $limit));
    }

    public function stalled(DateTimeImmutable $now, DateTimeImmutable $waitingBefore, DateTimeImmutable $leaseBefore, int $limit): array
    {
        $this->stalledQueries[] = [$now, $waitingBefore, $leaseBefore, $limit];

        return array_map(self::metadata(...), array_slice(array_values(array_filter($this->rows, static function (Extraction $e) use ($now, $waitingBefore, $leaseBefore): bool {
            return match ($e->status) {
                ExtractionStatus::Queued   => $e->updatedAt < $waitingBefore,
                ExtractionStatus::Deferred => $e->failure === 'budget'
                    ? ($e->retryAfter instanceof DateTimeImmutable ? $e->retryAfter <= $now : $e->updatedAt < $waitingBefore)
                    : $e->updatedAt < $waitingBefore,
                ExtractionStatus::Processing => $e->claimedAt instanceof DateTimeImmutable && $e->claimedAt < $leaseBefore,
                default                      => false,
            };
        })), 0, $limit));
    }

    public function clearIdempotencyKeys(DateTimeImmutable $before, int $limit): int
    {
        $cleared = 0;
        foreach ($this->rows as $id => $row) {
            if ($cleared >= $limit) {
                break;
            }
            if ($row->idempotencyKey !== null && $row->createdAt < $before) {
                $this->rows[$id] = ExtractionChanges::apply($row, ['idempotencyKey' => null, 'requestFingerprint' => null], $row->updatedAt);
                ++$cleared;
            }
        }

        return $cleared;
    }

    public function byActor(?TenantId $tenant, ActorId $actor, int $limit): array
    {
        return array_map(self::metadata(...), array_slice(array_values(array_filter(
            $this->rows,
            static fn (Extraction $e): bool => (!$tenant instanceof TenantId || $e->tenant->value === $tenant->value) && ($e->uploadedBy->value === $actor->value || $e->reviewedBy?->value === $actor->value),
        )), 0, $limit));
    }

    public function byPartyKey(TenantId $tenant, array $keys, int $limit): array
    {
        $out = [];
        foreach ($this->rows as $id => $row) {
            if ($row->tenant->equals($tenant) && array_intersect($keys, $this->partyKeys[$id] ?? []) !== []) {
                $out[] = $this->read($row) ?? $row;
            }
        }

        return array_slice($out, 0, $limit);
    }

    public function idsOfTenant(TenantId $tenant, int $limit, ?DocumentId $after = null): array
    {
        $ids = [];
        foreach ($this->rows as $row) {
            if ($row->tenant->equals($tenant) && (!$after instanceof DocumentId || $row->id->value > $after->value)) {
                $ids[] = $row->id;
            }
        }
        usort($ids, static fn (DocumentId $a, DocumentId $b): int => $a->value <=> $b->value);

        return array_slice($ids, 0, $limit);
    }

    public function splitGroup(TenantId $tenant, DocumentId $group): array
    {
        $out = [];
        foreach ($this->rows as $row) {
            if ($row->tenant->equals($tenant) && $row->splitGroup?->value === $group->value) {
                $out[] = self::metadata($row);
            }
        }
        usort($out, static fn (Extraction $a, Extraction $b): int => $a->splitPart <=> $b->splitPart);

        return $out;
    }

    public function delete(DocumentId $id): void
    {
        $this->deleted[] = $id->value;
        unset($this->rows[$id->value], $this->partyKeys[$id->value], $this->unreadable[$id->value]);
    }

    /**
     * A full read: fails like the DBAL row mapper when the row's data "cannot be decrypted".
     */
    private function read(?Extraction $row): ?Extraction
    {
        if ($row instanceof Extraction && isset($this->unreadable[$row->id->value])) {
            throw new UnreadablePayloadException('The extracted data of an extraction cannot be read.');
        }

        return $row;
    }

    /**
     * A metadata read: the extracted data left out, as the DBAL store does.
     */
    private static function metadata(Extraction $e): Extraction
    {
        return self::withData($e, [], [], [], []);
    }

    /**
     * The same extraction (same version and dates) with other extracted data.
     *
     * @param array<string, mixed> $payload
     * @param list<Issue> $issues
     * @param array<string, float> $fieldConfidence
     * @param array<string, list<PartyMatch>> $partyMatches
     */
    private static function withData(Extraction $e, array $payload, array $issues, array $fieldConfidence, array $partyMatches): Extraction
    {
        return new Extraction(
            $e->id,
            $e->tenant,
            $e->documentType,
            $e->status,
            $e->source,
            $e->uploadedBy,
            $e->createdAt,
            $e->updatedAt,
            $e->version,
            $e->subjects,
            $e->engine,
            $e->model,
            $e->confidence,
            $payload,
            $issues,
            $fieldConfidence,
            $partyMatches,
            $e->reviewedBy,
            $e->reviewedAt,
            $e->failure,
            $e->attempts,
            $e->sourcePurgedAt,
            $e->duplicateOf,
            $e->idempotencyKey,
            $e->claimedAt,
            $e->retryAfter,
            $e->sourcePurgeAfter,
            $e->dataPurgeAfter,
            $e->dataPurgedAt,
            $e->region,
            $e->retention,
            $e->remoteSkipped,
            $e->remoteRetryAfter,
            $e->requestFingerprint,
            $e->splitGroup,
            $e->splitPart,
            $e->decidedAutomatically,
            $e->reopenUntil,
        );
    }

    /**
     * Rows of the tenant matching the filters, newest first.
     *
     * @param list<ExtractionStatus> $statuses
     *
     * @return list<Extraction>
     */
    private function matching(TenantId $tenant, array $statuses, ?string $documentType, ?SubjectRef $subject): array
    {
        $out = [];
        foreach (array_reverse($this->rows) as $row) {
            if (!$row->tenant->equals($tenant)
                || ($statuses !== [] && !in_array($row->status, $statuses, true))
                || ($documentType !== null && $row->documentType !== $documentType)
                || ($subject instanceof SubjectRef && !$row->hasSubject($subject))) {
                continue;
            }
            $out[] = $row;
        }
        usort($out, static fn (Extraction $a, Extraction $b): int => $b->createdAt <=> $a->createdAt);

        return $out;
    }
}
