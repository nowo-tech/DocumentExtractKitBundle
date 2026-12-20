<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Tests\Unit\Application;

use DateTimeImmutable;
use Nowo\DocumentExtractKitBundle\Application\Auditor;
use Nowo\DocumentExtractKitBundle\Application\DocumentTypeRegistry;
use Nowo\DocumentExtractKitBundle\Application\PartyMatcher;
use Nowo\DocumentExtractKitBundle\Application\ReviewService;
use Nowo\DocumentExtractKitBundle\Application\Settings;
use Nowo\DocumentExtractKitBundle\Domain\Event\DocumentApproved;
use Nowo\DocumentExtractKitBundle\Domain\Event\DocumentCorrected;
use Nowo\DocumentExtractKitBundle\Domain\Event\DocumentRejected;
use Nowo\DocumentExtractKitBundle\Domain\Event\DocumentReopened;
use Nowo\DocumentExtractKitBundle\Domain\Exception\AccessDeniedException;
use Nowo\DocumentExtractKitBundle\Domain\Exception\ExtractionNotFoundException;
use Nowo\DocumentExtractKitBundle\Domain\Exception\InvalidReviewDataException;
use Nowo\DocumentExtractKitBundle\Domain\Exception\StaleExtractionException;
use Nowo\DocumentExtractKitBundle\Domain\Model\ActorId;
use Nowo\DocumentExtractKitBundle\Domain\Model\Extraction;
use Nowo\DocumentExtractKitBundle\Domain\Model\ExtractionStatus;
use Nowo\DocumentExtractKitBundle\Domain\Model\PartyMatch;
use Nowo\DocumentExtractKitBundle\Domain\Model\SubjectRef;
use Nowo\DocumentExtractKitBundle\Domain\Model\TenantId;
use Nowo\DocumentExtractKitBundle\Domain\Validation\Issue;
use Nowo\DocumentExtractKitBundle\Tests\Support\ConfigurableSubjectAccess;
use Nowo\DocumentExtractKitBundle\Tests\Support\Extractions;
use Nowo\DocumentExtractKitBundle\Tests\Support\FakeConfigProvider;
use Nowo\DocumentExtractKitBundle\Tests\Support\FakeDocumentType;
use Nowo\DocumentExtractKitBundle\Tests\Support\ImmediateWriteRunner;
use Nowo\DocumentExtractKitBundle\Tests\Support\InMemoryExtractionStore;
use Nowo\DocumentExtractKitBundle\Tests\Support\RecordingAuditSink;
use Nowo\DocumentExtractKitBundle\Tests\Support\RecordingEventDispatcher;
use Nowo\DocumentExtractKitBundle\Tests\Support\ScriptedPartyResolver;
use Nowo\DocumentExtractKitBundle\Tests\Support\SequentialIdGenerator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Throwable;

use function array_keys;
use function str_repeat;

/**
 * Review: versioned corrections, decisions with retention, subject links, stale-version refusals, events and audits.
 */
#[CoversClass(ReviewService::class)]
final class ReviewServiceTest extends TestCase
{
    private const UUID_V7 = '/\A[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/';

    private InMemoryExtractionStore $store;

    private FakeConfigProvider $config;

    private ConfigurableSubjectAccess $access;

    private ScriptedPartyResolver $resolver;

    private RecordingEventDispatcher $events;

    private RecordingAuditSink $audit;

    private MockClock $clock;

    private TenantId $tenant;

    private ActorId $bob;

    private FakeDocumentType $type;

    protected function setUp(): void
    {
        $this->store    = new InMemoryExtractionStore();
        $this->config   = new FakeConfigProvider(retentionDays: 30);
        $this->access   = new ConfigurableSubjectAccess();
        $this->resolver = new ScriptedPartyResolver();
        $this->events   = new RecordingEventDispatcher();
        $this->audit    = new RecordingAuditSink();
        $this->clock    = new MockClock('2026-01-05 09:00:00');
        $this->tenant   = new TenantId('acme');
        $this->bob      = new ActorId('bob');
        $this->type     = new FakeDocumentType();
    }

    public function testCorrectsFieldsAndRevalidates(): void
    {
        $this->resolver->answers['vendor'] = [new PartyMatch(new SubjectRef('supplier', 's9'), 0.8, PartyMatch::NAME_SIMILAR)];
        $this->seed(payload: ['total' => null, 'number' => 'A1', 'vendor' => ['name' => 'Old'], 'lines' => [['amount' => '1'], ['amount' => '2']]], fieldConfidence: ['total' => 0.2, 'number' => 0.4], issues: [Issue::error('TOTAL_MISSING', 'total')]);

        $next = $this->service()->correct($this->tenant, SequentialIdGenerator::id(1), 3, $this->bob, ['total' => ' 12.00 ', 'vendor.name' => 'New', 'lines.1.amount' => '5']);

        self::assertSame(4, $next->version);
        self::assertSame('12.00', $next->payload['total']);
        self::assertSame(['name' => 'New'], $next->payload['vendor']);
        self::assertSame([['amount' => '1'], ['amount' => '5']], $next->payload['lines']);
        self::assertSame([], $next->issues);
        self::assertSame(1.0, $next->fieldConfidence['total']);
        self::assertSame(0.4, $next->fieldConfidence['number']);
        self::assertSame(1.0, $next->fieldConfidence['vendor.name']);
        self::assertSame(1.0, $next->fieldConfidence['lines.1.amount']);
        self::assertSame(0.5, $this->type->validated[0][2]);
        self::assertSame('bob', $next->reviewedBy?->value);
        self::assertNull($next->reviewedAt);
        self::assertSame(ExtractionStatus::PendingReview, $next->status);
        self::assertSame('s9', $next->partyMatches['vendor'][0]->subject->id);
        self::assertSame('alice', $this->resolver->calls[0][1]);
        self::assertSame($next, $this->store->get(SequentialIdGenerator::id(1)));
        self::assertSame(['correct:allowed'], $this->audit->summary());
        self::assertSame(['fields' => ['total', 'vendor.name', 'lines.1.amount']], $this->audit->entries[0]->context);
        self::assertCount(1, $this->events->events);
        $event = $this->events->events[0];
        self::assertInstanceOf(DocumentCorrected::class, $event);
        self::assertMatchesRegularExpression(self::UUID_V7, $event->eventId);
        self::assertSame(4, $event->extractionVersion);
        self::assertSame('fake', $event->documentType);
        self::assertSame('bob', $event->reviewer->value);
        self::assertSame(3, $event->fieldsChanged);
        self::assertNull($event->collection);
        self::assertSame([0, 0, 0], [$event->rowsAdded, $event->rowsRemoved, $event->rowsChanged]);
    }

    public function testACardNumberTypedByTheReviewerIsMasked(): void
    {
        $this->seed(payload: ['total' => '1', 'number' => 'A1']);

        $next = $this->service()->correct($this->tenant, SequentialIdGenerator::id(1), 3, $this->bob, ['number' => '4111 1111 1111 1111']);

        self::assertSame('**** **** **** 1111', $next->payload['number']);
    }

    public function testClearsAFieldWithNull(): void
    {
        $this->seed(payload: ['total' => '1', 'number' => 'A1']);

        $next = $this->service()->correct($this->tenant, SequentialIdGenerator::id(1), 3, $this->bob, ['number' => null]);

        self::assertNull($next->payload['number']);
    }

    /**
     * @return iterable<string, array{array<string, string|null>, list<string>}>
     */
    public static function badCorrections(): iterable
    {
        yield 'not editable' => [['engine' => 'x'], ['engine']];
        yield 'too long' => [['total' => str_repeat('9', 501)], ['total']];
        yield 'missing path' => [['vendor.name' => 'x', 'lines.7.amount' => '1'], ['lines.7.amount']];
    }

    /**
     * @param array<string, string|null> $changes
     * @param list<string> $refused
     */
    #[DataProvider('badCorrections')]
    public function testRefusesCorrectionsThatDoNotFit(array $changes, array $refused): void
    {
        $this->seed(payload: ['total' => '1', 'number' => 'A1', 'vendor' => ['name' => 'V'], 'lines' => [['amount' => '1']]]);

        try {
            $this->service()->correct($this->tenant, SequentialIdGenerator::id(1), 3, $this->bob, $changes);
            self::fail('Expected a refusal.');
        } catch (InvalidReviewDataException $e) {
            self::assertSame($refused, $e->fields);
        }
        self::assertSame([], $this->store->updates);
        self::assertSame([], $this->audit->entries);
    }

    public function testRefusesPathsThroughScalarsOrOntoContainers(): void
    {
        $this->seed(payload: ['total' => '1', 'number' => 'A1', 'vendor' => 'flat', 'lines' => [['amount' => ['nested']]]]);

        try {
            $this->service()->correct($this->tenant, SequentialIdGenerator::id(1), 3, $this->bob, ['vendor.name' => 'x', 'lines.0.amount' => '1', 'number' => 'B2']);
            self::fail('Expected a refusal.');
        } catch (InvalidReviewDataException $e) {
            self::assertSame(['vendor.name', 'lines.0.amount'], $e->fields);
        }
    }

    public function testRefusesALongIndexAsAnEditablePath(): void
    {
        $this->seed(payload: ['lines' => [['amount' => '1']]]);

        $this->expectException(InvalidReviewDataException::class);
        $this->service()->correct($this->tenant, SequentialIdGenerator::id(1), 3, $this->bob, ['lines.00000.amount' => '1']);
    }

    public function testRefusesCorrectingAnExtractionOfAnUnregisteredType(): void
    {
        $this->seed(documentType: 'gone');

        $this->expectException(InvalidReviewDataException::class);
        $this->service()->correct($this->tenant, SequentialIdGenerator::id(1), 3, $this->bob, ['total' => '1']);
    }

    public function testStaleOrUnreviewableOrMissingExtractionsAreRefused(): void
    {
        $this->seed();
        $service = $this->service();

        $this->assertThrows(StaleExtractionException::class, fn (): Extraction => $service->correct($this->tenant, SequentialIdGenerator::id(1), 2, $this->bob, ['total' => '1']));
        $this->assertThrows(StaleExtractionException::class, fn (): Extraction => $service->approve($this->tenant, SequentialIdGenerator::id(1), 4, $this->bob));
        $this->assertThrows(ExtractionNotFoundException::class, fn (): Extraction => $service->reject($this->tenant, SequentialIdGenerator::id(2), 3, $this->bob));
        $this->assertThrows(ExtractionNotFoundException::class, fn (): Extraction => $service->approve(new TenantId('other'), SequentialIdGenerator::id(1), 3, $this->bob));

        $this->store->put(Extractions::make(status: ExtractionStatus::Approved, version: 3));
        $this->assertThrows(StaleExtractionException::class, fn (): Extraction => $service->reject($this->tenant, SequentialIdGenerator::id(1), 3, $this->bob));
        self::assertSame([], $this->events->events);
        self::assertSame([], $this->audit->entries);
    }

    public function testALostRaceIsReportedAsStale(): void
    {
        $this->seed(payload: ['total' => '1']);
        $this->store->updateOutcomes = [false];

        $this->assertThrows(StaleExtractionException::class, fn (): Extraction => $this->service()->approve($this->tenant, SequentialIdGenerator::id(1), 3, $this->bob));
        self::assertSame([], $this->events->events);
        self::assertSame([], $this->audit->entries);
    }

    public function testApprovesWithRetentionDatesAndAnEvent(): void
    {
        $this->config->dataRetentionByType['fake:approved'] = 0;
        $subjects                                           = [new SubjectRef('client', '7')];
        $this->seed(subjects: $subjects);

        $next = $this->service()->approve($this->tenant, SequentialIdGenerator::id(1), 3, $this->bob);

        self::assertSame([ExtractionStatus::Approved, 4, 'bob'], [$next->status, $next->version, $next->reviewedBy?->value]);
        self::assertEquals(new DateTimeImmutable('2026-01-05 09:00:00'), $next->reviewedAt);
        self::assertSame('2026-02-04 09:00:00', $next->sourcePurgeAfter?->format('Y-m-d H:i:s'));
        self::assertNull($next->dataPurgeAfter);
        self::assertSame(['approve:allowed'], $this->audit->summary());
        $events = $this->events->ofClass(DocumentApproved::class);
        self::assertCount(1, $events);
        self::assertMatchesRegularExpression(self::UUID_V7, $events[0]->eventId);
        self::assertEquals(new DateTimeImmutable('2026-01-05 09:00:00'), $events[0]->occurredAt);
        self::assertSame([SequentialIdGenerator::id(1)->value, 'acme', 4, 'fake', 'bob'], [$events[0]->documentId->value, $events[0]->tenant->value, $events[0]->extractionVersion, $events[0]->documentType, $events[0]->reviewer->value]);
        self::assertSame($subjects, $events[0]->subjects);
    }

    public function testRejectsWithDataRetentionAndAnEvent(): void
    {
        $this->config->dataRetentionByType['fake:rejected'] = 90;
        $this->seed();

        $next = $this->service()->reject($this->tenant, SequentialIdGenerator::id(1), 3, $this->bob);

        self::assertSame(ExtractionStatus::Rejected, $next->status);
        self::assertSame('2026-04-05 09:00:00', $next->dataPurgeAfter?->format('Y-m-d H:i:s'));
        self::assertSame(['reject:allowed'], $this->audit->summary());
        $events = $this->events->ofClass(DocumentRejected::class);
        self::assertCount(1, $events);
        self::assertMatchesRegularExpression(self::UUID_V7, $events[0]->eventId);
        self::assertSame([4, 'bob', 'fake'], [$events[0]->extractionVersion, $events[0]->reviewer->value, $events[0]->documentType]);
    }

    public function testLinksASubjectInAnyStatus(): void
    {
        $this->seed(status: ExtractionStatus::Approved, subjects: [new SubjectRef('client', '1')]);

        $next = $this->service()->linkSubject($this->tenant, SequentialIdGenerator::id(1), 3, $this->bob, new SubjectRef('project', 'p2'));

        self::assertSame(4, $next->version);
        self::assertCount(2, $next->subjects);
        self::assertTrue($next->hasSubject(new SubjectRef('project', 'p2')));
        self::assertSame(['bob|project:p2'], $this->access->asked);
        self::assertSame(['link:allowed'], $this->audit->summary());
        self::assertSame(['subject_type' => 'project', 'subject_id' => 'p2'], $this->audit->entries[0]->context);
    }

    public function testLinkingAnAlreadyLinkedSubjectChangesNothing(): void
    {
        $doc = $this->seed(subjects: [new SubjectRef('client', '1')]);

        self::assertSame($doc, $this->service()->linkSubject($this->tenant, SequentialIdGenerator::id(1), 3, $this->bob, new SubjectRef('client', '1')));
        self::assertSame([], $this->store->updates);
        self::assertSame([], $this->access->asked);
    }

    public function testRefusesALinkTheReviewerMayNotMake(): void
    {
        $this->seed();
        $this->access->deny(new SubjectRef('client', 'secret'));

        try {
            $this->service()->linkSubject($this->tenant, SequentialIdGenerator::id(1), 3, $this->bob, new SubjectRef('client', 'secret'));
            self::fail('Expected a refusal.');
        } catch (InvalidReviewDataException $e) {
            self::assertSame(['subject'], $e->fields);
        }
        self::assertSame(['link:denied'], $this->audit->summary());
        self::assertSame(['subject', ['subject_type' => 'client']], [$this->audit->entries[0]->reason, $this->audit->entries[0]->context]);
        self::assertSame([], $this->store->updates);
    }

    public function testRefusesALinkOverTheCap(): void
    {
        $this->seed(subjects: [new SubjectRef('client', '1'), new SubjectRef('client', '2')]);

        $this->assertThrows(InvalidReviewDataException::class, fn (): Extraction => $this->service(new Settings($this->config, maxSubjects: 2))->linkSubject($this->tenant, SequentialIdGenerator::id(1), 3, $this->bob, new SubjectRef('client', '3')));
        self::assertSame([], $this->store->updates);
    }

    public function testLinksAreVersionedAndRefusedAfterTheDataPurge(): void
    {
        $this->seed();
        $this->assertThrows(StaleExtractionException::class, fn (): Extraction => $this->service()->linkSubject($this->tenant, SequentialIdGenerator::id(1), 1, $this->bob, new SubjectRef('client', '3')));
        $this->assertThrows(ExtractionNotFoundException::class, fn (): Extraction => $this->service()->unlinkSubject($this->tenant, SequentialIdGenerator::id(5), 3, $this->bob, new SubjectRef('client', '3')));

        $this->store->put(Extractions::make(status: ExtractionStatus::Approved, version: 3, dataPurgedAt: new DateTimeImmutable('2026-01-02')));
        $this->assertThrows(StaleExtractionException::class, fn (): Extraction => $this->service()->linkSubject($this->tenant, SequentialIdGenerator::id(1), 3, $this->bob, new SubjectRef('client', '3')));
    }

    public function testUnlinksASubject(): void
    {
        $this->seed(subjects: [new SubjectRef('client', '1'), new SubjectRef('client', '2')]);

        $next = $this->service()->unlinkSubject($this->tenant, SequentialIdGenerator::id(1), 3, $this->bob, new SubjectRef('client', '1'));

        self::assertSame(4, $next->version);
        self::assertSame([['type' => 'client', 'id' => '2']], SubjectRef::listToArray($next->subjects));
        self::assertSame(['unlink:allowed'], $this->audit->summary());
        self::assertSame(['subject_type' => 'client', 'subject_id' => '1'], $this->audit->entries[0]->context);
    }

    public function testUnlinkingDropsTheRecordFromThePartyCandidates(): void
    {
        $one = new SubjectRef('client', '1');
        $two = new SubjectRef('client', '2');
        $this->store->put(Extractions::make(1, status: ExtractionStatus::PendingReview, version: 3, subjects: [$one], partyMatches: ['vendor' => [new PartyMatch($one, 0.9, PartyMatch::TAX_ID_EXACT), new PartyMatch($two, 0.4, PartyMatch::NAME_SIMILAR)], 'customer' => [new PartyMatch($one, 0.9, PartyMatch::EMAIL_EXACT)]]));

        $next = $this->service()->unlinkSubject($this->tenant, SequentialIdGenerator::id(1), 3, $this->bob, $one);

        self::assertSame(['vendor'], array_keys($next->partyMatches));
        self::assertCount(1, $next->partyMatches['vendor']);
        self::assertTrue($next->partyMatches['vendor'][0]->subject->equals($two));
    }

    public function testRefusesToUnlinkARecordTheActorMayNotLink(): void
    {
        $secret = new SubjectRef('client', 'secret');
        $this->seed(subjects: [$secret]);
        $this->access->deny($secret);

        $this->assertThrows(AccessDeniedException::class, fn (): Extraction => $this->service()->unlinkSubject($this->tenant, SequentialIdGenerator::id(1), 3, $this->bob, $secret));
        self::assertSame(['unlink:denied'], $this->audit->summary());
        self::assertSame(['subject', ['subject_type' => 'client']], [$this->audit->entries[0]->reason, $this->audit->entries[0]->context]);
        self::assertSame([], $this->store->updates);
    }

    public function testUnlinkingASubjectThatIsNotLinkedChangesNothing(): void
    {
        $doc = $this->seed();

        self::assertSame($doc, $this->service()->unlinkSubject($this->tenant, SequentialIdGenerator::id(1), 3, $this->bob, new SubjectRef('client', '1')));
        self::assertSame([], $this->store->updates);
        self::assertSame([], $this->audit->entries);
    }

    public function testALostLinkRaceIsStale(): void
    {
        $this->seed();
        $this->store->beforeUpdate = function (Extraction $next): void {
            $this->store->put(Extractions::make(status: ExtractionStatus::PendingReview, version: 4));
        };

        $this->assertThrows(StaleExtractionException::class, fn (): Extraction => $this->service()->linkSubject($this->tenant, SequentialIdGenerator::id(1), 3, $this->bob, new SubjectRef('client', '3')));
        self::assertSame([], $this->audit->entries);
    }

    /**
     * @param class-string<Throwable> $class
     */
    private function assertThrows(string $class, callable $call): void
    {
        try {
            $call();
        } catch (Throwable $e) {
            self::assertInstanceOf($class, $e);

            return;
        }
        self::fail('Expected ' . $class . '.');
    }

    public function testReopensAnAutomaticApprovalWithinTheWindow(): void
    {
        $this->store->put(Extractions::make(1, status: ExtractionStatus::Approved, version: 4, subjects: [new SubjectRef('client', '7')], reviewedBy: 'system:auto-approval', reviewedAt: new DateTimeImmutable('2026-01-05 08:00:00'), sourcePurgeAfter: new DateTimeImmutable('2026-02-04 08:00:00'), decidedAutomatically: true, reopenUntil: new DateTimeImmutable('2026-01-08 08:00:00')));

        $next = $this->service()->reopen($this->tenant, SequentialIdGenerator::id(1), 4, $this->bob);

        self::assertSame([ExtractionStatus::PendingReview, 5, false], [$next->status, $next->version, $next->decidedAutomatically]);
        self::assertNull($next->reviewedBy);
        self::assertNull($next->reviewedAt);
        self::assertNull($next->reopenUntil);
        self::assertEquals(new DateTimeImmutable('2026-07-04 09:00:00'), $next->sourcePurgeAfter, 'back on the pending-review retention');
        self::assertEquals($next->sourcePurgeAfter, $next->dataPurgeAfter);
        self::assertSame($next, $this->store->get(SequentialIdGenerator::id(1)));
        self::assertSame(['reopen:allowed'], $this->audit->summary());
        self::assertSame(['approved_version' => 4], $this->audit->entries[0]->context);
        self::assertSame('bob', $this->audit->entries[0]->actor->value);
        $event = $this->events->events[0];
        self::assertInstanceOf(DocumentReopened::class, $event);
        self::assertMatchesRegularExpression(self::UUID_V7, $event->eventId);
        self::assertSame([5, 4, 'fake', 'bob', 'acme'], [$event->extractionVersion, $event->approvedVersion, $event->documentType, $event->actor->value, $event->tenant->value]);
        self::assertEquals([new SubjectRef('client', '7')], $event->subjects);
    }

    /**
     * @return iterable<string, array{Extraction}>
     */
    public static function notReopenable(): iterable
    {
        $until = new DateTimeImmutable('2026-01-08 08:00:00');
        yield 'a person approved it' => [Extractions::make(1, status: ExtractionStatus::Approved, version: 4, reviewedBy: 'carol', reopenUntil: $until)];
        yield 'no window (reopen_hours 0)' => [Extractions::make(1, status: ExtractionStatus::Approved, version: 4, decidedAutomatically: true)];
        yield 'the window closed' => [Extractions::make(1, status: ExtractionStatus::Approved, version: 4, decidedAutomatically: true, reopenUntil: new DateTimeImmutable('2026-01-05 09:00:00'))];
        yield 'the data was purged' => [Extractions::make(1, status: ExtractionStatus::Approved, version: 4, dataPurgedAt: new DateTimeImmutable('2026-01-05 08:00:00'), decidedAutomatically: true, reopenUntil: $until)];
        yield 'not approved' => [Extractions::make(1, status: ExtractionStatus::Rejected, version: 4, decidedAutomatically: true, reopenUntil: $until)];
    }

    #[DataProvider('notReopenable')]
    public function testOnlyAnAutomaticApprovalInItsWindowReopensAndARefusalIsAudited(Extraction $doc): void
    {
        $this->store->put($doc);

        try {
            $this->service()->reopen($this->tenant, SequentialIdGenerator::id(1), 4, $this->bob);
            self::fail('Expected a refusal.');
        } catch (InvalidReviewDataException $e) {
            self::assertSame(['status'], $e->fields);
        }
        self::assertSame(['reopen:denied'], $this->audit->summary());
        self::assertSame('not_reopenable', $this->audit->entries[0]->reason);
        self::assertSame([], $this->events->events);
        self::assertSame(4, $this->store->get(SequentialIdGenerator::id(1))?->version);
    }

    public function testReopenChecksTheTenantAndTheVersion(): void
    {
        $this->store->put(Extractions::make(1, status: ExtractionStatus::Approved, version: 4, decidedAutomatically: true, reopenUntil: new DateTimeImmutable('2026-01-08 08:00:00')));

        try {
            $this->service()->reopen(new TenantId('globex'), SequentialIdGenerator::id(1), 4, $this->bob);
            self::fail('Another tenant cannot see it.');
        } catch (ExtractionNotFoundException) {
        }
        try {
            $this->service()->reopen($this->tenant, SequentialIdGenerator::id(1), 3, $this->bob);
            self::fail('A stale version is refused.');
        } catch (StaleExtractionException) {
        }
        $this->store->updateOutcomes = [false];
        try {
            $this->service()->reopen($this->tenant, SequentialIdGenerator::id(1), 4, $this->bob);
            self::fail('A lost write is stale.');
        } catch (StaleExtractionException) {
        }
        self::assertSame([], $this->audit->entries);
        self::assertSame(ExtractionStatus::Approved, $this->store->get(SequentialIdGenerator::id(1))?->status);
    }

    /**
     * @param list<SubjectRef> $subjects
     * @param array<string, mixed> $payload
     * @param array<string, float> $fieldConfidence
     * @param list<Issue> $issues
     */
    private function seed(ExtractionStatus $status = ExtractionStatus::PendingReview, array $subjects = [], array $payload = ['total' => '1'], array $fieldConfidence = [], array $issues = [], string $documentType = 'fake'): Extraction
    {
        return $this->store->put(Extractions::make(1, status: $status, documentType: $documentType, version: 3, subjects: $subjects, payload: $payload, issues: $issues, fieldConfidence: $fieldConfidence));
    }

    private function service(?Settings $settings = null): ReviewService
    {
        return new ReviewService(
            $this->store,
            new DocumentTypeRegistry([$this->type]),
            new PartyMatcher($this->resolver),
            $settings ?? new Settings($this->config),
            $this->access,
            new SequentialIdGenerator(),
            new ImmediateWriteRunner(),
            $this->events,
            new Auditor($this->audit),
            $this->clock,
        );
    }
}
