<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Tests\Integration\Database;

use Doctrine\DBAL\Connection;
use Nowo\DocumentExtractKitBundle\Application\Auditor;
use Nowo\DocumentExtractKitBundle\Application\AutoApproval;
use Nowo\DocumentExtractKitBundle\Application\ExtractionChanges;
use Nowo\DocumentExtractKitBundle\Domain\Model\ActorId;
use Nowo\DocumentExtractKitBundle\Domain\Model\ExtractionStatus;
use Nowo\DocumentExtractKitBundle\Infrastructure\Dbal\DbalBudgetGuard;
use Nowo\DocumentExtractKitBundle\Infrastructure\Dbal\DbalExtractionStore;
use Nowo\DocumentExtractKitBundle\Infrastructure\Dbal\DbalWriteRunner;
use Nowo\DocumentExtractKitBundle\Tests\Fixtures\App\TestDatabase;
use Nowo\DocumentExtractKitBundle\Tests\Support\AutoApprovalTenantPolicy;
use Nowo\DocumentExtractKitBundle\Tests\Support\RecordingAuditSink;
use Nowo\DocumentExtractKitBundle\Tests\Support\RecordingEventDispatcher;
use Nowo\DocumentExtractKitBundle\Tests\Support\SequentialIdGenerator;
use Nowo\TransactionContract\ConcurrencyConflict;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;

/**
 * REQ-RUNTIME-003 with two connections on one database: the version-conditional update lets one of two reviewers
 * win, a retry key raced from two connections keeps one row, the daily cap holds across connections and, on a
 * server database, a row lock held by another transaction ends as a conflict rather than a silent overwrite.
 */
#[CoversClass(DbalExtractionStore::class)]
#[CoversClass(DbalBudgetGuard::class)]
#[CoversClass(DbalWriteRunner::class)]
final class ConcurrencyTest extends DatabaseTestCase
{
    private Connection $other;

    protected function setUp(): void
    {
        parent::setUp();
        $this->other = TestDatabase::connection();
    }

    protected function tearDown(): void
    {
        $this->other->close();
        parent::tearDown();
    }

    #[Test]
    public function oneOfTwoReviewersWinsTheSameVersion(): void
    {
        $this->store->insert(self::extraction(1, ExtractionStatus::PendingReview));
        $second = $this->storeOn($this->other);
        $seenA  = $this->store->find(self::id(1));
        $seenB  = $second->find(self::id(1));
        self::assertNotNull($seenA);
        self::assertNotNull($seenB);

        self::assertTrue($this->store->update(ExtractionChanges::apply($seenA, ['status' => ExtractionStatus::Approved], $this->clock->now()), $seenA->version));
        self::assertFalse($second->update(ExtractionChanges::apply($seenB, ['status' => ExtractionStatus::Rejected], $this->clock->now()), $seenB->version));

        self::assertSame(ExtractionStatus::Approved, $second->find(self::id(1))?->status);
    }

    #[Test]
    public function anAutomaticApprovalLosesToAReviewerOnAnotherConnection(): void
    {
        $this->store->insert(self::extraction(1, ExtractionStatus::PendingReview, extra: ['engine' => 'norma43', 'confidence' => 0.6, 'fieldConfidence' => ['total' => 1.0], 'payload' => ['total' => '10.00'], 'version' => 3]));
        $reviewer = $this->storeOn($this->other);
        $seen     = $reviewer->find(self::id(1));
        self::assertNotNull($seen);
        self::assertTrue($reviewer->update(ExtractionChanges::apply($seen, ['status' => ExtractionStatus::Rejected, 'reviewedBy' => new ActorId('bob')], $this->clock->now()), 3));

        $policy = new AutoApprovalTenantPolicy(['default']);
        $auto   = new AutoApproval($policy, self::settings(), $this->store, new SequentialIdGenerator(), new RecordingEventDispatcher(), new Auditor(new RecordingAuditSink()), $this->clock, true, ['receipt']);
        $stale  = self::extraction(1, ExtractionStatus::PendingReview, extra: ['engine' => 'norma43', 'confidence' => 0.6, 'fieldConfidence' => ['total' => 1.0], 'payload' => ['total' => '10.00'], 'version' => 3]);
        $result = $this->writer($this->connection)->write(static fn (): array => $auto->approve([$stale]));

        self::assertSame([], $result, 'the approval is conditional on the version it saw');
        $stored = $this->store->find(self::id(1));
        self::assertSame([ExtractionStatus::Rejected, false, 'bob'], [$stored?->status, $stored?->decidedAutomatically, $stored?->reviewedBy?->value]);

        $this->store->insert(self::extraction(2, ExtractionStatus::PendingReview, extra: ['engine' => 'norma43', 'confidence' => 0.6, 'fieldConfidence' => ['total' => 1.0], 'payload' => ['total' => '10.00']]));
        $fresh = $this->store->find(self::id(2));
        self::assertNotNull($fresh);
        self::assertCount(1, $this->writer($this->connection)->write(static fn (): array => $auto->approve([$fresh])));
        $approved = $reviewer->find(self::id(2));
        self::assertSame([ExtractionStatus::Approved, true, 'system:auto-approval'], [$approved?->status, $approved?->decidedAutomatically, $approved?->reviewedBy?->value]);
        self::assertEquals(self::at('2026-11-27 10:00:00'), $approved?->reopenUntil);
    }

    #[Test]
    public function aRetryKeyRacedFromTwoConnectionsKeepsOneRow(): void
    {
        $first  = $this->store->insert(self::extraction(1, extra: ['idempotencyKey' => 'k']));
        $second = $this->storeOn($this->other)->insert(self::extraction(2, extra: ['idempotencyKey' => 'k']));

        self::assertSame($first->id->value, $second->id->value);
        self::assertSame(1, TestDatabase::int($this->connection->fetchOne('SELECT COUNT(*) FROM nowo_document_extraction')));
    }

    #[Test]
    public function theDailyCapHoldsAcrossConnections(): void
    {
        $a = new DbalBudgetGuard($this->connection, $this->tables, self::settings(3, 100), $this->writer($this->connection), $this->clock);
        $b = new DbalBudgetGuard($this->other, $this->tables, self::settings(3, 100), $this->writer($this->other), $this->clock);

        $granted = 0;
        foreach ([$a, $b, $a, $b, $a, $b] as $guard) {
            $granted += $guard->reserve(self::budget())->granted ? 1 : 0;
        }

        self::assertSame(3, $granted);
        self::assertSame(3, TestDatabase::int($this->connection->fetchOne('SELECT calls FROM nowo_document_extract_usage')));
    }

    #[Test]
    public function aHeldRowLockEndsAsAConflict(): void
    {
        if (!TestDatabase::isServer()) {
            self::markTestSkipped('SQLite locks the whole file; the row-lock race needs MySQL, MariaDB or PostgreSQL.');
        }
        $guard = new DbalBudgetGuard($this->connection, $this->tables, self::settings(5, 100), $this->writer($this->connection), $this->clock);
        self::assertTrue($guard->reserve(self::budget())->granted);
        TestDatabase::shortLockWait($this->other);
        $blocked = new DbalBudgetGuard($this->other, $this->tables, self::settings(5, 100), $this->writer($this->other, 1), $this->clock);

        $this->connection->beginTransaction();
        $this->connection->executeStatement('UPDATE nowo_document_extract_usage SET calls = calls WHERE tenant = ?', ['default']);
        try {
            $blocked->reserve(self::budget());
            self::fail('Expected a conflict.');
        } catch (ConcurrencyConflict $conflict) {
            self::assertFalse($conflict->committed);
        } finally {
            $this->connection->rollBack();
        }

        self::assertTrue($blocked->reserve(self::budget())->granted, 'free again after the other transaction ends');
        self::assertSame(2, TestDatabase::int($this->connection->fetchOne('SELECT calls FROM nowo_document_extract_usage')));
    }
}
