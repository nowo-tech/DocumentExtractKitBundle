<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Tests\Unit\Application;

use DateTimeImmutable;
use Nowo\DocumentExtractKitBundle\Application\Auditor;
use Nowo\DocumentExtractKitBundle\Application\ErasureResult;
use Nowo\DocumentExtractKitBundle\Application\PersonalData;
use Nowo\DocumentExtractKitBundle\Domain\Document\Party;
use Nowo\DocumentExtractKitBundle\Domain\Document\PartyKeys;
use Nowo\DocumentExtractKitBundle\Domain\Event\DocumentErased;
use Nowo\DocumentExtractKitBundle\Domain\Exception\ExtractionNotFoundException;
use Nowo\DocumentExtractKitBundle\Domain\Model\ActorId;
use Nowo\DocumentExtractKitBundle\Domain\Model\Extraction;
use Nowo\DocumentExtractKitBundle\Domain\Model\ExtractionStatus;
use Nowo\DocumentExtractKitBundle\Domain\Model\PartyMatch;
use Nowo\DocumentExtractKitBundle\Domain\Model\SubjectRef;
use Nowo\DocumentExtractKitBundle\Domain\Model\TenantId;
use Nowo\DocumentExtractKitBundle\Tests\Support\Extractions;
use Nowo\DocumentExtractKitBundle\Tests\Support\ImmediateWriteRunner;
use Nowo\DocumentExtractKitBundle\Tests\Support\InMemoryExtractionStore;
use Nowo\DocumentExtractKitBundle\Tests\Support\RecordingAuditSink;
use Nowo\DocumentExtractKitBundle\Tests\Support\RecordingEventDispatcher;
use Nowo\DocumentExtractKitBundle\Tests\Support\RecordingLogger;
use Nowo\DocumentExtractKitBundle\Tests\Support\SequentialIdGenerator;
use Nowo\DocumentExtractKitBundle\Tests\Support\TempDirSourceFileStore;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Clock\MockClock;
use UnexpectedValueException;

use function array_column;
use function array_keys;

/**
 * GDPR hooks: actor export and erasure, subject export and erasure, party-key search, document and tenant erasure.
 */
#[CoversClass(ErasureResult::class)]
#[CoversClass(PersonalData::class)]
final class PersonalDataTest extends TestCase
{
    private InMemoryExtractionStore $store;

    private TempDirSourceFileStore $sources;

    private RecordingEventDispatcher $events;

    private RecordingAuditSink $audit;

    private RecordingLogger $logger;

    private TenantId $tenant;

    private ActorId $admin;

    protected function setUp(): void
    {
        $this->store   = new InMemoryExtractionStore();
        $this->sources = new TempDirSourceFileStore();
        $this->events  = new RecordingEventDispatcher();
        $this->audit   = new RecordingAuditSink();
        $this->logger  = new RecordingLogger();
        $this->tenant  = new TenantId('acme');
        $this->admin   = new ActorId('admin');
    }

    protected function tearDown(): void
    {
        $this->sources->cleanUp();
    }

    public function testExportsWhatTheActorUploadedOrReviewed(): void
    {
        $this->store->put(Extractions::make(1, uploadedBy: 'alice'));
        $this->store->put(Extractions::make(2, status: ExtractionStatus::Approved, uploadedBy: 'carol', reviewedBy: 'alice', reviewedAt: new DateTimeImmutable('2026-01-03 08:00:00')));
        $this->store->put(Extractions::make(3, status: ExtractionStatus::PendingReview, uploadedBy: 'carol', updatedAt: '2026-01-04 08:00:00', reviewedBy: 'alice'));
        $this->store->put(Extractions::make(4, uploadedBy: 'carol'));

        $this->store->put(Extractions::make(5, tenant: 'other', uploadedBy: 'alice'));

        $rows = $this->service()->export($this->tenant, new ActorId('alice'));

        self::assertSame([
            ['document_id' => SequentialIdGenerator::id(1)->value, 'tenant' => 'acme', 'document_type' => 'fake', 'status' => 'queued', 'uploaded' => '2026-01-01T10:00:00+00:00', 'reviewed' => null],
            ['document_id' => SequentialIdGenerator::id(2)->value, 'tenant' => 'acme', 'document_type' => 'fake', 'status' => 'approved', 'uploaded' => null, 'reviewed' => '2026-01-03T08:00:00+00:00'],
            ['document_id' => SequentialIdGenerator::id(3)->value, 'tenant' => 'acme', 'document_type' => 'fake', 'status' => 'pending_review', 'uploaded' => null, 'reviewed' => '2026-01-04T08:00:00+00:00'],
        ], $rows);
        self::assertCount(4, $this->service()->export(null, new ActorId('alice')), 'every tenant on request');
    }

    public function testErasesTheActorsIdKeepingTheDocuments(): void
    {
        $this->store->put(Extractions::make(1, uploadedBy: 'alice', reviewedBy: 'carol'));
        $this->store->put(Extractions::make(2, uploadedBy: 'carol', reviewedBy: 'alice'));
        $this->store->put(Extractions::make(3, uploadedBy: 'carol'));
        $this->store->put(Extractions::make(4, uploadedBy: 'alice'));
        $this->store->put(Extractions::make(5, tenant: 'other', uploadedBy: 'alice'));
        $this->store->updateOutcomes = [true, true, false];

        $result = $this->service()->eraseActor($this->tenant, new ActorId('alice'), $this->admin);

        self::assertSame([3, 0, true], [$result->done, $result->remaining, $result->isComplete()], 'the lost race is retried in the same call');
        self::assertSame(['erased', 'carol', 2], [$this->get(1)->uploadedBy->value, $this->get(1)->reviewedBy?->value, $this->get(1)->version]);
        self::assertSame(['carol', 'erased'], [$this->get(2)->uploadedBy->value, $this->get(2)->reviewedBy?->value]);
        self::assertSame('carol', $this->get(3)->uploadedBy->value);
        self::assertSame('erased', $this->get(4)->uploadedBy->value);
        self::assertSame('alice', $this->get(5)->uploadedBy->value, 'another tenant is untouched');
        self::assertSame(['erase:allowed', 'erase:allowed', 'erase:allowed'], $this->audit->summary());
        self::assertSame(['admin', 'erase_actor'], [$this->audit->entries[0]->actor->value, $this->audit->entries[0]->reason]);

        self::assertSame(1, $this->service()->eraseActor(null, new ActorId('alice'), $this->admin)->done, 'every tenant on request');
        self::assertSame('erased', $this->get(5)->uploadedBy->value);
    }

    public function testAnErasureThatKeepsLosingRacesReportsWhatRemains(): void
    {
        $this->store->put(Extractions::make(1, uploadedBy: 'alice'));
        $this->store->updateOutcomes = [false, false, false];

        $result = $this->service()->eraseActor($this->tenant, new ActorId('alice'), $this->admin);

        self::assertSame([0, 1, false], [$result->done, $result->remaining, $result->isComplete()]);
        self::assertSame('alice', $this->get(1)->uploadedBy->value);
        self::assertSame([], $this->audit->summary());
    }

    public function testExportsTheDocumentsOfASubject(): void
    {
        $client = new SubjectRef('client', '7');
        $this->store->put(Extractions::make(1, subjects: [$client], payload: ['total' => '9']));
        $this->store->put(Extractions::make(2, subjects: [new SubjectRef('client', '8')]));
        $this->store->put(Extractions::make(3, tenant: 'other', subjects: [$client]));

        $rows = $this->service()->exportSubject($this->tenant, $client);

        self::assertSame([[
            'document_id'   => SequentialIdGenerator::id(1)->value,
            'document_type' => 'fake',
            'status'        => 'queued',
            'uploaded_at'   => '2026-01-01T10:00:00+00:00',
            'subjects'      => [['type' => 'client', 'id' => '7']],
            'data'          => ['total' => '9'],
        ]], $rows);
    }

    public function testErasesDocumentsLinkedOnlyToTheSubjectAndUnlinksTheOthers(): void
    {
        $client = new SubjectRef('client', '7');
        $other  = new SubjectRef('project', 'p');
        $only   = $this->store->put(Extractions::make(1, subjects: [$client]));
        $this->sources->seed($only->source->reference, 'x');
        $this->store->put(Extractions::make(2, subjects: [$client, $other], partyMatches: ['vendor' => [new PartyMatch($client, 0.9, 'tax_id'), new PartyMatch($other, 0.5, 'name')], 'customer' => [new PartyMatch($client, 0.8, 'tax_id')]]));
        $this->store->put(Extractions::make(3, subjects: [$other, $client]));
        $this->store->put(Extractions::make(4, subjects: [$other]));
        $this->store->updateOutcomes = [true, false];

        self::assertSame(3, $this->service()->eraseSubject($this->tenant, $client, $this->admin)->done);

        self::assertNull($this->store->get(SequentialIdGenerator::id(1)));
        self::assertFalse($this->sources->has($only->source->reference));
        self::assertSame([['type' => 'project', 'id' => 'p']], SubjectRef::listToArray($this->get(3)->subjects), 'newest first: 3 is unlinked');
        self::assertSame([['type' => 'project', 'id' => 'p']], SubjectRef::listToArray($this->get(2)->subjects), 'the lost race is retried');
        self::assertSame(['vendor'], array_keys($this->get(2)->partyMatches), 'the record leaves the party candidates; empty roles go');
        self::assertSame('p', $this->get(2)->partyMatches['vendor'][0]->subject->id);
        self::assertCount(1, $this->get(4)->subjects);
        self::assertSame(['unlink:allowed', 'erase:allowed', 'unlink:allowed'], $this->audit->summary());
        self::assertSame(['erase_subject', ['subject_type' => 'client', 'subject_id' => '7']], [$this->audit->entries[0]->reason, $this->audit->entries[0]->context]);
        self::assertSame(DocumentErased::REASON_SUBJECT, $this->audit->entries[1]->reason);
        $erased = $this->events->ofClass(DocumentErased::class);
        self::assertCount(1, $erased);
        self::assertSame([SequentialIdGenerator::id(1)->value, 'acme', 'fake', DocumentErased::REASON_SUBJECT], [$erased[0]->documentId->value, $erased[0]->tenant->value, $erased[0]->documentType, $erased[0]->reason]);
        self::assertSame([$client], $erased[0]->subjects);
    }

    public function testFindsDocumentsByAPartyKey(): void
    {
        $doc = $this->store->put(Extractions::make(1, payload: ['vendor' => ['tax_id' => 'B12345678']]));
        $this->store->setPartyKeys($doc->id, $this->keys()->ofParty($this->tenant, new Party(taxId: 'B12345678')));
        $this->store->put(Extractions::make(2));

        $rows = $this->service()->findByPartyKey($this->tenant, ' b-1234 5678 ');

        self::assertSame([SequentialIdGenerator::id(1)->value], array_column($rows, 'document_id'));
        self::assertSame([], $this->service()->findByPartyKey(new TenantId('other'), 'B12345678'));
    }

    public function testPartySearchIsRefusedWhenPartyKeysAreOff(): void
    {
        $this->expectException(UnexpectedValueException::class);

        (new PersonalData($this->store, $this->sources, new SequentialIdGenerator(), new ImmediateWriteRunner(), $this->events, new Auditor($this->audit), new MockClock(Extractions::NOW)))->findByPartyKey($this->tenant, 'B12345678');
    }

    private function keys(): PartyKeys
    {
        return new PartyKeys(str_repeat('test-party-key-', 3));
    }

    public function testErasesOneDocument(): void
    {
        $doc = $this->store->put(Extractions::make(1, subjects: [new SubjectRef('client', '1')]));
        $this->sources->seed($doc->source->reference, 'x');

        $this->service()->eraseDocument($this->tenant, $doc->id, $this->admin);

        self::assertSame([], $this->store->all());
        self::assertFalse($this->sources->has($doc->source->reference));
        self::assertSame(['erase:allowed'], $this->audit->summary());
        self::assertSame(['admin', DocumentErased::REASON_DOCUMENT], [$this->audit->entries[0]->actor->value, $this->audit->entries[0]->reason]);
        $erased = $this->events->ofClass(DocumentErased::class)[0];
        self::assertSame(DocumentErased::REASON_DOCUMENT, $erased->reason);
        self::assertEquals(new DateTimeImmutable(Extractions::NOW), $erased->occurredAt);
    }

    public function testErasingAnotherTenantsDocumentIsNotFound(): void
    {
        $this->store->put(Extractions::make(1, tenant: 'other'));

        $this->expectException(ExtractionNotFoundException::class);
        $this->service()->eraseDocument($this->tenant, SequentialIdGenerator::id(1), $this->admin);
    }

    public function testAFileThatCannotBeDeletedIsLoggedAndTheErasureGoesOn(): void
    {
        $this->store->put(Extractions::make(1));
        $this->sources->deleteFailure = new RuntimeException('busy');

        $this->service()->eraseDocument($this->tenant, SequentialIdGenerator::id(1), $this->admin);

        self::assertSame([], $this->store->all());
        self::assertSame(['warning: Document extract: an erased document file could not be deleted.'], $this->logger->lines());
        self::assertCount(1, $this->events->events);
    }

    public function testErasesATenantInBatches(): void
    {
        $this->store->put(Extractions::make(1));
        $this->store->put(Extractions::make(2));
        $this->store->put(Extractions::make(3, tenant: 'other'));

        self::assertSame(2, $this->service()->eraseTenant($this->tenant, $this->admin)->done);
        self::assertSame(0, $this->service()->eraseTenant($this->tenant, $this->admin)->done);
        self::assertCount(1, $this->store->all());
        self::assertSame([DocumentErased::REASON_TENANT, DocumentErased::REASON_TENANT], array_column($this->events->ofClass(DocumentErased::class), 'reason'));
    }

    private function get(int $n): Extraction
    {
        return $this->store->get(SequentialIdGenerator::id($n)) ?? throw new RuntimeException('missing');
    }

    private function service(): PersonalData
    {
        return new PersonalData($this->store, $this->sources, new SequentialIdGenerator(), new ImmediateWriteRunner(), $this->events, new Auditor($this->audit), new MockClock(Extractions::NOW), $this->keys(), $this->logger);
    }
}
