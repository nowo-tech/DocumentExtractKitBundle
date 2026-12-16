<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Tests\Integration\Database;

use Doctrine\DBAL\Driver\AbstractException;
use Doctrine\DBAL\Exception\DeadlockException;
use Doctrine\DBAL\Query;
use Doctrine\Persistence\ObjectManager;
use Doctrine\Persistence\ObjectRepository;
use InvalidArgumentException;
use Nowo\DocumentExtractKitBundle\Domain\Extraction\EngineUsage;
use Nowo\DocumentExtractKitBundle\Infrastructure\Dbal\ConnectionOnlyRegistry;
use Nowo\DocumentExtractKitBundle\Infrastructure\Dbal\DbalBudgetGuard;
use Nowo\DocumentExtractKitBundle\Infrastructure\Dbal\DbalSql;
use Nowo\DocumentExtractKitBundle\Infrastructure\Dbal\DbalWriteRunner;
use Nowo\DocumentExtractKitBundle\Infrastructure\Dbal\TableNames;
use Nowo\DocumentExtractKitBundle\Tests\Fixtures\App\TestDatabase;
use Nowo\TransactionContract\ConcurrencyConflict;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;

/**
 * The daily remote budget (caps, the atomic reservation, release) and the write runner (one transaction, deadlock
 * replay, conflict after the last attempt) on the test database.
 */
#[CoversClass(DbalBudgetGuard::class)]
#[CoversClass(DbalWriteRunner::class)]
#[CoversClass(ConnectionOnlyRegistry::class)]
#[CoversClass(DbalSql::class)]
#[CoversClass(TableNames::class)]
final class BudgetAndWritesTest extends DatabaseTestCase
{
    #[Test]
    public function theDailyCapsAreReservedAtomicallyAndReleased(): void
    {
        $guard = new DbalBudgetGuard($this->connection, $this->tables, self::settings(2, 5), $this->writer($this->connection), $this->clock);

        $first = $guard->reserve(self::budget(3));
        self::assertTrue($first->granted);
        self::assertSame('2026-11-24|3|default', $first->reservationId);
        $tooMany = $guard->reserve(self::budget(3));
        self::assertFalse($tooMany->granted);
        self::assertSame('tenant_day_quota', $tooMany->reason);
        self::assertEquals(self::at('2026-11-25 00:00:00'), $tooMany->retryAfter);
        self::assertTrue($guard->reserve(self::budget(2))->granted);
        self::assertSame('tenant_day_quota', $guard->reserve(self::budget(0))->reason, 'calls are used up');
        self::assertTrue($guard->reserve(self::budget(1, 'acme'))->granted, 'another tenant has its own day');

        $guard->settle($first->reservationId, new EngineUsage(1, 1));
        $guard->release($first->reservationId);
        self::assertSame([1, 2], $this->usage('default'));
        foreach (['', 'x|1|default', '2026-11-24|x|default', '2026-11-24|1|', '2026-11-24|1'] as $malformed) {
            $guard->release($malformed);
        }
        $guard->release('2026-11-24|9|default');
        self::assertSame([1, 2], $this->usage('default'), 'never below zero');

        $this->clock->modify('+1 day');
        self::assertTrue($guard->reserve(self::budget(5))->granted, 'a new UTC day starts empty');
    }

    #[Test]
    public function aZeroCapOrTooManyPagesIsRefusedWithoutWriting(): void
    {
        $none = new DbalBudgetGuard($this->connection, $this->tables, self::settings(0, 5), $this->writer($this->connection), $this->clock);
        self::assertSame('tenant_day_calls', $none->reserve(self::budget())->reason);
        $small  = new DbalBudgetGuard($this->connection, $this->tables, self::settings(5, 2), $this->writer($this->connection), $this->clock);
        $denied = $small->reserve(self::budget(3));
        self::assertSame('tenant_day_pages', $denied->reason);
        self::assertEquals(self::at('2026-11-25 00:00:00'), $denied->retryAfter);
        self::assertSame(0, TestDatabase::int($this->connection->fetchOne('SELECT COUNT(*) FROM nowo_document_extract_usage')));
    }

    #[Test]
    public function aDeadlockIsReplayedThenReportedAsAConflict(): void
    {
        $writer   = $this->writer($this->connection, 2);
        $attempts = 0;
        $result   = $writer->write(function () use (&$attempts): string {
            ++$attempts;
            $this->connection->insert('nowo_document_extract_usage', ['tenant' => 't' . $attempts, 'usage_day' => '2026-11-24', 'calls' => 1, 'pages' => 1]);
            if ($attempts === 1) {
                throw self::deadlock();
            }

            return 'done';
        });
        self::assertSame('done', $result);
        self::assertSame(['t2'], $this->connection->fetchFirstColumn('SELECT tenant FROM nowo_document_extract_usage'), 'the failed attempt was rolled back');

        $conflict = null;
        try {
            $writer->write(static fn (): mixed => throw self::deadlock());
        } catch (ConcurrencyConflict $caught) {
            $conflict = $caught;
        }
        self::assertSame(2, $conflict->attempts);
        self::assertFalse($conflict->committed);
        self::assertSame(1, $conflict->retryAfterSeconds());

        $this->expectException(RuntimeException::class);
        $writer->write(static fn (): mixed => throw new RuntimeException('Not transient.'));
    }

    #[Test]
    public function theRegistryOnlyKnowsTheConnection(): void
    {
        $registry = new ConnectionOnlyRegistry($this->connection);

        self::assertSame('nowo_document_extract_kit', $registry->getDefaultConnectionName());
        self::assertSame($this->connection, $registry->getConnection());
        self::assertSame($this->connection, $registry->getConnection('anything'));
        self::assertSame(['nowo_document_extract_kit' => $this->connection], $registry->getConnections());
        self::assertSame(['nowo_document_extract_kit' => 'nowo_document_extract_kit'], $registry->getConnectionNames());
        self::assertSame('nowo_document_extract_kit', $registry->getDefaultManagerName());
        self::assertSame([], $registry->getManagers());
        self::assertSame([], $registry->getManagerNames());
        self::assertNull($registry->getManagerForClass(self::class));
        foreach ([static fn (): ObjectManager => $registry->getManager(), static fn (): ObjectManager => $registry->resetManager(), static fn (): ObjectRepository => $registry->getRepository(self::class)] as $call) {
            try {
                $call();
                self::fail('Expected no manager.');
            } catch (InvalidArgumentException $exception) {
                self::assertStringContainsString('has no entity manager', $exception->getMessage());
            }
        }
    }

    /**
     * @return array{int, int} calls and pages of the tenant's day
     */
    private function usage(string $tenant): array
    {
        $row = $this->connection->fetchAssociative('SELECT calls, pages FROM nowo_document_extract_usage WHERE tenant = ?', [$tenant]);
        self::assertIsArray($row);

        return [TestDatabase::int($row['calls']), TestDatabase::int($row['pages'])];
    }

    private static function deadlock(): DeadlockException
    {
        return new DeadlockException(new class('Deadlock found.', '40001') extends AbstractException {
        }, new Query('UPDATE x', [], []));
    }
}
