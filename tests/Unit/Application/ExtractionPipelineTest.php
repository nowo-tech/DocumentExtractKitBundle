<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Tests\Unit\Application;

use DateTimeImmutable;
use LogicException;
use Nowo\DocumentExtractKitBundle\Application\Auditor;
use Nowo\DocumentExtractKitBundle\Application\Claim;
use Nowo\DocumentExtractKitBundle\Application\ClaimLostException;
use Nowo\DocumentExtractKitBundle\Application\DocumentTypeRegistry;
use Nowo\DocumentExtractKitBundle\Application\EngineRegistry;
use Nowo\DocumentExtractKitBundle\Application\ExtractionChanges;
use Nowo\DocumentExtractKitBundle\Application\ExtractionPipeline;
use Nowo\DocumentExtractKitBundle\Application\PartyMatcher;
use Nowo\DocumentExtractKitBundle\Application\Settings;
use Nowo\DocumentExtractKitBundle\Domain\Event\DocumentExtracted;
use Nowo\DocumentExtractKitBundle\Domain\Event\ExtractionUsageRecorded;
use Nowo\DocumentExtractKitBundle\Domain\Exception\EngineBudgetExceededException;
use Nowo\DocumentExtractKitBundle\Domain\Exception\EngineDeclinedException;
use Nowo\DocumentExtractKitBundle\Domain\Exception\EngineFailedException;
use Nowo\DocumentExtractKitBundle\Domain\Extraction\EngineCandidate;
use Nowo\DocumentExtractKitBundle\Domain\Extraction\EngineUsage;
use Nowo\DocumentExtractKitBundle\Domain\Extraction\ExtractionInput;
use Nowo\DocumentExtractKitBundle\Domain\Model\Extraction;
use Nowo\DocumentExtractKitBundle\Domain\Model\ExtractionStatus;
use Nowo\DocumentExtractKitBundle\Domain\Model\PartyMatch;
use Nowo\DocumentExtractKitBundle\Domain\Model\SubjectRef;
use Nowo\DocumentExtractKitBundle\Domain\Port\PdfCopyFailure;
use Nowo\DocumentExtractKitBundle\Domain\Port\BudgetDecision;
use Nowo\DocumentExtractKitBundle\Domain\Port\EngineKind;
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
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Clock\MockClock;

use function array_keys;
use function array_map;
use function file_exists;
use function str_repeat;

/**
 * The engine cascade: claim, text chaining, remote gating and budget, usage events per call, outcomes and retries.
 */
#[CoversClass(ClaimLostException::class)]
#[CoversClass(Claim::class)]
#[CoversClass(ExtractionPipeline::class)]
final class ExtractionPipelineTest extends TestCase
{
    private const UUID_V7 = '/\A[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/';

    private InMemoryExtractionStore $store;

    private TempDirSourceFileStore $sources;

    private TempScratchFiles $scratch;

    private FakePdfPageCopier $pdfPages;

    private FakeConfigProvider $config;

    private ConfigurableTenantPolicy $policy;

    private ScriptedBudgetGuard $budget;

    private ScriptedPartyResolver $resolver;

    private SequentialIdGenerator $ids;

    private RecordingQueue $queue;

    private RecordingEventDispatcher $events;

    private RecordingAuditSink $audit;

    private RecordingLogger $logger;

    private MockClock $clock;

    private Settings $settings;

    protected function setUp(): void
    {
        $this->store    = new InMemoryExtractionStore();
        $this->sources  = new TempDirSourceFileStore();
        $this->scratch  = new TempScratchFiles();
        $this->pdfPages = new FakePdfPageCopier($this->scratch);
        $this->config   = new FakeConfigProvider(retentionDays: 30);
        $this->policy   = new ConfigurableTenantPolicy();
        $this->budget   = new ScriptedBudgetGuard();
        $this->resolver = new ScriptedPartyResolver();
        $this->ids      = new SequentialIdGenerator();
        $this->queue    = new RecordingQueue();
        $this->events   = new RecordingEventDispatcher();
        $this->audit    = new RecordingAuditSink();
        $this->logger   = new RecordingLogger();
        $this->clock    = new MockClock(Extractions::NOW);
        $this->settings = new Settings($this->config, remoteEnabled: true, maxAttempts: 3, retryDelay: 120, remoteMaxPages: 5);
    }

    protected function tearDown(): void
    {
        $this->sources->cleanUp();
    }

    public function testIgnoresAMissingOrUnclaimableDocument(): void
    {
        $pipeline = $this->pipeline([]);

        self::assertNull($pipeline->process(SequentialIdGenerator::id(1)));
        $this->seed(status: ExtractionStatus::PendingReview);
        self::assertNull($pipeline->process(SequentialIdGenerator::id(1)));
        self::assertSame([], $this->store->updates);
    }

    public function testIgnoresABudgetDeferralBeforeItsRetryTime(): void
    {
        $this->seed(status: ExtractionStatus::Deferred, failure: 'budget', retryAfter: new DateTimeImmutable('2026-01-01 10:00:01'));

        self::assertNull($this->pipeline([])->process(SequentialIdGenerator::id(1)));
        self::assertSame([], $this->store->updates);
    }

    public function testProcessesADeferralWhoseRetryTimePassed(): void
    {
        $this->seed(status: ExtractionStatus::Deferred, failure: 'budget', retryAfter: new DateTimeImmutable('2026-01-01 10:00:00'), attempts: 1);
        $engine = new ScriptedExtractor('ocr', EngineKind::Local, [ScriptedExtractor::candidate(['total' => '1'])]);

        self::assertSame(ExtractionStatus::PendingReview, $this->pipeline([$engine])->process(SequentialIdGenerator::id(1)));
        $claim = $this->store->updates[0][0];
        self::assertSame(2, $claim->attempts);
        self::assertNull($claim->retryAfter);
    }

    public function testDoesNothingWhenTheClaimIsLost(): void
    {
        $this->seed();
        $this->store->updateOutcomes = [false];
        $engine                      = new ScriptedExtractor('ocr');

        self::assertNull($this->pipeline([$engine])->process(SequentialIdGenerator::id(1)));
        self::assertSame([], $engine->inputs);
        self::assertSame([], $this->events->events);
    }

    public function testReadsADocumentAndReportsEveryStep(): void
    {
        $subjects = [new SubjectRef('client', '7')];
        $this->seed(subjects: $subjects, pages: 2, bytes: 'PDF BYTES');
        $this->resolver->answers['vendor'] = [new PartyMatch(new SubjectRef('supplier', 's1'), 0.9, PartyMatch::TAX_ID_EXACT)];
        $usage                             = new EngineUsage(2, 100, 20, 5, 'EUR', false);
        $engine                            = new ScriptedExtractor('ocr', EngineKind::Local, [ScriptedExtractor::candidate(['total' => ' 12.00 ', 'vendor' => ['name' => 'Acme']], ['total' => 0.95], 0.9, 'model-1', $usage)], regionValue: 'eu', retentionValue: 'none');

        $status = $this->pipeline([$engine])->process(SequentialIdGenerator::id(1));

        self::assertSame(ExtractionStatus::PendingReview, $status);
        // claim
        $claim = $this->store->updates[0][0];
        self::assertSame([ExtractionStatus::Processing, 1, 2], [$claim->status, $claim->attempts, $claim->version]);
        self::assertEquals(new DateTimeImmutable(Extractions::NOW), $claim->claimedAt);
        // engine input
        self::assertCount(1, $engine->inputs);
        $input = $engine->inputs[0];
        self::assertSame([SequentialIdGenerator::id(1)->value, 'acme', 'alice', 'application/pdf', 2], [$input->documentId->value, $input->tenant->value, $input->actor->value, $input->mediaType, $input->pages]);
        self::assertSame($subjects, $input->subjects);
        self::assertNull($input->text);
        self::assertSame($this->scratch->created, [$input->path]);
        self::assertSame($this->scratch->created, $this->scratch->removed);
        self::assertFalse(file_exists($input->path));
        // outcome
        $doc = $this->stored();
        self::assertSame(3, $doc->version);
        self::assertSame(ExtractionStatus::PendingReview, $doc->status);
        self::assertSame('ocr', $doc->engine);
        self::assertSame('model-1', $doc->model);
        self::assertSame('12.00', $doc->payload['total']);
        self::assertSame(0.95, $doc->fieldConfidence['total']);
        self::assertSame([], $doc->issues);
        self::assertNotNull($doc->confidence);
        self::assertSame(['vendor'], array_keys($doc->partyMatches));
        self::assertSame('s1', $doc->partyMatches['vendor'][0]->subject->id);
        self::assertSame(['eu', 'none'], [$doc->region, $doc->retention]);
        self::assertNull($doc->failure);
        self::assertNull($doc->claimedAt);
        self::assertSame(1, $doc->attempts);
        // unreviewed documents do not stay forever: the pending retention (180 days by default) until the decision
        self::assertEquals(new DateTimeImmutable('2026-06-30 10:00:00'), $doc->sourcePurgeAfter);
        self::assertEquals(new DateTimeImmutable('2026-06-30 10:00:00'), $doc->dataPurgeAfter);
        self::assertNull($doc->remoteSkipped);
        self::assertNull($doc->remoteRetryAfter);
        // events: the usage right after the call, then the outcome
        self::assertSame([ExtractionUsageRecorded::class, DocumentExtracted::class], array_map(static fn (object $e): string => $e::class, $this->events->events));
        $recorded = $this->events->ofClass(ExtractionUsageRecorded::class)[0];
        self::assertMatchesRegularExpression(self::UUID_V7, $recorded->usageId);
        self::assertSame($this->ids->uuids[0], $recorded->usageId);
        self::assertSame([SequentialIdGenerator::id(1)->value, 'acme', 'alice', 1, 'ocr', EngineKind::Local, 'model-1'], [$recorded->documentId->value, $recorded->tenant->value, $recorded->actor->value, $recorded->attempt, $recorded->engine, $recorded->kind, $recorded->model]);
        self::assertSame([2, 100, 20, 5, 'EUR', false], [$recorded->pages, $recorded->inputTokens, $recorded->outputTokens, $recorded->estimatedCostMicros, $recorded->costCurrency, $recorded->costEstimated]);
        self::assertTrue($recorded->succeeded);
        self::assertNull($recorded->failureReason);
        self::assertFalse($recorded->hostMetered);
        self::assertGreaterThanOrEqual(0, $recorded->latencyMs);
        self::assertSame($subjects, $recorded->subjects);
        self::assertEquals(new DateTimeImmutable(Extractions::NOW), $recorded->occurredAt);
        $extracted = $this->events->ofClass(DocumentExtracted::class)[0];
        self::assertMatchesRegularExpression(self::UUID_V7, $extracted->eventId);
        self::assertNotSame($recorded->usageId, $extracted->eventId);
        self::assertSame([3, 'fake', ExtractionStatus::PendingReview, 'ocr', $doc->confidence, 0, null, null], [$extracted->extractionVersion, $extracted->documentType, $extracted->status, $extracted->engine, $extracted->confidence, $extracted->errorCount, $extracted->reason, $extracted->retryAfter]);
        self::assertSame($subjects, $extracted->subjects);
        self::assertSame([], $this->queue->queued);
        self::assertSame(['info: Document extract: processed.'], $this->logger->lines());
        self::assertSame(['document_id' => SequentialIdGenerator::id(1)->value, 'status' => 'pending_review', 'engine' => 'ocr', 'reason' => null], $this->logger->records[0][2]);
    }

    public function testStopsAtTheFirstAcceptedCandidate(): void
    {
        $this->seed();
        $first  = new ScriptedExtractor('csv', EngineKind::Parser, [ScriptedExtractor::candidate(['total' => '1'], [], 0.9)]);
        $second = new ScriptedExtractor('ocr', EngineKind::Local);

        self::assertSame(ExtractionStatus::PendingReview, $this->pipeline([$second, $first])->process(SequentialIdGenerator::id(1)));
        self::assertSame([], $second->inputs);
        self::assertSame('csv', $this->stored()->engine);
    }

    public function testKeepsTheBestCandidateWhenNoneIsAccepted(): void
    {
        $this->seed();
        $a = new ScriptedExtractor('aa', EngineKind::Parser, [ScriptedExtractor::candidate(['number' => 'n'], [], 0.99)]);
        $b = new ScriptedExtractor('bb', EngineKind::Local, [ScriptedExtractor::candidate(['total' => '2'], [], 0.6)]);
        $c = new ScriptedExtractor('cc', EngineKind::Local, [ScriptedExtractor::candidate(['total' => '3'], [], 0.5)]);

        $this->pipeline([$a, $b, $c])->process(SequentialIdGenerator::id(1));

        $doc = $this->stored();
        self::assertSame('bb', $doc->engine);
        self::assertSame(0.6, $doc->confidence);
        self::assertCount(1, $c->inputs);
    }

    public function testAnErrorCandidateIsKeptWhenNothingBetterCame(): void
    {
        $this->seed();
        $a = new ScriptedExtractor('aa', EngineKind::Local, [ScriptedExtractor::candidate(['number' => 'n'], [], 0.99)]);

        $this->pipeline([$a])->process(SequentialIdGenerator::id(1));

        $doc = $this->stored();
        self::assertSame(ExtractionStatus::PendingReview, $doc->status);
        self::assertSame(1, $doc->errorCount());
        self::assertSame(1, $this->events->ofClass(DocumentExtracted::class)[0]->errorCount);
    }

    public function testHandsTheBestTextReadToTheEnginesAfter(): void
    {
        $this->seed();
        $ocr    = new ScriptedExtractor('ocr', EngineKind::Local, [ScriptedExtractor::candidate(['number' => 'n'], [], 0.3, text: 'TOTAL 12', textConfidence: 0.7)]);
        $worse  = new ScriptedExtractor('worse', EngineKind::Local, [ScriptedExtractor::candidate(['number' => 'n'], [], 0.3, text: 'T0TAL', textConfidence: 0.5)]);
        $better = new ScriptedExtractor('better', EngineKind::Local, [ScriptedExtractor::candidate(['number' => 'n'], [], 0.3, text: 'TOTAL 12.00', textConfidence: 0.9)]);
        $empty  = new ScriptedExtractor('empty', EngineKind::Local, [ScriptedExtractor::candidate(['number' => 'n'], [], 0.3, text: '', textConfidence: 1.0)]);
        $reader = new ScriptedExtractor('reader', EngineKind::Local, [static fn (ExtractionInput $in): EngineCandidate => ScriptedExtractor::candidate(['total' => $in->text], [], 0.9)]);

        $this->pipeline([$ocr, $worse, $better, $empty, $reader])->process(SequentialIdGenerator::id(1));

        self::assertNull($ocr->inputs[0]->text);
        self::assertSame(['TOTAL 12', 0.7], [$worse->inputs[0]->text, $worse->inputs[0]->textConfidence]);
        self::assertSame('TOTAL 12', $better->inputs[0]->text);
        self::assertSame(['TOTAL 12.00', 0.9], [$empty->inputs[0]->text, $empty->inputs[0]->textConfidence]);
        self::assertSame('TOTAL 12.00', $reader->inputs[0]->text);
        self::assertSame('TOTAL 12.00', $this->stored()->payload['total']);
    }

    public function testSkipsUnavailableAndUnsupportedEngines(): void
    {
        $this->seed();
        $off    = new ScriptedExtractor('off', EngineKind::Local, available: false);
        $no     = new ScriptedExtractor('no', EngineKind::Local, supported: false);
        $remote = new ScriptedExtractor('cloud', EngineKind::Remote, available: false);

        self::assertSame(ExtractionStatus::Failed, $this->pipeline([$off, $no, $remote])->process(SequentialIdGenerator::id(1)));
        self::assertSame([[], [], []], [$off->inputs, $no->inputs, $remote->inputs]);
        self::assertSame('no_engine', $this->stored()->failure);
        self::assertSame([], $this->audit->entries);
    }

    public function testAFailureStartsTheRetentionClocks(): void
    {
        $this->config->dataRetentionByType['fake:failed'] = 10;
        $this->seed();

        $this->pipeline([])->process(SequentialIdGenerator::id(1));

        $doc = $this->stored();
        self::assertSame(ExtractionStatus::Failed, $doc->status);
        self::assertSame('2026-01-31 10:00:00', $doc->sourcePurgeAfter?->format('Y-m-d H:i:s'));
        self::assertSame('2026-01-11 10:00:00', $doc->dataPurgeAfter?->format('Y-m-d H:i:s'));
        self::assertSame('no_engine', $this->events->ofClass(DocumentExtracted::class)[0]->reason);
    }

    public function testRemoteEnginesNeverRunWhenTheKillSwitchIsOff(): void
    {
        $this->settings = new Settings($this->config, remoteEnabled: false);
        $this->seed();
        $remote = new ScriptedExtractor('cloud', EngineKind::Remote);

        self::assertSame(ExtractionStatus::Failed, $this->pipeline([$remote])->process(SequentialIdGenerator::id(1)));
        self::assertSame([], $remote->inputs);
        self::assertSame([], $this->policy->asked);
        self::assertSame([], $this->audit->entries);
        self::assertSame('no_engine', $this->stored()->failure);
    }

    public function testRemoteEnginesNeedTheTenantsOptIn(): void
    {
        $this->policy->allowsRemote = false;
        $this->seed();
        $remote = new ScriptedExtractor('cloud', EngineKind::Remote);

        self::assertSame(ExtractionStatus::Failed, $this->pipeline([$remote])->process(SequentialIdGenerator::id(1)));
        self::assertSame([], $remote->inputs);
        self::assertSame(['acme:cloud'], $this->policy->asked);
        self::assertSame(['remote_call:denied'], $this->audit->summary());
        self::assertSame(['tenant', ['engine' => 'cloud']], [$this->audit->entries[0]->reason, $this->audit->entries[0]->context]);
        self::assertSame([], $this->budget->requests);
        self::assertSame('no_engine', $this->stored()->failure);
    }

    public function testRemoteEnginesSkipLongDocuments(): void
    {
        $this->seed(pages: 6);
        $remote = new ScriptedExtractor('cloud', EngineKind::Remote);

        self::assertSame(ExtractionStatus::Failed, $this->pipeline([$remote])->process(SequentialIdGenerator::id(1)));
        self::assertSame('pages', $this->audit->entries[0]->reason);
        self::assertSame([], $this->budget->requests);
    }

    public function testAnEngineTheHostMetersSkipsTheBudgetGuard(): void
    {
        $this->seed();
        $remote = new ScriptedExtractor('cloud', EngineKind::Remote, [ScriptedExtractor::candidate(['total' => '1'], [], 0.9, usage: new EngineUsage(1, 10, 10))], metered: true);

        self::assertSame(ExtractionStatus::PendingReview, $this->pipeline([$remote])->process(SequentialIdGenerator::id(1)));
        self::assertSame([], $this->budget->requests);
        self::assertSame([], $this->budget->settled);
        self::assertSame(0, $remote->estimates);
        self::assertSame(['remote_call:allowed'], $this->audit->summary());
        self::assertTrue($this->events->ofClass(ExtractionUsageRecorded::class)[0]->hostMetered);
    }

    public function testTheGuardReservesAndSettlesWithTheRealUsage(): void
    {
        $subjects = [new SubjectRef('client', '7')];
        $this->seed(subjects: $subjects, pages: 2);
        $actual = new EngineUsage(2, 6100, 900);
        $remote = new ScriptedExtractor('cloud', EngineKind::Remote, [ScriptedExtractor::candidate(['total' => '1'], [], 0.9, 'm', $actual)], estimate: new EngineUsage(2, 6000, 16000));

        $this->pipeline([$remote])->process(SequentialIdGenerator::id(1));

        self::assertCount(1, $this->budget->requests);
        $request = $this->budget->requests[0];
        self::assertSame(['acme', SequentialIdGenerator::id(1)->value, 'alice', 'cloud', EngineKind::Remote, null, 2, 6000, 16000], [$request->tenant->value, $request->documentId->value, $request->actor->value, $request->engine, $request->kind, $request->model, $request->pages, $request->estimatedInputTokens, $request->maxOutputTokens]);
        self::assertSame($subjects, $request->subjects);
        self::assertSame([['res-1', $actual]], $this->budget->settled);
        self::assertSame([], $this->budget->released);
        self::assertSame(['remote_call:allowed'], $this->audit->summary());
    }

    public function testAnEstimateWithoutTokensAsksForZero(): void
    {
        $this->seed();
        $remote = new ScriptedExtractor('cloud', EngineKind::Remote, [ScriptedExtractor::candidate(['total' => '1'])], estimate: new EngineUsage(1));

        $this->pipeline([$remote])->process(SequentialIdGenerator::id(1));

        self::assertSame([0, 0], [$this->budget->requests[0]->estimatedInputTokens, $this->budget->requests[0]->maxOutputTokens]);
    }

    public function testABudgetDenialDefersUntilRetryAfterWithoutSpendingAnAttempt(): void
    {
        $this->seed(attempts: 1);
        $retry                   = new DateTimeImmutable('2026-01-02 00:00:00');
        $this->budget->decisions = [BudgetDecision::deny('daily_calls', $retry)];
        $remote                  = new ScriptedExtractor('cloud', EngineKind::Remote);

        self::assertSame(ExtractionStatus::Deferred, $this->pipeline([$remote])->process(SequentialIdGenerator::id(1)));

        $doc = $this->stored();
        self::assertSame([ExtractionStatus::Deferred, 'budget', 1], [$doc->status, $doc->failure, $doc->attempts]);
        self::assertSame($retry, $doc->retryAfter);
        self::assertNull($doc->claimedAt);
        self::assertNull($doc->sourcePurgeAfter);
        self::assertSame([], $remote->inputs);
        self::assertSame([], $this->queue->queued);
        self::assertSame([], $this->events->ofClass(ExtractionUsageRecorded::class));
        $extracted = $this->events->ofClass(DocumentExtracted::class);
        self::assertCount(1, $extracted);
        self::assertSame([ExtractionStatus::Deferred, 'budget', $retry], [$extracted[0]->status, $extracted[0]->reason, $extracted[0]->retryAfter]);
        self::assertSame(['remote_call:denied'], $this->audit->summary());
        self::assertSame('daily_calls', $this->audit->entries[0]->reason);
    }

    public function testAFailingGuardDefersAsABudgetDenial(): void
    {
        $this->seed();
        $this->budget->reserveFailure = new RuntimeException('db');

        self::assertSame(ExtractionStatus::Deferred, $this->pipeline([new ScriptedExtractor('cloud', EngineKind::Remote)])->process(SequentialIdGenerator::id(1)));
        $doc = $this->stored();
        self::assertSame(['budget', null, 0], [$doc->failure, $doc->retryAfter, $doc->attempts]);
        self::assertSame('guard_error', $this->audit->entries[0]->reason);
        self::assertContains('warning: Document extract: the budget guard failed; the remote engine is skipped.', $this->logger->lines());
    }

    public function testALocalResultWinsOverABudgetDenial(): void
    {
        $this->settings          = new Settings($this->config, remoteEnabled: true);
        $this->budget->decisions = [BudgetDecision::deny('daily_pages')];
        $this->seed();
        $remote = new ScriptedExtractor('cloud', EngineKind::Remote);
        $ocr    = new ScriptedExtractor('ocr', EngineKind::Local, [ScriptedExtractor::candidate(['total' => '1'], [], 0.4)]);

        self::assertSame(ExtractionStatus::PendingReview, $this->pipeline([$remote, $ocr], 'remote')->process(SequentialIdGenerator::id(1)));
        self::assertSame(['ocr', 'daily_pages', null], [$this->stored()->engine, $this->stored()->remoteSkipped, $this->stored()->remoteRetryAfter]);
    }

    public function testAHostMeteredCapAfterALocalResultIsKeptForTheReview(): void
    {
        $this->settings = new Settings($this->config, remoteEnabled: true);
        $this->seed();
        $retry  = new DateTimeImmutable('2026-01-02 00:00:00');
        $ocr    = new ScriptedExtractor('ocr', EngineKind::Local, [ScriptedExtractor::candidate(['total' => '1'], [], 0.4)]);
        $remote = new ScriptedExtractor('cloud', EngineKind::Remote, [new EngineBudgetExceededException('host_cap', $retry)], metered: true);

        self::assertSame(ExtractionStatus::PendingReview, $this->pipeline([$ocr, $remote])->process(SequentialIdGenerator::id(1)));

        $doc = $this->stored();
        self::assertSame(['ocr', 'host_cap', null], [$doc->engine, $doc->remoteSkipped, $doc->failure]);
        self::assertSame($retry, $doc->remoteRetryAfter);
        self::assertSame(['remote_call:allowed', 'remote_call:denied'], $this->audit->summary());
        self::assertSame(['host_cap', ['engine' => 'cloud']], [$this->audit->entries[1]->reason, $this->audit->entries[1]->context]);
    }

    /**
     * ZLA-v-I-3: the reason lands in `remote_skipped` (64 characters): a bounded code is kept, free text or a code
     * longer than 64 characters becomes `host_budget`.
     */
    #[DataProvider('hostGuardReasons')]
    public function testAHostGuardReasonIsStoredAsABoundedCode(string $reason, string $stored): void
    {
        $this->settings = new Settings($this->config, remoteEnabled: true);
        $this->seed();
        $ocr    = new ScriptedExtractor('ocr', EngineKind::Local, [ScriptedExtractor::candidate(['total' => '1'], [], 0.4)]);
        $remote = new ScriptedExtractor('cloud', EngineKind::Remote, [new EngineBudgetExceededException($reason)], metered: true);

        $this->pipeline([$ocr, $remote])->process(SequentialIdGenerator::id(1));

        self::assertSame($stored, $this->stored()->remoteSkipped);
        self::assertSame($stored, $this->audit->entries[1]->reason);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function hostGuardReasons(): iterable
    {
        yield '64 characters' => [str_repeat('a', 64), str_repeat('a', 64)];
        yield '65 characters' => [str_repeat('a', 65), 'host_budget'];
        yield 'free text' => ['Monthly cap reached for the organisation', 'host_budget'];
    }

    public function testALostClaimStopsBeforeThePaidCall(): void
    {
        $this->settings = new Settings($this->config, remoteEnabled: true);
        $this->seed();
        $calls                     = 0;
        $this->store->beforeUpdate = function () use (&$calls): void {
            if (++$calls === 2) {
                // The lease expired during the local engine and another worker claimed the document again.
                $this->store->put(ExtractionChanges::apply($this->stored(), ['claimedAt' => new DateTimeImmutable('2026-01-01 10:30:00')], new DateTimeImmutable('2026-01-01 10:30:00')));
            }
        };
        $ocr    = new ScriptedExtractor('ocr', EngineKind::Local, [ScriptedExtractor::candidate(['total' => '1'], [], 0.4)]);
        $remote = new ScriptedExtractor('cloud', EngineKind::Remote, [ScriptedExtractor::candidate(['total' => '1'], [], 0.9)]);

        self::assertNull($this->pipeline([$ocr, $remote])->process(SequentialIdGenerator::id(1)));

        self::assertSame([], $remote->inputs, 'the paid call never ran');
        self::assertSame(['res-1'], $this->budget->released);
        self::assertSame([], $this->budget->settled);
        self::assertSame([], $this->events->ofClass(DocumentExtracted::class));
        self::assertEquals(new DateTimeImmutable('2026-01-01 10:30:00'), $this->stored()->claimedAt, 'the new claim stays');
        self::assertContains('notice: Document extract: the claim was lost during the run; it stopped before the next paid call.', $this->logger->lines());
    }

    /**
     * ZLA-v-I-4: any failure of the renewal (here the database), not only a lost claim, gives the reservation back.
     */
    public function testAFailedRenewalReleasesTheReservation(): void
    {
        $this->settings = new Settings($this->config, remoteEnabled: true);
        $this->seed();
        $calls                     = 0;
        $this->store->beforeUpdate = static function () use (&$calls): void {
            if (++$calls === 2) {
                throw new RuntimeException('database gone');
            }
        };
        $ocr    = new ScriptedExtractor('ocr', EngineKind::Local, [ScriptedExtractor::candidate(['total' => '1'], [], 0.4)]);
        $remote = new ScriptedExtractor('cloud', EngineKind::Remote, [ScriptedExtractor::candidate(['total' => '1'], [], 0.9)]);

        try {
            $this->pipeline([$ocr, $remote])->process(SequentialIdGenerator::id(1));
            self::fail('Expected the database failure.');
        } catch (RuntimeException $e) {
            self::assertSame('database gone', $e->getMessage());
        }

        self::assertSame([], $remote->inputs, 'the paid call never ran');
        self::assertSame(['res-1'], $this->budget->released);
        self::assertSame([], $this->budget->settled);
    }

    /**
     * ZLA-v2-L-1: a remote engine reads the PDF rebuilt from the counted pages (a page tree claiming /Count 1 over 50
     * /Kids is counted and sent as 1 page), never the original; the copy is made once and removed afterwards.
     */
    public function testARemoteEngineGetsThePdfCutToTheCountedPages(): void
    {
        $this->settings = new Settings($this->config, remoteEnabled: true, remoteMaxPages: 5);
        $this->seed(pages: 2, bytes: 'ORIGINAL');
        $first = new ScriptedExtractor('cloud', EngineKind::Remote, [new EngineFailedException('timeout', false)]);
        $read  = [];
        $ocr   = new ScriptedExtractor('ocr', EngineKind::Local, [static function (ExtractionInput $input) use (&$read): EngineCandidate {
            $read['ocr'] = $input->bytes();

            return ScriptedExtractor::candidate(['total' => '1'], [], 0.4);
        }]);
        $second = new ScriptedExtractor('backup', EngineKind::Remote, [static function (ExtractionInput $input) use (&$read): EngineCandidate {
            $read['remote'] = $input->bytes();

            return ScriptedExtractor::candidate(['total' => '1'], [], 0.9);
        }]);

        self::assertSame(ExtractionStatus::PendingReview, $this->pipeline([$ocr, $first, $second])->process(SequentialIdGenerator::id(1)));

        self::assertSame(['ocr' => 'ORIGINAL', 'remote' => 'first 2 pages of ORIGINAL'], $read, 'local engines read the original, remote ones the cut copy');
        self::assertCount(1, $this->pdfPages->calls, 'cut once per run');
        self::assertSame([2, 20971520], [$this->pdfPages->calls[0][1], $this->pdfPages->calls[0][2]], 'counted pages, capped at max_bytes');
        self::assertSame(1, $this->scratch->sweeps, 'stale scratch swept before the run');
        $copy = $first->inputs[0]->path;
        self::assertSame($copy, $second->inputs[0]->path);
        self::assertNotSame($ocr->inputs[0]->path, $copy);
        self::assertContains($copy, $this->scratch->removed);
        self::assertEqualsCanonicalizing($this->scratch->created, $this->scratch->removed, 'source copy and PDF cut both removed');
        self::assertCount(2, $this->scratch->created);
    }

    public function testAPdfThatCannotBeCutSkipsTheRemoteEngines(): void
    {
        $this->settings        = new Settings($this->config, remoteEnabled: true);
        $this->pdfPages->fails = PdfCopyFailure::TooLarge;
        $this->seed();
        $ocr    = new ScriptedExtractor('ocr', EngineKind::Local, [ScriptedExtractor::candidate(['total' => '1'], [], 0.4)]);
        $remote = new ScriptedExtractor('cloud', EngineKind::Remote, [ScriptedExtractor::candidate(['total' => '1'], [], 0.9)]);
        $other  = new ScriptedExtractor('backup', EngineKind::Remote, [ScriptedExtractor::candidate(['total' => '1'], [], 0.9)]);

        self::assertSame(ExtractionStatus::PendingReview, $this->pipeline([$ocr, $remote, $other])->process(SequentialIdGenerator::id(1)));

        self::assertSame([[], []], [$remote->inputs, $other->inputs], 'no remote call without the cut copy');
        self::assertCount(1, $this->pdfPages->calls, 'tried once');
        self::assertSame(['res-1', 'res-2'], $this->budget->released);
        self::assertSame(['ocr', 'pdf_copy'], [$this->stored()->engine, $this->stored()->remoteSkipped], 'the reviewer sees why no remote engine ran');
        self::assertSame(['remote_call:allowed', 'remote_call:denied', 'remote_call:allowed', 'remote_call:denied'], $this->audit->summary());
        self::assertSame(['pdf_copy', ['engine' => 'cloud', 'copy' => 'too_large']], [$this->audit->entries[1]->reason, $this->audit->entries[1]->context]);
        self::assertContains('warning: Document extract: the PDF could not be cut to its counted pages; remote engines are skipped.', $this->logger->lines());
    }

    public function testWithoutAPageCopierNoPdfReachesARemoteEngine(): void
    {
        $this->settings = new Settings($this->config, remoteEnabled: true);
        $this->seed();
        $remote   = new ScriptedExtractor('cloud', EngineKind::Remote, [ScriptedExtractor::candidate(['total' => '1'], [], 0.9)]);
        $pipeline = new ExtractionPipeline($this->store, $this->sources, $this->scratch, new DocumentTypeRegistry([new FakeDocumentType()]), new EngineRegistry([$remote]), $this->settings, $this->policy, $this->budget, new PartyMatcher($this->resolver), $this->ids, new ImmediateWriteRunner(), $this->queue, $this->events, new Auditor($this->audit), $this->clock);

        self::assertSame(ExtractionStatus::Failed, $pipeline->process(SequentialIdGenerator::id(1)));
        self::assertSame([], $remote->inputs);
        self::assertSame(['no_engine', 'pdf_copy'], [$this->stored()->failure, $this->stored()->remoteSkipped]);
    }

    /**
     * ZLA-v3-I-2: a copy that timed out (or could not be written) is retried through the normal path, the reason
     * kept; a refused one (too large, hidden pages, broken) fails for good, also with the reason.
     */
    public function testATransientCopyFailureIsRetriedAndARefusalIsFinal(): void
    {
        $this->settings = new Settings($this->config, remoteEnabled: true);
        $this->seed();
        $this->pdfPages->fails = PdfCopyFailure::Unavailable;
        $remote                = new ScriptedExtractor('cloud', EngineKind::Remote, [ScriptedExtractor::candidate(['total' => '1'], [], 0.9)]);

        self::assertSame(ExtractionStatus::Deferred, $this->pipeline([$remote])->process(SequentialIdGenerator::id(1)));
        self::assertSame(['engine_unavailable', 'pdf_copy'], [$this->stored()->failure, $this->stored()->remoteSkipped]);
        self::assertSame(['res-1'], $this->budget->released);

        $this->seed();
        $this->pdfPages->fails = PdfCopyFailure::PageCount;

        self::assertSame(ExtractionStatus::Failed, $this->pipeline([$remote])->process(SequentialIdGenerator::id(1)));
        self::assertSame(['no_engine', 'pdf_copy'], [$this->stored()->failure, $this->stored()->remoteSkipped]);
        self::assertSame([], $remote->inputs);
    }

    public function testTheClaimIsRenewedBeforeEachPaidCall(): void
    {
        $this->settings = new Settings($this->config, remoteEnabled: true);
        $this->seed();
        $this->store->updateOutcomes = [true, false];
        $remote                      = new ScriptedExtractor('cloud', EngineKind::Remote, [ScriptedExtractor::candidate(['total' => '1'], [], 0.9)]);

        self::assertSame(ExtractionStatus::PendingReview, $this->pipeline([$remote])->process(SequentialIdGenerator::id(1)), 'a bump that kept the claim is not a loss');
        self::assertCount(1, $remote->inputs);
        self::assertSame([true, false, true, true], array_map(static fn (array $u): bool => $u[2], $this->store->updates));
    }

    public function testAnEngineBudgetExceptionReleasesTheReservationAndDefers(): void
    {
        $this->seed(attempts: 2);
        $retry  = new DateTimeImmutable('2026-01-01 11:00:00');
        $remote = new ScriptedExtractor('cloud', EngineKind::Remote, [new EngineBudgetExceededException('Provider Quota!', $retry)]);

        self::assertSame(ExtractionStatus::Deferred, $this->pipeline([$remote])->process(SequentialIdGenerator::id(1)));

        self::assertSame(['res-1'], $this->budget->released);
        self::assertSame([], $this->budget->settled);
        $usage = $this->events->ofClass(ExtractionUsageRecorded::class);
        self::assertCount(1, $usage);
        self::assertSame([false, 'budget', 3, 0], [$usage[0]->succeeded, $usage[0]->failureReason, $usage[0]->attempt, $usage[0]->pages]);
        $doc = $this->stored();
        self::assertSame([ExtractionStatus::Deferred, 'budget', 2], [$doc->status, $doc->failure, $doc->attempts]);
        self::assertSame($retry, $doc->retryAfter);
    }

    public function testADeclinedDocumentReleasesTheReservationAndMovesOn(): void
    {
        $this->seed();
        $remote = new ScriptedExtractor('cloud', EngineKind::Remote, [new EngineDeclinedException()]);
        $ocr    = new ScriptedExtractor('ocr', EngineKind::Local, [ScriptedExtractor::candidate(['total' => '1'])]);

        self::assertSame(ExtractionStatus::PendingReview, $this->pipeline([$remote, $ocr], 'remote')->process(SequentialIdGenerator::id(1)));
        self::assertSame(['res-1'], $this->budget->released);
        $usage = $this->events->ofClass(ExtractionUsageRecorded::class);
        self::assertSame([['cloud', false, 'declined'], ['ocr', true, null]], array_map(static fn (ExtractionUsageRecorded $u): array => [$u->engine, $u->succeeded, $u->failureReason], $usage));
        self::assertNotSame($usage[0]->usageId, $usage[1]->usageId);
    }

    public function testALocalEngineHoldsNoReservationToRelease(): void
    {
        $this->seed();
        $local = new ScriptedExtractor('ocr', EngineKind::Local, [new EngineDeclinedException()]);

        self::assertSame(ExtractionStatus::Failed, $this->pipeline([$local])->process(SequentialIdGenerator::id(1)));
        self::assertSame([], $this->budget->released);
        self::assertSame([], $this->budget->requests);
        self::assertSame('declined', $this->events->ofClass(ExtractionUsageRecorded::class)[0]->failureReason);
    }

    public function testATransientFailureIsRetriedThenFails(): void
    {
        $this->seed();
        $usage  = new EngineUsage(1, 500, 0);
        $remote = new ScriptedExtractor('cloud', EngineKind::Remote, [new EngineFailedException('rate_limited', true, null, true, $usage)]);

        self::assertSame(ExtractionStatus::Deferred, $this->pipeline([$remote])->process(SequentialIdGenerator::id(1)));

        $doc = $this->stored();
        self::assertSame([ExtractionStatus::Deferred, 'engine_unavailable', 1], [$doc->status, $doc->failure, $doc->attempts]);
        self::assertNull($doc->sourcePurgeAfter);
        self::assertSame([[SequentialIdGenerator::id(1)->value, 120]], $this->queue->queued);
        self::assertSame([['res-1', $usage]], $this->budget->settled);
        $recorded = $this->events->ofClass(ExtractionUsageRecorded::class)[0];
        self::assertSame([false, 'rate_limited', 500], [$recorded->succeeded, $recorded->failureReason, $recorded->inputTokens]);
        self::assertContains('warning: Document extract: an engine failed.', $this->logger->lines());
        self::assertSame('engine_unavailable', $this->events->ofClass(DocumentExtracted::class)[0]->reason);

        // Third attempt: failed for good.
        $this->store->put(Extractions::make(status: ExtractionStatus::Deferred, version: 10, failure: 'engine_unavailable', attempts: 2));
        $remote->steps = [new EngineFailedException('timeout', true)];
        self::assertSame(ExtractionStatus::Failed, $this->pipeline([$remote])->process(SequentialIdGenerator::id(1)));
        $doc = $this->stored();
        self::assertSame([ExtractionStatus::Failed, 'engine_unavailable', 3], [$doc->status, $doc->failure, $doc->attempts]);
        self::assertNotNull($doc->sourcePurgeAfter);
        self::assertCount(1, $this->queue->queued);
    }

    public function testATransientFailureWinsOverABudgetDenial(): void
    {
        $this->seed();
        $this->budget->decisions = [BudgetDecision::grant('r1'), BudgetDecision::deny('daily_calls')];
        $a                       = new ScriptedExtractor('aa', EngineKind::Remote, [new EngineFailedException('connection', true, null, false)]);
        $b                       = new ScriptedExtractor('bb', EngineKind::Remote);

        self::assertSame(ExtractionStatus::Deferred, $this->pipeline([$a, $b])->process(SequentialIdGenerator::id(1)));
        self::assertSame('engine_unavailable', $this->stored()->failure);
        self::assertSame(['r1'], $this->budget->released);
        self::assertSame([], $this->budget->settled);
    }

    public function testAPermanentFailureFallsThroughAndSettlesThePagesWhenNoUsageCame(): void
    {
        $this->seed(pages: 3);
        $remote = new ScriptedExtractor('cloud', EngineKind::Remote, [new EngineFailedException('Not A Code', false)]);

        self::assertSame(ExtractionStatus::Failed, $this->pipeline([$remote])->process(SequentialIdGenerator::id(1)));
        self::assertSame('no_engine', $this->stored()->failure);
        self::assertSame(3, $this->budget->settled[0][1]->pages);
        self::assertSame('other', $this->events->ofClass(ExtractionUsageRecorded::class)[0]->failureReason);
        self::assertSame([], $this->queue->queued);
    }

    public function testAnUnexpectedEngineErrorIsSettledLoggedAndSkipped(): void
    {
        $this->seed(pages: 2);
        $remote = new ScriptedExtractor('cloud', EngineKind::Remote, [new LogicException('bug')]);

        self::assertSame(ExtractionStatus::Failed, $this->pipeline([$remote])->process(SequentialIdGenerator::id(1)));
        self::assertSame(2, $this->budget->settled[0][1]->pages);
        $recorded = $this->events->ofClass(ExtractionUsageRecorded::class)[0];
        self::assertSame([false, 'error', 0], [$recorded->succeeded, $recorded->failureReason, $recorded->pages]);
        self::assertContains('error: Document extract: an engine threw an unexpected exception.', $this->logger->lines());
    }

    public function testFailingUsageListenersAndGuardCallsNeverBreakTheRun(): void
    {
        $this->seed();
        $this->events->failFor[ExtractionUsageRecorded::class] = new RuntimeException('listener');
        $this->budget->settleFailure                           = new RuntimeException('settle');
        $this->budget->releaseFailure                          = new RuntimeException('release');
        $a                                                     = new ScriptedExtractor('aa', EngineKind::Remote, [new EngineDeclinedException()]);
        $b                                                     = new ScriptedExtractor('bb', EngineKind::Remote, [ScriptedExtractor::candidate(['total' => '1'])]);

        self::assertSame(ExtractionStatus::PendingReview, $this->pipeline([$a, $b])->process(SequentialIdGenerator::id(1)));
        $lines = $this->logger->lines();
        self::assertContains('error: Document extract: a usage listener failed.', $lines);
        self::assertContains('warning: Document extract: the budget guard could not settle a reservation.', $lines);
        self::assertContains('warning: Document extract: the budget guard could not release a reservation.', $lines);
        self::assertCount(1, $this->events->ofClass(DocumentExtracted::class));
    }

    public function testAnUnknownDocumentTypeFails(): void
    {
        $this->seed(documentType: 'gone');

        self::assertSame(ExtractionStatus::Failed, $this->pipeline([new ScriptedExtractor('ocr')])->process(SequentialIdGenerator::id(1)));
        self::assertSame('document_type', $this->stored()->failure);
    }

    public function testAPurgedSourceFails(): void
    {
        $this->seed(sourcePurgedAt: new DateTimeImmutable('2025-12-01'));

        self::assertSame(ExtractionStatus::Failed, $this->pipeline([new ScriptedExtractor('ocr')])->process(SequentialIdGenerator::id(1)));
        self::assertSame('source_purged', $this->stored()->failure);
        self::assertSame([], $this->sources->calls);
    }

    public function testAnUnreadableSourceIsRetried(): void
    {
        $this->seed();
        $this->sources->readFailure = new RuntimeException('gone');

        self::assertSame(ExtractionStatus::Deferred, $this->pipeline([new ScriptedExtractor('ocr')])->process(SequentialIdGenerator::id(1)));
        self::assertSame('source_unreadable', $this->stored()->failure);
        self::assertSame([[SequentialIdGenerator::id(1)->value, 120]], $this->queue->queued);
        self::assertContains('warning: Document extract: the source file could not be read.', $this->logger->lines());
    }

    public function testAScratchCopyFailureClosesTheStreamAndIsRetried(): void
    {
        $this->seed();
        $this->scratch->failure = new RuntimeException('tmp full');

        self::assertSame(ExtractionStatus::Deferred, $this->pipeline([new ScriptedExtractor('ocr')])->process(SequentialIdGenerator::id(1)));
        self::assertSame('source_unreadable', $this->stored()->failure);
    }

    public function testALostFinalWriteDispatchesNothing(): void
    {
        $this->seed();
        $this->store->updateOutcomes = [true, false, false, false];
        $engine                      = new ScriptedExtractor('ocr', EngineKind::Local, [new EngineFailedException('busy', true)]);

        self::assertNull($this->pipeline([$engine])->process(SequentialIdGenerator::id(1)));
        self::assertSame([], $this->queue->queued);
        self::assertSame([], $this->events->ofClass(DocumentExtracted::class));
        self::assertCount(1, $this->events->ofClass(ExtractionUsageRecorded::class));
        self::assertSame(ExtractionStatus::Processing, $this->stored()->status);
    }

    public function testAnOutcomeSurvivesAVersionBumpThatKeptTheClaim(): void
    {
        $this->seed();
        $this->store->updateOutcomes = [true, false];
        $engine                      = new ScriptedExtractor('ocr', EngineKind::Local, [ScriptedExtractor::candidate(['total' => '1'])]);

        self::assertSame(ExtractionStatus::PendingReview, $this->pipeline([$engine])->process(SequentialIdGenerator::id(1)));
        self::assertSame(ExtractionStatus::PendingReview, $this->stored()->status);
        self::assertCount(1, $this->events->ofClass(DocumentExtracted::class));
    }

    public function testAnErasureDuringTheRunWinsOverTheOutcome(): void
    {
        $this->seed();
        $calls                     = 0;
        $this->store->beforeUpdate = function () use (&$calls): void {
            if (++$calls === 2) {
                $this->store->delete(SequentialIdGenerator::id(1));
            }
        };
        $engine = new ScriptedExtractor('ocr', EngineKind::Local, [ScriptedExtractor::candidate(['total' => '1'])]);

        self::assertNull($this->pipeline([$engine])->process(SequentialIdGenerator::id(1)));
        self::assertSame([], $this->events->ofClass(DocumentExtracted::class));
    }

    public function testADocumentWithEveryAttemptUsedFailsWithoutRunning(): void
    {
        $this->seed(attempts: 3);
        $engine = new ScriptedExtractor('ocr', EngineKind::Local, [ScriptedExtractor::candidate(['total' => '1'])]);

        self::assertSame(ExtractionStatus::Failed, $this->pipeline([$engine])->process(SequentialIdGenerator::id(1)));
        self::assertSame([], $engine->inputs);
        self::assertSame('attempts', $this->stored()->failure);
        self::assertNull($this->stored()->claimedAt);
        self::assertNotNull($this->stored()->sourcePurgeAfter);
        self::assertCount(1, $this->events->ofClass(DocumentExtracted::class));
    }

    public function testADocumentWithEveryAttemptUsedLosingItsWriteDoesNothing(): void
    {
        $this->seed(attempts: 3);
        $this->store->updateOutcomes = [false];

        self::assertNull($this->pipeline([])->process(SequentialIdGenerator::id(1)));
        self::assertSame([], $this->events->ofClass(DocumentExtracted::class));
    }

    public function testTheBudgetRequestNamesTheEngineModel(): void
    {
        $this->seed();
        $remote = new ScriptedExtractor('cloud', EngineKind::Remote, [ScriptedExtractor::candidate(['total' => '1'])], modelValue: 'model-x');

        $this->pipeline([$remote], 'remote')->process(SequentialIdGenerator::id(1));

        self::assertSame('model-x', $this->budget->requests[0]->model ?? null);
    }

    /**
     * @param list<ScriptedExtractor> $engines
     */
    private function pipeline(array $engines, string $prefer = 'local'): ExtractionPipeline
    {
        return new ExtractionPipeline(
            $this->store,
            $this->sources,
            $this->scratch,
            new DocumentTypeRegistry([new FakeDocumentType()]),
            new EngineRegistry($engines, $prefer),
            $this->settings,
            $this->policy,
            $this->budget,
            new PartyMatcher($this->resolver),
            $this->ids,
            new ImmediateWriteRunner(),
            $this->queue,
            $this->events,
            new Auditor($this->audit),
            $this->clock,
            $this->logger,
            $this->pdfPages,
        );
    }

    /**
     * @param list<SubjectRef> $subjects
     */
    private function seed(
        ExtractionStatus $status = ExtractionStatus::Queued,
        array $subjects = [],
        int $pages = 1,
        string $bytes = 'bytes',
        ?string $failure = null,
        ?DateTimeImmutable $retryAfter = null,
        int $attempts = 0,
        string $documentType = 'fake',
        ?DateTimeImmutable $sourcePurgedAt = null,
    ): Extraction {
        $doc = $this->store->put(Extractions::make(1, status: $status, documentType: $documentType, subjects: $subjects, failure: $failure, attempts: $attempts, sourcePurgedAt: $sourcePurgedAt, retryAfter: $retryAfter, pages: $pages));
        $this->sources->seed($doc->source->reference, $bytes);

        return $doc;
    }

    private function stored(): Extraction
    {
        return $this->store->get(SequentialIdGenerator::id(1)) ?? throw new LogicException('Not stored.');
    }
}
