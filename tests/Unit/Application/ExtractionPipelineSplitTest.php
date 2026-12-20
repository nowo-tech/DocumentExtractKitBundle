<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Tests\Unit\Application;

use LogicException;
use Nowo\DocumentExtractKitBundle\Application\Auditor;
use Nowo\DocumentExtractKitBundle\Application\DocumentTypeRegistry;
use Nowo\DocumentExtractKitBundle\Application\EngineRegistry;
use Nowo\DocumentExtractKitBundle\Application\ExtractionPipeline;
use Nowo\DocumentExtractKitBundle\Application\PartyMatcher;
use Nowo\DocumentExtractKitBundle\Application\Settings;
use Nowo\DocumentExtractKitBundle\Domain\Event\DocumentExtracted;
use Nowo\DocumentExtractKitBundle\Domain\Extraction\EngineCandidate;
use Nowo\DocumentExtractKitBundle\Domain\Model\DocumentId;
use Nowo\DocumentExtractKitBundle\Domain\Model\Extraction;
use Nowo\DocumentExtractKitBundle\Domain\Model\ExtractionStatus;
use Nowo\DocumentExtractKitBundle\Domain\Model\PartyMatch;
use Nowo\DocumentExtractKitBundle\Domain\Model\SubjectRef;
use Nowo\DocumentExtractKitBundle\Domain\Port\EngineKind;
use Nowo\DocumentExtractKitBundle\Domain\Validation\Issue;
use Nowo\DocumentExtractKitBundle\Tests\Support\ConfigurableTenantPolicy;
use Nowo\DocumentExtractKitBundle\Tests\Support\Extractions;
use Nowo\DocumentExtractKitBundle\Tests\Support\FakeConfigProvider;
use Nowo\DocumentExtractKitBundle\Tests\Support\FakeDocumentType;
use Nowo\DocumentExtractKitBundle\Tests\Support\FakePdfPageCopier;
use Nowo\DocumentExtractKitBundle\Tests\Support\ImmediateWriteRunner;
use Nowo\DocumentExtractKitBundle\Tests\Support\InMemoryExtractionStore;
use Nowo\DocumentExtractKitBundle\Tests\Support\RecordingAuditSink;
use Nowo\DocumentExtractKitBundle\Tests\Support\RecordingEventDispatcher;
use Nowo\DocumentExtractKitBundle\Tests\Support\RecordingLogger;
use Nowo\DocumentExtractKitBundle\Tests\Support\RecordingQueue;
use Nowo\DocumentExtractKitBundle\Tests\Support\ScriptedBudgetGuard;
use Nowo\DocumentExtractKitBundle\Tests\Support\ScriptedExtractor;
use Nowo\DocumentExtractKitBundle\Tests\Support\ScriptedPartyResolver;
use Nowo\DocumentExtractKitBundle\Tests\Support\SequentialIdGenerator;
use Nowo\DocumentExtractKitBundle\Tests\Support\TempDirSourceFileStore;
use Nowo\DocumentExtractKitBundle\Tests\Support\TempScratchFiles;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

use function array_keys;
use function array_map;

/**
 * A file with several documents (a Norma 43 file with several accounts, Q-DX2-6): siblings in the same write as the
 * outcome and only when it wins, `ACCOUNTS_IGNORED` when splitting is off, `too_many_accounts` above the cap, siblings
 * of a re-upload pointing at the earlier parts; card numbers masked before storage and in the text handed on.
 */
#[CoversClass(ExtractionPipeline::class)]
final class ExtractionPipelineSplitTest extends TestCase
{
    private InMemoryExtractionStore $store;

    private TempDirSourceFileStore $sources;

    private TempScratchFiles $scratch;

    private ScriptedPartyResolver $resolver;

    private SequentialIdGenerator $ids;

    private RecordingEventDispatcher $events;

    private RecordingLogger $logger;

    protected function setUp(): void
    {
        $this->store    = new InMemoryExtractionStore();
        $this->sources  = new TempDirSourceFileStore();
        $this->scratch  = new TempScratchFiles();
        $this->resolver = new ScriptedPartyResolver();
        $this->ids      = new SequentialIdGenerator(10);
        $this->events   = new RecordingEventDispatcher();
        $this->logger   = new RecordingLogger();
    }

    protected function tearDown(): void
    {
        $this->sources->cleanUp();
    }

    public function testEveryFurtherAccountBecomesASiblingInTheSameWrite(): void
    {
        $subjects = [new SubjectRef('client', '7')];
        $this->seed(subjects: $subjects);
        $this->resolver->answers['vendor'] = [new PartyMatch(new SubjectRef('supplier', 's1'), 0.9, PartyMatch::TAX_ID_EXACT)];
        $engine                            = $this->parser(['total' => '10.00'], [['total' => '20.00', 'vendor' => ['name' => 'Acme']], ['total' => null]]);

        self::assertSame(ExtractionStatus::PendingReview, $this->pipeline([$engine])->process(SequentialIdGenerator::id(1)));

        $first = $this->get(1);
        self::assertSame([SequentialIdGenerator::id(1)->value, 1], [$first->splitGroup?->value, $first->splitPart]);
        $group = $this->store->splitGroup($first->tenant, SequentialIdGenerator::id(1));
        self::assertSame([1, 2, 3], array_map(static fn (Extraction $e): ?int => $e->splitPart, $group));
        $second = $this->get($group[1]->id);
        $third  = $this->get($group[2]->id);
        foreach ([$second, $third] as $sibling) {
            self::assertSame(ExtractionStatus::PendingReview, $sibling->status);
            self::assertSame(SequentialIdGenerator::id(1)->value, $sibling->splitGroup?->value);
            self::assertEquals($first->source, $sibling->source);
            self::assertEquals($first->tenant, $sibling->tenant);
            self::assertSame('alice', $sibling->uploadedBy->value);
            self::assertEquals($first->createdAt, $sibling->createdAt);
            self::assertSame($subjects, $sibling->subjects);
            self::assertSame(['csv', 1], [$sibling->engine, $sibling->version]);
            self::assertEquals($first->sourcePurgeAfter, $sibling->sourcePurgeAfter);
            self::assertEquals($first->dataPurgeAfter, $sibling->dataPurgeAfter);
            self::assertNull($sibling->duplicateOf);
            self::assertNull($sibling->claimedAt);
        }
        self::assertSame('20.00', $second->payload['total']);
        self::assertSame([], $second->issues);
        self::assertSame(['vendor'], array_keys($second->partyMatches));
        self::assertSame(['TOTAL_MISSING'], array_map(static fn (Issue $i): string => $i->code, $third->issues));
        self::assertSame([], $first->partyMatches);

        $extracted = $this->events->ofClass(DocumentExtracted::class);
        self::assertSame([SequentialIdGenerator::id(1)->value, $second->id->value, $third->id->value], array_map(static fn (DocumentExtracted $e): string => $e->documentId->value, $extracted));
        foreach ($extracted as $event) {
            self::assertSame(SequentialIdGenerator::id(1)->value, $event->splitGroup?->value);
            self::assertSame(ExtractionStatus::PendingReview, $event->status);
        }
    }

    public function testAFileReadAsOneDocumentIsNotSplit(): void
    {
        $this->seed();

        $this->pipeline([$this->parser(['total' => '1.00'])])->process(SequentialIdGenerator::id(1));

        self::assertNull($this->get(1)->splitGroup);
        self::assertNull($this->get(1)->splitPart);
        self::assertNull($this->events->ofClass(DocumentExtracted::class)[0]->splitGroup);
        self::assertCount(1, $this->store->all());
    }

    public function testALostWriteLeavesNoSiblings(): void
    {
        $this->seed();
        // The claim wins; every outcome write loses (the row keeps its claim, so all three tries are made).
        $this->store->updateOutcomes = [true, false, false, false];

        self::assertNull($this->pipeline([$this->parser(['total' => '1.00'], [['total' => '2.00']])])->process(SequentialIdGenerator::id(1)));
        self::assertCount(1, $this->store->all());
        self::assertSame([], $this->events->ofClass(DocumentExtracted::class));
    }

    public function testAProcessedDocumentIsNeverSplitTwice(): void
    {
        $this->seed();
        $pipeline = $this->pipeline([$this->parser(['total' => '1.00'], [['total' => '2.00']])]);

        $pipeline->process(SequentialIdGenerator::id(1));
        self::assertNull($pipeline->process(SequentialIdGenerator::id(1)));
        self::assertCount(2, $this->store->all());
    }

    public function testSplittingOffKeepsTheFirstAccountAndWarns(): void
    {
        $this->seed();

        $this->pipeline([$this->parser(['total' => '1.00'], [['total' => '2.00']])], new Settings(new FakeConfigProvider(), splitAccounts: false))->process(SequentialIdGenerator::id(1));

        $doc = $this->get(1);
        self::assertSame(ExtractionStatus::PendingReview, $doc->status);
        self::assertNull($doc->splitGroup);
        self::assertSame(['ACCOUNTS_IGNORED'], array_map(static fn (Issue $i): string => $i->code, $doc->issues));
        self::assertSame('account', $doc->issues[0]->field);
        self::assertCount(1, $this->store->all());
    }

    public function testMoreAccountsThanAllowedFailTheFile(): void
    {
        $this->seed();
        $ocr = new ScriptedExtractor('ocr', EngineKind::Local, [ScriptedExtractor::candidate(['total' => '9.00'])]);

        $status = $this->pipeline([$this->parser(['total' => '1.00'], [['total' => '2.00'], ['total' => '3.00']]), $ocr], new Settings(new FakeConfigProvider(), maxAccounts: 2))->process(SequentialIdGenerator::id(1));

        self::assertSame(ExtractionStatus::Failed, $status);
        self::assertSame('too_many_accounts', $this->get(1)->failure);
        self::assertSame([], $this->get(1)->payload);
        self::assertSame([], $ocr->inputs);
        self::assertCount(1, $this->store->all());
        self::assertContains('warning: Document extract: the file holds more accounts than allowed.', $this->logger->lines());
    }

    public function testTheCapIsNotCheckedWhenSplittingIsOff(): void
    {
        $this->seed();

        $status = $this->pipeline([$this->parser(['total' => '1.00'], [['total' => '2.00'], ['total' => '3.00']])], new Settings(new FakeConfigProvider(), splitAccounts: false, maxAccounts: 2))->process(SequentialIdGenerator::id(1));

        self::assertSame(ExtractionStatus::PendingReview, $status);
    }

    public function testSiblingsOfAReUploadPointAtTheEarlierParts(): void
    {
        $this->store->put(Extractions::make(2, status: ExtractionStatus::Approved, splitGroup: 2, splitPart: 1));
        $this->store->put(Extractions::make(3, status: ExtractionStatus::Approved, splitGroup: 2, splitPart: 2));
        $this->store->put(Extractions::make(4, status: ExtractionStatus::Approved, splitGroup: 2, splitPart: 3));
        $this->seed(duplicateOf: 2);

        $this->pipeline([$this->parser(['total' => '1.00'], [['total' => '2.00'], ['total' => '3.00'], ['total' => '4.00']])])->process(SequentialIdGenerator::id(1));

        $parts = [];
        foreach ($this->store->splitGroup($this->get(1)->tenant, SequentialIdGenerator::id(1)) as $part) {
            $parts[$part->splitPart] = $part->duplicateOf?->value;
        }
        self::assertSame([1 => SequentialIdGenerator::id(2)->value, 2 => SequentialIdGenerator::id(3)->value, 3 => SequentialIdGenerator::id(4)->value, 4 => null], $parts);
    }

    public function testADuplicateOfAnUnsplitFileHasNoEarlierParts(): void
    {
        $this->store->put(Extractions::make(2, status: ExtractionStatus::Approved));
        $this->seed(duplicateOf: 2);

        $this->pipeline([$this->parser(['total' => '1.00'], [['total' => '2.00']])])->process(SequentialIdGenerator::id(1));

        $group = $this->store->splitGroup($this->get(1)->tenant, SequentialIdGenerator::id(1));
        self::assertNull($group[1]->duplicateOf);
    }

    public function testCardNumbersAreMaskedInEveryPayloadAndInTheTextHandedOn(): void
    {
        $this->seed();
        $ocr    = new ScriptedExtractor('ocr', EngineKind::Local, [ScriptedExtractor::candidate(['total' => null, 'number' => 'Card 4111 1111 1111 1111'], text: 'Paid 4111111111111111', textConfidence: 0.9)]);
        $second = new ScriptedExtractor('model', EngineKind::Local, [new EngineCandidate(['total' => '1.00', 'number' => 'INV-4111111111111111'], siblings: [['total' => '2.00', 'number' => '5555555555554444']])]);

        $this->pipeline([$ocr, $second])->process(SequentialIdGenerator::id(1));

        self::assertSame('Paid ************1111', $second->inputs[0]->text);
        $first = $this->get(1);
        self::assertSame(['total' => '1.00', 'number' => 'INV-4111111111111111'], $first->payload);
        $sibling = $this->store->splitGroup($first->tenant, SequentialIdGenerator::id(1))[1];
        self::assertSame('************4444', $this->get($sibling->id)->payload['number']);
    }

    public function testTheBestCandidateMaskedToo(): void
    {
        $this->seed();
        $ocr = new ScriptedExtractor('ocr', EngineKind::Local, [ScriptedExtractor::candidate(['total' => null, 'number' => '4111111111111111'])]);

        $this->pipeline([$ocr])->process(SequentialIdGenerator::id(1));

        self::assertSame('************1111', $this->get(1)->payload['number']);
    }

    /**
     * @param array<string, mixed> $fields
     * @param list<array<string, mixed>> $siblings
     */
    private function parser(array $fields, array $siblings = []): ScriptedExtractor
    {
        return new ScriptedExtractor('csv', EngineKind::Parser, [new EngineCandidate($fields, [], 1.0, siblings: $siblings)]);
    }

    /**
     * @param list<ScriptedExtractor> $engines
     */
    private function pipeline(array $engines, ?Settings $settings = null, string $prefer = 'local'): ExtractionPipeline
    {
        $scratch = $this->scratch;

        return new ExtractionPipeline(
            $this->store,
            $this->sources,
            $scratch,
            new DocumentTypeRegistry([new FakeDocumentType()]),
            new EngineRegistry($engines, $prefer),
            $settings ?? new Settings(new FakeConfigProvider()),
            new ConfigurableTenantPolicy(),
            new ScriptedBudgetGuard(),
            new PartyMatcher($this->resolver),
            $this->ids,
            new ImmediateWriteRunner(),
            new RecordingQueue(),
            $this->events,
            new Auditor(new RecordingAuditSink()),
            new MockClock(Extractions::NOW),
            $this->logger,
            new FakePdfPageCopier($scratch),
        );
    }

    /**
     * @param list<SubjectRef> $subjects
     */
    private function seed(array $subjects = [], ?int $duplicateOf = null): void
    {
        $doc = $this->store->put(Extractions::make(1, subjects: $subjects, mediaType: 'text/plain', duplicateOf: $duplicateOf));
        $this->sources->seed($doc->source->reference, 'bytes');
    }

    private function get(DocumentId|int $id): Extraction
    {
        return $this->store->get($id instanceof DocumentId ? $id : SequentialIdGenerator::id($id)) ?? throw new LogicException('Not stored.');
    }
}
