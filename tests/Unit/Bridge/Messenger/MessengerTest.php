<?php

declare(strict_types=1);

namespace Nowo\DocumentExtractKitBundle\Tests\Unit\Bridge\Messenger;

use Nowo\DocumentExtractKitBundle\Application\Auditor;
use Nowo\DocumentExtractKitBundle\Application\DocumentTypeRegistry;
use Nowo\DocumentExtractKitBundle\Application\EngineRegistry;
use Nowo\DocumentExtractKitBundle\Application\ExtractionPipeline;
use Nowo\DocumentExtractKitBundle\Application\PartyMatcher;
use Nowo\DocumentExtractKitBundle\Application\Settings;
use Nowo\DocumentExtractKitBundle\Bridge\Messenger\MessengerExtractionQueue;
use Nowo\DocumentExtractKitBundle\Bridge\Messenger\ProcessExtraction;
use Nowo\DocumentExtractKitBundle\Bridge\Messenger\ProcessExtractionHandler;
use Nowo\DocumentExtractKitBundle\Domain\Model\ExtractionStatus;
use Nowo\DocumentExtractKitBundle\Domain\Port\EngineKind;
use Nowo\DocumentExtractKitBundle\Tests\Support\ConfigurableTenantPolicy;
use Nowo\DocumentExtractKitBundle\Tests\Support\Extractions;
use Nowo\DocumentExtractKitBundle\Tests\Support\FakeConfigProvider;
use Nowo\DocumentExtractKitBundle\Tests\Support\FakeDocumentType;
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
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Messenger\Stamp\TransportNamesStamp;

/**
 * The Messenger queue sends id-only messages with delay and transport stamps; the handler runs the pipeline once.
 */
#[CoversClass(MessengerExtractionQueue::class)]
#[CoversClass(ProcessExtraction::class)]
#[CoversClass(ProcessExtractionHandler::class)]
final class MessengerTest extends TestCase
{
    public function testQueuesWithoutStampsByDefault(): void
    {
        $bus = self::bus();

        (new MessengerExtractionQueue($bus))->enqueue(SequentialIdGenerator::id(1));

        self::assertCount(1, $bus->envelopes);
        $envelope = $bus->envelopes[0];
        self::assertInstanceOf(ProcessExtraction::class, $envelope->getMessage());
        self::assertSame(SequentialIdGenerator::id(1)->value, $envelope->getMessage()->extractionId);
        self::assertSame([], $envelope->all());
    }

    public function testQueuesOnTheConfiguredTransportWithADelay(): void
    {
        $bus = self::bus();

        (new MessengerExtractionQueue($bus, 'document_extract'))->enqueue(SequentialIdGenerator::id(1), 90);

        $envelope = $bus->envelopes[0];
        $delay    = $envelope->last(DelayStamp::class);
        self::assertInstanceOf(DelayStamp::class, $delay);
        self::assertSame(90000, $delay->getDelay());
        $transport = $envelope->last(TransportNamesStamp::class);
        self::assertInstanceOf(TransportNamesStamp::class, $transport);
        self::assertSame(['document_extract'], $transport->getTransportNames());
    }

    public function testANegativeOrZeroDelayAddsNoDelayStamp(): void
    {
        $bus = self::bus();

        (new MessengerExtractionQueue($bus))->enqueue(SequentialIdGenerator::id(1), -5);

        self::assertNull($bus->envelopes[0]->last(DelayStamp::class));
    }

    public function testTheHandlerRunsThePipelineAndIsIdempotent(): void
    {
        $store   = new InMemoryExtractionStore();
        $sources = new TempDirSourceFileStore();
        $doc     = $store->put(Extractions::make(1));
        $sources->seed($doc->source->reference, 'bytes');
        $engine  = new ScriptedExtractor('ocr', EngineKind::Local, [ScriptedExtractor::candidate(['total' => '1'])]);
        $handler = new ProcessExtractionHandler(self::pipeline($store, $sources, $engine));

        try {
            $handler(new ProcessExtraction($doc->id->value));
            $handler(new ProcessExtraction($doc->id->value));
        } finally {
            $sources->cleanUp();
        }

        self::assertSame(ExtractionStatus::PendingReview, $store->get($doc->id)?->status);
        self::assertCount(1, $engine->inputs);
    }

    public function testTheHandlerIgnoresAMalformedId(): void
    {
        $store   = new InMemoryExtractionStore();
        $sources = new TempDirSourceFileStore();
        $engine  = new ScriptedExtractor('ocr');

        try {
            (new ProcessExtractionHandler(self::pipeline($store, $sources, $engine)))(new ProcessExtraction('not-a-uuid'));
        } finally {
            $sources->cleanUp();
        }

        self::assertSame([], $store->updates);
        self::assertSame([], $engine->inputs);
    }

    /**
     * @return MessageBusInterface&object{envelopes: list<Envelope>}
     */
    private static function bus(): MessageBusInterface
    {
        return new class implements MessageBusInterface {
            /** @var list<Envelope> */
            public array $envelopes = [];

            public function dispatch(object $message, array $stamps = []): Envelope
            {
                return $this->envelopes[] = Envelope::wrap($message, $stamps);
            }
        };
    }

    private static function pipeline(InMemoryExtractionStore $store, TempDirSourceFileStore $sources, ScriptedExtractor $engine): ExtractionPipeline
    {
        return new ExtractionPipeline(
            $store,
            $sources,
            new TempScratchFiles(),
            new DocumentTypeRegistry([new FakeDocumentType()]),
            new EngineRegistry([$engine]),
            new Settings(new FakeConfigProvider()),
            new ConfigurableTenantPolicy(),
            new ScriptedBudgetGuard(),
            new PartyMatcher(new ScriptedPartyResolver()),
            new SequentialIdGenerator(),
            new ImmediateWriteRunner(),
            new RecordingQueue(),
            new RecordingEventDispatcher(),
            new Auditor(new RecordingAuditSink()),
            new MockClock(Extractions::NOW),
        );
    }
}
