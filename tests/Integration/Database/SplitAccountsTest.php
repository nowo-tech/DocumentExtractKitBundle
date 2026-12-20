<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Tests\Integration\Database;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Nowo\DocumentExtractKitBundle\Application\Auditor;
use Nowo\DocumentExtractKitBundle\Application\DocumentTypeRegistry;
use Nowo\DocumentExtractKitBundle\Application\EngineRegistry;
use Nowo\DocumentExtractKitBundle\Application\ExtractionChanges;
use Nowo\DocumentExtractKitBundle\Application\ExtractionPipeline;
use Nowo\DocumentExtractKitBundle\Application\PartyMatcher;
use Nowo\DocumentExtractKitBundle\Application\Settings;
use Nowo\DocumentExtractKitBundle\Domain\Extraction\EngineCandidate;
use Nowo\DocumentExtractKitBundle\Domain\Extraction\ExtractionInput;
use Nowo\DocumentExtractKitBundle\Domain\Model\Extraction;
use Nowo\DocumentExtractKitBundle\Domain\Model\ExtractionStatus;
use Nowo\DocumentExtractKitBundle\Domain\Model\SourceFile;
use Nowo\DocumentExtractKitBundle\Domain\Model\TenantId;
use Nowo\DocumentExtractKitBundle\Domain\Port\DocumentExtractorInterface;
use Nowo\DocumentExtractKitBundle\Domain\Port\EngineKind;
use Nowo\DocumentExtractKitBundle\Domain\Type\BankStatementType;
use Nowo\DocumentExtractKitBundle\Infrastructure\Config\ConfiguredConfigProvider;
use Nowo\DocumentExtractKitBundle\Infrastructure\Dbal\DbalExtractionStore;
use Nowo\DocumentExtractKitBundle\Infrastructure\Engine\Norma43Parser;
use Nowo\DocumentExtractKitBundle\Infrastructure\Support\NullPartyResolver;
use Nowo\DocumentExtractKitBundle\Infrastructure\Support\UuidV7IdGenerator;
use Nowo\DocumentExtractKitBundle\Tests\Fixtures\App\TestDatabase;
use Nowo\DocumentExtractKitBundle\Tests\Support\ConfigurableTenantPolicy;
use Nowo\DocumentExtractKitBundle\Tests\Support\RecordingAuditSink;
use Nowo\DocumentExtractKitBundle\Tests\Support\RecordingEventDispatcher;
use Nowo\DocumentExtractKitBundle\Tests\Support\RecordingQueue;
use Nowo\DocumentExtractKitBundle\Tests\Support\ScriptedBudgetGuard;
use Nowo\DocumentExtractKitBundle\Tests\Support\ScriptedExtractor;
use Nowo\DocumentExtractKitBundle\Tests\Support\TempDirSourceFileStore;
use Nowo\DocumentExtractKitBundle\Tests\Support\TempScratchFiles;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use UnexpectedValueException;

use function array_map;
use function dirname;
use function file_get_contents;
use function hash;
use function strlen;

/**
 * Norma 43 files with several accounts on a real database (Q-DX2-6): one sibling per further account with its own
 * movement rows, written once even when a run whose lease expired races the run that took the document over (two
 * connections), one row per part (unique key), re-uploads pointing at the earlier parts; card numbers never at rest.
 */
#[CoversClass(DbalExtractionStore::class)]
#[CoversClass(ExtractionPipeline::class)]
final class SplitAccountsTest extends DatabaseTestCase
{
    private Connection $other;

    private TempDirSourceFileStore $sources;

    protected function setUp(): void
    {
        parent::setUp();
        $this->other   = TestDatabase::connection();
        $this->sources = new TempDirSourceFileStore();
    }

    protected function tearDown(): void
    {
        $this->sources->cleanUp();
        $this->other->close();
        parent::tearDown();
    }

    #[Test]
    public function everyAccountOfTheFileIsStoredWithItsMovements(): void
    {
        $this->upload(1);

        self::assertSame(ExtractionStatus::PendingReview, $this->pipeline($this->connection, [new Norma43Parser()])->process(self::id(1)));

        $group = $this->store->splitGroup(new TenantId('default'), self::id(1));
        self::assertSame([1, 2, 3], array_map(static fn (Extraction $e): ?int => $e->splitPart, $group));
        self::assertSame([], $this->store->splitGroup(new TenantId('other'), self::id(1)), 'another tenant never sees the group');
        foreach ($group as $part) {
            self::assertSame(self::id(1)->value, $part->splitGroup?->value);
            self::assertSame('default/1', $part->source->reference);
            self::assertSame('default', $part->tenant->value);
            self::assertSame(ExtractionStatus::PendingReview, $part->status);
            self::assertSame('norma43', $part->engine);
            self::assertSame([], $part->payload, 'a group read is metadata only');
        }
        $usd = $this->store->find($group[1]->id);
        self::assertSame('USD', $usd?->payload['currency']);
        $movements = $this->connection->fetchAllAssociative('SELECT extraction_id FROM nowo_document_extraction_movement ORDER BY extraction_id, line_no');
        self::assertSame([self::id(1)->value, self::id(1)->value, $group[1]->id->value], array_map(static fn (array $r): mixed => $r['extraction_id'], $movements));
        // A re-upload of the same file finds the first part, never a sibling.
        self::assertSame(self::id(1)->value, $this->store->latestOfFile(new TenantId('default'), self::sha(), BankStatementType::NAME)?->id->value);
    }

    #[Test]
    public function aReUploadPointsEachPartAtTheEarlierOne(): void
    {
        $this->upload(1);
        $this->pipeline($this->connection, [new Norma43Parser()])->process(self::id(1));
        $earlier = $this->store->splitGroup(new TenantId('default'), self::id(1));
        $this->upload(2, duplicateOf: true);

        $this->pipeline($this->connection, [new Norma43Parser()])->process(self::id(2));

        $again = $this->store->splitGroup(new TenantId('default'), self::id(2));
        self::assertSame(array_map(static fn (Extraction $e): string => $e->id->value, $earlier), array_map(static fn (Extraction $e): ?string => $e->duplicateOf?->value, $again));
    }

    /**
     * The first run's lease expires during its engine call; maintenance re-queues the document and a second worker on
     * another connection takes it over and finishes. The first run's outcome write then loses: it adds no siblings.
     */
    #[Test]
    public function aRunThatLostItsLeaseNeverAddsSiblings(): void
    {
        $this->upload(1);
        $takeOver = $this->pipeline($this->other, [new Norma43Parser()]);
        $slow     = new ScriptedExtractor(Norma43Parser::NAME, EngineKind::Parser, [function (ExtractionInput $input) use ($takeOver): EngineCandidate {
            $claimed = $this->storeOn($this->other)->find($input->documentId);
            self::assertNotNull($claimed);
            $this->storeOn($this->other)->writeMetadata(ExtractionChanges::apply($claimed, ['status' => ExtractionStatus::Queued, 'claimedAt' => null], $this->clock->now()), $claimed->version);
            self::assertSame(ExtractionStatus::PendingReview, $takeOver->process($input->documentId));

            return (new Norma43Parser())->extract($input, new BankStatementType());
        }]);

        self::assertNull($this->pipeline($this->connection, [$slow])->process(self::id(1)));

        self::assertSame(3, TestDatabase::int($this->connection->fetchOne('SELECT COUNT(*) FROM nowo_document_extraction')));
        self::assertCount(3, $this->store->splitGroup(new TenantId('default'), self::id(1)));
    }

    #[Test]
    public function aPartIsStoredOnceAcrossConnections(): void
    {
        $this->store->insert(self::extraction(1, ExtractionStatus::PendingReview, extra: ['splitGroup' => self::id(1), 'splitPart' => 1]));
        $this->store->insert(self::extraction(2, ExtractionStatus::PendingReview, extra: ['splitGroup' => self::id(1), 'splitPart' => 2]));

        try {
            $this->storeOn($this->other)->insert(self::extraction(3, ExtractionStatus::PendingReview, extra: ['splitGroup' => self::id(1), 'splitPart' => 2]));
            self::fail('Expected the unique key to refuse a second part 2.');
        } catch (UniqueConstraintViolationException|UnexpectedValueException) {
            // PostgreSQL and SQLite raise the key violation; MySQL / MariaDB `INSERT IGNORE` stores nothing and the store refuses.
        }

        self::assertSame(2, TestDatabase::int($this->connection->fetchOne('SELECT COUNT(*) FROM nowo_document_extraction')));
    }

    #[Test]
    public function cardNumbersNeverReachStorageAndOldRowsAreMaskedWhenRead(): void
    {
        $payload = [
            'number'    => 'INV-2026-1',
            'lines'     => [['description' => 'Card 4111 1111 1111 1111', 'amount' => '1.00']],
            'movements' => [['date' => '2026-01-05', 'merchant' => 'Shop 5555555555554444', 'amount' => '9.00']],
        ];
        $this->store->insert(self::extraction(1, ExtractionStatus::PendingReview, extra: ['payload' => $payload]));

        $raw = $this->connection->fetchOne('SELECT payload FROM nowo_document_extraction');
        self::assertIsString($raw);
        self::assertStringNotContainsString('4111 1111 1111 1111', $raw);
        self::assertStringContainsString('**** **** **** 1111', $raw);
        self::assertSame('Card **** **** **** 1111', $this->connection->fetchOne('SELECT description FROM nowo_document_extraction_line'));
        // A card statement movement names the merchant: it is the movement row's description.
        self::assertSame('Shop ************4444', $this->connection->fetchOne('SELECT description FROM nowo_document_extraction_movement'));

        // A row written before 0.2 (card number in clear) is masked on the way out.
        $this->connection->executeStatement('UPDATE nowo_document_extraction SET payload = ?', ['{"number":"4111111111111111"}']);
        self::assertSame(['number' => '************1111'], $this->store->find(self::id(1))?->payload);
    }

    /**
     * @param list<DocumentExtractorInterface> $engines
     */
    private function pipeline(Connection $connection, array $engines): ExtractionPipeline
    {
        $scratch = new TempScratchFiles();

        return new ExtractionPipeline(
            $this->storeOn($connection),
            $this->sources,
            $scratch,
            new DocumentTypeRegistry([new BankStatementType()]),
            new EngineRegistry($engines),
            new Settings(new ConfiguredConfigProvider()),
            new ConfigurableTenantPolicy(),
            new ScriptedBudgetGuard(),
            new PartyMatcher(new NullPartyResolver()),
            new UuidV7IdGenerator(),
            $this->writer($connection),
            new RecordingQueue(),
            new RecordingEventDispatcher(),
            new Auditor(new RecordingAuditSink()),
            $this->clock,
        );
    }

    private function upload(int $number, bool $duplicateOf = false): void
    {
        $bytes = self::bytes();
        $this->store->insert(self::extraction($number, extra: [
            'documentType' => BankStatementType::NAME,
            'source'       => new SourceFile('default/' . $number, 'text/plain', strlen($bytes), self::sha(), 1),
            'duplicateOf'  => $duplicateOf ? self::id(1) : null,
        ]));
        $this->sources->seed('default/' . $number, $bytes);
    }

    private static function bytes(): string
    {
        return (string) file_get_contents(dirname(__DIR__, 2) . '/Fixtures/Files/norma43-multi.txt');
    }

    private static function sha(): string
    {
        return hash('sha256', self::bytes());
    }
}
