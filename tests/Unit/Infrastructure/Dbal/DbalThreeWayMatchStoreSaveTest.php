<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Tests\Unit\Infrastructure\Dbal;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\MySQLPlatform;
use Nowo\DocumentExtractKitBundle\Domain\Model\DocumentId;
use Nowo\DocumentExtractKitBundle\Domain\Model\TenantId;
use Nowo\DocumentExtractKitBundle\Domain\Model\ThreeWayMatch;
use Nowo\DocumentExtractKitBundle\Infrastructure\Dbal\DbalThreeWayMatchStore;
use Nowo\DocumentExtractKitBundle\Infrastructure\Dbal\TableNames;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

use function str_starts_with;

/**
 * ZNV-v-I1: the insert's row count is not trusted. MySQL with `MYSQL_ATTR_FOUND_ROWS` reports 1 for an
 * `ON DUPLICATE KEY UPDATE` on an existing row, so the update must run whatever the insert returns, or a refresh or a
 * decision would be dropped silently.
 */
#[CoversClass(DbalThreeWayMatchStore::class)]
final class DbalThreeWayMatchStoreSaveTest extends TestCase
{
    #[Test]
    public function theUpdateRunsEvenWhenTheInsertReportsARow(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('getDatabasePlatform')->willReturn(new MySQLPlatform());
        $connection->expects(self::once())->method('executeStatement')
            ->with(self::callback(static fn (string $sql): bool => str_starts_with($sql, 'INSERT INTO nowo_document_extraction_match ')))
            ->willReturn(1);
        $connection->expects(self::once())->method('update')
            ->with('nowo_document_extraction_match', self::callback(static fn (array $data): bool => $data['decision'] === 'proposed' && $data['result'] === '{"issues":[]}'), ['extraction_id' => '01936f2a-0000-7000-8000-000000000001', 'related_id' => '01936f2a-0000-7000-8000-000000000002', 'tenant' => 'acme'])
            ->willReturn(1);

        $match = ThreeWayMatch::pair(new TenantId('acme'), new DocumentId('01936f2a-0000-7000-8000-000000000002'), 'invoice', new DocumentId('01936f2a-0000-7000-8000-000000000001'), 'purchase_order', [], new DateTimeImmutable('2026-01-05 09:00:00'));
        (new DbalThreeWayMatchStore($connection, new TableNames()))->save($match);
    }
}
