<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Tests\Integration\Database;

use Doctrine\DBAL\Connection;
use Nowo\DocumentExtractKitBundle\Application\Auditor;
use Nowo\DocumentExtractKitBundle\Application\ExtractionChanges;
use Nowo\DocumentExtractKitBundle\Application\ThreeWayMatcher;
use Nowo\DocumentExtractKitBundle\Domain\Model\ActorId;
use Nowo\DocumentExtractKitBundle\Domain\Model\DocumentId;
use Nowo\DocumentExtractKitBundle\Domain\Model\ExtractionStatus;
use Nowo\DocumentExtractKitBundle\Domain\Model\MatchDecision;
use Nowo\DocumentExtractKitBundle\Domain\Model\TenantId;
use Nowo\DocumentExtractKitBundle\Domain\Model\ThreeWayMatch;
use Nowo\DocumentExtractKitBundle\Domain\Port\ExtractionStoreInterface;
use Nowo\DocumentExtractKitBundle\Domain\Port\WriteRunnerInterface;
use Nowo\DocumentExtractKitBundle\Domain\Support\PanMasker;
use Nowo\DocumentExtractKitBundle\Infrastructure\Dbal\DbalCardMasker;
use Nowo\DocumentExtractKitBundle\Infrastructure\Dbal\DbalThreeWayMatchStore;
use Nowo\DocumentExtractKitBundle\Infrastructure\Dbal\ExtractionRowMapper;
use Nowo\DocumentExtractKitBundle\Infrastructure\Dbal\TableNames;
use Nowo\DocumentExtractKitBundle\Tests\Fixtures\App\TestDatabase;
use Nowo\DocumentExtractKitBundle\Tests\Fixtures\App\TestPayloadCipher;
use Nowo\DocumentExtractKitBundle\Tests\Support\RecordingAuditSink;
use Nowo\DocumentExtractKitBundle\Tests\Support\RecordingLogger;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Process\Process;

use function array_map;
use function array_values;
use function dirname;
use function hrtime;
use function is_int;
use function is_string;
use function json_encode;
use function mb_substr;
use function str_contains;
use function str_repeat;

use const PHP_BINARY;

/**
 * The three-way match tables (0.2.1, S8) and the rewrite of card numbers stored before 0.2 (ZNT-I1) on every
 * supported database.
 */
#[CoversClass(DbalThreeWayMatchStore::class)]
#[CoversClass(DbalCardMasker::class)]
#[CoversClass(ExtractionRowMapper::class)]
final class ThreeWayMatchAndCardsTest extends DatabaseTestCase
{
    private const CARD = '4111111111111111';

    #[Test]
    public function proposalsAndOrderKeysAreStoredPerTenant(): void
    {
        $matches = new DbalThreeWayMatchStore($this->connection, $this->tables);
        $tenant  = new TenantId('default');
        $other   = new TenantId('other');

        $matches->writeOrderKey($tenant, self::id(1), 'invoice', 'k1');
        $matches->writeOrderKey($tenant, self::id(2), 'purchase_order', 'k1');
        $matches->writeOrderKey($other, self::id(3), 'invoice', 'k1');
        self::assertSame('k1', $matches->orderKeyOf($tenant, self::id(1)));
        self::assertNull($matches->orderKeyOf($other, self::id(1)));
        self::assertSame([self::id(1)->value, self::id(2)->value], array_map(static fn (DocumentId $id): string => $id->value, $matches->withOrderKey($tenant, 'k1', 5)));
        self::assertCount(1, $matches->withOrderKey($tenant, 'k1', 1));
        $matches->writeOrderKey($tenant, self::id(2), 'purchase_order', 'k2');
        self::assertSame('k2', $matches->orderKeyOf($tenant, self::id(2)));
        $matches->writeOrderKey($tenant, self::id(2), 'purchase_order', null);
        self::assertNull($matches->orderKeyOf($tenant, self::id(2)));

        $now   = $this->clock->now();
        $match = ThreeWayMatch::pair($tenant, self::id(2), 'invoice', self::id(1), 'purchase_order', [['code' => 'not_ordered', 'line' => 4, 'related_line' => null]], $now);
        $matches->save($match);
        $matches->save($match->decided(MatchDecision::Confirmed, $now));
        $found = $matches->find($tenant, self::id(2), self::id(1));
        self::assertNotNull($found);
        self::assertSame([self::id(1)->value, 'purchase_order', 'invoice', MatchDecision::Confirmed], [$found->extractionId->value, $found->extractionType, $found->relatedType, $found->decision]);
        self::assertSame([['code' => 'not_ordered', 'line' => null, 'related_line' => 4]], $found->issues);
        self::assertEquals($now, $found->decidedAt);
        self::assertEquals($now, $found->createdAt);
        self::assertNull($matches->find($other, self::id(1), self::id(2)), 'tenant-scoped');
        self::assertCount(1, $matches->matchesOf($tenant, self::id(1)));
        self::assertCount(1, $matches->matchesOf($tenant, self::id(2)));
        self::assertSame([], $matches->matchesOf($other, self::id(1)));

        $this->connection->update($this->tables->match(), ['result' => 'not json', 'decision' => 'evil'], ['extraction_id' => self::id(1)->value]);
        $broken = $matches->find($tenant, self::id(1), self::id(2));
        self::assertSame([[], MatchDecision::Proposed], [$broken?->issues, $broken?->decision], 'a corrupt row reads as an open proposal without issues');

        $matches->delete($other, self::id(1), self::id(2));
        self::assertNotNull($matches->find($tenant, self::id(1), self::id(2)));
        $matches->delete($tenant, self::id(2), self::id(1));
        self::assertNull($matches->find($tenant, self::id(1), self::id(2)));
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function races(): iterable
    {
        yield 'a stored pair saved again by both' => [true];
        yield 'a new pair saved by both' => [false];
    }

    /**
     * ZNV-I5: a line row written before 0.2 cut the description at 500 characters, through a card number. What is left
     * of it fails the Luhn check, so it is rebuilt from the masked payload, cut the same way; a row without a payload
     * line is masked as stored.
     */
    #[Test]
    public function aCardNumberCutByTheLineLengthIsRebuiltFromTheMaskedPayload(): void
    {
        $long = str_repeat('x', 485) . ' ' . self::CARD;
        $this->store->insert(self::extraction(1, ExtractionStatus::PendingReview, extra: ['payload' => ['lines' => [['description' => 'x', 'amount' => '1.00'], ['description' => 'y', 'amount' => '1.00']], 'movements' => [['description' => 'z', 'amount' => '1.00']]]]));
        $this->connection->update($this->tables->extraction(), ['payload' => json_encode(['lines' => [['description' => $long]], 'movements' => [['description' => 'z', 'amount' => '1.00']]])], ['id' => self::id(1)->value]);
        $this->connection->update($this->tables->line(), ['description' => mb_substr($long, 0, 500)], ['extraction_id' => self::id(1)->value, 'line_no' => 1]);
        $this->connection->update($this->tables->line(), ['description' => 'Card ' . self::CARD], ['extraction_id' => self::id(1)->value, 'line_no' => 2]);
        self::assertSame(mb_substr($long, 0, 500), PanMasker::text(mb_substr($long, 0, 500)), 'the cut digits alone are not masked');
        $masker = new DbalCardMasker($this->connection, $this->tables, new ExtractionRowMapper(), $this->writer($this->connection), new RecordingLogger());

        self::assertSame(1, $masker->batch(10)['masked']);
        $rows = $this->connection->fetchFirstColumn('SELECT description FROM ' . $this->tables->line() . ' WHERE extraction_id = ? ORDER BY line_no', [self::id(1)->value]);
        self::assertSame([mb_substr(str_repeat('x', 485) . ' ************1111', 0, 500), 'Card ************1111'], $rows);
        self::assertSame(['z', null], array_values((array) $this->connection->fetchAssociative('SELECT description, reference FROM ' . $this->tables->movement() . ' WHERE extraction_id = ?', [self::id(1)->value])), 'an empty column is left alone');
    }

    /**
     * ZNV-L3 with two connections: while another transaction holds its save of the same pair, this write unit saves
     * the pair too. It waits for the other one and then writes its own version instead of failing on the key. With the
     * 0.2.1 draft's delete-then-insert, the second delete on PostgreSQL waited, then did not see the row the first had
     * inserted, and its insert raised a unique violation that failed the whole write unit.
     */
    #[Test]
    #[DataProvider('races')]
    public function twoWriteUnitsSavingTheSamePairBothSucceed(bool $stored): void
    {
        if (!TestDatabase::isServer()) {
            self::markTestSkipped('SQLite locks the whole file; the race needs MySQL, MariaDB or PostgreSQL.');
        }
        $matches = new DbalThreeWayMatchStore($this->connection, $this->tables);
        $tenant  = new TenantId('default');
        if ($stored) {
            $matches->save(ThreeWayMatch::pair($tenant, self::id(1), 'purchase_order', self::id(2), 'invoice', [], $this->clock->now()));
        }
        $child = new Process([PHP_BINARY, dirname(__DIR__, 2) . '/Fixtures/bin/save-match.php', self::id(1)->value, self::id(2)->value, '1500']);
        $child->setTimeout(30);
        $child->start();
        try {
            $child->waitUntil(static fn (string $type, string $output): bool => str_contains($output, 'saved'));
            self::assertTrue($child->isRunning(), 'the other writer holds its transaction: ' . $child->getErrorOutput());
            $mine = ThreeWayMatch::pair($tenant, self::id(1), 'purchase_order', self::id(2), 'invoice', [['code' => 'price_mismatch', 'line' => 1, 'related_line' => 1]], $this->clock->now());
            // Waits for the other transaction's row until it commits, then writes this version.
            $start = hrtime(true);
            $this->writer($this->connection)->write(static function () use ($matches, $mine): bool {
                $matches->save($mine);

                return true;
            });
            self::assertGreaterThan(0.5, (hrtime(true) - $start) / 1e9, 'this write waited for the other one');
        } finally {
            self::assertSame(0, $child->wait(), $child->getErrorOutput());
        }
        self::assertStringContainsString('committed', $child->getOutput());

        self::assertSame(1, TestDatabase::int($this->connection->fetchOne('SELECT COUNT(*) FROM ' . $this->tables->match())));
        self::assertSame(['price_mismatch'], array_map(static fn (array $i): string => $i['code'], $matches->find($tenant, self::id(1), self::id(2))->issues ?? []), 'the later writer wins');
    }

    #[Test]
    public function theMatcherRunsOnTheDatabaseAndErasingOrPurgingADocumentDropsItsRows(): void
    {
        $matches  = new DbalThreeWayMatchStore($this->connection, $this->tables);
        $matcher  = new ThreeWayMatcher($this->store, $matches, $this->writer($this->connection), new Auditor(new RecordingAuditSink()), $this->clock, true, keySecret: 'test-order-key-test-order-key-test-order-key-');
        $supplier = ['name' => 'Acme', 'tax_id' => 'B12345674'];
        $order    = $this->store->insert(self::extraction(1, ExtractionStatus::PendingReview, extra: ['documentType' => 'purchase_order', 'payload' => ['number' => 'PO-1', 'supplier' => $supplier, 'lines' => [['description' => 'Widget', 'quantity' => '2', 'unit_price' => '1.00']]]]));
        $invoice  = $this->store->insert(self::extraction(2, ExtractionStatus::PendingReview, extra: ['documentType' => 'invoice', 'payload' => ['order_number' => 'PO-1', 'issuer' => $supplier, 'lines' => [['description' => 'Widget', 'quantity' => '3', 'unit_price' => '1.00']]]]));
        $note     = $this->store->insert(self::extraction(3, ExtractionStatus::Approved, extra: ['documentType' => 'delivery_note', 'payload' => ['order_number' => 'po1', 'supplier' => $supplier, 'lines' => [['description' => 'Widget', 'quantity' => '2']]]]));
        foreach ([$order, $invoice, $note] as $doc) {
            $matcher->refresh($doc);
        }
        self::assertCount(2, $matcher->matchesFor(new TenantId('default'), $invoice));
        self::assertSame(['quantity_mismatch'], array_map(static fn (array $i): string => $i['code'], $matches->find(new TenantId('default'), $order->id, $invoice->id)->issues ?? []));
        $matcher->decide(new TenantId('default'), $invoice->id, 1, new ActorId('bob'), $order->id, MatchDecision::Confirmed);

        $purged = ExtractionChanges::apply($invoice, ['dataPurgedAt' => $this->clock->now()], $this->clock->now());
        self::assertTrue($this->store->writeMetadata($purged, 1, ExtractionStoreInterface::DATA_FIELDS));
        self::assertNull($matches->orderKeyOf(new TenantId('default'), $invoice->id));
        self::assertCount(1, $matches->matchesOf(new TenantId('default'), $order->id), 'only the order and the delivery note');
        $this->store->delete($note->id);
        self::assertSame([], $matches->matchesOf(new TenantId('default'), $order->id));
        self::assertNotNull($matches->orderKeyOf(new TenantId('default'), $order->id));
    }

    #[Test]
    public function cardNumbersStoredBefore02AreRewrittenMaskedOnce(): void
    {
        $this->store->insert(self::extraction(1, ExtractionStatus::PendingReview, extra: ['payload' => ['lines' => [['description' => 'x', 'amount' => '1.00']], 'movements' => [['description' => 'y', 'reference' => 'z', 'amount' => '1.00']]]]));
        $this->store->insert(self::extraction(2, ExtractionStatus::PendingReview, extra: ['payload' => ['note' => 'clean']]));
        $this->store->insert(self::extraction(3, ExtractionStatus::Queued));
        $this->store->insert(self::extraction(4, ExtractionStatus::PendingReview, 'other', extra: ['payload' => ['note' => 'x']]));
        $this->store->insert(self::extraction(5, ExtractionStatus::PendingReview, extra: ['payload' => ['note' => 'x']]));
        $this->connection->update($this->tables->extraction(), ['payload' => json_encode(['lines' => [['description' => 'Card ' . self::CARD]], 'movements' => [['description' => 'Paid ' . self::CARD, 'reference' => self::CARD]]])], ['id' => self::id(1)->value]);
        $this->connection->update($this->tables->line(), ['description' => 'Card ' . self::CARD], ['extraction_id' => self::id(1)->value]);
        $this->connection->update($this->tables->movement(), ['description' => 'Paid ' . self::CARD, 'reference' => self::CARD], ['extraction_id' => self::id(1)->value]);
        $this->connection->update($this->tables->extraction(), ['payload' => json_encode(['note' => self::CARD])], ['id' => self::id(4)->value]);
        $this->connection->update($this->tables->extraction(), ['payload' => '{broken'], ['id' => self::id(5)->value]);
        $logger = new RecordingLogger();
        $masker = new DbalCardMasker($this->connection, $this->tables, new ExtractionRowMapper(), $this->writer($this->connection), $logger);

        self::assertSame(['scanned' => 4, 'masked' => 2, 'unchanged' => 1, 'skipped' => 0, 'unreadable' => 1, 'last' => self::id(5)->value], $masker->batch(10, dryRun: true));
        self::assertStringContainsString(self::CARD, $this->column('payload', 1), 'a dry run writes nothing');
        self::assertSame(['scanned' => 1, 'masked' => 1, 'unchanged' => 0, 'skipped' => 0, 'unreadable' => 0, 'last' => self::id(4)->value], $masker->batch(10, tenant: new TenantId('other'), dryRun: true));

        self::assertSame(['scanned' => 2, 'masked' => 1, 'unchanged' => 1, 'skipped' => 0, 'unreadable' => 0, 'last' => self::id(2)->value], $masker->batch(2));
        $payload = $this->column('payload', 1);
        self::assertStringNotContainsString(self::CARD, $payload);
        self::assertStringContainsString('1111', $payload);
        self::assertSame(1, (int) $this->column('version', 1), 'the version is not raised');
        self::assertSame('Card ************1111', $this->connection->fetchOne('SELECT description FROM ' . $this->tables->line() . ' WHERE extraction_id = ?', [self::id(1)->value]));
        self::assertSame(['Paid ************1111', '************1111'], array_values((array) $this->connection->fetchAssociative('SELECT description, reference FROM ' . $this->tables->movement() . ' WHERE extraction_id = ?', [self::id(1)->value])));
        self::assertSame(['scanned' => 2, 'masked' => 1, 'unchanged' => 0, 'skipped' => 0, 'unreadable' => 1, 'last' => self::id(5)->value], $masker->batch(5, self::id(2)->value), 'resumed after the last id');
        self::assertSame(['scanned' => 4, 'masked' => 0, 'unchanged' => 3, 'skipped' => 0, 'unreadable' => 1, 'last' => self::id(5)->value], $masker->batch(10), 'a second run changes nothing');
        self::assertSame(['scanned' => 0, 'masked' => 0, 'unchanged' => 0, 'skipped' => 0, 'unreadable' => 0, 'last' => null], $masker->batch(10, self::id(5)->value));
        foreach ($logger->records as $record) {
            self::assertArrayNotHasKey('last', $record[2], 'counts only');
        }
    }

    #[Test]
    public function aRowChangedMeanwhileIsSkippedAndEncryptedRowsAreEncryptedAgain(): void
    {
        $cipher = new TestPayloadCipher();
        $store  = $this->storeOn($this->connection, $cipher);
        $store->insert(self::extraction(1, ExtractionStatus::PendingReview, extra: ['payload' => ['note' => 'x']]));
        $store->insert(self::extraction(2, ExtractionStatus::PendingReview, extra: ['payload' => ['note' => 'x']]));
        foreach ([1, 2] as $n) {
            $this->connection->update($this->tables->extraction(), ['payload' => $cipher->encrypt(new TenantId('default'), self::id($n), (string) json_encode(['note' => self::CARD]))], ['id' => self::id($n)->value]);
        }
        $connection = $this->connection;
        $tables     = $this->tables;
        $inner      = $this->writer($this->connection);
        $racing     = new class($connection, $tables, $inner) implements WriteRunnerInterface {
            public function __construct(private readonly Connection $connection, private readonly TableNames $tables, private readonly WriteRunnerInterface $inner)
            {
            }

            public function write(callable $work): mixed
            {
                // Another writer raises the version of the first row before the rewrite.
                $this->connection->executeStatement('UPDATE ' . $this->tables->extraction() . ' SET version = version + 1 WHERE id = ?', ['01936f2a-0000-7000-8000-000000000001']);

                return $this->inner->write($work);
            }
        };
        $mapper = new ExtractionRowMapper($cipher);
        self::assertSame(['scanned' => 1, 'masked' => 0, 'unchanged' => 0, 'skipped' => 1, 'unreadable' => 0, 'last' => self::id(1)->value], (new DbalCardMasker($this->connection, $this->tables, $mapper, $racing))->batch(1));
        self::assertSame(['scanned' => 2, 'masked' => 2, 'unchanged' => 0, 'skipped' => 0, 'unreadable' => 0, 'last' => self::id(2)->value], (new DbalCardMasker($this->connection, $this->tables, $mapper, $inner))->batch(5));
        $read = $store->find(self::id(2));
        self::assertSame('************1111', $read?->payload['note'] ?? null);
        $raw = $this->column('payload', 2);
        self::assertSame(['note' => '************1111'], $mapper->storedPayload(['id' => self::id(2)->value, 'tenant' => 'default', 'payload' => $raw]), 'encrypted again');
        self::assertStringNotContainsString('note', $mapper->payloadColumn(new TenantId('default'), self::id(2), ['note' => self::CARD]));
    }

    private function column(string $column, int $number): string
    {
        $value = $this->connection->fetchOne('SELECT ' . $column . ' FROM ' . $this->tables->extraction() . ' WHERE id = ?', [self::id($number)->value]);
        self::assertTrue(is_string($value) || is_int($value));

        return (string) $value;
    }
}
