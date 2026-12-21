<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Infrastructure\Dbal;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use JsonException;
use Nowo\DocumentExtractKitBundle\Domain\Model\DocumentId;
use Nowo\DocumentExtractKitBundle\Domain\Model\MatchDecision;
use Nowo\DocumentExtractKitBundle\Domain\Model\TenantId;
use Nowo\DocumentExtractKitBundle\Domain\Model\ThreeWayMatch;
use Nowo\DocumentExtractKitBundle\Domain\Port\ThreeWayMatchStoreInterface;

use function array_map;
use function is_array;
use function is_scalar;
use function is_string;
use function json_decode;
use function json_encode;
use function max;
use function strcmp;
use function substr;

use const JSON_THROW_ON_ERROR;

/**
 * The DBAL store of the three-way match (0.2.1): the order key table and the proposal table, one row per pair with
 * the lower id first. Every query names the tenant. The proposal result holds issue codes and line positions only
 * (no document value), so it is stored as plain JSON even when the extracted data is encrypted. Writes run inside the
 * caller's write unit.
 */
final readonly class DbalThreeWayMatchStore implements ThreeWayMatchStoreInterface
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
    public function orderKeyOf(TenantId $tenant, DocumentId $id): ?string
    {
        $key = $this->connection->createQueryBuilder()->select('order_key')->from($this->tables->orderKey())
            ->where('tenant = :tenant')->andWhere('extraction_id = :id')
            ->setParameter('tenant', $tenant->value)->setParameter('id', $id->value)
            ->executeQuery()->fetchOne();

        return is_string($key) ? $key : null;
    }

    /**
     * {@inheritDoc}
     */
    public function writeOrderKey(TenantId $tenant, DocumentId $id, string $documentType, ?string $key): void
    {
        $this->connection->delete($this->tables->orderKey(), ['extraction_id' => $id->value, 'tenant' => $tenant->value]);
        if ($key !== null) {
            $this->connection->insert($this->tables->orderKey(), ['extraction_id' => $id->value, 'tenant' => $tenant->value, 'document_type' => $documentType, 'order_key' => $key]);
        }
    }

    /**
     * {@inheritDoc}
     */
    public function withOrderKey(TenantId $tenant, string $key, int $limit): array
    {
        $ids = $this->connection->createQueryBuilder()->select('extraction_id')->from($this->tables->orderKey())
            ->where('tenant = :tenant')->andWhere('order_key = :key')
            ->setParameter('tenant', $tenant->value)->setParameter('key', $key)
            ->orderBy('extraction_id', 'ASC')->setMaxResults(max(1, $limit))
            ->executeQuery()->fetchFirstColumn();

        return array_map(static fn (mixed $id): DocumentId => new DocumentId(is_scalar($id) ? (string) $id : ''), $ids);
    }

    /**
     * {@inheritDoc}
     */
    public function matchesOf(TenantId $tenant, DocumentId $id): array
    {
        $rows = $this->connection->createQueryBuilder()->select('*')->from($this->tables->match())
            ->where('tenant = :tenant')->andWhere('(extraction_id = :id OR related_id = :id)')
            ->setParameter('tenant', $tenant->value)->setParameter('id', $id->value)
            ->orderBy('extraction_id', 'ASC')->addOrderBy('related_id', 'ASC')
            ->executeQuery()->fetchAllAssociative();

        return array_map(self::fromRow(...), $rows);
    }

    /**
     * {@inheritDoc}
     */
    public function find(TenantId $tenant, DocumentId $a, DocumentId $b): ?ThreeWayMatch
    {
        [$low, $high] = strcmp($a->value, $b->value) <= 0 ? [$a, $b] : [$b, $a];
        $row          = $this->connection->createQueryBuilder()->select('*')->from($this->tables->match())
            ->where('tenant = :tenant')->andWhere('extraction_id = :low')->andWhere('related_id = :high')
            ->setParameter('tenant', $tenant->value)->setParameter('low', $low->value)->setParameter('high', $high->value)
            ->executeQuery()->fetchAssociative();

        return $row === false ? null : self::fromRow($row);
    }

    /**
     * {@inheritDoc}
     */
    public function save(ThreeWayMatch $match): void
    {
        // ZNV-L3: an upsert, so two write units rebuilding the same pair never fail on the primary key. The insert
        // raises no error on a row that is there (or that another transaction just inserted: it waits for it), so a
        // PostgreSQL transaction is never aborted; the update then always writes this version (last writer wins). The
        // insert's row count is not trusted (ZNV-v-I1: MySQL with MYSQL_ATTR_FOUND_ROWS reports 1 for an existing row).
        $result    = json_encode(['issues' => $match->issues], JSON_THROW_ON_ERROR);
        $decidedAt = $match->decidedAt instanceof DateTimeImmutable ? ExtractionRowMapper::date($match->decidedAt) : null;
        DbalSql::insertIgnore($this->connection, $this->tables->match(), [
            'extraction_id'   => $match->extractionId->value,
            'related_id'      => $match->relatedId->value,
            'tenant'          => $match->tenant->value,
            'extraction_type' => $match->extractionType,
            'related_type'    => $match->relatedType,
            'decision'        => $match->decision->value,
            'result'          => $result,
            'decided_at'      => $decidedAt,
            'created_at'      => ExtractionRowMapper::date($match->createdAt),
            'updated_at'      => ExtractionRowMapper::date($match->updatedAt),
        ], ['extraction_id', 'related_id']);
        $this->connection->update($this->tables->match(), [
            'extraction_type' => $match->extractionType,
            'related_type'    => $match->relatedType,
            'decision'        => $match->decision->value,
            'result'          => $result,
            'decided_at'      => $decidedAt,
            'updated_at'      => ExtractionRowMapper::date($match->updatedAt),
        ], ['extraction_id' => $match->extractionId->value, 'related_id' => $match->relatedId->value, 'tenant' => $match->tenant->value]);
    }

    /**
     * {@inheritDoc}
     */
    public function delete(TenantId $tenant, DocumentId $a, DocumentId $b): void
    {
        [$low, $high] = strcmp($a->value, $b->value) <= 0 ? [$a, $b] : [$b, $a];
        $this->connection->delete($this->tables->match(), ['extraction_id' => $low->value, 'related_id' => $high->value, 'tenant' => $tenant->value]);
    }

    /**
     * The proposal of a row.
     *
     * @param array<string, mixed> $row
     */
    private static function fromRow(array $row): ThreeWayMatch
    {
        try {
            $result = json_decode(self::text($row, 'result'), true, 8, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            $result = [];
        }
        $decidedAt = self::text($row, 'decided_at');

        return new ThreeWayMatch(
            new TenantId(self::text($row, 'tenant')),
            new DocumentId(self::text($row, 'extraction_id')),
            new DocumentId(self::text($row, 'related_id')),
            self::text($row, 'extraction_type'),
            self::text($row, 'related_type'),
            MatchDecision::tryFrom(self::text($row, 'decision')) ?? MatchDecision::Proposed,
            ThreeWayMatch::issuesFromArray(is_array($result) ? ($result['issues'] ?? null) : null),
            self::date(self::text($row, 'created_at')),
            self::date(self::text($row, 'updated_at')),
            $decidedAt === '' ? null : self::date($decidedAt),
        );
    }

    /**
     * A column as text ('' when null).
     *
     * @param array<string, mixed> $row
     */
    private static function text(array $row, string $column): string
    {
        $value = $row[$column] ?? null;

        return is_scalar($value) ? (string) $value : '';
    }

    /**
     * A stored UTC date (PostgreSQL may add fractions).
     */
    private static function date(string $text): DateTimeImmutable
    {
        return new DateTimeImmutable(substr($text, 0, 19), new DateTimeZone('UTC'));
    }
}
