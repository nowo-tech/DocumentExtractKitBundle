<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Infrastructure\Dbal;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Nowo\DocumentExtractKitBundle\Domain\Model\DocumentId;
use Nowo\DocumentExtractKitBundle\Domain\Model\TenantId;
use Nowo\DocumentExtractKitBundle\Domain\Port\WriteRunnerInterface;
use Nowo\DocumentExtractKitBundle\Domain\Support\PanMasker;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

use function array_values;
use function is_array;
use function is_scalar;
use function is_string;
use function max;
use function mb_substr;
use function min;

/**
 * Rewrites card numbers masked in rows stored before 0.2 (0.2.1, ZNT-I1; `nowo:document-extract:mask-cards`). Since
 * 0.2.0 card numbers are masked on every write and on every read, but the stored JSON and the line / movement query
 * rows of older rows keep the digits until the row is next written. This walks the extraction table in id order, one
 * batch at a time, and for each row whose stored payload changes when masked:
 *
 * - writes the masked payload (encrypted again with a payload cipher) only if the row is still at the version read
 *   (`WHERE version = :read`), in its own write unit, and masks the description and reference of its line / movement
 *   rows in the same unit. The version is not raised: readers already saw the masked payload, so the document a
 *   reviewer or an API client holds does not change and their `If-Match` stays valid. A row changed meanwhile is
 *   skipped: whatever the application wrote was masked already;
 * - with `dryRun`, only counts it.
 *
 * Rows already masked, without data, or whose data cannot be read are left as they are (counted). A run can stop at
 * any time and start again from the last id it reported (`$after`); running it twice changes nothing more. Logs counts
 * only, never ids or values. Stateless.
 */
final readonly class DbalCardMasker
{
    /** Largest batch. */
    public const MAX_BATCH = 1000;

    /**
     * Collaborators.
     */
    public function __construct(
        private Connection $connection,
        private TableNames $tables,
        private ExtractionRowMapper $mapper,
        private WriteRunnerInterface $writer,
        private LoggerInterface $logger = new NullLogger(),
    ) {
    }

    /**
     * Masks one batch of rows after `$after` (ids in order; null: from the start), optionally of one tenant.
     *
     * @return array{scanned: int, masked: int, unchanged: int, skipped: int, unreadable: int, last: string|null}
     */
    public function batch(int $size, ?string $after = null, ?TenantId $tenant = null, bool $dryRun = false): array
    {
        $qb = $this->connection->createQueryBuilder()->select('id', 'tenant', 'version', 'payload')->from($this->tables->extraction())
            ->where('payload IS NOT NULL');
        if ($after !== null) {
            $qb->andWhere('id > :after')->setParameter('after', $after);
        }
        if ($tenant instanceof TenantId) {
            $qb->andWhere('tenant = :tenant')->setParameter('tenant', $tenant->value);
        }
        $rows   = $qb->orderBy('id', 'ASC')->setMaxResults(max(1, min(self::MAX_BATCH, $size)))->executeQuery()->fetchAllAssociative();
        $counts = ['scanned' => 0, 'masked' => 0, 'unchanged' => 0, 'skipped' => 0, 'unreadable' => 0, 'last' => null];
        foreach ($rows as $row) {
            ++$counts['scanned'];
            $counts['last'] = self::text($row['id'] ?? null);
            try {
                $stored = $this->mapper->storedPayload($row);
            } catch (UnreadablePayloadException) {
                ++$counts['unreadable'];
                continue;
            }
            $masked = PanMasker::payload($stored);
            if ($masked === $stored) {
                ++$counts['unchanged'];
                continue;
            }
            if ($dryRun || $this->rewrite($row, $masked)) {
                ++$counts['masked'];
            } else {
                ++$counts['skipped'];
            }
        }
        $logged = $counts;
        unset($logged['last']);
        $this->logger->info('Document extract: card number rewrite batch.', ['dry_run' => $dryRun] + $logged);

        return $counts;
    }

    /**
     * Writes the masked payload and masks the query rows, if the row is still at the version read.
     *
     * @param array<string, mixed> $row
     * @param array<array-key, mixed> $masked
     */
    private function rewrite(array $row, array $masked): bool
    {
        $id      = new DocumentId(self::text($row['id'] ?? null));
        $tenant  = new TenantId(self::text($row['tenant'] ?? null));
        $version = (int) self::text($row['version'] ?? null);

        return (bool) $this->writer->write(fn (): bool => $this->rewriteRow($id, $tenant, $version, $masked));
    }

    /**
     * The conditional rewrite of one row and of its query rows (inside the write unit).
     *
     * @param array<array-key, mixed> $masked
     */
    private function rewriteRow(DocumentId $id, TenantId $tenant, int $version, array $masked): bool
    {
        $changed = $this->connection->createQueryBuilder()->update($this->tables->extraction())
            ->set('payload', ':payload')->setParameter('payload', $this->mapper->payloadColumn($tenant, $id, $masked))
            ->where('id = :id')->andWhere('version = :version')
            ->setParameter('id', $id->value)->setParameter('version', $version, ParameterType::INTEGER)
            ->executeStatement();
        if ((int) $changed !== 1) {
            return false;
        }
        $lines     = [];
        $movements = [];
        foreach (is_array($masked['lines'] ?? null) ? array_values($masked['lines']) : [] as $i => $line) {
            $lines[$i + 1] = ['description' => self::cut(is_array($line) ? ($line['description'] ?? null) : null, 500)];
        }
        foreach (is_array($masked['movements'] ?? null) ? array_values($masked['movements']) : [] as $i => $movement) {
            $movement          = is_array($movement) ? $movement : [];
            $movements[$i + 1] = ['description' => self::cut($movement['description'] ?? $movement['merchant'] ?? null, 500), 'reference' => self::cut($movement['reference'] ?? null, 64)];
        }
        $this->maskRows($this->tables->line(), $id, ['description'], $lines);
        $this->maskRows($this->tables->movement(), $id, ['description', 'reference'], $movements);

        return true;
    }

    /**
     * Masks text columns of the query rows of an extraction. Each column is rebuilt from the masked payload, cut as
     * the store cuts it (ZNV-I5: a card number cut by that limit no longer passes the Luhn check, so masking the
     * stored text alone would leave its digits); a row without a payload counterpart is masked as stored.
     *
     * @param list<string> $columns
     * @param array<int, array<string, string|null>> $expected line number => column => text from the masked payload
     */
    private function maskRows(string $table, DocumentId $id, array $columns, array $expected): void
    {
        $rows = $this->connection->createQueryBuilder()->select('line_no', ...$columns)->from($table)
            ->where('extraction_id = :id')->setParameter('id', $id->value)
            ->executeQuery()->fetchAllAssociative();
        foreach ($rows as $row) {
            $lineNo  = (int) self::text($row['line_no'] ?? null);
            $changes = [];
            foreach ($columns as $column) {
                $value = $row[$column] ?? null;
                if (!is_string($value)) {
                    continue;
                }
                $rebuilt = $expected[$lineNo][$column] ?? PanMasker::text($value);
                if ($rebuilt !== $value) {
                    $changes[$column] = $rebuilt;
                }
            }
            if ($changes !== []) {
                $this->connection->update($table, $changes, ['extraction_id' => $id->value, 'line_no' => $lineNo]);
            }
        }
    }

    /**
     * Text cut to the column length, as the store writes it (null for anything else).
     */
    private static function cut(mixed $value, int $max): ?string
    {
        return is_string($value) ? mb_substr($value, 0, $max) : null;
    }

    /**
     * A database scalar as text ('' for anything else).
     */
    private static function text(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }
}
