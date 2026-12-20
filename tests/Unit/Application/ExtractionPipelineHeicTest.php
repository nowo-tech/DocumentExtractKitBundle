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
use Nowo\DocumentExtractKitBundle\Domain\Exception\EngineFailedException;
use Nowo\DocumentExtractKitBundle\Domain\Extraction\EngineCandidate;
use Nowo\DocumentExtractKitBundle\Domain\Model\Extraction;
use Nowo\DocumentExtractKitBundle\Domain\Model\ExtractionStatus;
use Nowo\DocumentExtractKitBundle\Domain\Port\EngineKind;
use Nowo\DocumentExtractKitBundle\Tests\Support\ConfigurableTenantPolicy;
use Nowo\DocumentExtractKitBundle\Tests\Support\Extractions;
use Nowo\DocumentExtractKitBundle\Tests\Support\FakeConfigProvider;
use Nowo\DocumentExtractKitBundle\Tests\Support\FakeDocumentType;
use Nowo\DocumentExtractKitBundle\Tests\Support\FakeImageConverter;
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

use function file_exists;
use function file_get_contents;

/**
 * HEIC / HEIF before OCR (S7, Q-DX2-10): the source goes through the converter port into a private PNG copy, the
 * engines read the PNG as `image/png`, both scratch files are removed whatever happens; without a usable converter,
 * or when it refuses, the document fails with a clear code (never an in-process decode); transient failures retry.
 */
#[CoversClass(ExtractionPipeline::class)]
final class ExtractionPipelineHeicTest extends TestCase
{
    private InMemoryExtractionStore $store;

    private TempDirSourceFileStore $sources;

    private TempScratchFiles $scratch;

    private RecordingLogger $logger;

    protected function setUp(): void
    {
        $this->store   = new InMemoryExtractionStore();
        $this->sources = new TempDirSourceFileStore();
        $this->scratch = new TempScratchFiles();
        $this->logger  = new RecordingLogger();
    }

    protected function tearDown(): void
    {
        $this->sources->cleanUp();
    }

    public function testTheEnginesReadAPrivatePngCopy(): void
    {
        $this->seed('image/heic');
        $converter = new FakeImageConverter();
        $ocr       = new ScriptedExtractor('tesseract', EngineKind::Local, [static function ($input): EngineCandidate {
            self::assertSame("\x89PNG\r\n\x1a\nfake", file_get_contents($input->path));

            return ScriptedExtractor::candidate(['total' => '10.00']);
        }]);

        $status = $this->pipeline([$ocr], $converter)->process(SequentialIdGenerator::id(1));

        self::assertSame(ExtractionStatus::PendingReview, $status);
        self::assertSame(['heic bytes'], $converter->read, 'the converter got the source copy');
        self::assertSame('image/png', $ocr->inputs[0]->mediaType);
        self::assertSame($this->scratch->created, $this->scratch->removed, 'the source copy and the PNG are removed');
        self::assertCount(2, $this->scratch->removed);
        foreach ($this->scratch->created as $path) {
            self::assertFalse(file_exists($path));
        }
    }

    public function testHeifToo(): void
    {
        $this->seed('image/heif');
        $ocr = new ScriptedExtractor('tesseract', EngineKind::Local, [ScriptedExtractor::candidate(['total' => '10.00'])]);

        $this->pipeline([$ocr], new FakeImageConverter())->process(SequentialIdGenerator::id(1));

        self::assertSame('image/png', $ocr->inputs[0]->mediaType);
    }

    public function testOtherImagesAreNotConverted(): void
    {
        $this->seed('image/png');
        $converter = new FakeImageConverter();
        $ocr       = new ScriptedExtractor('tesseract', EngineKind::Local, [ScriptedExtractor::candidate(['total' => '10.00'])]);

        $this->pipeline([$ocr], $converter)->process(SequentialIdGenerator::id(1));

        self::assertSame([], $converter->paths);
        self::assertCount(1, $this->scratch->removed);
    }

    public function testNoConverterOrAnUnavailableOneFailsTheDocument(): void
    {
        $this->seed('image/heic');
        $ocr = new ScriptedExtractor('tesseract', EngineKind::Local);
        self::assertSame(ExtractionStatus::Failed, $this->pipeline([$ocr], null)->process(SequentialIdGenerator::id(1)));
        self::assertSame('converter', $this->get()->failure);

        $this->store = new InMemoryExtractionStore();
        $this->seed('image/heic');
        $converter = new FakeImageConverter(available: false);
        self::assertSame(ExtractionStatus::Failed, $this->pipeline([$ocr], $converter)->process(SequentialIdGenerator::id(1)));
        self::assertSame([], $converter->paths);
        self::assertSame([], $ocr->inputs, 'no engine sees the HEIC bytes');
        self::assertCount(2, $this->scratch->removed);
        self::assertContains('warning: Document extract: no image converter can read this HEIC / HEIF file.', $this->logger->lines());
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function refusals(): iterable
    {
        yield 'unavailable' => ['unavailable', 'converter'];
        yield 'too large' => ['too_large', 'image_too_large'];
        yield 'unreadable' => ['unreadable', 'image_unreadable'];
        yield 'process' => ['process', 'converter_failed'];
    }

    #[DataProvider('refusals')]
    public function testARefusalFailsTheDocumentWithAClearCode(string $reason, string $failure): void
    {
        $this->seed('image/heic');

        $status = $this->pipeline([new ScriptedExtractor('tesseract', EngineKind::Local)], new FakeImageConverter(failure: new EngineFailedException($reason, false, null, false)))->process(SequentialIdGenerator::id(1));

        self::assertSame(ExtractionStatus::Failed, $status);
        self::assertSame($failure, $this->get()->failure);
        self::assertCount(1, $this->scratch->removed);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function transient(): iterable
    {
        yield 'timeout' => ['timeout', 'timeout'];
        yield 'work dir' => ['work_dir', 'work_dir'];
    }

    #[DataProvider('transient')]
    public function testATransientFailureRetries(string $reason, string $failure): void
    {
        $this->seed('image/heic');

        $status = $this->pipeline([new ScriptedExtractor('tesseract', EngineKind::Local)], new FakeImageConverter(failure: new EngineFailedException($reason, true, null, false)))->process(SequentialIdGenerator::id(1));

        self::assertSame(ExtractionStatus::Deferred, $status);
        self::assertSame($failure, $this->get()->failure);

        $this->store = new InMemoryExtractionStore();
        $this->seed('image/heic', attempts: 2);
        $status = $this->pipeline([new ScriptedExtractor('tesseract', EngineKind::Local)], new FakeImageConverter(failure: new EngineFailedException($reason, true, null, false)))->process(SequentialIdGenerator::id(1));
        self::assertSame(ExtractionStatus::Failed, $status, 'the last attempt fails');
    }

    public function testAPngThatCannotBeWrittenRetries(): void
    {
        $this->seed('image/heic');
        $this->scratch->failure      = new RuntimeException('disk full');
        $this->scratch->failFromCall = 2;

        $status = $this->pipeline([new ScriptedExtractor('tesseract', EngineKind::Local)], new FakeImageConverter())->process(SequentialIdGenerator::id(1));

        self::assertSame(ExtractionStatus::Deferred, $status);
        self::assertSame('work_dir', $this->get()->failure);
        self::assertCount(1, $this->scratch->removed, 'the source copy is removed');
        self::assertContains('warning: Document extract: the converted image could not be written.', $this->logger->lines());
    }

    /**
     * @param list<ScriptedExtractor> $engines
     */
    private function pipeline(array $engines, ?FakeImageConverter $converter): ExtractionPipeline
    {
        return new ExtractionPipeline(
            $this->store,
            $this->sources,
            $this->scratch,
            new DocumentTypeRegistry([new FakeDocumentType()]),
            new EngineRegistry($engines, 'local'),
            new Settings(new FakeConfigProvider()),
            new ConfigurableTenantPolicy(),
            new ScriptedBudgetGuard(),
            new PartyMatcher(new ScriptedPartyResolver()),
            new SequentialIdGenerator(10),
            new ImmediateWriteRunner(),
            new RecordingQueue(),
            new RecordingEventDispatcher(),
            new Auditor(new RecordingAuditSink()),
            new MockClock(Extractions::NOW),
            $this->logger,
            images: $converter,
        );
    }

    private function seed(string $mediaType, int $attempts = 0): void
    {
        $doc = $this->store->put(Extractions::make(1, attempts: $attempts, mediaType: $mediaType));
        $this->sources->seed($doc->source->reference, 'heic bytes');
    }

    private function get(): Extraction
    {
        return $this->store->get(SequentialIdGenerator::id(1)) ?? throw new LogicException('Not stored.');
    }
}
