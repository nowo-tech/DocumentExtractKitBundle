<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Infrastructure\Dbal;

use DateTimeImmutable;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Query\QueryBuilder;
use Nowo\DocumentExtractKitBundle\Domain\Model\ActorId;
use Nowo\DocumentExtractKitBundle\Domain\Model\DocumentId;
use Nowo\DocumentExtractKitBundle\Domain\Model\Extraction;
use Nowo\DocumentExtractKitBundle\Domain\Model\ExtractionStatus;
use Nowo\DocumentExtractKitBundle\Domain\Model\SubjectRef;
use Nowo\DocumentExtractKitBundle\Domain\Model\TenantId;
use Nowo\DocumentExtractKitBundle\Domain\Port\ExtractionStoreInterface;
use Nowo\DocumentExtractKitBundle\Domain\Support\Coerce;
use Nowo\DocumentExtractKitBundle\Domain\Support\Decimal;
use UnexpectedValueException;

use function array_map;
use function array_values;
use function is_array;
use function is_string;
use function mb_substr;

/**
 * DBAL store of extractions (no entity manager, REQ-RUNTIME-003). Writes run inside the caller's write unit; every
 * update is conditional on `version` and replaces the line / movement rows of the payload. Reads are tenant-scoped
 * where the port says so.
 */
final readonly class DbalExtractionStore implements ExtractionStoreInterface
{
    /**
     * Collaborators.
     */
    public function __construct(private Connection $connection, private TableNames $tables)
    {
    }

    /**
     * {@inheritDoc}
     */
    public function insertOnce(Extraction $extraction): Extraction
    {
        $row      = ExtractionRowMapper::toRow($extraction);
        $inserted = DbalSql::insertIgnore($this->connection, $this->tables->extraction(), $row, ['tenant', 'sha256', 'document_type']);
        if ($inserted === 1) {
            $this->writeRows($extraction);

            return $extraction;
        }
        $existing = $this->select()
            ->where('tenant = :tenant')->andWhere('sha256 = :sha')->andWhere('document_type = :type')
            ->setParameter('tenant', $extraction->tenant->value)
            ->setParameter('sha', $extraction->source->sha256)
            ->setParameter('type', $extraction->documentType)
            ->executeQuery()->fetchAssociative();
        if ($existing === false) {
            // MySQL reports 0 rows for the no-op update of a duplicate only; nothing found means a lost race with a delete.
            throw new UnexpectedValueException('The extraction could not be stored.');
        }

        return ExtractionRowMapper::fromRow($existing);
    }

    /**
     * {@inheritDoc}
     */
    public function find(DocumentId $id): ?Extraction
    {
        $row = $this->select()->where('id = :id')->setParameter('id', $id->value)->executeQuery()->fetchAssociative();

        return $row === false ? null : ExtractionRowMapper::fromRow($row);
    }

    /**
     * {@inheritDoc}
     */
    public function findForTenant(TenantId $tenant, DocumentId $id): ?Extraction
    {
        $row = $this->select()->where('id = :id')->andWhere('tenant = :tenant')
            ->setParameter('id', $id->value)->setParameter('tenant', $tenant->value)
            ->executeQuery()->fetchAssociative();

        return $row === false ? null : ExtractionRowMapper::fromRow($row);
    }

    /**
     * {@inheritDoc}
     */
    public function update(Extraction $next, int $expectedVersion): bool
    {
        $row = ExtractionRowMapper::toRow($next);
        unset($row['id'], $row['tenant'], $row['created_at']);
        $qb = $this->connection->createQueryBuilder()->update($this->tables->extraction());
        foreach ($row as $column => $value) {
            $qb->set($column, ':v_' . $column)->setParameter('v_' . $column, $value, \is_int($value) ? ParameterType::INTEGER : ParameterType::STRING);
        }
        $changed = $qb->where('id = :id')->andWhere('version = :expected')
            ->setParameter('id', $next->id->value)
            ->setParameter('expected', $expectedVersion, ParameterType::INTEGER)
            ->executeStatement();
        if ((int) $changed !== 1) {
            return false;
        }
        $this->deleteRows($next->id);
        $this->writeRows($next);

        return true;
    }

    /**
     * {@inheritDoc}
     */
    public function search(TenantId $tenant, array $statuses, ?string $documentType, ?SubjectRef $subject, int $offset, int $limit): array
    {
        $qb = $this->filtered($this->select(), $tenant, $statuses, $documentType, $subject)
            ->orderBy('created_at', 'DESC')->addOrderBy('id', 'DESC')
            ->setFirstResult(\max(0, $offset))->setMaxResults(\max(1, \min(500, $limit)));

        return array_map(ExtractionRowMapper::fromRow(...), $qb->executeQuery()->fetchAllAssociative());
    }

    /**
     * {@inheritDoc}
     */
    public function count(TenantId $tenant, array $statuses, ?string $documentType, ?SubjectRef $subject): int
    {
        $qb = $this->filtered($this->connection->createQueryBuilder()->select('COUNT(*)')->from($this->tables->extraction()), $tenant, $statuses, $documentType, $subject);

        return (int) $qb->executeQuery()->fetchOne();
    }

    /**
     * {@inheritDoc}
     */
    public function dueForSourcePurge(DateTimeImmutable $decidedBefore, int $limit): array
    {
        $before = ExtractionRowMapper::date($decidedBefore);
        $qb     = $this->select()
            ->where('source_purged_at IS NULL')
            ->andWhere('((status IN (:decided) AND reviewed_at < :before) OR (status = :failed AND updated_at < :before))')
            ->setParameter('decided', [ExtractionStatus::Approved->value, ExtractionStatus::Rejected->value], ArrayParameterType::STRING)
            ->setParameter('failed', ExtractionStatus::Failed->value)
            ->setParameter('before', $before)
            ->orderBy('updated_at', 'ASC')
            ->setMaxResults(\max(1, $limit));

        return array_map(ExtractionRowMapper::fromRow(...), $qb->executeQuery()->fetchAllAssociative());
    }

    /**
     * {@inheritDoc}
     */
    public function stalled(DateTimeImmutable $before, int $limit): array
    {
        $qb = $this->select()
            ->where('status IN (:waiting)')
            ->andWhere('updated_at < :before')
            ->setParameter('waiting', [ExtractionStatus::Queued->value, ExtractionStatus::Deferred->value, ExtractionStatus::Processing->value], ArrayParameterType::STRING)
            ->setParameter('before', ExtractionRowMapper::date($before))
            ->orderBy('updated_at', 'ASC')
            ->setMaxResults(\max(1, $limit));

        return array_map(ExtractionRowMapper::fromRow(...), $qb->executeQuery()->fetchAllAssociative());
    }

    /**
     * {@inheritDoc}
     */
    public function byActor(ActorId $actor, int $limit): array
    {
        $qb = $this->select()
            ->where('uploaded_by = :actor OR reviewed_by = :actor')
            ->setParameter('actor', $actor->value)
            ->orderBy('created_at', 'ASC')->addOrderBy('id', 'ASC')
            ->setMaxResults(\max(1, $limit));

        return array_map(ExtractionRowMapper::fromRow(...), $qb->executeQuery()->fetchAllAssociative());
    }

    /**
     * {@inheritDoc}
     */
    public function delete(DocumentId $id): void
    {
        $this->deleteRows($id);
        $this->connection->delete($this->tables->extraction(), ['id' => $id->value]);
    }

    /**
     * Base select of the extraction table.
     */
    private function select(): QueryBuilder
    {
        return $this->connection->createQueryBuilder()->select('*')->from($this->tables->extraction());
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
        if ($subject !== null) {
            $qb->andWhere('subject_type = :subject_type')->andWhere('subject_id = :subject_id')
                ->setParameter('subject_type', $subject->type)->setParameter('subject_id', $subject->id);
        }

        return $qb;
    }

    /**
     * Deletes the line and movement rows of an extraction.
     */
    private function deleteRows(DocumentId $id): void
    {
        $this->connection->delete($this->tables->line(), ['extraction_id' => $id->value]);
        $this->connection->delete($this->tables->movement(), ['extraction_id' => $id->value]);
    }

    /**
     * Writes the line and movement rows of the payload (lines of invoices and receipts, movements of statements).
     */
    private function writeRows(Extraction $extraction): void
    {
        $lines = is_array($extraction->payload['lines'] ?? null) ? array_values($extraction->payload['lines']) : [];
        foreach ($lines as $i => $line) {
            $line = is_array($line) ? $line : [];
            $this->connection->insert($this->tables->line(), [
                'extraction_id' => $extraction->id->value,
                'line_no'       => $i + 1,
                'tenant'        => $extraction->tenant->value,
                'description'   => self::text($line['description'] ?? null, 500),
                'quantity'      => self::decimal($line['quantity'] ?? null),
                'unit_price'    => self::decimal($line['unit_price'] ?? null),
                'tax_rate'      => self::decimal($line['tax_rate'] ?? null),
                'amount'        => self::decimal($line['amount'] ?? null),
            ], ['line_no' => ParameterType::INTEGER]);
        }
        $movements = is_array($extraction->payload['movements'] ?? null) ? array_values($extraction->payload['movements']) : [];
        foreach ($movements as $i => $movement) {
            $movement = is_array($movement) ? $movement : [];
            $this->connection->insert($this->tables->movement(), [
                'extraction_id' => $extraction->id->value,
                'line_no'       => $i + 1,
                'tenant'        => $extraction->tenant->value,
                'booking_date'  => Coerce::date($movement['date'] ?? null),
                'value_date'    => Coerce::date($movement['value_date'] ?? null),
                'amount'        => self::decimal($movement['amount'] ?? null),
                'description'   => self::text($movement['description'] ?? null, 500),
                'reference'     => self::text($movement['reference'] ?? null, 64),
                'balance'       => self::decimal($movement['balance'] ?? null),
            ], ['line_no' => ParameterType::INTEGER]);
        }
    }

    /**
     * A canonical decimal string, or null.
     */
    private static function decimal(mixed $value): ?string
    {
        return is_string($value) && Decimal::isCanonical($value) ? Decimal::of($value)->format(4) : null;
    }

    /**
     * Bounded text, or null.
     */
    private static function text(mixed $value, int $max): ?string
    {
        return is_string($value) ? mb_substr($value, 0, $max) : null;
    }
}
