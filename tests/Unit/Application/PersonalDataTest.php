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
use Nowo\DocumentExtractKitBundle\Infrastructure\Dbal\UnreadablePayloadException;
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
use function array_filter;
use function array_keys;
use function array_map;
use function array_values;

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
        $this->store->put(Extractions::make(4, uploadedBy: 'alice', idempotencyKey: 'retry-1'));
        $this->store->put(Extractions::make(5, tenant: 'other', uploadedBy: 'alice'));
        $this->store->unreadable[SequentialIdGenerator::id(1)->value] = true;
        $this->store->updateOutcomes                                  = [true, true, false];

        $result = $this->service()->eraseActor($this->tenant, new ActorId('alice'), $this->admin);

        self::assertSame([3, 0, true], [$result->done, $result->remaining, $result->isComplete()], 'the lost race is retried in the same call');
        self::assertSame(['erased', 'carol', 2], [$this->get(1)->uploadedBy->value, $this->get(1)->reviewedBy?->value, $this->get(1)->version]);
        self::assertSame(['carol', 'erased'], [$this->get(2)->uploadedBy->value, $this->get(2)->reviewedBy?->value]);
        self::assertSame('carol', $this->get(3)->uploadedBy->value);
        self::assertSame(['erased', null], [$this->get(4)->uploadedBy->value, $this->get(4)->idempotencyKey], 'the retry key goes with the uploader id');
        self::assertSame('alice', $this->get(5)->uploadedBy->value, 'another tenant is untouched');
        self::assertSame([[], [], [], []], array_column($this->store->metadataWrites, 2), 'metadata only: document 1 cannot be decrypted and is still erased');
        self::assertSame(['erase:allowed', 'erase:allowed', 'erase:allowed'], $this->audit->summary());
        self::assertSame(['admin', 'erase_actor'], [$this->audit->entries[0]->actor->value, $this->audit->entries[0]->reason]);

        self::assertSame(1, $this->service()->eraseActor(null, new ActorId('alice'), $this->admin)->done, 'every tenant on request');
        self::assertSame('erased', $this->get(5)->uploadedBy->value);
    }

    public function testThePlaceholderIdIsNeverErasedAgain(): void
    {
        $this->store->put(Extractions::make(1, uploadedBy: PersonalData::ERASED, reviewedBy: PersonalData::ERASED));

        $result = $this->service()->eraseActor(null, new ActorId(PersonalData::ERASED), $this->admin);

        self::assertSame([0, 0, true], [$result->done, $result->remaining, $result->isComplete()], 'short-circuits instead of matching its own replacement forever');
        self::assertSame([], $this->store->updates);
        self::assertSame([], $this->audit->summary());
        self::assertSame(['notice: Document extract: "erased" is the placeholder of erased actors; nothing to erase.'], $this->logger->lines());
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

        $result = $this->service()->eraseSubject($this->tenant, $client, $this->admin);

        self::assertSame([4, 0], [$result->done, $result->remaining], '1 erased, 2 and 3 unlinked, then the candidates of 2');
        self::assertNull($this->store->get(SequentialIdGenerator::id(1)));
        self::assertFalse($this->sources->has($only->source->reference));
        self::assertSame([['type' => 'project', 'id' => 'p']], SubjectRef::listToArray($this->get(2)->subjects));
        self::assertSame([['type' => 'project', 'id' => 'p']], SubjectRef::listToArray($this->get(3)->subjects), 'the lost race is retried');
        self::assertSame(['vendor'], array_keys($this->get(2)->partyMatches), 'the record leaves the party candidates; empty roles go');
        self::assertSame('p', $this->get(2)->partyMatches['vendor'][0]->subject->id);
        self::assertCount(1, $this->get(4)->subjects);
        self::assertSame(['erase:allowed', 'unlink:allowed', 'unlink:allowed'], $this->audit->summary());
        self::assertSame(['erase_subject', ['subject_type' => 'client', 'subject_id' => '7']], [$this->audit->entries[1]->reason, $this->audit->entries[1]->context]);
        self::assertSame(DocumentErased::REASON_SUBJECT, $this->audit->entries[0]->reason);
        $erased = $this->events->ofClass(DocumentErased::class);
        self::assertCount(1, $erased);
        self::assertSame([SequentialIdGenerator::id(1)->value, 'acme', 'fake', DocumentErased::REASON_SUBJECT], [$erased[0]->documentId->value, $erased[0]->tenant->value, $erased[0]->documentType, $erased[0]->reason]);
        self::assertSame([$client], $erased[0]->subjects);
    }

    /**
     * ZLA-v-I-6: the record also leaves the candidates of documents it is not linked to; ZLA-v-L-1: rows whose data
     * cannot be decrypted are still erased or unlinked, and lose their candidates (they cannot be filtered).
     */
    public function testTheRecordLeavesThePartyCandidatesOfEveryDocumentOfTheTenant(): void
    {
        $client  = new SubjectRef('client', '7');
        $other   = new SubjectRef('project', 'p');
        $matches = ['vendor' => [new PartyMatch($client, 0.9, 'tax_id'), new PartyMatch($other, 0.5, 'name')]];
        $this->store->put(Extractions::make(1, partyMatches: $matches));
        $this->store->put(Extractions::make(2, partyMatches: ['customer' => [new PartyMatch($other, 0.5, 'name')]]));
        $this->store->put(Extractions::make(3, tenant: 'other', partyMatches: $matches));
        $this->store->put(Extractions::make(4, subjects: [$client]));
        $this->store->put(Extractions::make(5, subjects: [$client, $other], partyMatches: $matches));
        $this->store->put(Extractions::make(6, partyMatches: $matches));
        foreach ([4, 5, 6] as $n) {
            $this->store->unreadable[SequentialIdGenerator::id($n)->value] = true;
        }

        $result = $this->service()->eraseSubject($this->tenant, $client, $this->admin);

        self::assertSame([5, 0], [$result->done, $result->remaining], '4 erased, 5 unlinked; candidates of 1, 5 and 6');
        self::assertSame(['p'], array_map(static fn (PartyMatch $m): string => $m->subject->id, $this->get(1)->partyMatches['vendor']), 'not linked, still cleaned');
        self::assertCount(1, $this->get(2)->partyMatches['customer'] ?? [], 'nothing to change');
        self::assertCount(2, $this->get(3)->partyMatches['vendor'] ?? [], 'another tenant is untouched');
        self::assertNull($this->store->get(SequentialIdGenerator::id(4)), 'an unreadable document linked only to the record is erased');
        self::assertSame([['type' => 'project', 'id' => 'p']], SubjectRef::listToArray($this->get(5)->subjects));
        self::assertSame([], $this->get(5)->partyMatches, 'unreadable: every candidate goes');
        self::assertSame([], $this->get(6)->partyMatches);
        self::assertSame([[SequentialIdGenerator::id(5)->value, ['partyMatches']], [SequentialIdGenerator::id(6)->value, ['partyMatches']]], array_values(array_map(
            static fn (array $w): array => [$w[0], $w[2]],
            array_filter($this->store->metadataWrites, static fn (array $w): bool => $w[2] !== []),
        )));
        self::assertSame(['document_id' => SequentialIdGenerator::id(5)->value, 'exception_class' => UnreadablePayloadException::class], $this->logger->records[0][2]);
        self::assertSame(
            ['warning: Document extract: the party candidates of a row that cannot be read are dropped.', 'warning: Document extract: the party candidates of a row that cannot be read are dropped.'],
            $this->logger->lines(),
        );
    }

    public function testCandidatesThatKeepLosingRacesAreReportedAsRemaining(): void
    {
        $client = new SubjectRef('client', '7');
        $this->store->put(Extractions::make(1, partyMatches: ['vendor' => [new PartyMatch($client, 0.9, 'tax_id')]]));
        $this->store->put(Extractions::make(2, partyMatches: ['vendor' => [new PartyMatch($client, 0.9, 'tax_id')]]));
        $this->store->unreadable[SequentialIdGenerator::id(2)->value] = true;
        $this->store->updateOutcomes                                  = [false, false, false, false, false, false];

        $result = $this->service()->eraseSubject($this->tenant, $client, $this->admin);

        self::assertSame([0, 2, false], [$result->done, $result->remaining, $result->isComplete()]);
        self::assertCount(1, $this->get(1)->partyMatches['vendor'] ?? []);
    }

    public function testADocumentGoneDuringTheScanIsSkipped(): void
    {
        $client = new SubjectRef('client', '7');
        $this->store->put(Extractions::make(1, partyMatches: ['vendor' => [new PartyMatch($client, 0.9, 'tax_id')]]));
        $this->store->put(Extractions::make(2, partyMatches: ['vendor' => [new PartyMatch($client, 0.9, 'tax_id')]]));
        $this->store->unreadable[SequentialIdGenerator::id(2)->value] = true;
        $store                                                        = $this->store;
        $this->store->put(Extractions::make(3, partyMatches: ['vendor' => [new PartyMatch($client, 0.9, 'tax_id')]]));
        $this->store->beforeUpdate = static function () use ($store): void {
            // While document 1 is written, 2 (unreadable) and 3 are deleted by someone else.
            $store->delete(SequentialIdGenerator::id(2));
            $store->unreadable[SequentialIdGenerator::id(2)->value] = true;
            $store->delete(SequentialIdGenerator::id(3));
        };

        $result = $this->service()->eraseSubject($this->tenant, $client, $this->admin);

        self::assertSame([1, 0], [$result->done, $result->remaining], 'gone during the scan: nothing left to clean');
        self::assertSame([], $this->get(1)->partyMatches);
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

    public function testAnUnreadableDocumentIsStillErased(): void
    {
        $doc                                      = $this->store->put(Extractions::make(1, payload: ['total' => '9']));
        $this->store->unreadable[$doc->id->value] = true;

        $this->service()->eraseDocument($this->tenant, $doc->id, $this->admin);

        self::assertSame([], $this->store->all());
        self::assertSame([$doc->id->value], $this->store->deleted);
    }

    public function testErasingAnUnknownDocumentIsNotFound(): void
    {
        $this->expectException(ExtractionNotFoundException::class);
        $this->service()->eraseDocument($this->tenant, SequentialIdGenerator::id(9), $this->admin);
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
        $this->store->unreadable[SequentialIdGenerator::id(2)->value] = true;
        $this->store->put(Extractions::make(3, tenant: 'other'));

        self::assertSame(2, $this->service()->eraseTenant($this->tenant, $this->admin)->done);
        self::assertSame(0, $this->service()->eraseTenant($this->tenant, $this->admin)->done);
        self::assertCount(1, $this->store->all());
        self::assertSame([DocumentErased::REASON_TENANT, DocumentErased::REASON_TENANT], array_column($this->events->ofClass(DocumentErased::class), 'reason'));
    }

    public function testErasingOnePartOfASplitFileErasesEverySibling(): void
    {
        $doc = $this->store->put(Extractions::make(2, reference: 'acme/file', splitGroup: 1, splitPart: 2));
        $this->store->put(Extractions::make(1, reference: 'acme/file', splitGroup: 1, splitPart: 1));
        $this->store->put(Extractions::make(3, reference: 'acme/file', splitGroup: 1, splitPart: 3));
        $this->store->put(Extractions::make(4, tenant: 'other', reference: 'other/file', splitGroup: 1, splitPart: 4));
        $this->store->put(Extractions::make(5));
        $this->sources->seed('acme/file', 'x');

        $this->service()->eraseDocument($this->tenant, $doc->id, $this->admin);

        self::assertSame([SequentialIdGenerator::id(4)->value, SequentialIdGenerator::id(5)->value], array_map(static fn (Extraction $e): string => $e->id->value, $this->store->all()));
        self::assertFalse($this->sources->has('acme/file'));
        self::assertSame(['erase:allowed', 'erase:allowed', 'erase:allowed'], $this->audit->summary());
        self::assertSame([SequentialIdGenerator::id(2)->value, SequentialIdGenerator::id(1)->value, SequentialIdGenerator::id(3)->value], array_map(static fn (DocumentErased $e): string => $e->documentId->value, $this->events->ofClass(DocumentErased::class)));
    }

    public function testErasingATenantErasesASplitFileOnce(): void
    {
        $this->store->put(Extractions::make(1, splitGroup: 1, splitPart: 1));
        $this->store->put(Extractions::make(2, splitGroup: 1, splitPart: 2));

        self::assertSame(2, $this->service()->eraseTenant($this->tenant, $this->admin)->done);
        self::assertSame([], $this->store->all());
        self::assertCount(2, $this->events->ofClass(DocumentErased::class));
    }

    public function testTheExportOfASubjectCoversTheSiblingsOfItsFiles(): void
    {
        $client = new SubjectRef('client', '7');
        $this->store->put(Extractions::make(1, subjects: [$client], payload: ['total' => '1'], splitGroup: 1, splitPart: 1));
        // Unlinked from the record later, still read from the same file.
        $this->store->put(Extractions::make(2, payload: ['total' => '2'], splitGroup: 1, splitPart: 2));
        $this->store->put(Extractions::make(3, subjects: [$client], payload: ['total' => '3'], splitGroup: 1, splitPart: 3));

        $rows = $this->service()->exportSubject($this->tenant, $client);

        self::assertEqualsCanonicalizing([['total' => '1'], ['total' => '2'], ['total' => '3']], array_column($rows, 'data'));
        self::assertCount(3, $rows);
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
