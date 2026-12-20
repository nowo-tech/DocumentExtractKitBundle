<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Tests\Unit\Application;

use LogicException;
use Nowo\DocumentExtractKitBundle\Application\Auditor;
use Nowo\DocumentExtractKitBundle\Application\AutoApproval;
use Nowo\DocumentExtractKitBundle\Application\DocumentTypeRegistry;
use Nowo\DocumentExtractKitBundle\Application\EngineRegistry;
use Nowo\DocumentExtractKitBundle\Application\ExtractionPipeline;
use Nowo\DocumentExtractKitBundle\Application\PartyMatcher;
use Nowo\DocumentExtractKitBundle\Application\ReviewService;
use Nowo\DocumentExtractKitBundle\Application\Settings;
use Nowo\DocumentExtractKitBundle\Domain\Event\DocumentApproved;
use Nowo\DocumentExtractKitBundle\Domain\Event\DocumentExtracted;
use Nowo\DocumentExtractKitBundle\Domain\Event\ExtractionUsageRecorded;
use Nowo\DocumentExtractKitBundle\Domain\Exception\StaleExtractionException;
use Nowo\DocumentExtractKitBundle\Domain\Extraction\EngineCandidate;
use Nowo\DocumentExtractKitBundle\Domain\Model\ActorId;
use Nowo\DocumentExtractKitBundle\Domain\Model\DocumentId;
use Nowo\DocumentExtractKitBundle\Domain\Model\Extraction;
use Nowo\DocumentExtractKitBundle\Domain\Model\ExtractionStatus;
use Nowo\DocumentExtractKitBundle\Domain\Model\TenantId;
use Nowo\DocumentExtractKitBundle\Domain\Port\EngineKind;
use Nowo\DocumentExtractKitBundle\Domain\Port\WriteRunnerInterface;
use Nowo\DocumentExtractKitBundle\Domain\Validation\Issue;
use Nowo\DocumentExtractKitBundle\Tests\Support\AutoApprovalTenantPolicy;
use Nowo\DocumentExtractKitBundle\Tests\Support\ConfigurableSubjectAccess;
use Nowo\DocumentExtractKitBundle\Tests\Support\Extractions;
use Nowo\DocumentExtractKitBundle\Tests\Support\FakeConfigProvider;
use Nowo\DocumentExtractKitBundle\Tests\Support\FakeDocumentType;
use Nowo\DocumentExtractKitBundle\Tests\Support\FakePdfPageCopier;
use Nowo\DocumentExtractKitBundle\Tests\Support\ImmediateWriteRunner;
use Nowo\DocumentExtractKitBundle\Tests\Support\InMemoryExtractionStore;
use Nowo\DocumentExtractKitBundle\Tests\Support\RecordingAuditSink;
use Nowo\DocumentExtractKitBundle\Tests\Support\RecordingEventDispatcher;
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

use function array_map;

/**
 * The auto-approval in the pipeline (S6): in the same write unit as the `pending_review` outcome, as a separate status
 * change; events after the commit (extracted, then approved automatically); never for a document the masking or the
 * validation flagged, an engine not listed, a split file with an issue, a lost write; a replayed unit starts over; a
 * reviewer acting on any version the run wrote is refused.
 */
#[CoversClass(ExtractionPipeline::class)]
#[CoversClass(AutoApproval::class)]
final class ExtractionPipelineAutoApprovalTest extends TestCase
{
    private InMemoryExtractionStore $store;

    private TempDirSourceFileStore $sources;

    private RecordingEventDispatcher $events;

    private RecordingAuditSink $audit;

    private AutoApprovalTenantPolicy $policy;

    protected function setUp(): void
    {
        $this->store   = new InMemoryExtractionStore();
        $this->sources = new TempDirSourceFileStore();
        $this->events  = new RecordingEventDispatcher();
        $this->audit   = new RecordingAuditSink();
        $this->policy  = new AutoApprovalTenantPolicy();
    }

    protected function tearDown(): void
    {
        $this->sources->cleanUp();
    }

    public function testACleanBankFileIsApprovedInTheSameWriteUnit(): void
    {
        $this->seed();
        $writer = new ImmediateWriteRunner();

        $status = $this->pipeline([$this->parser(['total' => '10.00'])], writer: $writer)->process(SequentialIdGenerator::id(1));

        self::assertSame(ExtractionStatus::Approved, $status);
        $doc = $this->get(1);
        self::assertSame([ExtractionStatus::Approved, 4, true, 'system:auto-approval'], [$doc->status, $doc->version, $doc->decidedAutomatically, $doc->reviewedBy?->value]);
        self::assertSame(2, $writer->calls, 'the claim, then the outcome and the approval in one unit');
        $writes = array_map(static fn (array $u): string => $u[0]->status->value . '@' . $u[1], $this->store->updates);
        self::assertSame(['processing@1', 'pending_review@2', 'approved@3'], $writes, 'a separate status change');
        $events = array_map(static fn (object $e): string => $e::class, $this->events->events);
        self::assertSame([ExtractionUsageRecorded::class, DocumentExtracted::class, DocumentApproved::class], $events, 'extracted first, then approved, after the commit');
        $extracted = $this->events->ofClass(DocumentExtracted::class)[0];
        self::assertSame([ExtractionStatus::PendingReview, 3], [$extracted->status, $extracted->extractionVersion]);
        $approved = $this->events->ofClass(DocumentApproved::class)[0];
        self::assertSame([true, 4], [$approved->automatic, $approved->extractionVersion]);
        self::assertContains('approve:automatic', $this->audit->summary());
    }

    public function testAReviewerCanNeverActOnTheVersionsTheRunWrote(): void
    {
        $this->seed();
        $this->pipeline([$this->parser(['total' => '10.00'])])->process(SequentialIdGenerator::id(1));
        $review = new ReviewService($this->store, new DocumentTypeRegistry([new FakeDocumentType()]), new PartyMatcher(new ScriptedPartyResolver()), new Settings(new FakeConfigProvider()), new ConfigurableSubjectAccess(), new SequentialIdGenerator(50), new ImmediateWriteRunner(), $this->events, new Auditor($this->audit), new MockClock(Extractions::NOW));

        foreach ([3, 4] as $version) {
            try {
                $review->reject(new TenantId('acme'), SequentialIdGenerator::id(1), $version, new ActorId('bob'));
                self::fail('A decided document cannot be rejected.');
            } catch (StaleExtractionException) {
                self::assertSame(ExtractionStatus::Approved, $this->get(1)->status);
            }
        }
    }

    public function testAMaskedCardNumberKeepsTheDocumentForAPerson(): void
    {
        $this->seed();

        $status = $this->pipeline([$this->parser(['total' => '10.00', 'number' => 'Card 4111 1111 1111 1111'])])->process(SequentialIdGenerator::id(1));

        self::assertSame(ExtractionStatus::PendingReview, $status);
        $doc = $this->get(1);
        self::assertSame('Card **** **** **** 1111', $doc->payload['number']);
        self::assertSame(['CARD_NUMBER_MASKED:number:warning'], array_map(static fn (Issue $i): string => $i->code . ':' . $i->field . ':' . $i->severity->value, $doc->issues));
        self::assertSame([], $this->events->ofClass(DocumentApproved::class));
    }

    public function testTheMaskedFieldIsNamedByItsPath(): void
    {
        $this->seed();

        $this->pipeline([$this->parser(['total' => '10.00', 'vendor' => ['name' => 'Acme', 'note' => 'card 5555555555554444']])])->process(SequentialIdGenerator::id(1));

        self::assertSame('vendor.note', $this->get(1)->issues[0]->field);
    }

    public function testAValidationIssueOrAnUnlistedEngineIsNeverApproved(): void
    {
        $this->seed();
        self::assertSame(ExtractionStatus::PendingReview, $this->pipeline([$this->parser(['total' => null])])->process(SequentialIdGenerator::id(1)));

        $this->store = new InMemoryExtractionStore();
        $this->seed();
        $ocr = new ScriptedExtractor('tesseract', EngineKind::Local, [ScriptedExtractor::candidate(['total' => '10.00'], default: 1.0)]);
        self::assertSame(ExtractionStatus::PendingReview, $this->pipeline([$ocr])->process(SequentialIdGenerator::id(1)));
        self::assertSame([], $this->events->ofClass(DocumentApproved::class));
    }

    public function testEveryPartOfACleanSplitFileIsApproved(): void
    {
        $this->seed();

        $this->pipeline([$this->parser(['total' => '10.00'], [['total' => '20.00'], ['total' => '30.00']])])->process(SequentialIdGenerator::id(1));

        $group = $this->store->splitGroup(new TenantId('acme'), SequentialIdGenerator::id(1));
        self::assertSame([ExtractionStatus::Approved, ExtractionStatus::Approved, ExtractionStatus::Approved], array_map(fn (Extraction $e): ExtractionStatus => $this->get($e->id)->status, $group));
        self::assertCount(3, $this->events->ofClass(DocumentApproved::class));
        self::assertSame(2, $this->get($group[1]->id)->version, 'inserted pending, then approved');
    }

    public function testASplitFileWithAnIssueInAnyPartWaitsForAPerson(): void
    {
        $this->seed();

        $this->pipeline([$this->parser(['total' => '10.00'], [['total' => null]])])->process(SequentialIdGenerator::id(1));

        foreach ($this->store->splitGroup(new TenantId('acme'), SequentialIdGenerator::id(1)) as $part) {
            self::assertSame(ExtractionStatus::PendingReview, $this->get($part->id)->status);
        }
        self::assertSame([], $this->events->ofClass(DocumentApproved::class));
    }

    public function testALostApprovalWriteLeavesTheDocumentPendingForAPerson(): void
    {
        $this->seed();
        // The claim and the outcome win; the approval's conditional write loses.
        $this->store->updateOutcomes = [true, true, false];

        $status = $this->pipeline([$this->parser(['total' => '10.00'])])->process(SequentialIdGenerator::id(1));

        self::assertSame(ExtractionStatus::PendingReview, $status);
        self::assertFalse($this->get(1)->decidedAutomatically);
        self::assertSame([], $this->events->ofClass(DocumentApproved::class));
        self::assertNotContains('approve:automatic', $this->audit->summary());
    }

    public function testAReplayedWriteUnitStartsOver(): void
    {
        $this->seed();
        // The first attempt of the outcome unit approves, then rolls back (simulated: the next attempt runs on the
        // same rows); the second attempt loses the approval write, so nothing from the first attempt is announced.
        $store  = $this->store;
        $writer = new class($store) implements WriteRunnerInterface {
            private int $units = 0;

            public function __construct(private readonly InMemoryExtractionStore $store)
            {
            }

            public function write(callable $work): mixed
            {
                if (++$this->units !== 2) {
                    return $work();
                }
                $rows = $this->store->all();
                $work();
                foreach ($rows as $row) {
                    $this->store->put($row);
                }
                $this->store->updateOutcomes = [true, false];

                return $work();
            }
        };

        $status = $this->pipeline([$this->parser(['total' => '10.00'])], writer: $writer)->process(SequentialIdGenerator::id(1));

        self::assertSame(ExtractionStatus::PendingReview, $status);
        self::assertSame([], $this->events->ofClass(DocumentApproved::class));
    }

    public function testOffByDefault(): void
    {
        $this->seed();

        self::assertSame(ExtractionStatus::PendingReview, $this->pipeline([$this->parser(['total' => '10.00'])], enabled: false)->process(SequentialIdGenerator::id(1)));
        $this->store = new InMemoryExtractionStore();
        $this->seed();
        self::assertSame(ExtractionStatus::PendingReview, $this->pipeline([$this->parser(['total' => '10.00'])], auto: false)->process(SequentialIdGenerator::id(1)), 'no auto-approval service at all');
    }

    /**
     * @param array<string, mixed> $fields
     * @param list<array<string, mixed>> $siblings
     */
    private function parser(array $fields, array $siblings = []): ScriptedExtractor
    {
        return new ScriptedExtractor('norma43', EngineKind::Parser, [new EngineCandidate($fields, [], 1.0, siblings: $siblings)]);
    }

    /**
     * @param list<ScriptedExtractor> $engines
     */
    private function pipeline(array $engines, bool $enabled = true, bool $auto = true, ?WriteRunnerInterface $writer = null): ExtractionPipeline
    {
        $scratch  = new TempScratchFiles();
        $ids      = new SequentialIdGenerator(10);
        $clock    = new MockClock(Extractions::NOW);
        $settings = new Settings(new FakeConfigProvider());

        return new ExtractionPipeline(
            $this->store,
            $this->sources,
            $scratch,
            new DocumentTypeRegistry([new FakeDocumentType()]),
            new EngineRegistry($engines, 'local'),
            $settings,
            $this->policy,
            new ScriptedBudgetGuard(),
            new PartyMatcher(new ScriptedPartyResolver()),
            $ids,
            $writer ?? new ImmediateWriteRunner(),
            new RecordingQueue(),
            $this->events,
            new Auditor($this->audit),
            $clock,
            pdfPages: new FakePdfPageCopier($scratch),
            autoApproval: $auto ? new AutoApproval($this->policy, $settings, $this->store, $ids, $this->events, new Auditor($this->audit), $clock, $enabled, ['fake']) : null,
        );
    }

    private function seed(): void
    {
        $doc = $this->store->put(Extractions::make(1, mediaType: 'text/plain'));
        $this->sources->seed($doc->source->reference, 'bytes');
    }

    private function get(DocumentId|int $id): Extraction
    {
        return $this->store->get($id instanceof DocumentId ? $id : SequentialIdGenerator::id($id)) ?? throw new LogicException('Not stored.');
    }
}
