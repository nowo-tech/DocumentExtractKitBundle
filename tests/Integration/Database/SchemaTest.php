<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Tests\Integration\Database;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Platforms\MariaDBPlatform;
use Doctrine\DBAL\Platforms\MySQL80Platform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\LoadClassMetadataEventArgs;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\Tools\SchemaTool;
use Doctrine\Persistence\Mapping\RuntimeReflectionService;
use Nowo\DocumentExtractKitBundle\Domain\Model\SubjectRef;
use Nowo\DocumentExtractKitBundle\Infrastructure\Dbal\DbalBudgetGuard;
use Nowo\DocumentExtractKitBundle\Infrastructure\Doctrine\Entity\DocumentExtraction;
use Nowo\DocumentExtractKitBundle\Infrastructure\Doctrine\Entity\DocumentExtractionLine;
use Nowo\DocumentExtractKitBundle\Infrastructure\Doctrine\Entity\DocumentExtractionMatch;
use Nowo\DocumentExtractKitBundle\Infrastructure\Doctrine\Entity\DocumentExtractionMovement;
use Nowo\DocumentExtractKitBundle\Infrastructure\Doctrine\Entity\DocumentExtractionOrderKey;
use Nowo\DocumentExtractKitBundle\Infrastructure\Doctrine\Entity\DocumentExtractionPartyKey;
use Nowo\DocumentExtractKitBundle\Infrastructure\Doctrine\Entity\DocumentExtractionSubject;
use Nowo\DocumentExtractKitBundle\Infrastructure\Doctrine\Entity\DocumentExtractUsage;
use Nowo\DocumentExtractKitBundle\Infrastructure\Doctrine\SchemaMetadataListener;
use Nowo\DocumentExtractKitBundle\Tests\Fixtures\App\TestDatabase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use stdClass;

use function array_keys;
use function sort;
use function str_repeat;

/**
 * The read-only mapping: XML and attributes describe the same prefixed tables, the entities read the rows the DBAL
 * store writes, and on MySQL / MariaDB the exact-key columns get a binary NO PAD collation.
 */
#[CoversClass(SchemaMetadataListener::class)]
#[CoversClass(DocumentExtraction::class)]
#[CoversClass(DocumentExtractionLine::class)]
#[CoversClass(DocumentExtractionMatch::class)]
#[CoversClass(DocumentExtractionOrderKey::class)]
#[CoversClass(DocumentExtractionMovement::class)]
#[CoversClass(DocumentExtractionPartyKey::class)]
#[CoversClass(DocumentExtractionSubject::class)]
#[CoversClass(DocumentExtractUsage::class)]
final class SchemaTest extends DatabaseTestCase
{
    #[Test]
    public function theAttributeMappingDescribesThePrefixedTables(): void
    {
        self::assertSame(['document_extract_usage', 'document_extraction', 'document_extraction_line', 'document_extraction_match', 'document_extraction_movement', 'document_extraction_order_key', 'document_extraction_party_key', 'document_extraction_subject'], array_keys($this->describe($this->schema(''))));
        self::assertSame('acme_document_extraction', array_keys($this->describe($this->schema('acme_')))[1]);
        $tables = $this->describe($this->schema('nowo_'));
        self::assertSame(['nowo_document_extract_usage', 'nowo_document_extraction', 'nowo_document_extraction_line', 'nowo_document_extraction_match', 'nowo_document_extraction_movement', 'nowo_document_extraction_order_key', 'nowo_document_extraction_party_key', 'nowo_document_extraction_subject'], array_keys($tables));
        self::assertContains('unique nowo_document_extraction_retry_key(tenant,uploaded_by,idempotency_key)', $tables['nowo_document_extraction']);
        self::assertContains('index nowo_document_extraction_list(tenant,status,created_at)', $tables['nowo_document_extraction']);
    }

    #[Test]
    public function theEntitiesReadTheRowsTheStoreWrites(): void
    {
        $this->store->insert(self::extraction(1, extra: [
            'payload'  => ['merchant' => ['tax_id' => 'B12345674'], 'lines' => [['description' => 'Coffee', 'amount' => '1.20']], 'movements' => [['date' => '2026-01-05', 'amount' => '-3.00']]],
            'subjects' => [new SubjectRef('customer', '7')],
        ]));
        (new DbalBudgetGuard($this->connection, $this->tables, self::settings(5, 5), $this->writer($this->connection), $this->clock))->reserve(self::budget(2));

        $em         = $this->entityManager;
        $extraction = $em->find(DocumentExtraction::class, self::id(1)->value);
        self::assertInstanceOf(DocumentExtraction::class, $extraction);
        self::assertSame(['default', 'receipt', 'queued', 1, 'alice'], [$extraction->tenant, $extraction->documentType, $extraction->status, $extraction->version, $extraction->uploadedBy]);
        self::assertEquals(self::at('2026-11-24 09:01:00'), $extraction->createdAt);
        $line = $em->getRepository(DocumentExtractionLine::class)->findOneBy([]);
        self::assertInstanceOf(DocumentExtractionLine::class, $line);
        self::assertSame(['Coffee', 1], [$line->description, $line->lineNo]);
        $movement = $em->getRepository(DocumentExtractionMovement::class)->findOneBy([]);
        self::assertInstanceOf(DocumentExtractionMovement::class, $movement);
        self::assertSame('2026-01-05', $movement->bookingDate?->format('Y-m-d'));
        self::assertCount(1, $em->getRepository(DocumentExtractionPartyKey::class)->findAll());
        $subject = $em->getRepository(DocumentExtractionSubject::class)->findOneBy([]);
        self::assertSame(['customer', '7'], [$subject?->subjectType, $subject?->subjectId]);
        // The usage entity has a date in its key, which the ORM cannot hydrate (it maps the table only): read by DQL scalars.
        $usage = $em->createQuery('SELECT u.calls, u.pages FROM ' . DocumentExtractUsage::class . ' u')->getScalarResult();
        self::assertIsArray($usage[0] ?? null);
        self::assertSame([1, 2], [TestDatabase::int($usage[0]['calls'] ?? null), TestDatabase::int($usage[0]['pages'] ?? null)]);
    }

    #[Test]
    public function theEntitiesAreConstructible(): void
    {
        $at         = new DateTimeImmutable('2026-11-24');
        $extraction = new DocumentExtraction('id', 't', 'receipt', 'queued', 1, 'ref', 'application/pdf', 1, str_repeat('a', 64), 1, 'alice', null, null, null, null, null, null, null, null, null, 0, null, null, null, null, null, null, $at, $at, null, null, null, null, null, null, null);
        self::assertSame('alice', $extraction->uploadedBy);
        self::assertSame(2, (new DocumentExtractionLine('id', 2, 't', null, null, null, null, '1.0000'))->lineNo);
        self::assertSame($at, (new DocumentExtractionMovement('id', 1, 't', $at, null, null, null, null, null))->bookingDate);
        self::assertSame('k', (new DocumentExtractionPartyKey('id', 'k', 'k1', 't'))->partyKey);
        self::assertSame('7', (new DocumentExtractionSubject('id', 'customer', '7', 't'))->subjectId);
        self::assertSame('rel', (new DocumentExtractionMatch('id', 'rel', 't', 'invoice', 'purchase_order', 'proposed', '{}', null, $at, $at))->relatedId);
        self::assertSame('k', (new DocumentExtractionOrderKey('id', 't', 'invoice', 'k'))->orderKey);
        self::assertSame(3, (new DocumentExtractUsage('t', $at, 3, 4))->calls);
    }

    #[Test]
    public function mysqlAndMariadbGetBinaryNoPadCollationsOnExactKeys(): void
    {
        foreach ([MySQL80Platform::class => 'utf8mb4_0900_bin', MariaDBPlatform::class => 'utf8mb4_nopad_bin'] as $platform => $collation) {
            $metadata = $this->load(DocumentExtraction::class, new $platform());
            self::assertSame('nowo_document_extraction', $metadata->getTableName());
            self::assertSame(['charset' => 'utf8mb4', 'collation' => $collation], $metadata->fieldMappings['tenant']->options);
            self::assertSame(['charset' => 'utf8mb4', 'collation' => $collation], $metadata->fieldMappings['idempotencyKey']->options);
            self::assertNull($metadata->fieldMappings['payload']->options);
            self::assertArrayHasKey('nowo_document_extraction_retry_key', $metadata->table['uniqueConstraints'] ?? []);
        }
        $sqlite = $this->load(DocumentExtraction::class, new SQLitePlatform());
        self::assertNull($sqlite->fieldMappings['tenant']->options);
        $usage = $this->load(DocumentExtractUsage::class, new MySQL80Platform());
        self::assertSame('nowo_document_extract_usage', $usage->getTableName());
        self::assertArrayNotHasKey('indexes', $usage->table);
    }

    #[Test]
    public function foreignEntitiesAreLeftAlone(): void
    {
        $metadata = new ClassMetadata(stdClass::class);
        $metadata->setPrimaryTable(['name' => 'host_table']);
        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects(self::never())->method('getConnection');

        (new SchemaMetadataListener('nowo_'))->loadClassMetadata(new LoadClassMetadataEventArgs($metadata, $em));

        self::assertSame('host_table', $metadata->getTableName());
    }

    /**
     * Runs the listener on fresh XML metadata of a class for a platform.
     *
     * @param class-string $class
     *
     * @return ClassMetadata<object>
     */
    private function load(string $class, AbstractPlatform $platform): ClassMetadata
    {
        $metadata = new ClassMetadata($class);
        $metadata->initializeReflection(new RuntimeReflectionService());
        $this->entityManager->getConfiguration()->getMetadataDriverImpl()?->loadMetadataForClass($class, $metadata);
        $connection = $this->createStub(Connection::class);
        $connection->method('getDatabasePlatform')->willReturn($platform);
        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('getConnection')->willReturn($connection);

        (new SchemaMetadataListener('nowo_'))->loadClassMetadata(new LoadClassMetadataEventArgs($metadata, $em));

        return $metadata;
    }

    private function schema(string $prefix): Schema
    {
        $em = TestDatabase::entityManager($this->connection, $prefix);

        return (new SchemaTool($em))->getSchemaFromMetadata($em->getMetadataFactory()->getAllMetadata());
    }

    /**
     * Tables => sorted column, index and key descriptions.
     *
     * @return array<string, list<string>>
     */
    private function describe(Schema $schema): array
    {
        $out = [];
        foreach ($schema->getTables() as $table) {
            $lines = [];
            foreach ($table->getColumns() as $column) {
                $lines[] = 'column ' . $column->getName() . ' ' . $column->getType()::class . ' ' . (int) $column->getLength() . ' ' . ($column->getNotnull() ? 'not null' : 'null') . ' ' . (int) $column->getPrecision() . ',' . $column->getScale();
            }
            foreach ($table->getIndexes() as $index) {
                $lines[] = ($index->isPrimary() ? 'primary' : ($index->isUnique() ? 'unique ' . $index->getName() : 'index ' . $index->getName())) . '(' . implode(',', $index->getColumns()) . ')';
            }
            sort($lines);
            $out[$table->getName()] = $lines;
        }
        ksort($out);

        return $out;
    }
}
