<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Tests\Integration\Database;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManager;
use Nowo\DocumentExtractKitBundle\Application\Settings;
use Nowo\DocumentExtractKitBundle\Domain\Document\PartyKeys;
use Nowo\DocumentExtractKitBundle\Domain\Model\ActorId;
use Nowo\DocumentExtractKitBundle\Domain\Model\DocumentId;
use Nowo\DocumentExtractKitBundle\Domain\Model\Extraction;
use Nowo\DocumentExtractKitBundle\Domain\Model\ExtractionStatus;
use Nowo\DocumentExtractKitBundle\Domain\Model\SourceFile;
use Nowo\DocumentExtractKitBundle\Domain\Model\TenantId;
use Nowo\DocumentExtractKitBundle\Domain\Port\BudgetRequest;
use Nowo\DocumentExtractKitBundle\Domain\Port\EngineKind;
use Nowo\DocumentExtractKitBundle\Domain\Port\PayloadCipherInterface;
use Nowo\DocumentExtractKitBundle\Infrastructure\Config\ConfiguredConfigProvider;
use Nowo\DocumentExtractKitBundle\Infrastructure\Dbal\ConnectionOnlyRegistry;
use Nowo\DocumentExtractKitBundle\Infrastructure\Dbal\DbalExtractionStore;
use Nowo\DocumentExtractKitBundle\Infrastructure\Dbal\DbalWriteRunner;
use Nowo\DocumentExtractKitBundle\Infrastructure\Dbal\ExtractionRowMapper;
use Nowo\DocumentExtractKitBundle\Infrastructure\Dbal\TableNames;
use Nowo\DocumentExtractKitBundle\Tests\Fixtures\App\TestDatabase;
use Nowo\TransactionDoctrine\DoctrineTransactionRunner;
use Nowo\TransactionDoctrine\WriteUnit\WriteUnit;
use Nowo\TransactionDoctrine\WriteUnit\WriteUnitPolicy;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Symfony\Component\Clock\MockClock;

use function array_replace;
use function sprintf;
use function str_repeat;

/**
 * A fresh database per test (SQLite, or MySQL 8.4 / MariaDB 11.4 / PostgreSQL 17 through `NOWO_TEST_DATABASE_URL`)
 * with the bundle's tables (attribute mapping, prefix `nowo_`) and the DBAL store built by hand on a MockClock.
 */
abstract class DatabaseTestCase extends TestCase
{
    protected Connection $connection;

    protected EntityManager $entityManager;

    protected MockClock $clock;

    protected TableNames $tables;

    protected DbalExtractionStore $store;

    protected function setUp(): void
    {
        [$this->connection, $this->entityManager] = TestDatabase::fresh();
        $this->clock                              = new MockClock('2026-11-24 10:00:00', 'UTC');
        $this->tables                             = new TableNames();
        $this->store                              = $this->storeOn($this->connection);
    }

    protected function tearDown(): void
    {
        if (isset($this->connection)) {
            $this->connection->close();
        }
    }

    /**
     * A store on a connection, optionally encrypting the extracted data.
     */
    protected function storeOn(Connection $connection, ?PayloadCipherInterface $cipher = null): DbalExtractionStore
    {
        return new DbalExtractionStore($connection, $this->tables, new ExtractionRowMapper($cipher), self::partyKeys());
    }

    /**
     * The party keys of the tests (a test-only secret built at runtime).
     */
    protected static function partyKeys(): PartyKeys
    {
        return new PartyKeys(str_repeat('test-party-key-', 3));
    }

    /**
     * The bundle's write runner on a connection (as the extension builds it).
     */
    protected function writer(Connection $connection, int $attempts = 3): DbalWriteRunner
    {
        return new DbalWriteRunner(
            new WriteUnit(new ConnectionOnlyRegistry($connection), new WriteUnitPolicy($attempts), null, $this->clock),
            DoctrineTransactionRunner::forConnection($connection, 1),
        );
    }

    /**
     * Settings with daily caps.
     */
    protected static function settings(int $calls = 0, int $pages = 0): Settings
    {
        return new Settings(new ConfiguredConfigProvider($calls, $pages));
    }

    /**
     * A remote budget request.
     */
    protected static function budget(int $pages = 1, string $tenant = 'default'): BudgetRequest
    {
        return new BudgetRequest(new TenantId($tenant), self::id(1), new ActorId('alice'), [], 'anthropic', EngineKind::Remote, 'claude-x', $pages);
    }

    /**
     * A document id from a number.
     */
    protected static function id(int $number): DocumentId
    {
        return new DocumentId(sprintf('01936f2a-0000-7000-8000-%012d', $number));
    }

    /**
     * A UTC date.
     */
    protected static function at(string $time): DateTimeImmutable
    {
        return new DateTimeImmutable($time, new DateTimeZone('UTC'));
    }

    /**
     * An extraction.
     *
     * @param array<string, mixed> $extra further named arguments
     */
    protected static function extraction(int $number, ExtractionStatus $status = ExtractionStatus::Queued, string $tenant = 'default', string $uploader = 'alice', array $extra = []): Extraction
    {
        /** @var array<string, mixed> $arguments */
        $arguments = [
            'id'           => self::id($number),
            'tenant'       => new TenantId($tenant),
            'documentType' => 'receipt',
            'status'       => $status,
            'source'       => new SourceFile('default/' . $number, 'application/pdf', 100 + $number, str_repeat('a', 63) . ($number % 10), 1),
            'uploadedBy'   => new ActorId($uploader),
            'createdAt'    => self::at('2026-11-24 09:00:00')->modify('+' . $number . ' minutes'),
            'updatedAt'    => self::at('2026-11-24 09:00:00'),
        ];
        $arguments = array_replace($arguments, $extra);

        // Named arguments from an array: the overrides keep the constructor's own checks.
        return (new ReflectionClass(Extraction::class))->newInstanceArgs($arguments);
    }
}
