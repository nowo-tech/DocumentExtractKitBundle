<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Infrastructure\Dbal;

use DateTimeImmutable;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Query\QueryBuilder;
use Nowo\DocumentExtractKitBundle\Domain\Document\Party;
use Nowo\DocumentExtractKitBundle\Domain\Document\PartyKeys;
use Nowo\DocumentExtractKitBundle\Domain\Model\ActorId;
use Nowo\DocumentExtractKitBundle\Domain\Model\DocumentId;
use Nowo\DocumentExtractKitBundle\Domain\Model\Extraction;
use Nowo\DocumentExtractKitBundle\Domain\Model\ExtractionStatus;
use Nowo\DocumentExtractKitBundle\Domain\Model\ListCursor;
use Nowo\DocumentExtractKitBundle\Domain\Model\SubjectRef;
use Nowo\DocumentExtractKitBundle\Domain\Model\TenantId;
use Nowo\DocumentExtractKitBundle\Domain\Port\ExtractionStoreInterface;
use Nowo\DocumentExtractKitBundle\Domain\Support\Coerce;
use Nowo\DocumentExtractKitBundle\Domain\Support\Decimal;
use Nowo\DocumentExtractKitBundle\Domain\Support\PanMasker;
use UnexpectedValueException;

use function array_map;
use function array_unique;
use function array_values;
use function in_array;
use function is_array;
use function is_int;
use function is_numeric;
use function is_scalar;
use function is_string;
use function max;
use function mb_substr;
use function min;

/**
 * The DBAL store: the extraction table plus its subject links, party keys and (unless the extracted data is
 * encrypted) line and movement rows, all rewritten with every version. Erasing an extraction or purging its data also
 * removes its three-way match rows (order key and proposals, 0.2.1). Writes run inside the caller's write unit.
 */
final readonly class DbalExtractionStore implements ExtractionStoreInterface
{
    /**
     * Collaborators.
     */
    public function __construct(private Connection $connection, private TableNames $tables, private ExtractionRowMapper $mapper = new ExtractionRowMapper(), private PartyKeys $partyKeys = new PartyKeys())
    {
    }

    /**
     * {@inheritDoc}
     */
    public function insert(Extraction $extraction): Extraction
    {
        $inserted = DbalSql::insertIgnore($this->connection, $this->tables->extraction(), $this->mapper->toRow($extraction), ['tenant', 'uploaded_by', 'idempotency_key']);
        if ($inserted === 1) {
            $this->writeChildren($extraction);

            return $extraction;
        }
        $existing = $extraction->idempotencyKey === null ? null : $this->byIdempotencyKey($extraction->tenant, $extraction->uploadedBy, $extraction->idempotencyKey);

        return $existing ?? throw new UnexpectedValueException('The extraction could not be stored.');
    }

    /**
     * {@inheritDoc}
     */
    public function byIdempotencyKey(TenantId $tenant, ActorId $actor, string $key): ?Extraction
    {
        return $this->one($this->select()->where('tenant = :tenant')->andWhere('uploaded_by = :actor')->andWhere('idempotency_key = :key')
            ->setParameter('tenant', $tenant->value)->setParameter('actor', $actor->value)->setParameter('key', $key));
    }

    /**
     * {@inheritDoc}
     */
    public function latestOfFile(TenantId $tenant, string $sha256, string $documentType): ?Extraction
    {
        return $this->one($this->select()->where('tenant = :tenant')->andWhere('sha256 = :sha')->andWhere('document_type = :type')
            ->andWhere('(split_part IS NULL OR split_part = 1)')
            ->setParameter('tenant', $tenant->value)->setParameter('sha', $sha256)->setParameter('type', $documentType)
            ->orderBy('created_at', 'DESC')->addOrderBy('id', 'DESC')->setMaxResults(1));
    }

    /**
     * {@inheritDoc}
     */
    public function find(DocumentId $id): ?Extraction
    {
        return $this->one($this->select()->where('id = :id')->setParameter('id', $id->value));
    }

    /**
     * {@inheritDoc}
     */
    public function findForTenant(TenantId $tenant, DocumentId $id): ?Extraction
    {
        return $this->one($this->select()->where('id = :id')->andWhere('tenant = :tenant')->setParameter('id', $id->value)->setParameter('tenant', $tenant->value));
    }

    /**
     * {@inheritDoc}
     */
    public function update(Extraction $next, int $expectedVersion): bool
    {
        $row = $this->mapper->toRow($next);
        unset($row['id'], $row['tenant'], $row['created_at']);
        if (!$this->conditionalUpdate($next->id, $expectedVersion, $row)) {
            return false;
        }
        $this->deleteChildren($next->id);
        $this->writeChildren($next);

        return true;
    }

    /**
     * Writes the columns of `$row` when the stored version is still `$expectedVersion`.
     *
     * @param array<string, int|string|null> $row
     */
    private function conditionalUpdate(DocumentId $id, int $expectedVersion, array $row): bool
    {
        $qb = $this->connection->createQueryBuilder()->update($this->tables->extraction());
        foreach ($row as $column => $value) {
            $qb->set($column, ':v_' . $column)->setParameter('v_' . $column, $value, $value === null ? ParameterType::NULL : (is_int($value) ? ParameterType::INTEGER : ParameterType::STRING));
        }
        $changed = $qb->where('id = :id')->andWhere('version = :expected')
            ->setParameter('id', $id->value)
            ->setParameter('expected', $expectedVersion, ParameterType::INTEGER)
            ->executeStatement();

        return (int) $changed === 1;
    }

    /**
     * {@inheritDoc}
     */
    public function writeMetadata(Extraction $next, int $expectedVersion, array $clear = []): bool
    {
        $row = $this->mapper->toRow($next);
        unset($row['id'], $row['tenant'], $row['created_at']);
        foreach (ExtractionRowMapper::DATA_COLUMNS as $field => $column) {
            if (in_array($field, $clear, true)) {
                $row[$column] = null;
            } else {
                unset($row[$column]);
            }
        }
        if (!$this->conditionalUpdate($next->id, $expectedVersion, $row)) {
            return false;
        }
        $this->connection->delete($this->tables->subject(), ['extraction_id' => $next->id->value]);
        $this->writeSubjects($next);
        if (in_array('payload', $clear, true)) {
            foreach ([$this->tables->partyKey(), $this->tables->line(), $this->tables->movement()] as $table) {
                $this->connection->delete($table, ['extraction_id' => $next->id->value]);
            }
            $this->deleteMatches($next->id);
        }

        return true;
    }

    /**
     * {@inheritDoc}
     */
    public function metadataOf(DocumentId $id): ?Extraction
    {
        return $this->many($this->select(true)->where('id = :id')->setParameter('id', $id->value), true)[0] ?? null;
    }

    /**
     * {@inheritDoc}
     */
    public function linkedTo(TenantId $tenant, SubjectRef $subject, int $limit): array
    {
        return $this->many($this->filtered($this->select(true), $tenant, [], null, $subject)
            ->orderBy('created_at', 'ASC')->addOrderBy('id', 'ASC')->setMaxResults(max(1, $limit)), true);
    }

    /**
     * {@inheritDoc}
     */
    public function search(TenantId $tenant, array $statuses, ?string $documentType, ?SubjectRef $subject, int $offset, int $limit): array
    {
        return $this->many($this->filtered($this->select(), $tenant, $statuses, $documentType, $subject)
            ->orderBy('created_at', 'DESC')->addOrderBy('id', 'DESC')
            ->setFirstResult(max(0, $offset))->setMaxResults(max(1, min(500, $limit))));
    }

    /**
     * {@inheritDoc}
     */
    public function searchAfter(TenantId $tenant, array $statuses, ?string $documentType, ?DateTimeImmutable $from, ?DateTimeImmutable $to, int $limit, ?ListCursor $after = null): array
    {
        $qb = $this->filtered($this->select(), $tenant, $statuses, $documentType, null);
        if ($from instanceof DateTimeImmutable) {
            $qb->andWhere('created_at >= :from')->setParameter('from', ExtractionRowMapper::date($from));
        }
        if ($to instanceof DateTimeImmutable) {
            $qb->andWhere('created_at <= :to')->setParameter('to', ExtractionRowMapper::date($to));
        }
        if ($after instanceof ListCursor) {
            $qb->andWhere('(created_at < :after_at OR (created_at = :after_at AND id < :after_id))')
                ->setParameter('after_at', ExtractionRowMapper::date($after->createdAt))->setParameter('after_id', $after->id->value);
        }

        return $this->many($qb->orderBy('created_at', 'DESC')->addOrderBy('id', 'DESC')->setMaxResults(max(1, min(500, $limit))));
    }

    /**
     * {@inheritDoc}
     */
    public function count(TenantId $tenant, array $statuses, ?string $documentType, ?SubjectRef $subject): int
    {
        $qb = $this->filtered($this->connection->createQueryBuilder()->select('COUNT(*)')->from($this->tables->extraction()), $tenant, $statuses, $documentType, $subject);

        $count = $qb->executeQuery()->fetchOne();

        return is_numeric($count) ? (int) $count : 0;
    }

    /**
     * {@inheritDoc}
     */
    public function dueForSourcePurge(DateTimeImmutable $now, int $limit): array
    {
        return $this->many($this->select(true)
            ->where('source_purged_at IS NULL')->andWhere('source_purge_after IS NOT NULL')->andWhere('source_purge_after < :now')
            ->setParameter('now', ExtractionRowMapper::date($now))
            ->orderBy('source_purge_after', 'ASC')->setMaxResults(max(1, $limit)), true);
    }

    /**
     * {@inheritDoc}
     */
    public function dueForDataPurge(DateTimeImmutable $now, int $limit): array
    {
        return $this->many($this->select(true)
            ->where('data_purged_at IS NULL')->andWhere('data_purge_after IS NOT NULL')->andWhere('data_purge_after < :now')
            ->setParameter('now', ExtractionRowMapper::date($now))
            ->orderBy('data_purge_after', 'ASC')->setMaxResults(max(1, $limit)), true);
    }

    /**
     * {@inheritDoc}
     */
    public function stalled(DateTimeImmutable $now, DateTimeImmutable $waitingBefore, DateTimeImmutable $leaseBefore, int $limit): array
    {
        $qb = $this->select(true);

        return $this->many($qb
            ->where($qb->expr()->or(
                '(status = :queued AND updated_at < :waiting)',
                "(status = :deferred AND (failure IS NULL OR failure <> 'budget') AND updated_at < :waiting)",
                "(status = :deferred AND failure = 'budget' AND ((retry_after IS NOT NULL AND retry_after <= :now) OR (retry_after IS NULL AND updated_at < :waiting)))",
                '(status = :processing AND (claimed_at IS NULL OR claimed_at < :lease))',
            ))
            ->setParameter('queued', ExtractionStatus::Queued->value)
            ->setParameter('deferred', ExtractionStatus::Deferred->value)
            ->setParameter('processing', ExtractionStatus::Processing->value)
            ->setParameter('waiting', ExtractionRowMapper::date($waitingBefore))
            ->setParameter('lease', ExtractionRowMapper::date($leaseBefore))
            ->setParameter('now', ExtractionRowMapper::date($now))
            ->orderBy('updated_at', 'ASC')->setMaxResults(max(1, $limit)), true);
    }

    /**
     * {@inheritDoc}
     */
    public function clearIdempotencyKeys(DateTimeImmutable $before, int $limit): int
    {
        $ids = $this->connection->createQueryBuilder()->select('id')->from($this->tables->extraction())
            ->where('idempotency_key IS NOT NULL')->andWhere('created_at < :before')
            ->setParameter('before', ExtractionRowMapper::date($before))
            ->setMaxResults(max(1, $limit))->executeQuery()->fetchFirstColumn();
        if ($ids === []) {
            return 0;
        }

        return (int) $this->connection->createQueryBuilder()->update($this->tables->extraction())
            ->set('idempotency_key', 'NULL')
            ->set('request_fingerprint', 'NULL')
            ->where('id IN (:ids)')->setParameter('ids', array_map(self::scalar(...), $ids), ArrayParameterType::STRING)
            ->executeStatement();
    }

    /**
     * {@inheritDoc}
     */
    public function byActor(?TenantId $tenant, ActorId $actor, int $limit): array
    {
        $qb = $this->select(true)->where('(uploaded_by = :actor OR reviewed_by = :actor)')->setParameter('actor', $actor->value);
        if ($tenant instanceof TenantId) {
            $qb->andWhere('tenant = :tenant')->setParameter('tenant', $tenant->value);
        }

        return $this->many($qb->orderBy('created_at', 'ASC')->addOrderBy('id', 'ASC')->setMaxResults(max(1, $limit)), true);
    }

    /**
     * {@inheritDoc}
     */
    public function byPartyKey(TenantId $tenant, array $keys, int $limit): array
    {
        if ($keys === []) {
            return [];
        }

        return $this->many($this->select()
            ->where('tenant = :tenant')
            ->andWhere('id IN (SELECT k.extraction_id FROM ' . $this->tables->partyKey() . ' k WHERE k.tenant = :tenant AND k.party_key IN (:keys))')
            ->setParameter('tenant', $tenant->value)->setParameter('keys', array_values($keys), ArrayParameterType::STRING)
            ->orderBy('created_at', 'ASC')->addOrderBy('id', 'ASC')->setMaxResults(max(1, $limit)));
    }

    /**
     * {@inheritDoc}
     */
    public function idsOfTenant(TenantId $tenant, int $limit, ?DocumentId $after = null): array
    {
        $qb = $this->connection->createQueryBuilder()->select('id')->from($this->tables->extraction())
            ->where('tenant = :tenant')->setParameter('tenant', $tenant->value);
        if ($after instanceof DocumentId) {
            $qb->andWhere('id > :after')->setParameter('after', $after->value);
        }
        $ids = $qb->orderBy('id', 'ASC')->setMaxResults(max(1, $limit))->executeQuery()->fetchFirstColumn();

        return array_map(static fn (mixed $id): DocumentId => new DocumentId(self::scalar($id)), $ids);
    }

    /**
     * {@inheritDoc}
     */
    public function splitGroup(TenantId $tenant, DocumentId $group): array
    {
        return $this->many($this->select(true)->where('tenant = :tenant')->andWhere('split_group = :group')
            ->setParameter('tenant', $tenant->value)->setParameter('group', $group->value)
            ->orderBy('split_part', 'ASC')->setMaxResults(500), true);
    }

    /**
     * {@inheritDoc}
     */
    public function delete(DocumentId $id): void
    {
        $this->deleteChildren($id);
        $this->deleteMatches($id);
        $this->connection->delete($this->tables->extraction(), ['id' => $id->value]);
    }

    /**
     * Deletes the three-way match rows of an extraction (its order key and every proposal it is part of; 0.2.1), when
     * it is erased or its data is purged.
     */
    private function deleteMatches(DocumentId $id): void
    {
        $this->connection->delete($this->tables->orderKey(), ['extraction_id' => $id->value]);
        $this->connection->delete($this->tables->match(), ['extraction_id' => $id->value]);
        $this->connection->delete($this->tables->match(), ['related_id' => $id->value]);
    }

    /**
     * Base select of the extraction table: every column, or the metadata columns only (the extracted data is not
     * even fetched).
     */
    private function select(bool $metadataOnly = false): QueryBuilder
    {
        return $this->connection->createQueryBuilder()->select(...($metadataOnly ? ExtractionRowMapper::METADATA_COLUMNS : ['*']))->from($this->tables->extraction());
    }

    /**
     * The first extraction of a query, with its subjects.
     */
    private function one(QueryBuilder $qb): ?Extraction
    {
        return $this->many($qb)[0] ?? null;
    }

    /**
     * The extractions of a query, with their subjects (one extra query).
     *
     * @param bool $metadataOnly leave the extracted data unread (see {@see ExtractionStoreInterface})
     *
     * @return list<Extraction>
     */
    private function many(QueryBuilder $qb, bool $metadataOnly = false): array
    {
        $rows = $qb->executeQuery()->fetchAllAssociative();
        if ($rows === []) {
            return [];
        }
        $subjects = [];
        $links    = $this->connection->createQueryBuilder()->select('extraction_id', 'subject_type', 'subject_id')->from($this->tables->subject())
            ->where('extraction_id IN (:ids)')
            ->setParameter('ids', array_map(static fn (array $row): string => self::scalar($row['id'] ?? null), $rows), ArrayParameterType::STRING)
            ->orderBy('subject_type', 'ASC')->addOrderBy('subject_id', 'ASC')
            ->executeQuery()->fetchAllAssociative();
        foreach ($links as $link) {
            $subjects[self::scalar($link['extraction_id'] ?? null)][] = ['type' => $link['subject_type'], 'id' => $link['subject_id']];
        }

        return array_map(fn (array $row): Extraction => $this->mapper->fromRow($row, SubjectRef::listFromArray($subjects[self::scalar($row['id'] ?? null)] ?? []), $metadataOnly), $rows);
    }

    /**
     * Adds the search filters.
     *
     * @param list<ExtractionStatus> $statuses
     */
    private function filtered(QueryBuilder $qb, TenantId $tenant, array $statuses, ?string $documentType, ?SubjectRef $subject): QueryBuilder
    {
        $qb->where('tenant = :tenant')->setParameter('tenant', $tenant->value);
        if ($statuses !== []) {
            $qb->andWhere('status IN (:statuses)')->setParameter('statuses', array_map(static fn (ExtractionStatus $s): string => $s->value, $statuses), ArrayParameterType::STRING);
        }
        if ($documentType !== null) {
            $qb->andWhere('document_type = :type')->setParameter('type', $documentType);
        }
        if ($subject instanceof SubjectRef) {
            $qb->andWhere('id IN (SELECT s.extraction_id FROM ' . $this->tables->subject() . ' s WHERE s.tenant = :tenant AND s.subject_type = :subject_type AND s.subject_id = :subject_id)')
                ->setParameter('subject_type', $subject->type)->setParameter('subject_id', $subject->id);
        }

        return $qb;
    }

    /**
     * Deletes the links, keys and rows of an extraction.
     */
    private function deleteChildren(DocumentId $id): void
    {
        foreach ([$this->tables->subject(), $this->tables->partyKey(), $this->tables->line(), $this->tables->movement()] as $table) {
            $this->connection->delete($table, ['extraction_id' => $id->value]);
        }
    }

    /**
     * Writes the links, the party keys and (in clear storage only) the line and movement rows.
     */
    private function writeChildren(Extraction $extraction): void
    {
        $id      = $extraction->id->value;
        $tenant  = $extraction->tenant->value;
        $payload = PanMasker::payload($extraction->payload);
        $this->writeSubjects($extraction);
        foreach ($this->partyKeys($extraction->tenant, $payload) as $key) {
            $this->connection->insert($this->tables->partyKey(), ['extraction_id' => $id, 'party_key' => $key, 'key_id' => $this->partyKeys->keyId(), 'tenant' => $tenant]);
        }
        if ($this->mapper->encrypts()) {
            return;
        }
        $lines = is_array($payload['lines'] ?? null) ? array_values($payload['lines']) : [];
        foreach ($lines as $i => $line) {
            $line = is_array($line) ? $line : [];
            $this->connection->insert($this->tables->line(), [
                'extraction_id' => $id,
                'line_no'       => $i + 1,
                'tenant'        => $tenant,
                'description'   => self::text($line['description'] ?? null, 500),
                'quantity'      => self::decimal($line['quantity'] ?? null),
                'unit_price'    => self::decimal($line['unit_price'] ?? null),
                'tax_rate'      => self::decimal($line['tax_rate'] ?? null),
                'amount'        => self::decimal($line['amount'] ?? null),
            ], ['line_no' => ParameterType::INTEGER]);
        }
        $movements = is_array($payload['movements'] ?? null) ? array_values($payload['movements']) : [];
        foreach ($movements as $i => $movement) {
            $movement = is_array($movement) ? $movement : [];
            $this->connection->insert($this->tables->movement(), [
                'extraction_id' => $id,
                'line_no'       => $i + 1,
                'tenant'        => $tenant,
                'booking_date'  => Coerce::date($movement['date'] ?? null),
                'value_date'    => Coerce::date($movement['value_date'] ?? null),
                'amount'        => self::decimal($movement['amount'] ?? null),
                // A card statement movement names the merchant instead of a description.
                'description' => self::text($movement['description'] ?? $movement['merchant'] ?? null, 500),
                'reference'   => self::text($movement['reference'] ?? null, 64),
                'balance'     => self::decimal($movement['balance'] ?? null),
            ], ['line_no' => ParameterType::INTEGER]);
        }
    }

    /**
     * Writes the subject links.
     */
    private function writeSubjects(Extraction $extraction): void
    {
        foreach ($extraction->subjects as $subject) {
            $this->connection->insert($this->tables->subject(), ['extraction_id' => $extraction->id->value, 'subject_type' => $subject->type, 'subject_id' => $subject->id, 'tenant' => $extraction->tenant->value]);
        }
    }

    /**
     * Keyed search keys of the party objects of a payload (top-level objects with a tax id, IBAN or e-mail); none
     * when party keys are off.
     *
     * @param array<string, mixed> $payload
     *
     * @return list<string>
     */
    private function partyKeys(TenantId $tenant, array $payload): array
    {
        $keys = [];
        foreach ($payload as $value) {
            if (is_array($value) && (isset($value['tax_id']) || isset($value['iban']) || isset($value['email']))) {
                $keys = [...$keys, ...$this->partyKeys->ofParty($tenant, Party::fromArray($value))];
            }
        }

        return array_values(array_unique($keys));
    }

    /**
     * A canonical decimal string, or null.
     */
    private static function decimal(mixed $value): ?string
    {
        return is_string($value) && Decimal::isCanonical($value) ? Decimal::of($value)->format(4) : null;
    }

    /**
     * A database scalar as a string ('' for anything else).
     */
    private static function scalar(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }

    /**
     * Bounded text, or null.
     */
    private static function text(mixed $value, int $max): ?string
    {
        return is_string($value) ? mb_substr($value, 0, $max) : null;
    }
}
