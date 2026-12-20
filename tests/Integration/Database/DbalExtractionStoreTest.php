<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Tests\Integration\Database;

use Nowo\DocumentExtractKitBundle\Application\ExtractionChanges;
use Nowo\DocumentExtractKitBundle\Domain\Document\Party;
use Nowo\DocumentExtractKitBundle\Domain\Model\ActorId;
use Nowo\DocumentExtractKitBundle\Domain\Model\Extraction;
use Nowo\DocumentExtractKitBundle\Domain\Model\ExtractionStatus;
use Nowo\DocumentExtractKitBundle\Domain\Model\ListCursor;
use Nowo\DocumentExtractKitBundle\Domain\Model\PartyMatch;
use Nowo\DocumentExtractKitBundle\Domain\Model\SubjectRef;
use Nowo\DocumentExtractKitBundle\Domain\Model\TenantId;
use Nowo\DocumentExtractKitBundle\Domain\Validation\Issue;
use Nowo\DocumentExtractKitBundle\Domain\Validation\Severity;
use Nowo\DocumentExtractKitBundle\Infrastructure\Dbal\DbalExtractionStore;
use Nowo\DocumentExtractKitBundle\Infrastructure\Dbal\DbalSql;
use Nowo\DocumentExtractKitBundle\Infrastructure\Dbal\ExtractionRowMapper;
use Nowo\DocumentExtractKitBundle\Infrastructure\Dbal\TableNames;
use Nowo\DocumentExtractKitBundle\Infrastructure\Dbal\UnreadablePayloadException;
use Nowo\DocumentExtractKitBundle\Tests\Fixtures\App\TestDatabase;
use Nowo\DocumentExtractKitBundle\Tests\Fixtures\App\TestPayloadCipher;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;

use function array_keys;
use function array_map;
use function str_repeat;
use function str_starts_with;

/**
 * The DBAL store on the test database: every query and write, the retry-key conflict, the version-conditional update,
 * the child rows (subjects, party keys, lines, movements) and encryption at rest.
 */
#[CoversClass(DbalExtractionStore::class)]
#[CoversClass(DbalSql::class)]
#[CoversClass(ExtractionRowMapper::class)]
#[CoversClass(TableNames::class)]
final class DbalExtractionStoreTest extends DatabaseTestCase
{
    /**
     * A payload with a party, lines and movements.
     *
     * @return array<string, mixed>
     */
    private static function payload(): array
    {
        return [
            'number'   => 'T-1',
            'merchant' => ['name' => 'Shop', 'tax_id' => 'B12345674', 'email' => 'Shop@Example.com'],
            'customer' => ['name' => 'Nobody'],
            'lines'    => [
                ['description' => str_repeat('é', 600), 'quantity' => '2', 'unit_price' => '1.5', 'tax_rate' => '21', 'amount' => '3.00'],
                ['description' => null, 'quantity' => 'two', 'amount' => 3],
                'not a line',
            ],
            'movements' => [
                ['date' => '2026-01-05', 'value_date' => '20260106', 'amount' => '-25.50', 'description' => 'Rent', 'reference' => str_repeat('R', 80), 'balance' => '1000'],
            ],
        ];
    }

    #[Test]
    public function anExtractionRoundTripsWithEveryField(): void
    {
        $extraction = self::extraction(1, ExtractionStatus::PendingReview, extra: [
            'subjects'           => [new SubjectRef('customer', '7'), new SubjectRef('account', 'A-1')],
            'engine'             => 'anthropic',
            'model'              => 'claude-x',
            'confidence'         => 0.87654,
            'payload'            => self::payload(),
            'issues'             => [new Issue('FIELD_MISSING', 'total', Severity::Warning)],
            'fieldConfidence'    => ['total' => 0.5, 'number' => 1.0],
            'partyMatches'       => ['merchant' => [new PartyMatch(new SubjectRef('supplier', '3'), 0.9, PartyMatch::TAX_ID_EXACT)]],
            'reviewedBy'         => new ActorId('bob'),
            'reviewedAt'         => self::at('2026-11-24 09:30:00'),
            'failure'            => 'budget',
            'attempts'           => 2,
            'duplicateOf'        => self::id(9),
            'idempotencyKey'     => 'key-1',
            'requestFingerprint' => str_repeat('f', 64),
            'claimedAt'          => self::at('2026-11-24 09:10:00'),
            'retryAfter'         => self::at('2026-11-25 00:00:00'),
            'sourcePurgeAfter'   => self::at('2026-12-24 00:00:00'),
            'dataPurgeAfter'     => self::at('2027-01-24 00:00:00'),
            'region'             => 'eu',
            'retention'          => '30d',
            // ZLA-v-I-3: the longest host guard code fits (strict MySQL / PostgreSQL refuse an overflow).
            'remoteSkipped'        => str_repeat('q', 64),
            'remoteRetryAfter'     => self::at('2026-11-25 06:00:00'),
            'decidedAutomatically' => true,
            'reopenUntil'          => self::at('2026-11-27 09:30:00'),
        ]);

        self::assertSame($extraction, $this->store->insert($extraction));
        $found = $this->store->find(self::id(1));

        self::assertNotNull($found);
        self::assertSame(0.877, $found->confidence);
        self::assertSame(['account', 'customer'], array_map(static fn (SubjectRef $s): string => $s->type, $found->subjects));
        self::assertEquals(self::payload(), $found->payload);
        self::assertEquals($extraction->issues, $found->issues);
        self::assertSame(['total' => 0.5, 'number' => 1.0], $found->fieldConfidence);
        self::assertEquals($extraction->partyMatches, $found->partyMatches);
        self::assertSame('bob', $found->reviewedBy?->value);
        self::assertEquals(self::at('2026-11-24 09:30:00'), $found->reviewedAt);
        self::assertSame(['budget', 2, 'key-1', 'eu', '30d'], [$found->failure, $found->attempts, $found->idempotencyKey, $found->region, $found->retention]);
        self::assertSame(self::id(9)->value, $found->duplicateOf?->value);
        self::assertSame(str_repeat('f', 64), $found->requestFingerprint);
        self::assertSame(str_repeat('f', 64), $this->store->metadataOf(self::id(1))?->requestFingerprint);
        self::assertSame(str_repeat('q', 64), $found->remoteSkipped);
        self::assertEquals($extraction->remoteRetryAfter, $found->remoteRetryAfter);
        self::assertEquals($extraction->createdAt, $found->createdAt);
        self::assertEquals($extraction->retryAfter, $found->retryAfter);
        self::assertEquals($extraction->dataPurgeAfter, $found->dataPurgeAfter);
        self::assertNull($found->dataPurgedAt);
        self::assertEquals($extraction->source, $found->source);
        self::assertTrue($found->decidedAutomatically);
        self::assertEquals($extraction->reopenUntil, $found->reopenUntil);
        self::assertTrue($this->store->metadataOf(self::id(1))?->decidedAutomatically);

        // A person's decision: false and no window, written over the automatic one.
        self::assertTrue($this->store->update(ExtractionChanges::apply($found, ['decidedAutomatically' => false, 'reopenUntil' => null], $this->clock->now()), $found->version));
        $manual = $this->store->find(self::id(1));
        self::assertNotNull($manual);
        self::assertFalse($manual->decidedAutomatically);
        self::assertNull($manual->reopenUntil);

        self::assertSame($found->id->value, $this->store->findForTenant(new TenantId('default'), self::id(1))?->id->value);
        self::assertNull($this->store->findForTenant(new TenantId('other'), self::id(1)));
        self::assertNull($this->store->find(self::id(2)));
    }

    #[Test]
    public function theChildRowsMirrorThePayload(): void
    {
        $this->store->insert(self::extraction(1, extra: ['payload' => self::payload(), 'subjects' => [new SubjectRef('customer', '7')]]));

        $lines = $this->connection->fetchAllAssociative('SELECT * FROM nowo_document_extraction_line ORDER BY line_no');
        self::assertCount(3, $lines);
        self::assertSame(500, mb_strlen(self::text($lines[0]['description'])));
        self::assertSame(['2.0000', '1.5000', '21.0000', '3.0000'], [self::decimal($lines[0]['quantity']), self::decimal($lines[0]['unit_price']), self::decimal($lines[0]['tax_rate']), self::decimal($lines[0]['amount'])]);
        self::assertNull($lines[1]['quantity']);
        self::assertNull($lines[1]['amount']);
        self::assertNull($lines[2]['description']);
        $movement = $this->connection->fetchAssociative('SELECT * FROM nowo_document_extraction_movement');
        self::assertIsArray($movement);
        self::assertSame('2026-01-05', $movement['booking_date']);
        self::assertSame('2026-01-06', $movement['value_date']);
        self::assertSame('-25.5000', self::decimal($movement['amount']));
        self::assertSame(64, mb_strlen(self::text($movement['reference'])));
        $keys = $this->connection->fetchFirstColumn('SELECT party_key FROM nowo_document_extraction_party_key ORDER BY party_key');
        self::assertEqualsCanonicalizing([...self::partyKeys()->lookup(new TenantId('default'), 'B12345674'), ...self::partyKeys()->lookup(new TenantId('default'), 'shop@example.com')], $keys);
        self::assertSame(['k1'], $this->connection->fetchFirstColumn('SELECT DISTINCT key_id FROM nowo_document_extraction_party_key'));
        self::assertSame(1, TestDatabase::int($this->connection->fetchOne('SELECT COUNT(*) FROM nowo_document_extraction_subject')));
    }

    #[Test]
    public function theSameRetryKeyReturnsTheStoredExtraction(): void
    {
        $first  = $this->store->insert(self::extraction(1, extra: ['idempotencyKey' => 'k', 'subjects' => [new SubjectRef('customer', '7')]]));
        $second = $this->store->insert(self::extraction(2, extra: ['idempotencyKey' => 'k']));

        self::assertSame($first->id->value, $second->id->value);
        self::assertTrue($second->hasSubject(new SubjectRef('customer', '7')));
        self::assertNull($this->store->find(self::id(2)));
        // Another uploader or tenant may use the same key.
        self::assertSame(self::id(3)->value, $this->store->insert(self::extraction(3, uploader: 'bob', extra: ['idempotencyKey' => 'k']))->id->value);
        self::assertSame(self::id(4)->value, $this->store->insert(self::extraction(4, tenant: 'acme', extra: ['idempotencyKey' => 'k']))->id->value);
        self::assertSame($first->id->value, $this->store->byIdempotencyKey(new TenantId('default'), new ActorId('alice'), 'k')?->id->value);
        self::assertNull($this->store->byIdempotencyKey(new TenantId('default'), new ActorId('alice'), 'other'));
    }

    #[Test]
    public function anUpdateNeedsTheExpectedVersionAndRewritesTheChildren(): void
    {
        $stored = $this->store->insert(self::extraction(1, extra: ['payload' => self::payload(), 'subjects' => [new SubjectRef('customer', '7')]]));
        $next   = ExtractionChanges::apply($stored, ['status' => ExtractionStatus::Approved, 'payload' => ['number' => 'T-2', 'lines' => [['amount' => '1.00']]], 'subjects' => [new SubjectRef('customer', '8')]], $this->clock->now());

        self::assertFalse($this->store->update($next, 5));
        self::assertSame(ExtractionStatus::Queued, $this->store->find(self::id(1))?->status);
        self::assertTrue($this->store->update($next, 1));
        self::assertFalse($this->store->update($next, 1), 'the version moved on');

        $found = $this->store->find(self::id(1));
        self::assertNotNull($found);
        self::assertSame(ExtractionStatus::Approved, $found->status);
        self::assertSame(2, $found->version);
        self::assertSame(['number' => 'T-2', 'lines' => [['amount' => '1.00']]], $found->payload);
        self::assertTrue($found->hasSubject(new SubjectRef('customer', '8')));
        self::assertFalse($found->hasSubject(new SubjectRef('customer', '7')));
        self::assertSame(1, TestDatabase::int($this->connection->fetchOne('SELECT COUNT(*) FROM nowo_document_extraction_line')));
        self::assertSame(0, TestDatabase::int($this->connection->fetchOne('SELECT COUNT(*) FROM nowo_document_extraction_movement')));
        self::assertSame(0, TestDatabase::int($this->connection->fetchOne('SELECT COUNT(*) FROM nowo_document_extraction_party_key')));
    }

    #[Test]
    public function searchAndCountFilterByTenantStatusTypeAndSubject(): void
    {
        $this->store->insert(self::extraction(1, ExtractionStatus::PendingReview, extra: ['subjects' => [new SubjectRef('customer', '7')]]));
        $this->store->insert(self::extraction(2, ExtractionStatus::Approved, extra: ['subjects' => [new SubjectRef('customer', '7')]]));
        $this->store->insert(self::extraction(3, ExtractionStatus::Approved, extra: ['documentType' => 'invoice']));
        $this->store->insert(self::extraction(4, ExtractionStatus::Approved, 'acme', extra: ['subjects' => [new SubjectRef('customer', '7')]]));
        $default = new TenantId('default');

        self::assertSame(['3', '2', '1'], self::lastDigits($this->store->search($default, [], null, null, 0, 10)));
        self::assertSame(3, $this->store->count($default, [], null, null));
        self::assertSame(['3', '2'], self::lastDigits($this->store->search($default, [ExtractionStatus::Approved], null, null, 0, 10)));
        self::assertSame(['2'], self::lastDigits($this->store->search($default, [ExtractionStatus::Approved], 'receipt', null, 0, 10)));
        self::assertSame(1, $this->store->count($default, [ExtractionStatus::Approved], 'receipt', null));
        self::assertSame(['2', '1'], self::lastDigits($this->store->search($default, [], null, new SubjectRef('customer', '7'), 0, 10)));
        self::assertSame(2, $this->store->count($default, [], null, new SubjectRef('customer', '7')));
        self::assertSame(['2'], self::lastDigits($this->store->search($default, [], null, null, 1, 1)));
        self::assertSame(['3'], self::lastDigits($this->store->search($default, [], null, null, -5, 0)));
        self::assertSame([], $this->store->search(new TenantId('none'), [], null, null, 0, 10));
        self::assertSame(self::id(3)->value, $this->store->latestOfFile($default, str_repeat('a', 63) . '3', 'invoice')?->id->value);
        self::assertNull($this->store->latestOfFile($default, str_repeat('a', 63) . '3', 'receipt'));
    }

    #[Test]
    public function searchAfterPagesByKeysetWithFiltersAndDates(): void
    {
        $this->store->insert(self::extraction(1, ExtractionStatus::PendingReview));
        $this->store->insert(self::extraction(2, ExtractionStatus::Approved));
        // Same creation time as 2: the id breaks the tie.
        $this->store->insert(self::extraction(3, ExtractionStatus::Approved, extra: ['createdAt' => self::at('2026-11-24 09:02:00'), 'documentType' => 'invoice']));
        $this->store->insert(self::extraction(4, ExtractionStatus::Approved, 'acme'));
        $default = new TenantId('default');

        $page = $this->store->searchAfter($default, [], null, null, null, 2);
        self::assertSame(['3', '2'], self::lastDigits($page));
        self::assertSame(['1'], self::lastDigits($this->store->searchAfter($default, [], null, null, null, 2, ListCursor::after($page[1]))));
        self::assertSame(['2', '1'], self::lastDigits($this->store->searchAfter($default, [], null, null, null, 5, ListCursor::after($page[0]))));
        self::assertSame(['2'], self::lastDigits($this->store->searchAfter($default, [ExtractionStatus::Approved], 'receipt', null, null, 0)));
        self::assertSame(['3', '2'], self::lastDigits($this->store->searchAfter($default, [], null, self::at('2026-11-24 09:02:00'), self::at('2026-11-24 09:02:00'), 10)));
        self::assertSame([], $this->store->searchAfter($default, [], null, self::at('2026-11-25 00:00:00'), null, 10));
    }

    #[Test]
    public function purgesFindTheDueDocuments(): void
    {
        $now = $this->clock->now();
        $this->store->insert(self::extraction(1, ExtractionStatus::Rejected, extra: ['sourcePurgeAfter' => $now->modify('-1 day'), 'dataPurgeAfter' => $now->modify('-1 hour')]));
        $this->store->insert(self::extraction(2, ExtractionStatus::Rejected, extra: ['sourcePurgeAfter' => $now->modify('+1 day'), 'dataPurgeAfter' => $now->modify('+1 day')]));
        $this->store->insert(self::extraction(3, ExtractionStatus::Rejected, extra: ['sourcePurgeAfter' => $now->modify('-2 days'), 'sourcePurgedAt' => $now, 'dataPurgeAfter' => $now->modify('-2 days'), 'dataPurgedAt' => $now]));
        $this->store->insert(self::extraction(4, ExtractionStatus::Approved, extra: ['sourcePurgeAfter' => $now->modify('-3 days')]));

        self::assertSame([self::id(4)->value, self::id(1)->value], array_map(static fn (Extraction $e): string => $e->id->value, $this->store->dueForSourcePurge($now, 10)));
        self::assertCount(1, $this->store->dueForSourcePurge($now, 0));
        self::assertSame([self::id(1)->value], array_map(static fn (Extraction $e): string => $e->id->value, $this->store->dueForDataPurge($now, 10)));
    }

    #[Test]
    public function stalledDocumentsAreTheWaitingOnesPastTheirTime(): void
    {
        $now   = $this->clock->now();
        $old   = ['updatedAt' => $now->modify('-2 hours')];
        $fresh = ['updatedAt' => $now];
        $this->store->insert(self::extraction(1, ExtractionStatus::Queued, extra: $old));
        $this->store->insert(self::extraction(2, ExtractionStatus::Queued, extra: $fresh));
        $this->store->insert(self::extraction(3, ExtractionStatus::Deferred, extra: $old + ['failure' => 'engine_unavailable']));
        $this->store->insert(self::extraction(4, ExtractionStatus::Deferred, extra: $old));
        $this->store->insert(self::extraction(5, ExtractionStatus::Deferred, extra: $fresh + ['failure' => 'budget', 'retryAfter' => $now->modify('-1 minute')]));
        $this->store->insert(self::extraction(6, ExtractionStatus::Deferred, extra: $old + ['failure' => 'budget', 'retryAfter' => $now->modify('+1 hour')]));
        $this->store->insert(self::extraction(7, ExtractionStatus::Deferred, extra: $old + ['failure' => 'budget']));
        $this->store->insert(self::extraction(8, ExtractionStatus::Processing, extra: $fresh + ['claimedAt' => $now->modify('-1 hour')]));
        $this->store->insert(self::extraction(9, ExtractionStatus::Processing, extra: $fresh + ['claimedAt' => $now->modify('-1 minute')]));
        $this->store->insert(self::extraction(10, ExtractionStatus::Processing, extra: $fresh));
        $this->store->insert(self::extraction(11, ExtractionStatus::PendingReview, extra: $old));

        $stalled = $this->store->stalled($now, $now->modify('-30 minutes'), $now->modify('-30 minutes'), 50);

        self::assertEqualsCanonicalizing(['1', '3', '4', '5', '7', '8', '10'], array_map(static fn (Extraction $e): string => ltrim(substr($e->id->value, -2), '0'), $stalled));
        self::assertCount(1, $this->store->stalled($now, $now->modify('-30 minutes'), $now->modify('-30 minutes'), 0));
    }

    #[Test]
    public function oldRetryKeysAreForgotten(): void
    {
        $this->store->insert(self::extraction(1, extra: ['idempotencyKey' => 'a', 'requestFingerprint' => str_repeat('e', 64)]));
        $this->store->insert(self::extraction(2, extra: ['idempotencyKey' => 'b', 'createdAt' => $this->clock->now()->modify('+1 day')]));
        $this->store->insert(self::extraction(3));

        self::assertSame(1, $this->store->clearIdempotencyKeys($this->clock->now(), 10));
        self::assertNull($this->store->find(self::id(1))?->idempotencyKey);
        self::assertNull($this->store->find(self::id(1))?->requestFingerprint);
        self::assertSame('b', $this->store->find(self::id(2))?->idempotencyKey);
        self::assertSame(0, $this->store->clearIdempotencyKeys($this->clock->now(), 10));
    }

    #[Test]
    public function personalDataQueriesFindActorsPartiesAndTenantDocuments(): void
    {
        $this->store->insert(self::extraction(1, extra: ['payload' => self::payload()]));
        $this->store->insert(self::extraction(2, uploader: 'bob', extra: ['reviewedBy' => new ActorId('alice')]));
        $this->store->insert(self::extraction(3, uploader: 'bob'));
        $this->store->insert(self::extraction(4, tenant: 'acme', uploader: 'carol', extra: ['payload' => self::payload()]));

        self::assertSame([self::id(1)->value, self::id(2)->value], array_map(static fn (Extraction $e): string => $e->id->value, $this->store->byActor(new TenantId('default'), new ActorId('alice'), 10)));
        self::assertSame([self::id(1)->value, self::id(2)->value], array_map(static fn (Extraction $e): string => $e->id->value, $this->store->byActor(null, new ActorId('alice'), 10)));
        self::assertSame([], $this->store->byActor(new TenantId('acme'), new ActorId('alice'), 10));
        self::assertSame([self::id(1)->value], array_map(static fn (Extraction $e): string => $e->id->value, $this->store->byPartyKey(new TenantId('default'), self::partyKeys()->lookup(new TenantId('default'), 'b-12345674'), 10)));
        self::assertSame([], $this->store->byPartyKey(new TenantId('default'), self::partyKeys()->lookup(new TenantId('default'), 'nobody@example.com'), 10));
        self::assertSame([], $this->store->byPartyKey(new TenantId('default'), [], 10));
        self::assertSame([self::id(1)->value, self::id(2)->value], array_map(static fn (object $id): string => $id->value, $this->store->idsOfTenant(new TenantId('default'), 2)));
        self::assertSame([self::id(3)->value], array_map(static fn (object $id): string => $id->value, $this->store->idsOfTenant(new TenantId('default'), 5, self::id(2))));
    }

    #[Test]
    public function aDeleteRemovesTheRowAndItsChildren(): void
    {
        $this->store->insert(self::extraction(1, extra: ['payload' => self::payload(), 'subjects' => [new SubjectRef('customer', '7')]]));
        $this->store->insert(self::extraction(2, extra: ['payload' => self::payload()]));

        $this->store->delete(self::id(1));

        self::assertNull($this->store->find(self::id(1)));
        self::assertNotNull($this->store->find(self::id(2)));
        foreach (['subject' => 0, 'party_key' => 2, 'line' => 3, 'movement' => 1] as $table => $count) {
            self::assertSame($count, TestDatabase::int($this->connection->fetchOne('SELECT COUNT(*) FROM nowo_document_extraction_' . $table)), $table);
        }
    }

    #[Test]
    public function aPayloadThatIsNotAnObjectOrListIsRefused(): void
    {
        $this->store->insert(self::extraction(1, extra: ['payload' => self::payload()]));
        $this->connection->update('nowo_document_extraction', ['payload' => '5'], ['id' => self::id(1)->value]);

        $this->expectException(UnreadablePayloadException::class);
        $this->store->find(self::id(1));
    }

    #[Test]
    public function encryptedDataIsUnreadableAtRestAndHasNoLineRows(): void
    {
        $store = $this->storeOn($this->connection, new TestPayloadCipher());
        $store->insert(self::extraction(1, extra: [
            'payload'         => self::payload(),
            'issues'          => [new Issue('FIELD_MISSING', 'total')],
            'fieldConfidence' => ['total' => 0.5],
            'partyMatches'    => ['merchant' => [new PartyMatch(new SubjectRef('supplier', '3'), 0.9, PartyMatch::TAX_ID_EXACT)]],
        ]));

        $row = $this->connection->fetchAssociative('SELECT payload, issues, field_confidence, party_matches FROM nowo_document_extraction');
        self::assertIsArray($row);
        foreach ($row as $column => $value) {
            self::assertTrue(str_starts_with(self::text($value), 'enc:default:'), $column);
        }
        self::assertSame(0, TestDatabase::int($this->connection->fetchOne('SELECT COUNT(*) FROM nowo_document_extraction_line')));
        self::assertSame(0, TestDatabase::int($this->connection->fetchOne('SELECT COUNT(*) FROM nowo_document_extraction_movement')));
        self::assertSame(2, TestDatabase::int($this->connection->fetchOne('SELECT COUNT(*) FROM nowo_document_extraction_party_key')), 'the search keys are hashes, kept');

        $found = $store->find(self::id(1));
        self::assertNotNull($found);
        self::assertEquals(self::payload(), $found->payload);
        self::assertCount(1, $found->issues);
        self::assertCount(1, $found->partyMatches['merchant'] ?? []);
        // Without the right cipher the row is refused (never read as empty, so never overwritten with nothing).
        try {
            $this->store->find(self::id(1));
            self::fail('Expected a refused row.');
        } catch (UnreadablePayloadException) {
        }
    }

    /**
     * ZLA-v-L-1: maintenance and erasure read and write metadata only, so a row whose data cannot be decrypted (here:
     * written with another cipher) is listed, re-queued, purged, unlinked and erased; its data stays as stored unless
     * cleared.
     */
    #[Test]
    public function metadataReadsAndWritesNeverTouchUndecryptableData(): void
    {
        $now       = $this->clock->now();
        $encrypted = $this->storeOn($this->connection, new TestPayloadCipher());
        $encrypted->insert(self::extraction(1, ExtractionStatus::PendingReview, extra: [
            'payload'          => self::payload(),
            'partyMatches'     => ['merchant' => [new PartyMatch(new SubjectRef('supplier', '3'), 0.9, PartyMatch::TAX_ID_EXACT)]],
            'subjects'         => [new SubjectRef('customer', '7'), new SubjectRef('project', 'a')],
            'reviewedBy'       => new ActorId('bob'),
            'sourcePurgeAfter' => $now->modify('-1 day'),
            'dataPurgeAfter'   => $now->modify('-1 day'),
        ]));
        $this->store->insert(self::extraction(2, extra: ['subjects' => [new SubjectRef('customer', '7')]]));
        $stored = fn (string $column): mixed => $this->connection->fetchOne('SELECT ' . $column . ' FROM nowo_document_extraction WHERE id = ?', [self::id(1)->value]);
        $sealed = $stored('payload');

        // $this->store has no cipher: a full read refuses the row, every metadata read lists it with empty data.
        foreach ([
            $this->store->dueForSourcePurge($now, 10),
            $this->store->dueForDataPurge($now, 10),
            $this->store->byActor(null, new ActorId('bob'), 10),
            $this->store->linkedTo(new TenantId('default'), new SubjectRef('customer', '7'), 1),
            [$this->store->metadataOf(self::id(1))],
        ] as $listed) {
            $first = $listed[0] ?? null;
            self::assertInstanceOf(Extraction::class, $first);
            self::assertSame(self::id(1)->value, $first->id->value);
            self::assertSame([], $first->payload);
            self::assertSame([], $first->partyMatches);
            self::assertCount(2, $first->subjects);
        }
        self::assertNull($this->store->metadataOf(self::id(9)));
        // ZLA-v2-I-2: metadata reads select the metadata columns, which with the data columns are the whole row.
        self::assertEqualsCanonicalizing(array_keys((new ExtractionRowMapper())->toRow(self::extraction(5))), [...ExtractionRowMapper::METADATA_COLUMNS, ...ExtractionRowMapper::SECRET_COLUMNS]);
        $linked = fn (): array => array_map(static fn (Extraction $e): string => $e->id->value, $this->store->linkedTo(new TenantId('default'), new SubjectRef('customer', '7'), 10));
        self::assertSame([self::id(1)->value, self::id(2)->value], $linked());
        self::assertSame([self::id(2)->value], array_map(static fn (object $id): string => $id->value, $this->store->idsOfTenant(new TenantId('default'), 10, self::id(1))));

        // A metadata write keeps the sealed data and the party keys, and rewrites the links.
        $meta = $this->store->metadataOf(self::id(1));
        self::assertNotNull($meta);
        $next = ExtractionChanges::apply($meta, ['subjects' => [new SubjectRef('project', 'a')], 'reviewedBy' => new ActorId('erased')], $now);
        self::assertTrue($this->store->writeMetadata($next, $meta->version));
        self::assertFalse($this->store->writeMetadata($next, $meta->version), 'the version moved on');
        self::assertSame($sealed, $stored('payload'));
        self::assertSame('erased', $stored('reviewed_by'));
        self::assertSame(2, TestDatabase::int($this->connection->fetchOne('SELECT COUNT(*) FROM nowo_document_extraction_party_key')));
        self::assertSame([self::id(2)->value], $linked());

        // Clearing the candidates only: the payload stays sealed.
        $next2 = ExtractionChanges::apply($next, [], $now);
        self::assertTrue($this->store->writeMetadata($next2, $next->version, ['partyMatches']));
        self::assertNull($stored('party_matches'));
        self::assertSame($sealed, $stored('payload'));

        // The data purge clears every data column and the rows derived from the payload: the row reads again.
        $next3 = ExtractionChanges::apply($next2, ['dataPurgedAt' => $now], $now);
        self::assertTrue($this->store->writeMetadata($next3, $next2->version, ['payload', 'issues', 'fieldConfidence', 'partyMatches']));
        self::assertNull($stored('payload'));
        self::assertSame(0, TestDatabase::int($this->connection->fetchOne('SELECT COUNT(*) FROM nowo_document_extraction_party_key')));
        self::assertSame([], $this->store->find(self::id(1))?->payload);
    }

    #[Test]
    public function aPrefixedSchemaIsUsedThroughTheTableNames(): void
    {
        [$connection] = TestDatabase::fresh('acme_');
        $store        = new DbalExtractionStore($connection, new TableNames('acme_'));
        $store->insert(self::extraction(1, extra: ['payload' => self::payload(), 'subjects' => [new SubjectRef('customer', '7')]]));

        self::assertSame(1, TestDatabase::int($connection->fetchOne('SELECT COUNT(*) FROM acme_document_extraction')));
        self::assertSame(3, TestDatabase::int($connection->fetchOne('SELECT COUNT(*) FROM acme_document_extraction_line')));
        self::assertTrue($store->find(self::id(1))?->hasSubject(new SubjectRef('customer', '7')));
        $connection->close();
    }

    #[Test]
    public function insertIgnoreReportsTheInsertedRows(): void
    {
        $row = ['tenant' => 'default', 'usage_day' => '2026-11-24', 'calls' => 0, 'pages' => 0];

        self::assertSame(1, DbalSql::insertIgnore($this->connection, 'nowo_document_extract_usage', $row, ['tenant', 'usage_day']));
        self::assertSame(0, DbalSql::insertIgnore($this->connection, 'nowo_document_extract_usage', ['calls' => 5] + $row, ['tenant', 'usage_day']));
        self::assertSame(0, TestDatabase::int($this->connection->fetchOne('SELECT calls FROM nowo_document_extract_usage')));
    }

    /**
     * @param list<Extraction> $list
     *
     * @return list<string>
     */
    private static function lastDigits(array $list): array
    {
        return array_map(static fn (Extraction $e): string => substr($e->id->value, -1), $list);
    }

    private static function text(mixed $value): string
    {
        self::assertIsString($value);

        return $value;
    }

    private static function decimal(mixed $value): string
    {
        // PostgreSQL / MySQL return "2.0000"; SQLite may return the stored text.
        return number_format(is_numeric($value) ? (float) $value : -1.0, 4, '.', '');
    }
}
